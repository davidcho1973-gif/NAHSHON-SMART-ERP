<?php

namespace App\Services\Slack;

use App\Models\MicrosoftFileConnection;
use App\Models\SlackIntakeFeed;
use App\Models\SlackOriginalArchive;
use App\Models\SlackOriginalArchiveItem;
use App\Models\User;
use App\Services\Storage\MicrosoftFileClient;
use App\Services\Storage\OneDriveVerifiedStorage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Explicit, private source preservation. No document intake, AI, chat or business writes. */
class SlackThreadArchive
{
    public const MAX_FILE_BYTES = 50 * 1024 * 1024;

    public const MAX_TOTAL_BYTES = 100 * 1024 * 1024;

    public const QUEUED_LOCK_SECONDS = 660;

    private const PINNED_FIELDS = ['owner_user_id', 'team_id', 'slack_user_id', 'peer_user_id', 'channel_id',
        'microsoft_file_connection_id', 'provider_user_id', 'drive_id', 'folder_id', 'folder_name'];

    private const FAILURE = 'Slack 원본 보관을 완료하지 못했습니다. 저장된 원본과 성공한 보관 기록은 유지됩니다. 연결·권한·파일 제한을 확인한 뒤 같은 요청을 재시도해 주세요.';

    public function __construct(
        private readonly SlackOriginalClient $slack,
        private readonly MicrosoftFileClient $graph,
        private readonly OneDriveVerifiedStorage $storage,
    ) {}

    public function archive(string $anchor, MicrosoftFileConnection $connection, User $actor): array
    {
        $key = $this->lockKey($anchor, $actor);

        try {
            // A host-local application cache cannot serialize archives across servers.
            return Cache::store('database')->lock('slack-original-archive:'.$key, 3600)->block(3, function () use ($anchor, $connection, $actor): array {
                $archive = $this->receipt($anchor, $connection, $actor);

                return $this->preserve($archive, $actor);
            });
        } catch (Throwable) {
            // Provider exceptions may contain private text, download URLs or credentials.
            throw new RuntimeException(self::FAILURE);
        }
    }

    /** Reserve immutable source/destination metadata inside the caller's intake transaction. */
    public function reservePinned(string $anchor, MicrosoftFileConnection $connection, User $actor, array $target): SlackOriginalArchive
    {
        $this->lockKey($anchor, $actor);

        return $this->receipt($anchor, $connection, $actor, target: $target);
    }

    /** Process only the existing generation; no discovery or replacement receipt is allowed. */
    public function archiveQueued(int $archiveId, string $requestId): ?array
    {
        try {
            $snapshot = SlackOriginalArchive::find($archiveId);
            if (! $snapshot || $snapshot->intake_request_id !== $requestId
                || ! in_array($snapshot->intake_state, ['queued', 'processing'], true)) {
                return null;
            }
            $key = hash('sha256', implode(':', [$snapshot->owner_user_id, $snapshot->team_id, $snapshot->channel_id, $snapshot->anchor_ts]));
            $lock = Cache::store('database')->lock('slack-original-archive:'.$key, self::QUEUED_LOCK_SECONDS);
            if (! $lock->get()) {
                throw new SlackArchiveBusy;
            }
            try {
                $run = DB::transaction(function () use ($snapshot, $requestId): ?array {
                    // The poller uses the same row-lock order. Never hold this
                    // transaction open while fetching source or remote bytes.
                    $feed = SlackIntakeFeed::whereKey($snapshot->intake_feed_id)->lockForUpdate()->first();
                    $actor = User::whereKey($snapshot->owner_user_id)->lockForUpdate()->first();
                    $connection = MicrosoftFileConnection::whereKey($snapshot->microsoft_file_connection_id)->lockForUpdate()->first();
                    $current = SlackOriginalArchive::whereKey($snapshot->id)->lockForUpdate()->first();
                    if (! $current || $current->intake_request_id !== $requestId
                        || ! in_array($current->intake_state, ['queued', 'processing'], true)) {
                        return null;
                    }
                    if (! $feed || ! $actor || ! $connection || (int) $current->intake_feed_id !== (int) $feed->id) {
                        throw new RuntimeException(self::FAILURE);
                    }
                    if (! $feed->enabled) {
                        $current->update(['intake_state' => 'cancelled', 'intake_checked_at' => now(), 'intake_error' => null]);

                        return null;
                    }
                    $this->lockKey($current->anchor_ts, $actor);
                    $target = $this->pinnedTarget($feed->only(self::PINNED_FIELDS), $connection, $actor);
                    $this->assertSameTarget($current, $target);
                    $this->connection($current, $actor);
                    $current->update(['intake_state' => 'processing', 'intake_error' => null]);

                    return [$current, $actor];
                });
                if ($run === null) {
                    return null;
                }
                [$archive, $actor] = $run;
                $result = $this->preserve($archive, $actor);
                SlackOriginalArchive::whereKey($archiveId)->where('intake_request_id', $requestId)
                    ->where('intake_state', 'processing')->update([
                        'intake_state' => 'verified', 'intake_checked_at' => now()->format('Y-m-d H:i:sP'), 'intake_error' => null,
                    ]);

                return $result;
            } finally {
                $lock->release();
            }
        } catch (SlackArchiveBusy $error) {
            throw $error;
        } catch (Throwable) {
            throw new RuntimeException(self::FAILURE);
        }
    }

    public function markQueuedFailed(int $archiveId, string $requestId): void
    {
        SlackOriginalArchive::whereKey($archiveId)->where('intake_request_id', $requestId)
            ->whereIn('intake_state', ['queued', 'processing'])->update([
                'intake_state' => 'failed', 'intake_checked_at' => now()->format('Y-m-d H:i:sP'), 'intake_error' => self::FAILURE,
            ]);
    }

    /** One preservation path for manual and queued requests. */
    private function preserve(SlackOriginalArchive $archive, User $actor): array
    {
        $anchor = $archive->anchor_ts;
        try {
            $archive->update(['status' => 'collecting', 'error' => null]);
            $messages = $this->slack->thread($archive->channel_id, $anchor);
            $this->connection($archive, $actor);
            if ($messages === [] || count($messages) > 100) {
                throw new RuntimeException(self::FAILURE);
            }
            $snapshot = $this->snapshot($archive, $messages);
            $snapshotBytes = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (strlen($snapshotBytes) > self::MAX_FILE_BYTES) {
                throw new RuntimeException(self::FAILURE);
            }
            // Keep received source even when an attachment cannot be copied.
            $items = [$this->original($archive, 'thread', $anchor, 'thread-'.$anchor.'.json', 'application/json', $snapshotBytes, [])];
            if ($snapshot['unsupported_content'] ?? false) {
                throw new RuntimeException(self::FAILURE);
            }
            $references = [];
            foreach ($messages as $message) {
                foreach (($message['files'] ?? []) as $reference) {
                    if (! is_array($reference) || ! is_string($reference['id'] ?? null) || $reference['id'] === '') {
                        throw new RuntimeException(self::FAILURE);
                    }
                    $references[$reference['id']] = $reference;
                }
            }
            if (count($references) > 20) {
                throw new RuntimeException(self::FAILURE);
            }
            $total = strlen($snapshotBytes);
            foreach ($references as $reference) {
                $this->connection($archive, $actor);
                $file = $this->slack->file($reference);
                if (($file['id'] ?? null) !== $reference['id'] || ! is_string($file['bytes'] ?? null)
                    || strlen($file['bytes']) > self::MAX_FILE_BYTES) {
                    throw new RuntimeException(self::FAILURE);
                }
                $total += strlen($file['bytes']);
                if ($total > self::MAX_TOTAL_BYTES) {
                    throw new RuntimeException(self::FAILURE);
                }
                $this->connection($archive, $actor);
                $items[] = $this->original($archive, 'file', $file['id'], (string) ($file['name'] ?? 'original.bin'),
                    (string) ($file['mime_type'] ?? 'application/octet-stream'), $file['bytes'], $this->safeFile($reference));
            }
            // Preserve earlier received versions when upstream contents change.
            $currentIds = array_map(fn (SlackOriginalArchiveItem $item): int => $item->id, $items);
            $previous = $archive->items()->where('status', '!=', 'verified')->whereNotIn('id', $currentIds)
                ->orderBy('id')->limit(22)->get();
            $items = array_merge($items, $previous->all());
            $total = $this->validateBatch($items);
            $this->assertDestination($archive, $actor);
            $archive->update(['status' => 'saving']);
            foreach ($items as $item) {
                $this->store($archive, $item, $actor);
            }
            if ($archive->items()->where('status', '!=', 'verified')->exists()) {
                throw new RuntimeException(self::FAILURE);
            }
            $archive->update(['status' => 'verified', 'last_archived_at' => now(), 'error' => null]);

            return ['archive_id' => $archive->id, 'status' => 'verified', 'items' => count($items),
                'verified' => count($items), 'files' => count(array_filter($items, fn (SlackOriginalArchiveItem $item): bool => $item->kind === 'file')),
                'bytes' => $total, 'remaining' => 0, 'source_refreshed' => true, 'source_complete' => true];
        } catch (Throwable) {
            $archive->update(['status' => 'failed', 'error' => self::FAILURE]);
            throw new RuntimeException(self::FAILURE);
        }
    }

    /** Retry already received bytes for this anchor, even after Slack removes its source. */
    public function retryStored(string $anchor, MicrosoftFileConnection $connection, User $actor): array
    {
        $key = $this->lockKey($anchor, $actor);

        try {
            return Cache::store('database')->lock('slack-original-archive:'.$key, 3600)->block(3, function () use ($anchor, $connection, $actor): array {
                $archive = $this->receipt($anchor, $connection, $actor, create: false);
                try {
                    if (! $archive->items()->exists()) {
                        throw new RuntimeException(self::FAILURE);
                    }
                    $items = [];
                    $total = 0;
                    foreach ($archive->items()->where('status', '!=', 'verified')->orderBy('id')->limit(21)->get() as $item) {
                        if ($item->file_size < 0 || $item->file_size > self::MAX_FILE_BYTES) {
                            throw new RuntimeException(self::FAILURE);
                        }
                        if ($total + $item->file_size > self::MAX_TOTAL_BYTES) {
                            break;
                        }
                        $total += $item->file_size;
                        $items[] = $item;
                    }
                    // Read and hash every selected original before any Graph request. Missing
                    // or corrupted local bytes cannot be restored without fetching the source.
                    $total = $this->validateBatch($items);
                    if ($items !== []) {
                        $this->assertDestination($archive, $actor);
                        $archive->update(['status' => 'saving', 'error' => null]);
                        foreach ($items as $item) {
                            $this->store($archive, $item, $actor);
                        }
                    }
                    $this->connection($archive, $actor);
                    $remaining = $archive->items()->where('status', '!=', 'verified')->count();
                    $status = $remaining === 0 ? 'stored_verified' : 'partial';
                    $archive->update(['status' => $status, 'error' => null,
                        'last_archived_at' => $remaining === 0 && $items !== [] ? now() : $archive->last_archived_at]);

                    // A stored-only retry cannot prove upstream attachments or replies were complete.
                    return ['archive_id' => $archive->id, 'status' => $status, 'items' => count($items),
                        'verified' => count($items), 'files' => count(array_filter($items, fn (SlackOriginalArchiveItem $item): bool => $item->kind === 'file')),
                        'bytes' => $total, 'remaining' => $remaining, 'source_refreshed' => false, 'source_complete' => false];
                } catch (Throwable) {
                    $archive->update(['status' => 'failed', 'error' => self::FAILURE]);
                    throw new RuntimeException(self::FAILURE);
                }
            });
        } catch (Throwable) {
            throw new RuntimeException(self::FAILURE);
        }
    }

    private function lockKey(string $anchor, User $actor): string
    {
        $this->authorize($actor);
        if (! preg_match('/^[0-9]{10}\.[0-9]{6}$/D', $anchor)) {
            throw new RuntimeException('보관할 Slack 메시지 식별자를 확인해 주세요.');
        }

        return hash('sha256', implode(':', [$actor->id, config('slack-intake.team_id'), config('slack-intake.channel_id'), $anchor]));
    }

    /** @param list<SlackOriginalArchiveItem> $items */
    private function validateBatch(array $items): int
    {
        if (count($items) > 21) {
            throw new RuntimeException(self::FAILURE);
        }
        $total = 0;
        foreach ($items as $item) {
            if ($item->file_size < 0 || $item->file_size > self::MAX_FILE_BYTES) {
                throw new RuntimeException(self::FAILURE);
            }
            $total += $item->file_size;
            if ($total > self::MAX_TOTAL_BYTES) {
                throw new RuntimeException(self::FAILURE);
            }
        }
        foreach ($items as $item) {
            $this->readOriginal($item);
        }

        return $total;
    }

    private function assertDestination(SlackOriginalArchive $archive, User $actor): void
    {
        $current = $this->connection($archive, $actor);
        $folder = $this->graph->folder($current, $archive->folder_id);
        if (isset($folder['root']) || isset($folder['remoteItem'])) {
            throw new RuntimeException(self::FAILURE);
        }
        $this->graph->assertPrivate($current, $archive->folder_id);
    }

    private function authorize(User $actor): void
    {
        $fresh = $actor->exists ? User::find($actor->id) : null;
        if (! config('slack-intake.enabled') || ! $fresh || $fresh->account_status !== 'active'
            || (int) $fresh->id !== (int) config('slack-intake.owner_user_id')) {
            throw new RuntimeException('지정된 활성 소유자만 Slack 원본 보관을 요청할 수 있습니다.');
        }
        foreach (['team_id', 'user_id', 'peer_user_id', 'channel_id'] as $field) {
            if (! is_string(config('slack-intake.'.$field)) || config('slack-intake.'.$field) === '') {
                throw new RuntimeException('Slack 원본 보관의 고정 수신 범위를 확인해 주세요.');
            }
        }
    }

    private function receipt(string $anchor, MicrosoftFileConnection $connection, User $actor, bool $create = true, ?array $target = null): SlackOriginalArchive
    {
        return DB::transaction(function () use ($anchor, $connection, $actor, $create, $target): SlackOriginalArchive {
            $actor = $actor->exists ? User::whereKey($actor->id)->lockForUpdate()->first() : null;
            if (! $actor) {
                throw new RuntimeException(self::FAILURE);
            }
            $this->authorize($actor);
            $fresh = $connection->exists ? MicrosoftFileConnection::whereKey($connection->id)->lockForUpdate()->first() : null;
            if (! $fresh || $fresh->status !== 'active' || (int) $fresh->user_id !== (int) $actor->id) {
                throw new RuntimeException(self::FAILURE);
            }
            $pinned = $target === null ? null : $this->pinnedTarget($target, $fresh, $actor);
            $archive = SlackOriginalArchive::where('owner_user_id', $actor->id)
                ->where('team_id', config('slack-intake.team_id'))->where('channel_id', config('slack-intake.channel_id'))
                ->where('anchor_ts', $anchor)->lockForUpdate()->first();
            if ($archive) {
                if ((int) $archive->microsoft_file_connection_id !== (int) $connection->id) {
                    throw new RuntimeException(self::FAILURE);
                }
                $this->connection($archive, $actor);
                if ($pinned !== null) {
                    $this->assertSameTarget($archive, $pinned);
                }

                return $archive;
            }
            if (! $create) {
                throw new RuntimeException(self::FAILURE);
            }
            if (! $this->graph->configured() || ! $fresh || $fresh->status !== 'active'
                || (int) $fresh->user_id !== (int) $actor->id || ($pinned === null && blank($fresh->selected_folder_id))
                || blank($fresh->provider_user_id) || blank($fresh->drive_id)) {
                throw new RuntimeException(self::FAILURE);
            }

            return SlackOriginalArchive::create([
                'uuid' => (string) Str::uuid(), 'owner_user_id' => $actor->id,
                'team_id' => config('slack-intake.team_id'), 'slack_user_id' => config('slack-intake.user_id'),
                'peer_user_id' => config('slack-intake.peer_user_id'), 'channel_id' => config('slack-intake.channel_id'), 'anchor_ts' => $anchor,
                'microsoft_file_connection_id' => $fresh->id, 'provider_user_id' => $fresh->provider_user_id,
                'drive_id' => $fresh->drive_id, 'folder_id' => $pinned['folder_id'] ?? $fresh->selected_folder_id,
                'folder_name' => $pinned !== null ? $pinned['folder_name'] : $fresh->selected_folder_name,
                'status' => $pinned === null ? 'collecting' : 'queued',
            ]);
        });
    }

    private function pinnedTarget(array $target, MicrosoftFileConnection $connection, User $actor): array
    {
        $this->authorize($actor);
        foreach (self::PINNED_FIELDS as $field) {
            if (! array_key_exists($field, $target)) {
                throw new RuntimeException(self::FAILURE);
            }
        }
        if ((int) $target['owner_user_id'] !== (int) $actor->id
            || (int) $target['microsoft_file_connection_id'] !== (int) $connection->id
            || (int) $connection->user_id !== (int) $actor->id || $connection->status !== 'active'
            || $target['team_id'] !== config('slack-intake.team_id')
            || $target['slack_user_id'] !== config('slack-intake.user_id')
            || $target['peer_user_id'] !== config('slack-intake.peer_user_id')
            || $target['channel_id'] !== config('slack-intake.channel_id')
            || $target['provider_user_id'] !== $connection->provider_user_id || blank($connection->provider_user_id)
            || $target['drive_id'] !== $connection->drive_id || blank($connection->drive_id)
            || ! is_string($target['folder_id']) || trim($target['folder_id']) === ''
            || strlen($target['folder_id']) > 255
            || ($target['folder_name'] !== null && ! is_string($target['folder_name']))) {
            throw new RuntimeException(self::FAILURE);
        }

        return array_intersect_key($target, array_flip(self::PINNED_FIELDS));
    }

    private function assertSameTarget(SlackOriginalArchive $archive, array $target): void
    {
        foreach (self::PINNED_FIELDS as $field) {
            $same = in_array($field, ['owner_user_id', 'microsoft_file_connection_id'], true)
                ? (int) $archive->{$field} === (int) $target[$field]
                : $archive->{$field} === $target[$field];
            if (! $same) {
                throw new RuntimeException(self::FAILURE);
            }
        }
    }

    private function connection(SlackOriginalArchive $archive, User $actor): MicrosoftFileConnection
    {
        $this->authorize($actor);
        $connection = MicrosoftFileConnection::find($archive->microsoft_file_connection_id);
        if ((int) $archive->owner_user_id !== (int) $actor->id || $archive->team_id !== config('slack-intake.team_id')
            || $archive->slack_user_id !== config('slack-intake.user_id') || $archive->peer_user_id !== config('slack-intake.peer_user_id')
            || $archive->channel_id !== config('slack-intake.channel_id') || ! $connection || $connection->status !== 'active'
            || (int) $connection->user_id !== (int) $actor->id || $connection->provider_user_id !== $archive->provider_user_id
            || $connection->drive_id !== $archive->drive_id) {
            throw new RuntimeException(self::FAILURE);
        }

        return $connection;
    }

    private function snapshot(SlackOriginalArchive $archive, array $messages): array
    {
        $safe = [];
        $unsupported = false;
        foreach ($messages as $message) {
            if (! is_array($message) || ! is_string($message['ts'] ?? null)) {
                throw new RuntimeException(self::FAILURE);
            }
            $item = $this->scalars($message, ['type', 'subtype', 'user', 'text', 'ts', 'thread_ts', 'client_msg_id', 'parent_user_id', 'reply_count']);
            if (isset($message['edited']) && is_array($message['edited'])) {
                $item['edited'] = $this->scalars($message['edited'], ['user', 'ts']);
            }
            $allowedFiles = array_values(array_filter(array_map(fn ($file) => is_array($file) ? ($file['id'] ?? null) : null, $message['files'] ?? []), 'is_string'));
            foreach (['blocks', 'attachments'] as $field) {
                if (array_key_exists($field, $message)) {
                    if (! is_array($message[$field])) {
                        $unsupported = true;
                        $item[$field] = ['unsupported_content' => true];
                    } else {
                        $item[$field] = $this->structuredContent($message[$field], $unsupported, $allowedFiles);
                    }
                }
            }
            $item['files'] = [];
            foreach (($message['files'] ?? []) as $file) {
                $item['files'][] = is_array($file) ? $this->safeFile($file) : ['unsupported_reference' => true];
            }
            $safe[] = $item;
        }
        usort($safe, fn (array $left, array $right): int => strcmp($left['ts'], $right['ts']));

        return ['format' => 'slack-thread-snapshot-v1', 'team_id' => $archive->team_id,
            'channel_id' => $archive->channel_id, 'anchor_ts' => $archive->anchor_ts, 'messages' => $safe,
            'unsupported_content' => $unsupported];
    }

    /** Preserve Block Kit and legacy attachment content, not transport credentials or file URLs. */
    private function structuredContent(array $source, bool &$unsupported, array $allowedFiles, int $depth = 0): array
    {
        if ($depth > 20) {
            $unsupported = true;

            return ['unsupported_content' => true];
        }
        if (array_is_list($source)) {
            return array_map(function ($value) use (&$unsupported, $allowedFiles, $depth) {
                if (is_array($value)) {
                    return $this->structuredContent($value, $unsupported, $allowedFiles, $depth + 1);
                }

                return is_scalar($value) || $value === null ? $value : null;
            }, $source);
        }
        $allowed = ['type', 'block_id', 'text', 'elements', 'fields', 'accessory', 'style', 'indent', 'border',
            'url', 'image_url', 'alt_text', 'emoji', 'verbatim', 'fallback', 'value', 'label', 'title', 'description',
            'options', 'option_groups', 'initial_option', 'initial_options', 'placeholder', 'confirm', 'action_id',
            'user_id', 'channel_id', 'usergroup_id', 'name', 'unicode', 'range', 'timestamp', 'format', 'color', 'slack_file', 'id',
            'bold', 'italic', 'strike', 'code', 'pretext', 'title_link', 'author_name', 'author_link', 'footer', 'ts',
            'mrkdwn_in', 'short', 'blocks', 'video_url', 'thumbnail_url', 'author_icon', 'footer_icon',
            'image_width', 'image_height', 'image_bytes', 'service_name', 'service_url',
            'rows', 'column_settings', 'align', 'is_wrapped', 'wrap', 'number'];
        $safe = [];
        // A new content container must not silently disappear while the receipt says verified.
        // Transport-only fields are deliberately excluded; unknown content needs explicit support.
        $transport = ['token', 'access_token', 'refresh_token', 'url_private', 'url_private_download',
            'permalink_public', 'thumb_64', 'thumb_80', 'thumb_160', 'thumb_360', 'thumb_720', 'thumb_1024'];
        $unknown = array_values(array_diff(array_keys($source), $allowed, $transport));
        $types = ['section', 'divider', 'image', 'actions', 'context', 'input', 'file', 'header', 'video', 'markdown',
            'rich_text', 'rich_text_section', 'rich_text_list', 'rich_text_quote', 'rich_text_preformatted', 'table',
            'plain_text', 'mrkdwn', 'text', 'link', 'emoji', 'user', 'channel', 'usergroup', 'broadcast', 'date', 'color',
            'raw_text', 'raw_number', 'button', 'overflow', 'static_select', 'multi_static_select', 'external_select',
            'multi_external_select', 'users_select', 'multi_users_select', 'conversations_select',
            'multi_conversations_select', 'channels_select', 'multi_channels_select', 'datepicker', 'datetimepicker',
            'timepicker', 'checkboxes', 'radio_buttons', 'plain_text_input', 'number_input', 'url_text_input',
            'email_text_input', 'rich_text_input', 'workflow_button', 'icon_button', 'feedback_buttons'];
        if ($unknown !== [] || (isset($source['type']) && ! in_array($source['type'], $types, true))) {
            $unsupported = true;
            $safe['unsupported_content'] = true;
        }
        foreach ($allowed as $key) {
            if (! array_key_exists($key, $source)) {
                continue;
            }
            $value = $source[$key];
            if ($key === 'slack_file' && (! is_array($value) || ! in_array($value['id'] ?? null, $allowedFiles, true))) {
                $safe['unsupported_private_media'] = true;
                $unsupported = true;

                continue;
            }
            if (is_string($value) && in_array($key, ['url', 'image_url', 'title_link', 'author_link', 'video_url', 'thumbnail_url', 'author_icon', 'footer_icon', 'service_url'], true)
                && $this->privateFileUrl($value)) {
                if (preg_match('~/files-pri/[^/]*-(F[A-Z0-9]+)(?:/|$)~', (string) parse_url($value, PHP_URL_PATH), $match)
                    && in_array($match[1], $allowedFiles, true)) {
                    $safe[$key.'_slack_file_id'] = $match[1];
                } else {
                    // A private image embedded only in a block is not a successfully archived file.
                    $safe['unsupported_private_media'] = true;
                    $unsupported = true;
                }

                continue;
            }
            if (is_string($value) && in_array($key, ['image_url', 'video_url'], true)) {
                // An external image URL is only a reference; its bytes were not received.
                $unsupported = true;
                $safe['unsupported_external_media'] = true;
            }
            if (is_array($value)) {
                $safe[$key] = $this->structuredContent($value, $unsupported, $allowedFiles, $depth + 1);
            } elseif (is_scalar($value) || $value === null) {
                $safe[$key] = $value;
            }
        }

        return $safe;
    }

    private function privateFileUrl(string $value): bool
    {
        $host = strtolower((string) parse_url($value, PHP_URL_HOST));

        return in_array($host, ['files.slack.com', 'files-origin.slack.com'], true)
            || str_contains((string) parse_url($value, PHP_URL_PATH), '/files-pri/');
    }

    private function safeFile(array $file): array
    {
        return $this->scalars($file, ['id', 'name', 'title', 'mimetype', 'filetype', 'size', 'mode', 'is_external', 'external_type',
            'created', 'timestamp', 'updated', 'user', 'editable']);
    }

    private function scalars(array $source, array $keys): array
    {
        $safe = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $source) && (is_scalar($source[$key]) || $source[$key] === null)) {
                $safe[$key] = $source[$key];
            }
        }

        return $safe;
    }

    private function original(SlackOriginalArchive $archive, string $kind, string $externalId, string $name, string $mime, string $bytes, array $metadata): SlackOriginalArchiveItem
    {
        $sha = hash('sha256', $bytes);
        $existing = $archive->items()->where('kind', $kind)->where('external_id', $externalId)->where('sha256', $sha)->first();
        if ($existing) {
            $this->assertDisk($existing->disk);
            if (! Storage::disk($existing->disk)->exists($existing->file_path)) {
                if ($existing->file_size !== strlen($bytes)) {
                    throw new RuntimeException(self::FAILURE);
                }
                // Only restore an absent original from newly fetched, identically hashed bytes.
                // A present but corrupted original is evidence of tampering and is never replaced.
                $this->writeOriginal($existing->disk, $existing->file_path, $bytes, $sha);
            }
            $this->readOriginal($existing);

            return $existing;
        }
        $diskName = (string) config('document-intelligence.disk', 'local');
        $this->assertDisk($diskName);
        $uuid = (string) Str::uuid();
        $safeName = mb_substr(trim(preg_replace('/[\x00-\x1F"*:<>?\/\\\\|#%]/u', '_', $name), ' .'), 0, 120) ?: 'original.bin';
        $path = 'slack-originals/'.$archive->owner_user_id.'/'.$archive->uuid.'/'.$uuid;
        $this->writeOriginal($diskName, $path, $bytes, $sha);

        return $archive->items()->create([
            'uuid' => $uuid, 'kind' => $kind, 'external_id' => $externalId, 'sha256' => $sha,
            'original_name' => $name, 'mime_type' => mb_substr($mime, 0, 255), 'file_size' => strlen($bytes),
            'disk' => $diskName, 'file_path' => $path, 'stored_file_name' => $uuid.'-'.$safeName,
            'source_metadata' => $metadata, 'status' => 'local',
        ]);
    }

    private function writeOriginal(string $diskName, string $path, string $bytes, string $sha): void
    {
        $disk = Storage::disk($diskName);
        if (! $disk->put($path, $bytes, ['visibility' => 'private'])) {
            throw new RuntimeException(self::FAILURE);
        }
        $stored = $disk->get($path);
        if (! is_string($stored) || strlen($stored) !== strlen($bytes) || ! hash_equals($sha, hash('sha256', $stored))) {
            throw new RuntimeException(self::FAILURE);
        }
    }

    private function assertDisk(string $diskName): void
    {
        if ($diskName === 'public' || config("filesystems.disks.{$diskName}.visibility") === 'public'
            || (app()->environment('production') && config("filesystems.disks.{$diskName}.driver") === 'local')) {
            throw new RuntimeException(self::FAILURE);
        }
    }

    private function readOriginal(SlackOriginalArchiveItem $item): string
    {
        $this->assertDisk($item->disk);
        $bytes = Storage::disk($item->disk)->get($item->file_path);
        if (! is_string($bytes) || strlen($bytes) !== $item->file_size || strlen($bytes) > self::MAX_FILE_BYTES
            || ! hash_equals($item->sha256, hash('sha256', $bytes))) {
            throw new RuntimeException(self::FAILURE);
        }

        return $bytes;
    }

    private function store(SlackOriginalArchive $archive, SlackOriginalArchiveItem $item, User $actor): void
    {
        try {
            $bytes = $this->readOriginal($item);
            $this->graph->assertPrivate($this->connection($archive, $actor), $archive->folder_id);
            $request = fn () => $this->graph->request($this->connection($archive, $actor));
            $remote = $this->storage->store($request, OneDriveVerifiedStorage::GRAPH.'/drives/'.rawurlencode($archive->drive_id).'/items',
                $archive->folder_id, $item->stored_file_name, $bytes, $item->sha256,
                fn (array $remote) => $this->graph->assertPrivate($this->connection($archive, $actor), $remote['id']));
            $this->connection($archive, $actor);
            $url = $remote['webUrl'] ?? null;
            $safeUrl = is_string($url) && parse_url($url, PHP_URL_SCHEME) === 'https'
                && in_array(strtolower((string) parse_url($url, PHP_URL_HOST)), ['onedrive.live.com', '1drv.ms'], true);
            $item->update(['status' => 'verified', 'remote_item_id' => $remote['id'], 'web_url' => $safeUrl ? $url : null,
                'verified_at' => now(), 'error' => null]);
        } catch (Throwable) {
            $item->update(['status' => 'failed', 'error' => self::FAILURE]);
            throw new RuntimeException(self::FAILURE);
        }
    }
}
