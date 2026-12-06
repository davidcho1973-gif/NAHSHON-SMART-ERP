<?php

namespace Tests\Feature;

use App\Jobs\ArchiveSlackOriginalJob;
use App\Models\MicrosoftFileConnection;
use App\Models\SlackIntakeFeed;
use App\Models\SlackOriginalArchive;
use App\Models\User;
use App\Services\Slack\SlackIncrementalIntake;
use App\Services\Slack\SlackOriginalClient;
use App\Services\Slack\SlackThreadArchive;
use App\Services\Slack\SlackWorkerRuntime;
use App\Services\Storage\MicrosoftFileClient;
use App\Services\Storage\OneDriveVerifiedStorage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SlackIncrementalIntakeTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private MicrosoftFileConnection $connection;

    private SlackIncrementalIntake $intake;

    private array $anchors = [];

    private array $windows = [];

    private array $graphCalls = [];

    private mixed $onHistory = null;

    private mixed $onPrivate = null;

    private bool $supportsTimeouts = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-05T20:00:00Z'));
        Http::preventStrayRequests();
        $this->owner = User::factory()->create(['account_status' => 'active']);
        config([
            'services.microsoft_files.client_id' => 'files-client', 'services.microsoft_files.client_secret' => 'files-secret',
            'slack-intake.enabled' => true, 'slack-intake.owner_user_id' => $this->owner->id,
            'slack-intake.team_id' => 'TTEST', 'slack-intake.user_id' => 'UOWNER',
            'slack-intake.peer_user_id' => 'UPEER', 'slack-intake.channel_id' => 'DTEST',
            'slack-intake.user_token' => 'synthetic-private-slack-token',
            'queue.connections.document-analysis' => ['driver' => 'database', 'connection' => config('database.default'),
                'table' => 'jobs', 'queue' => 'documents', 'retry_after' => 900, 'after_commit' => true],
        ]);
        $this->connection = MicrosoftFileConnection::create([
            'user_id' => $this->owner->id, 'provider_user_id' => 'personal-owner', 'drive_id' => 'personal-drive',
            'client_id' => 'files-client', 'status' => 'active', 'email' => 'private@example.test',
            'access_token' => 'private-access-token', 'refresh_token' => 'private-refresh-token',
            'granted_scopes' => MicrosoftFileClient::SCOPES, 'token_expires_at' => now()->addHour(),
            'selected_folder_id' => 'folder-a', 'selected_folder_name' => 'Original folder',
        ]);
        $slack = Mockery::mock(SlackOriginalClient::class)->makePartial();
        $slack->shouldNotReceive('thread');
        $slack->shouldNotReceive('file');
        $slack->shouldReceive('historyWindow')->andReturnUsing(function (string $channel, string $oldest, string $latest): array {
            $this->windows[] = compact('channel', 'oldest', 'latest');
            if ($this->onHistory) {
                $callback = $this->onHistory;
                $this->onHistory = null;
                $callback();
            }

            return ['oldest' => $oldest, 'latest' => $latest, 'complete' => true,
                'message_count' => count($this->anchors), 'anchors' => $this->anchors];
        });
        $graph = Mockery::mock(MicrosoftFileClient::class)->makePartial();
        $graph->shouldReceive('folder')->andReturnUsing(function ($connection, $id): array {
            $this->graphCalls[] = ['folder', $id];

            return ['id' => $id, 'folder' => [], 'parentReference' => ['driveId' => $connection->drive_id]];
        });
        $graph->shouldReceive('assertPrivate')->andReturnUsing(function ($connection, $id): void {
            $this->graphCalls[] = ['private', $id];
            if ($this->onPrivate) {
                ($this->onPrivate)();
            }
        });
        $storage = Mockery::mock(OneDriveVerifiedStorage::class);
        $storage->shouldNotReceive('store');
        $runtime = Mockery::mock(SlackWorkerRuntime::class);
        $runtime->shouldReceive('supportsTimeouts')->andReturnUsing(fn () => $this->supportsTimeouts);
        $this->intake = new SlackIncrementalIntake($slack, $graph, new SlackThreadArchive($slack, $graph, $storage), $runtime);
    }

    protected function tearDown(): void
    {
        try {
            Http::assertNothingSent();
            Queue::createPayloadUsing(null);
            parent::tearDown();
        } finally {
            $this->onHistory = $this->onPrivate = null;
            $this->anchors = $this->windows = $this->graphCalls = [];
            unset($this->owner, $this->connection, $this->intake);
        }
    }

    public function test_enable_pins_explicit_scope_start_and_private_destination_without_jobs_or_history(): void
    {
        $feed = $this->enable();
        $this->assertTrue($feed->enabled);
        $this->assertSame($this->startTimestamp(), $feed->start_ts);
        $this->assertSame($this->startTimestamp(), $feed->discovered_through);
        $this->assertSame('folder-a', $feed->folder_id);
        $this->assertSame([['folder', 'folder-a'], ['private', 'folder-a']], $this->graphCalls);
        $this->assertSame([], $this->windows);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('slack_original_archives', 0);
    }

    public static function invalidStarts(): array
    {
        return ['malformed' => ['x'], 'precision' => ['1796500000.1'], 'future' => ['future'], 'older than seven days' => ['old']];
    }

    #[DataProvider('invalidStarts')]
    public function test_enable_rejects_invalid_start_before_provider_calls(string $start): void
    {
        $start = match ($start) {
            'future' => now()->addMicrosecond()->format('U.u'),
            'old' => now()->subDays(7)->subMicrosecond()->format('U.u'),
            default => $start,
        };
        $this->assertSafeFailure(fn () => $this->intake->enable($this->connection, $this->owner, $start));
        $this->assertSame([], $this->graphCalls);
        $this->assertDatabaseCount('slack_intake_feeds', 0);
    }

    public static function changedDuringPrivateCheck(): array
    {
        return ['folder' => ['folder'], 'owner disabled' => ['owner'], 'connection revoked' => ['connection'],
            'provider identity' => ['provider'], 'Slack scope' => ['scope']];
    }

    #[DataProvider('changedDuringPrivateCheck')]
    public function test_enable_rechecks_identity_and_selection_after_provider_calls(string $change): void
    {
        $this->onPrivate = function () use ($change): void {
            match ($change) {
                'folder' => $this->connection->update(['selected_folder_id' => 'folder-b']),
                'owner' => $this->owner->update(['account_status' => 'inactive']),
                'connection' => $this->connection->update(['status' => 'disconnected']),
                'provider' => DB::table('microsoft_file_connections')->where('id', $this->connection->id)->update(['provider_user_id' => 'changed']),
                'scope' => config(['slack-intake.peer_user_id' => 'UOTHER']),
            };
        };
        $this->assertSafeFailure(fn () => $this->enable());
        $this->assertDatabaseCount('slack_intake_feeds', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_existing_feed_cannot_be_retargeted_or_reset_on_reenable(): void
    {
        $feed = $this->enable();
        $feed->update(['enabled' => false, 'discovered_through' => $this->anchor(10), 'last_error' => 'existing error']);
        $this->assertSafeFailure(fn () => $this->intake->enable($this->connection, $this->owner, $this->anchor(2)));
        $this->connection->update(['selected_folder_id' => 'folder-b']);
        $this->assertSafeFailure(fn () => $this->enable());
        $this->assertFalse($feed->fresh()->enabled);
        $this->assertSame($this->anchor(10), $feed->fresh()->discovered_through);
        $this->assertSame('folder-a', $feed->fresh()->folder_id);
        $this->connection->update(['selected_folder_id' => 'folder-a']);
        $this->enable();
        $this->assertTrue($feed->fresh()->enabled);
        $this->assertSame('existing error', $feed->fresh()->last_error);
        $this->assertDatabaseCount('slack_intake_feeds', 1);
    }

    public function test_reenable_keeps_old_start_and_progress_even_when_start_is_over_seven_days_old(): void
    {
        $feed = $this->enable();
        $from = $feed->start_ts;
        $cursor = $this->anchor(10);
        $feed->update(['enabled' => false, 'discovered_through' => $cursor]);
        $this->travel(10)->days();
        $result = $this->intake->enable($this->connection, $this->owner, $from);
        $this->assertTrue($result->enabled);
        $this->assertSame($from, $result->start_ts);
        $this->assertSame($cursor, $result->discovered_through);
        $this->assertDatabaseCount('slack_intake_feeds', 1);
    }

    public function test_feed_source_destination_and_start_are_model_immutable(): void
    {
        $feed = $this->enable();
        foreach (['folder_id', 'provider_user_id', 'drive_id', 'channel_id', 'start_ts'] as $field) {
            try {
                $feed->update([$field => 'changed']);
                $this->fail('The feed identity must remain pinned.');
            } catch (RuntimeException) {
                $feed->refresh();
            }
        }
        $this->assertSame('folder-a', $feed->folder_id);
        $this->assertSame($this->startTimestamp(), $feed->start_ts);
    }

    public function test_poll_commits_real_database_jobs_receipts_and_progress_without_any_ai_or_business_writes(): void
    {
        $feed = $this->enable();
        $this->anchors = [$this->anchor(1), $this->anchor(2)];
        $result = $this->intake->poll();
        $this->assertInstanceOf(DatabaseQueue::class, Queue::connection('document-analysis'));
        $this->assertSame('polled', $result['status']);
        $this->assertSame(2, $result['queued']);
        $this->assertTrue($result['cursor_advanced']);
        $this->assertSame(now()->subSeconds(2)->format('U.u'), $feed->fresh()->discovered_through);
        $this->assertDatabaseCount('jobs', 2);
        $this->assertDatabaseCount('slack_original_archives', 2);
        foreach (DB::table('jobs')->get() as $row) {
            $this->assertSame('chat-files', $row->queue);
            $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(ArchiveSlackOriginalJob::class, $payload['displayName']);
            $this->assertStringNotContainsString('synthetic-private-slack-token', $row->payload);
            $this->assertStringNotContainsString('private-access-token', $row->payload);
            $this->assertStringNotContainsString('folder-a', $row->payload);
        }
        $this->assertSame(2, SlackOriginalArchive::where('intake_feed_id', $feed->id)->where('intake_state', 'queued')->count());
        $this->assertDatabaseCount('slack_original_archive_items', 0);
        $this->assertDatabaseCount('intelligent_documents', 0);
        $this->assertDatabaseCount('communication_messages', 0);
        $this->assertSame(2, count($this->graphCalls), 'Only explicit enable checks Graph.');
    }

    public function test_enqueue_failure_rolls_back_earlier_real_job_receipts_and_progress_even_with_after_commit_configuration(): void
    {
        $feed = $this->enable();
        $this->anchors = [$this->anchor(1), $this->anchor(2)];
        $calls = 0;
        Queue::createPayloadUsing(function () use (&$calls): array {
            if (++$calls === 2) {
                $this->assertSame(1, DB::table('jobs')->count(), 'First push must already be in the same transaction.');
                throw new RuntimeException('provider-body-private-url-token');
            }

            return [];
        });
        $this->assertSafeFailure(fn () => $this->intake->poll());
        $this->assertSame(2, $calls);
        $this->assertSame($this->startTimestamp(), $feed->fresh()->discovered_through);
        $this->assertNotNull($feed->fresh()->last_error);
        $this->assertStringNotContainsString('provider-body', $feed->fresh()->last_error);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('slack_original_archives', 0);
    }

    public function test_overlapping_poll_reads_cannot_enqueue_twice_or_overwrite_committed_progress(): void
    {
        $feed = $this->enable();
        $this->anchors = [$this->anchor()];
        $inner = null;
        $this->onHistory = function () use (&$inner): void {
            $inner = $this->intake->poll();
        };
        $outer = $this->intake->poll();
        $this->assertSame('polled', $inner['status']);
        $this->assertSame('stale', $outer['status']);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('slack_original_archives', 1);
        $this->assertSame($inner['discovered_through'], $feed->fresh()->discovered_through);
    }

    public function test_selected_folder_changes_after_enable_never_reroute_new_receipts(): void
    {
        $this->enable();
        $this->connection->update(['selected_folder_id' => 'folder-b', 'selected_folder_name' => 'Other folder']);
        $this->anchors = [$this->anchor()];
        $this->intake->poll();
        $receipt = SlackOriginalArchive::sole();
        $this->assertSame('folder-a', $receipt->folder_id);
        $this->assertSame('Original folder', $receipt->folder_name);
    }

    #[DataProvider('changedDuringPrivateCheck')]
    public function test_identity_changes_during_history_prevent_atomic_enqueue(string $change): void
    {
        $feed = $this->enable();
        $this->anchors = [$this->anchor()];
        $this->onHistory = function () use ($change): void {
            match ($change) {
                'folder' => DB::table('slack_intake_feeds')->where('id', SlackIntakeFeed::sole()->id)->update(['folder_id' => 'tampered']),
                'owner' => $this->owner->update(['account_status' => 'inactive']),
                'connection' => $this->connection->update(['status' => 'disconnected']),
                'provider' => DB::table('microsoft_file_connections')->where('id', $this->connection->id)->update(['provider_user_id' => 'changed']),
                'scope' => config(['slack-intake.peer_user_id' => 'UOTHER']),
            };
        };
        $this->assertSafeFailure(fn () => $this->intake->poll());
        $this->assertSame($this->startTimestamp(), $feed->fresh()->discovered_through);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('slack_original_archives', 0);
    }

    public function test_reader_failure_does_not_advance_or_expose_provider_errors(): void
    {
        DB::statement("SET LOCAL TIME ZONE 'UTC'");
        $feed = $this->enable();
        $this->onHistory = fn () => throw new RuntimeException('provider-body-private-url-token');
        $this->assertSafeFailure(fn () => $this->intake->poll());
        $this->assertSame($this->startTimestamp(), $feed->fresh()->discovered_through);
        $this->assertSame(now()->timestamp, $feed->fresh()->last_polled_at->timestamp);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_disable_cancels_only_waiting_generations_and_keeps_running_and_terminal_results(): void
    {
        $feed = $this->enable();
        $queued = $this->receipt($feed, 1, ['intake_state' => 'queued']);
        $running = $this->receipt($feed, 2, ['intake_state' => 'processing']);
        $failed = $this->receipt($feed, 3, ['intake_state' => 'failed']);
        $this->intake->disable();
        $this->assertFalse($feed->fresh()->enabled);
        $this->assertSame('cancelled', $queued->fresh()->intake_state);
        $this->assertNull($queued->fresh()->intake_request_id);
        $this->assertSame('processing', $running->fresh()->intake_state);
        $this->assertSame($running->intake_request_id, $running->fresh()->intake_request_id);
        $this->assertSame('failed', $failed->fresh()->intake_state);
        $this->assertSame('disabled', $this->intake->poll()['status']);
        $this->assertSame([], $this->windows);
    }

    public function test_disabled_feed_or_global_integration_never_reads_providers(): void
    {
        $feed = $this->enable();
        config(['slack-intake.enabled' => false]);
        $this->assertSame('disabled', $this->intake->poll()['status']);
        config(['slack-intake.enabled' => true]);
        $feed->update(['enabled' => false]);
        $this->assertSame('disabled', $this->intake->poll()['status']);
        $this->assertSame([], $this->windows);
        $this->assertDatabaseCount('jobs', 0);
    }

    public static function databaseTimezones(): array
    {
        return ['UTC database' => ['UTC'], 'Phoenix database' => ['America/Phoenix']];
    }

    #[DataProvider('databaseTimezones')]
    public function test_recheck_uses_one_due_receipt_and_never_resets_failed_or_recent_verified_requests(string $timezone): void
    {
        DB::statement("SET LOCAL TIME ZONE '".$timezone."'");
        $feed = $this->enable();
        $failed = $this->receipt($feed, 1, ['intake_state' => 'failed']);
        $recent = $this->receipt($feed, 2, ['intake_state' => 'verified', 'intake_checked_at' => now()->subMinutes(59)]);
        $oldest = $this->receipt($feed, 3, ['intake_state' => 'verified', 'intake_checked_at' => now()->subHours(3)]);
        $later = $this->receipt($feed, 4, ['intake_state' => 'verified', 'intake_checked_at' => now()->subHours(2)]);
        $result = $this->intake->poll();
        $this->assertSame(1, $result['queued']);
        $this->assertSame('queued', $oldest->fresh()->intake_state);
        $this->assertSame('verified', $later->fresh()->intake_state);
        $this->assertSame('verified', $recent->fresh()->intake_state);
        $this->assertSame('failed', $failed->fresh()->intake_state);
        $this->assertNotSame($oldest->intake_request_id, $oldest->fresh()->intake_request_id);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_manual_receipt_is_reused_without_duplicate_source_or_job_in_same_poll(): void
    {
        $feed = $this->enable();
        $manual = $this->receipt($feed, 1, ['intake_feed_id' => null, 'intake_state' => null, 'intake_request_id' => null]);
        $this->anchors = [$this->anchor(1)];
        $this->intake->poll();
        $this->assertSame($feed->id, $manual->fresh()->intake_feed_id);
        $this->assertDatabaseCount('slack_original_archives', 1);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_incompatible_existing_receipt_rolls_back_entire_window(): void
    {
        $feed = $this->enable();
        $this->receipt($feed, 2, ['intake_feed_id' => null, 'intake_state' => null, 'folder_id' => 'different-pinned-folder']);
        $this->anchors = [$this->anchor(1), $this->anchor(2)];
        $this->assertSafeFailure(fn () => $this->intake->poll());
        $this->assertDatabaseCount('slack_original_archives', 1);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame($this->startTimestamp(), $feed->fresh()->discovered_through);
    }

    public function test_backpressure_before_read_and_while_reserving_never_loses_a_window(): void
    {
        $feed = $this->enable();
        for ($i = 1; $i <= 100; $i++) {
            $this->receipt($feed, $i, ['intake_state' => 'queued']);
        }
        $this->assertSame('backpressure', $this->intake->poll()['status']);
        $this->assertSame([], $this->windows);
        SlackOriginalArchive::orderBy('id')->first()->update(['intake_state' => 'verified', 'intake_checked_at' => now()]);
        $this->anchors = [$this->anchor(101), $this->anchor(102)];
        $this->assertSame('backpressure', $this->intake->poll()['status']);
        $this->assertDatabaseCount('slack_original_archives', 100);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame($this->startTimestamp(), $feed->fresh()->discovered_through);
    }

    public function test_one_poll_caps_time_window_at_one_day_and_does_not_claim_current_completion(): void
    {
        $from = now()->subDays(3)->format('U.u');
        $feed = $this->intake->enable($this->connection, $this->owner, $from);
        $result = $this->intake->poll();
        $this->assertSame(now()->subDays(2)->format('U.u'), $result['discovered_through']);
        $this->assertSame($from, $this->windows[0]['oldest']);
        $this->assertSame(1, count($this->windows));
        $this->assertSame(0, $result['queued']);
        $this->assertSame(0, $this->intake->status()['counts']['verified']);
        $this->assertSame($result['discovered_through'], $feed->fresh()->discovered_through);
    }

    public static function incompatibleQueues(): array
    {
        return ['sync' => ['sync'], 'different table' => ['table'], 'different connection object' => ['connection'],
            'stale resolved configuration' => ['resolved'], 'retry lease too short' => ['retry']];
    }

    #[DataProvider('incompatibleQueues')]
    public function test_queue_must_be_a_real_jobs_database_queue_on_the_model_connection(string $case): void
    {
        $this->enable();
        if ($case === 'sync') {
            config(['queue.connections.document-analysis.driver' => 'sync']);
        } elseif ($case === 'table') {
            config(['queue.connections.document-analysis.table' => 'other_jobs']);
        } elseif ($case === 'connection') {
            config(['database.connections.other_queue' => config('database.connections.'.config('database.default')),
                'queue.connections.document-analysis.connection' => 'other_queue']);
        } elseif ($case === 'retry') {
            config(['queue.connections.document-analysis.retry_after' => 600]);
        } else {
            config(['queue.connections.document-analysis.table' => 'other_jobs']);
            $manager = new QueueManager($this->app);
            (new QueueServiceProvider($this->app))->registerConnectors($manager);
            Queue::swap($manager);
            Queue::connection('document-analysis');
            config(['queue.connections.document-analysis.table' => 'jobs']);
        }
        $this->assertSafeFailure(fn () => $this->intake->poll());
        $this->assertSame([], $this->windows);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_runtime_without_enforced_timeouts_cannot_enable_or_poll(): void
    {
        $this->supportsTimeouts = false;
        $this->assertSafeFailure(fn () => $this->enable());
        $this->assertSame([], $this->graphCalls);
        $this->assertDatabaseCount('slack_intake_feeds', 0);
        $this->supportsTimeouts = true;
        $feed = $this->enable();
        $this->supportsTimeouts = false;
        $this->assertSafeFailure(fn () => $this->intake->poll());
        $this->assertSame([], $this->windows);
        $this->assertSame($feed->discovered_through, $feed->fresh()->discovered_through);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_status_contains_only_scoped_metadata_and_cannot_expose_untrusted_saved_error(): void
    {
        $feed = $this->enable();
        $feed->update(['last_error' => 'provider-body-private-url-token']);
        $this->receipt($feed, 1, ['intake_state' => 'queued']);
        $this->receipt($feed, 2, ['intake_state' => 'failed']);
        $status = $this->intake->status();
        $this->assertSame(['total' => 2, 'queued' => 1, 'processing' => 0, 'verified' => 0, 'failed' => 1, 'cancelled' => 0], $status['counts']);
        $text = json_encode($status);
        foreach (['private@example', 'private-access', 'private-refresh', 'provider-body', 'personal-owner', 'personal-drive', 'folder-a', 'TTEST', 'UPEER'] as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
        config(['slack-intake.owner_user_id' => User::factory()->create(['account_status' => 'active'])->id]);
        $this->assertFalse($this->intake->status()['exists']);
        $this->assertSame([], $this->windows);
    }

    public function test_readiness_reflects_local_graph_configuration_and_write_consent_without_provider_reads(): void
    {
        $this->enable();
        $this->assertTrue($this->intake->status()['connection_active']);
        $this->connection->update(['granted_scopes' => 'User.Read Files.Read']);
        $this->assertFalse($this->intake->status()['connection_active']);
        config(['services.microsoft_files.client_secret' => '']);
        $this->assertFalse($this->intake->status()['configured']);
        $this->assertSame([], $this->windows);
    }

    private function enable(): SlackIntakeFeed
    {
        return $this->intake->enable($this->connection, $this->owner, $this->startTimestamp());
    }

    private function startTimestamp(): string
    {
        return now()->subHours(2)->format('U.u');
    }

    private function anchor(int $offset = 1): string
    {
        return sprintf('%010d.000001', now()->subHours(2)->timestamp + $offset);
    }

    private function receipt(SlackIntakeFeed $feed, int $offset, array $overrides = []): SlackOriginalArchive
    {
        return SlackOriginalArchive::create(array_merge($feed->only(['owner_user_id', 'team_id', 'slack_user_id', 'peer_user_id', 'channel_id',
            'microsoft_file_connection_id', 'provider_user_id', 'drive_id', 'folder_id', 'folder_name']), [
                'uuid' => (string) Str::uuid(), 'anchor_ts' => $this->anchor($offset), 'status' => 'verified',
                'intake_feed_id' => $feed->id, 'intake_request_id' => (string) Str::uuid(), 'intake_state' => 'verified',
                'intake_requested_at' => now()->subHours(2), 'intake_checked_at' => now()->subHours(2),
            ], $overrides));
    }

    private function assertSafeFailure(callable $action): void
    {
        $error = null;
        try {
            $action();
        } catch (RuntimeException $caught) {
            $error = $caught;
        }
        $this->assertNotNull($error);
        $this->assertNull($error->getPrevious());
        $this->assertStringNotContainsString('provider-body', $error->getMessage());
        $this->assertStringNotContainsString('private-url-token', $error->getMessage());
    }
}
