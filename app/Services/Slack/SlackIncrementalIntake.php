<?php

namespace App\Services\Slack;

use App\Jobs\ArchiveSlackOriginalJob;
use App\Models\MicrosoftFileConnection;
use App\Models\SlackIntakeFeed;
use App\Models\SlackOriginalArchive;
use App\Models\User;
use App\Services\Storage\MicrosoftFileClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Discovery progress and original-only jobs commit together for one explicitly pinned DM. */
class SlackIncrementalIntake
{
    private const FAILURE = 'Slack 자동 원본 보관을 진행하지 못했습니다. 연결·권한·고정 보관 위치·대기열을 확인해 주세요. 확인한 구간의 진행 위치는 유지됩니다.';

    private const TARGET = ['owner_user_id', 'team_id', 'slack_user_id', 'peer_user_id', 'channel_id',
        'microsoft_file_connection_id', 'provider_user_id', 'drive_id', 'folder_id', 'folder_name'];

    public function __construct(
        private readonly SlackOriginalClient $slack,
        private readonly MicrosoftFileClient $graph,
        private readonly SlackThreadArchive $archives,
        private readonly SlackWorkerRuntime $runtime,
    ) {}

    public function enable(MicrosoftFileConnection $connection, User $owner, string $from): SlackIntakeFeed
    {
        try {
            $scope = $this->scope();
            $this->assertAtomicQueue();
            $now = (int) now()->format('Uu');
            $existing = $this->feedQuery()->first();
            if (! $this->timestamp($from) || $this->micros($from) > $now
                || ($existing ? $existing->start_ts !== $from : $this->micros($from) < $now - 7 * 86400 * 1000000)) {
                throw new RuntimeException(self::FAILURE);
            }
            $freshOwner = User::find($owner->id);
            $fresh = MicrosoftFileConnection::find($connection->id);
            $this->assertIdentity($scope, $freshOwner, $fresh);
            if (blank($fresh->selected_folder_id)) {
                throw new RuntimeException(self::FAILURE);
            }
            $target = $scope + ['microsoft_file_connection_id' => $fresh->id, 'provider_user_id' => $fresh->provider_user_id,
                'drive_id' => $fresh->drive_id, 'folder_id' => $fresh->selected_folder_id, 'folder_name' => $fresh->selected_folder_name];
            // Never keep a database transaction open across provider requests.
            $folder = $this->graph->folder($fresh, $target['folder_id']);
            if (isset($folder['root']) || isset($folder['remoteItem'])) {
                throw new RuntimeException(self::FAILURE);
            }
            $this->graph->assertPrivate($fresh, $target['folder_id']);

            return DB::transaction(function () use ($target, $from, $now): SlackIntakeFeed {
                $feed = $this->feedQuery()->lockForUpdate()->first();
                $owner = User::whereKey($target['owner_user_id'])->lockForUpdate()->first();
                $connection = MicrosoftFileConnection::whereKey($target['microsoft_file_connection_id'])->lockForUpdate()->first();
                $this->assertIdentity($this->scope(), $owner, $connection, $target);
                if ($connection->selected_folder_id !== $target['folder_id'] || $connection->selected_folder_name !== $target['folder_name']) {
                    throw new RuntimeException(self::FAILURE);
                }
                // The owner row also serializes concurrent first-time enables.
                $feed ??= $this->feedQuery()->lockForUpdate()->first();
                if ($feed) {
                    if ($feed->only(self::TARGET) != $target || $feed->start_ts !== $from) {
                        throw new RuntimeException(self::FAILURE);
                    }
                    $feed->update(['enabled' => true]);

                    return $feed;
                }

                if ($this->micros($from) < $now - 7 * 86400 * 1000000) {
                    throw new RuntimeException(self::FAILURE);
                }

                return SlackIntakeFeed::create($target + ['start_ts' => $from, 'discovered_through' => $from, 'enabled' => true]);
            });
        } catch (Throwable) {
            throw new RuntimeException(self::FAILURE);
        }
    }

    public function disable(): ?SlackIntakeFeed
    {
        return DB::transaction(function (): ?SlackIntakeFeed {
            $feed = $this->feedQuery()->lockForUpdate()->first();
            if ($feed) {
                $feed->update(['enabled' => false]);
                // Already running original preservation may finish; stale queued jobs must not revive on re-enable.
                SlackOriginalArchive::where('intake_feed_id', $feed->id)->where('intake_state', 'queued')
                    ->update(['intake_state' => 'cancelled', 'intake_request_id' => null]);
            }

            return $feed;
        });
    }

    /** Metadata only. A discovered boundary never means its files have been copied. */
    public function status(): array
    {
        $feed = $this->feedQuery()->first();
        $owner = User::find((int) config('slack-intake.owner_user_id'));
        if (! $feed || ! $owner || $owner->account_status !== 'active') {
            return ['exists' => false, 'enabled' => false, 'configured' => $this->slack->configured()];
        }
        $connection = MicrosoftFileConnection::find($feed->microsoft_file_connection_id);
        if (! $connection || (int) $connection->user_id !== (int) $feed->owner_user_id
            || $connection->provider_user_id !== $feed->provider_user_id || $connection->drive_id !== $feed->drive_id
            || $feed->slack_user_id !== config('slack-intake.user_id') || $feed->peer_user_id !== config('slack-intake.peer_user_id')) {
            return ['exists' => false, 'enabled' => false, 'configured' => false];
        }
        $counts = array_fill_keys(['total', 'queued', 'processing', 'verified', 'failed', 'cancelled'], 0);
        foreach ($this->receipts($feed)->where('intake_feed_id', $feed->id)
            ->selectRaw('intake_state, count(*) AS aggregate')->groupBy('intake_state')->get() as $row) {
            $counts['total'] += (int) $row->aggregate;
            if (array_key_exists((string) $row->intake_state, $counts)) {
                $counts[$row->intake_state] += (int) $row->aggregate;
            }
        }

        return ['exists' => true, 'enabled' => $feed->enabled, 'configured' => $this->slack->configured() && $this->graph->configured(),
            'connection_active' => $connection->status === 'active' && $connection->client_id === config('services.microsoft_files.client_id')
                && in_array('Files.ReadWrite', preg_split('/\s+/', trim((string) $connection->granted_scopes)) ?: [], true), 'start_ts' => $feed->start_ts,
            'discovered_through' => $feed->discovered_through, 'folder_name' => $feed->folder_name,
            'last_polled_at' => $feed->last_polled_at?->toIso8601String(),
            'last_error' => $feed->last_error === null ? null : self::FAILURE, 'counts' => $counts];
    }

    public function poll(): array
    {
        $feed = $this->feedQuery()->first();
        if (! $feed || ! $feed->enabled || config('slack-intake.enabled') !== true) {
            return ['status' => 'disabled', 'queued' => 0, 'cursor_advanced' => false];
        }
        $cursor = $feed->discovered_through;
        try {
            $scope = $this->scope();
            $this->assertIdentity($scope, User::find($feed->owner_user_id), MicrosoftFileConnection::find($feed->microsoft_file_connection_id), $feed->only(self::TARGET));
            $this->assertAtomicQueue();
            if ($this->pending($feed) >= 100) {
                return ['status' => 'backpressure', 'queued' => 0, 'cursor_advanced' => false];
            }
            if (! $this->timestamp($cursor) || $this->micros($cursor) > (int) now()->format('Uu')) {
                throw new RuntimeException(self::FAILURE);
            }
            $latest = $this->formatMicros(min((int) now()->format('Uu') - 2000000, $this->micros($cursor) + 86400 * 1000000));
            $anchors = [];
            if (strcmp($latest, $cursor) > 0) {
                $window = $this->slack->historyWindow($feed->channel_id, $cursor, $latest);
                $anchors = $this->validateWindow($window, $cursor, $latest);
            } else {
                $latest = $cursor;
            }

            return DB::transaction(function () use ($feed, $cursor, $latest, $anchors, $scope): array {
                $current = SlackIntakeFeed::whereKey($feed->id)->lockForUpdate()->first();
                if (! $current || ! $current->enabled || $current->discovered_through !== $cursor) {
                    return ['status' => 'stale', 'queued' => 0, 'cursor_advanced' => false];
                }
                if ($current->only(self::TARGET) != $feed->only(self::TARGET) || $this->scope() !== $scope) {
                    throw new RuntimeException(self::FAILURE);
                }
                $owner = User::whereKey($current->owner_user_id)->lockForUpdate()->first();
                $connection = MicrosoftFileConnection::whereKey($current->microsoft_file_connection_id)->lockForUpdate()->first();
                $this->assertIdentity($scope, $owner, $connection, $current->only(self::TARGET));
                $this->assertAtomicQueue();
                $pending = $this->pending($current);
                $queued = [];
                foreach ($anchors as $anchor) {
                    $receipt = $this->archives->reservePinned($anchor, $connection, $owner, $current->only(self::TARGET));
                    $this->assertFeed($receipt, $current);
                    if (! in_array($receipt->intake_state, [null, 'cancelled'], true)) {
                        continue;
                    }
                    if ($pending + count($queued) >= 100) {
                        // Throwing rolls back reservations and any prior pushes from this window.
                        throw new RuntimeException(self::FAILURE, 429);
                    }
                    $this->enqueue($receipt, $current);
                    $queued[] = $anchor;
                }
                if ($pending + count($queued) < 100) {
                    $due = $this->receipts($current)->whereNotIn('anchor_ts', $queued)
                        ->where(fn (Builder $q) => $q->whereNull('intake_feed_id')->orWhere('intake_feed_id', $current->id))
                        ->where(function (Builder $q): void {
                            $q->whereNull('intake_state')->orWhere('intake_state', 'cancelled')
                                ->orWhere(fn (Builder $q) => $q->where('intake_state', 'verified')
                                    // Query bindings otherwise drop the timezone offset before PostgreSQL sees them.
                                    ->where('intake_checked_at', '<=', now()->subHour()->format('Y-m-d H:i:sP')));
                        })->orderByRaw('intake_checked_at ASC NULLS FIRST')->orderBy('id')->lockForUpdate()->first();
                    if ($due) {
                        $receipt = $this->archives->reservePinned($due->anchor_ts, $connection, $owner, $current->only(self::TARGET));
                        $this->assertFeed($receipt, $current);
                        $this->enqueue($receipt, $current);
                        $queued[] = $receipt->anchor_ts;
                    }
                }
                $current->update(['discovered_through' => $latest, 'last_polled_at' => now(), 'last_error' => null]);

                return ['status' => 'polled', 'queued' => count($queued), 'cursor_advanced' => $latest !== $cursor,
                    'discovered_through' => $latest];
            });
        } catch (Throwable $error) {
            if ($error instanceof RuntimeException && $error->getCode() === 429 && $error->getMessage() === self::FAILURE) {
                return ['status' => 'backpressure', 'queued' => 0, 'cursor_advanced' => false];
            }
            // Never copy provider bodies, tokens, file URLs or exception chains into receipts/logs.
            try {
                SlackIntakeFeed::whereKey($feed->id)->where('enabled', true)->where('discovered_through', $cursor)
                    ->update(['last_polled_at' => now()->format('Y-m-d H:i:sP'), 'last_error' => self::FAILURE]);
            } catch (Throwable) {
                // An unavailable database cannot save diagnostics; still expose only the fixed error.
            }
            throw new RuntimeException(self::FAILURE);
        }
    }

    private function enqueue(SlackOriginalArchive $receipt, SlackIntakeFeed $feed): void
    {
        $request = (string) Str::uuid();
        $receipt->update(['intake_feed_id' => $feed->id, 'intake_request_id' => $request, 'intake_state' => 'queued',
            'intake_requested_at' => now(), 'intake_error' => null]);
        Bus::dispatch((new ArchiveSlackOriginalJob($receipt->id, $request))
            ->onConnection('document-analysis')->onQueue('chat-files')->beforeCommit());
    }

    private function assertFeed(SlackOriginalArchive $receipt, SlackIntakeFeed $feed): void
    {
        if ($receipt->intake_feed_id !== null && (int) $receipt->intake_feed_id !== (int) $feed->id) {
            throw new RuntimeException(self::FAILURE);
        }
    }

    private function assertAtomicQueue(): void
    {
        $queue = Queue::connection('document-analysis');
        $configured = config('queue.connections.document-analysis');
        if (! $queue instanceof DatabaseQueue || ! is_array($configured)
            || ($configured['driver'] ?? null) !== 'database' || ($configured['table'] ?? null) !== 'jobs'
            || ($queue->getConfig()['driver'] ?? null) !== 'database' || ($queue->getConfig()['table'] ?? null) !== 'jobs'
            || (int) ($configured['retry_after'] ?? 0) < 900 || (int) ($queue->getConfig()['retry_after'] ?? 0) < 900
            || DB::connection($configured['connection'] ?? null) !== (new SlackIntakeFeed)->getConnection()
            || $queue->getDatabase() !== (new SlackIntakeFeed)->getConnection()
            || (new SlackOriginalArchive)->getConnection() !== (new SlackIntakeFeed)->getConnection()
            || ! $this->runtime->supportsTimeouts()) {
            throw new RuntimeException(self::FAILURE);
        }
    }

    private function feedQuery(): Builder
    {
        return SlackIntakeFeed::where('owner_user_id', (int) config('slack-intake.owner_user_id'))
            ->where('team_id', (string) config('slack-intake.team_id'))->where('channel_id', (string) config('slack-intake.channel_id'));
    }

    private function receipts(SlackIntakeFeed $feed): Builder
    {
        return SlackOriginalArchive::query()->where($feed->only(self::TARGET));
    }

    private function pending(SlackIntakeFeed $feed): int
    {
        return $this->receipts($feed)->where('intake_feed_id', $feed->id)->whereIn('intake_state', ['queued', 'processing'])->count();
    }

    private function scope(): array
    {
        if (! $this->slack->configured() || ! $this->graph->configured()) {
            throw new RuntimeException(self::FAILURE);
        }

        return ['owner_user_id' => (int) config('slack-intake.owner_user_id'), 'team_id' => config('slack-intake.team_id'),
            'slack_user_id' => config('slack-intake.user_id'), 'peer_user_id' => config('slack-intake.peer_user_id'),
            'channel_id' => config('slack-intake.channel_id')];
    }

    private function assertIdentity(array $scope, ?User $owner, ?MicrosoftFileConnection $connection, ?array $target = null): void
    {
        if (! $owner || $owner->account_status !== 'active' || (int) $owner->id !== $scope['owner_user_id']
            || ! $connection || $connection->status !== 'active' || (int) $connection->user_id !== (int) $owner->id
            || blank($connection->provider_user_id) || blank($connection->drive_id)
            || $connection->client_id !== config('services.microsoft_files.client_id')) {
            throw new RuntimeException(self::FAILURE);
        }
        if ($target !== null && (array_intersect_key($target, $scope) != $scope
            || (int) $target['microsoft_file_connection_id'] !== (int) $connection->id
            || $target['provider_user_id'] !== $connection->provider_user_id || $target['drive_id'] !== $connection->drive_id
            || blank($target['folder_id']))) {
            throw new RuntimeException(self::FAILURE);
        }
    }

    private function validateWindow(array $window, string $oldest, string $latest): array
    {
        $anchors = $window['anchors'] ?? null;
        if (($window['complete'] ?? null) !== true || ($window['oldest'] ?? null) !== $oldest || ($window['latest'] ?? null) !== $latest
            || ! is_array($anchors) || ! array_is_list($anchors) || count($anchors) > 100 || ($window['message_count'] ?? null) !== count($anchors)) {
            throw new RuntimeException(self::FAILURE);
        }
        $previous = null;
        foreach ($anchors as $anchor) {
            if (! $this->timestamp($anchor) || strcmp($anchor, $oldest) < 0 || strcmp($anchor, $latest) > 0
                || ($previous !== null && strcmp($anchor, $previous) <= 0)) {
                throw new RuntimeException(self::FAILURE);
            }
            $previous = $anchor;
        }

        return $anchors;
    }

    private function timestamp(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9]{10}\.[0-9]{6}$/D', $value) === 1;
    }

    private function micros(string $timestamp): int
    {
        return (int) str_replace('.', '', $timestamp);
    }

    private function formatMicros(int $value): string
    {
        return sprintf('%010d.%06d', intdiv($value, 1000000), $value % 1000000);
    }
}
