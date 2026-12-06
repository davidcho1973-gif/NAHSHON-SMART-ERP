<?php

namespace Tests\Feature;

use App\Jobs\ArchiveSlackOriginalJob;
use App\Models\CommunicationMessage;
use App\Models\MicrosoftFileConnection;
use App\Models\SlackIntakeFeed;
use App\Models\SlackOriginalArchive;
use App\Models\User;
use App\Services\Slack\SlackArchiveBusy;
use App\Services\Slack\SlackOriginalClient;
use App\Services\Slack\SlackThreadArchive;
use App\Services\Storage\MicrosoftFileClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class QueuedSlackArchiveTest extends TestCase
{
    use RefreshDatabase;

    private const ANCHOR = '1796500000.000001';

    private User $owner;

    private MicrosoftFileConnection $connection;

    private SlackIntakeFeed $feed;

    private array $target;

    private array $remote = [];

    private array $reads = [];

    private mixed $onThread = null;

    private bool $failUpload = false;

    private const BYTES = "PK\x03\x04\0original bytes\xff";

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        $db = (string) config('database.default');
        config(['database.connections.slack_queue_locks' => config('database.connections.'.$db),
            'cache.stores.database.lock_connection' => 'slack_queue_locks',
            'cache.stores.database.connection' => 'slack_queue_locks',
            'cache.stores.database.lock_table' => 'cache_locks',
            'cache.prefix' => 'queued-slack-test:'.Str::uuid().':']);
        // The lease is committed independently, including when a contender's
        // duplicate INSERT fails; business fixtures retain their normal rollback.
        Cache::forgetDriver('database');
        $this->owner = User::factory()->create(['account_status' => 'active']);
        config(['services.microsoft_files.client_id' => 'files-client', 'services.microsoft_files.client_secret' => 'files-secret',
            'document-intelligence.disk' => 'local', 'filesystems.disks.local.visibility' => 'private',
            'slack-intake.enabled' => true, 'slack-intake.owner_user_id' => $this->owner->id,
            'slack-intake.team_id' => 'TTEST', 'slack-intake.user_id' => 'UOWNER',
            'slack-intake.peer_user_id' => 'UPEER', 'slack-intake.channel_id' => 'DTEST']);
        $this->connection = MicrosoftFileConnection::create([
            'user_id' => $this->owner->id, 'provider_user_id' => 'personal-owner', 'drive_id' => 'personal-drive',
            'client_id' => 'files-client', 'email' => 'synthetic@example.test', 'access_token' => 'synthetic-access',
            'refresh_token' => 'synthetic-refresh', 'token_expires_at' => now()->addHour(), 'status' => 'active',
            'granted_scopes' => MicrosoftFileClient::SCOPES, 'selected_folder_id' => 'folder-a', 'selected_folder_name' => 'Pinned folder',
        ]);
        $this->target = ['owner_user_id' => $this->owner->id, 'team_id' => 'TTEST', 'slack_user_id' => 'UOWNER',
            'peer_user_id' => 'UPEER', 'channel_id' => 'DTEST', 'microsoft_file_connection_id' => $this->connection->id,
            'provider_user_id' => 'personal-owner', 'drive_id' => 'personal-drive', 'folder_id' => 'folder-a', 'folder_name' => 'Pinned folder'];
        $this->feed = SlackIntakeFeed::create($this->target + ['start_ts' => self::ANCHOR,
            'discovered_through' => self::ANCHOR, 'enabled' => true]);
        $slack = Mockery::mock(SlackOriginalClient::class);
        $slack->shouldReceive('thread')->andReturnUsing(function (string $channel, string $anchor): array {
            $this->reads[] = 'thread';
            if ($this->onThread !== null) {
                ($this->onThread)();
            }

            return [['type' => 'message', 'user' => 'UPEER', 'ts' => $anchor, 'text' => 'Synthetic message',
                'files' => [['id' => 'FORIGINAL', 'name' => 'original.zip', 'mimetype' => 'application/zip', 'size' => strlen(self::BYTES)]]]];
        });
        $slack->shouldReceive('file')->andReturnUsing(function (): array {
            $this->reads[] = 'file';

            return ['id' => 'FORIGINAL', 'name' => 'original.zip', 'mime_type' => 'application/zip', 'bytes' => self::BYTES];
        });
        $this->app->instance(SlackOriginalClient::class, $slack);
        $this->fakeGraph();
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('slack_queue_locks');
            parent::tearDown();
        } finally {
            $this->onThread = null;
            $this->remote = [];
            $this->reads = [];
            unset($this->owner, $this->connection, $this->feed);
        }
    }

    public function test_reservation_pins_the_feed_target_even_after_the_default_folder_changes(): void
    {
        $this->connection->update(['selected_folder_id' => 'folder-new', 'selected_folder_name' => 'New default']);
        $receipt = DB::transaction(fn () => $this->service()->reservePinned(self::ANCHOR, $this->connection, $this->owner, $this->target));
        $this->assertSame('folder-a', $receipt->folder_id);
        $this->assertSame('Pinned folder', $receipt->folder_name);
        $this->assertSame('queued', $receipt->status);
        $this->assertNull($receipt->intake_request_id);
        $this->assertSame([], $this->reads);
        Http::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public static function targetConflicts(): array
    {
        return ['folder' => ['folder_id', 'another-folder'], 'folder label' => ['folder_name', 'Changed label'],
            'workspace' => ['team_id', 'TOTHER'], 'peer' => ['peer_user_id', 'UOTHER'],
            'drive' => ['drive_id', 'other-drive'], 'provider' => ['provider_user_id', 'other-provider']];
    }

    #[DataProvider('targetConflicts')]
    public function test_existing_receipt_requires_the_exact_source_and_destination(string $field, string $value): void
    {
        $receipt = $this->service()->reservePinned(self::ANCHOR, $this->connection, $this->owner, $this->target)->refresh();
        $before = $receipt->getRawOriginal();
        $this->safeFailure(fn () => $this->service()->reservePinned(self::ANCHOR, $this->connection, $this->owner,
            array_replace($this->target, [$field => $value])));
        $this->assertSame($before, $receipt->fresh()->getRawOriginal());
        $this->assertDatabaseCount('slack_original_archives', 1);
        $this->assertSame([], $this->reads);
        Http::assertNothingSent();
    }

    public function test_reservation_rolls_back_with_the_callers_transaction_without_provider_io(): void
    {
        try {
            DB::transaction(function (): void {
                $this->service()->reservePinned(self::ANCHOR, $this->connection, $this->owner, $this->target);
                throw new RuntimeException('rollback reservation');
            });
        } catch (RuntimeException $error) {
            $this->assertSame('rollback reservation', $error->getMessage());
        }
        $this->assertDatabaseCount('slack_original_archives', 0);
        Http::assertNothingSent();
    }

    public static function databaseTimezones(): array
    {
        return ['UTC database' => ['UTC'], 'Phoenix database' => ['America/Phoenix']];
    }

    #[DataProvider('databaseTimezones')]
    public function test_queued_success_reuses_original_bytes_and_pinned_target_without_business_or_ai_jobs(string $timezone): void
    {
        $this->freezeTime();
        DB::statement("SET LOCAL TIME ZONE '".$timezone."'");
        $receipt = $this->queued();
        $this->connection->update(['selected_folder_id' => 'folder-new']);
        $this->job($receipt)->handle($this->service());
        $this->assertSame('verified', $receipt->fresh()->intake_state);
        $this->assertSame('verified', $receipt->fresh()->status);
        $this->assertNotNull($receipt->fresh()->intake_checked_at);
        $this->assertSame(now()->timestamp, $receipt->fresh()->intake_checked_at->timestamp);
        $this->assertSame(['thread', 'file'], $this->reads);
        $this->assertCount(2, $this->remote);
        $file = $receipt->items()->where('kind', 'file')->firstOrFail();
        $this->assertSame(self::BYTES, Storage::disk($file->disk)->get($file->file_path));
        $this->assertSame(hash('sha256', self::BYTES), $file->sha256);
        $this->assertSame(self::BYTES, $this->remote[$file->stored_file_name]['bytes']);
        $this->assertSame('verified', $file->status);
        $calls = Http::recorded()->count();
        $this->assertNull($this->service()->archiveQueued($receipt->id, $receipt->intake_request_id));
        $this->assertSame($calls, Http::recorded()->count());
        $this->assertSame(['thread', 'file'], $this->reads);
        Bus::assertNothingDispatched();
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('intelligent_documents', 0);
        $this->assertSame(0, CommunicationMessage::count());
    }

    public static function noOpStates(): array
    {
        return ['missing' => ['missing'], 'old generation' => ['stale'], 'cancelled' => ['cancelled'], 'already verified' => ['verified']];
    }

    #[DataProvider('databaseTimezones')]
    public function test_terminal_failure_records_the_same_instant_in_every_database_timezone(string $timezone): void
    {
        $this->freezeTime();
        DB::statement("SET LOCAL TIME ZONE '".$timezone."'");
        $receipt = $this->queued();
        $this->service()->markQueuedFailed($receipt->id, $receipt->intake_request_id);
        $this->assertSame('failed', $receipt->fresh()->intake_state);
        $this->assertSame(now()->timestamp, $receipt->fresh()->intake_checked_at->timestamp);
        $this->assertSame([], $this->reads);
        Http::assertNothingSent();
    }

    #[DataProvider('noOpStates')]
    public function test_missing_or_obsolete_work_never_recreates_a_receipt_or_reads_providers(string $state): void
    {
        $receipt = $this->queued();
        $id = $receipt->id;
        $request = $receipt->intake_request_id;
        if ($state === 'missing') {
            $receipt->delete();
        } elseif ($state === 'stale') {
            $receipt->update(['intake_request_id' => (string) Str::uuid()]);
        } else {
            $receipt->update(['intake_state' => $state]);
        }
        $before = $receipt->fresh()?->getRawOriginal();
        $this->assertNull($this->service()->archiveQueued($id, $request));
        $this->assertSame($before, $receipt->fresh()?->getRawOriginal());
        $this->assertDatabaseCount('slack_original_archives', $state === 'missing' ? 0 : 1);
        $this->assertSame([], $this->reads);
        Http::assertNothingSent();
    }

    public function test_disabled_feed_cancels_unstarted_work_but_an_authorized_run_can_finish(): void
    {
        $receipt = $this->queued();
        $this->feed->update(['enabled' => false]);
        $this->assertNull($this->service()->archiveQueued($receipt->id, $receipt->intake_request_id));
        $this->assertSame('cancelled', $receipt->fresh()->intake_state);
        $this->assertSame('queued', $receipt->fresh()->status);
        $this->assertSame([], $this->reads);
        Http::assertNothingSent();
        $this->feed->update(['enabled' => true]);
        $receipt->refresh()->update(['intake_state' => 'queued', 'intake_request_id' => (string) Str::uuid()]);
        $this->onThread = fn () => $this->feed->update(['enabled' => false]);
        $this->job($receipt)->handle($this->service());
        $this->assertSame('verified', $receipt->fresh()->intake_state);
    }

    public function test_revoked_personal_connection_is_checked_again_before_attachment_download(): void
    {
        $receipt = $this->queued();
        $this->onThread = fn () => $this->connection->update(['status' => 'disconnected']);
        $this->safeFailure(fn () => $this->job($receipt)->handle($this->service()));
        $this->assertSame(['thread'], $this->reads);
        Http::assertNothingSent();
        $this->assertCount(0, $this->remote);
    }

    public static function revokedScopes(): array
    {
        return ['owner' => ['owner'], 'connection' => ['connection'], 'configuration' => ['configuration'],
            'missing feed' => ['missing-feed'], 'changed feed destination' => ['feed-target']];
    }

    #[DataProvider('revokedScopes')]
    public function test_fresh_scope_and_feed_identity_are_required_before_the_first_source_read(string $change): void
    {
        $receipt = $this->queued();
        match ($change) {
            'owner' => $this->owner->update(['account_status' => 'suspended']),
            'connection' => $this->connection->update(['status' => 'disconnected']),
            'configuration' => config(['slack-intake.peer_user_id' => 'UOTHER']),
            'missing-feed' => $receipt->update(['intake_feed_id' => null]),
            // Model mutation is prohibited; simulate inconsistent stored metadata
            // to prove the worker does not trust an already enqueued receipt.
            'feed-target' => DB::table('slack_intake_feeds')->where('id', $this->feed->id)->update(['folder_id' => 'wrong-folder']),
        };
        $before = $receipt->fresh()->getRawOriginal();
        $this->safeFailure(fn () => $this->service()->archiveQueued($receipt->id, $receipt->intake_request_id));
        $this->assertSame($before, $receipt->fresh()->getRawOriginal());
        $this->assertSame([], $this->reads);
        Http::assertNothingSent();
    }

    public function test_manual_busy_lease_defers_without_receipt_mutation_and_last_attempt_fails_only_intake(): void
    {
        $receipt = $this->queued()->refresh();
        $before = $receipt->getRawOriginal();
        $held = Cache::store('database')->lock($this->key(), 3600);
        $this->assertTrue($held->get());
        try {
            try {
                $this->service()->archiveQueued($receipt->id, $receipt->intake_request_id);
                $this->fail('A manual lease must block the queued path.');
            } catch (SlackArchiveBusy $error) {
                $this->assertNull($error->getPrevious());
            }
            foreach ([1, 2] as $attempt) {
                $job = $this->job($receipt)->withFakeQueueInteractions();
                $job->job->attempts = $attempt;
                $job->handle($this->service());
                $job->assertReleased(3610)->assertNotFailed();
                $this->assertSame($before, $receipt->fresh()->getRawOriginal());
            }
            $last = $this->job($receipt)->withFakeQueueInteractions();
            $last->job->attempts = 3;
            $last->handle($this->service());
            $last->assertFailed()->assertNotReleased();
            $this->assertSame('failed', $receipt->fresh()->intake_state);
            $this->assertSame('queued', $receipt->fresh()->status);
            $this->assertTrue($held->isOwnedByCurrentProcess());
            $this->assertSame([], $this->reads);
            Http::assertNothingSent();
        } finally {
            $held->release();
        }
    }

    public function test_expired_killed_work_recovers_with_a_shorter_lease_and_owner_safe_release(): void
    {
        $receipt = $this->queued();
        $receipt->update(['intake_state' => 'processing']);
        $dead = Cache::store('database')->lock($this->key(), SlackThreadArchive::QUEUED_LOCK_SECONDS);
        $this->assertTrue($dead->get());
        DB::connection('slack_queue_locks')->table('cache_locks')->where('key', config('cache.prefix').$this->key())
            ->update(['expiration' => now()->subSecond()->timestamp]);
        $observed = [];
        $this->onThread = function () use ($dead, &$observed): void {
            $lease = DB::connection('slack_queue_locks')->table('cache_locks')->where('key', config('cache.prefix').$this->key())->first();
            $observed = [(int) $lease->expiration - now()->timestamp, $dead->release()];
        };
        $this->job($receipt)->handle($this->service());
        $this->assertGreaterThanOrEqual(655, $observed[0]);
        $this->assertLessThanOrEqual(660, $observed[0]);
        $this->assertFalse($observed[1]);
        $this->assertSame('verified', $receipt->fresh()->intake_state);
        $this->assertGreaterThan(660, config('queue.connections.document-analysis.retry_after'));
        $this->onThread = function () use (&$observed): void {
            $lease = DB::connection('slack_queue_locks')->table('cache_locks')->where('key', config('cache.prefix').$this->key())->first();
            $observed = [(int) $lease->expiration - now()->timestamp];
        };
        $this->service()->archive(self::ANCHOR, $this->connection, $this->owner);
        $this->assertGreaterThanOrEqual(3595, $observed[0]);
        $this->assertLessThanOrEqual(3600, $observed[0]);
    }

    public function test_received_originals_survive_failure_and_final_hook_does_not_replace_manual_verification_or_new_generation(): void
    {
        $receipt = $this->queued();
        $job = $this->job($receipt);
        $this->failUpload = true;
        $this->safeFailure(fn () => $job->handle($this->service()));
        $this->assertSame(2, $receipt->items()->count());
        $file = $receipt->items()->where('kind', 'file')->firstOrFail();
        $this->assertSame(self::BYTES, Storage::disk($file->disk)->get($file->file_path));
        $receipt->refresh()->update(['status' => 'verified', 'last_archived_at' => now(), 'error' => null]);
        $job->failed(new RuntimeException('provider-secret'));
        $this->assertSame('verified', $receipt->fresh()->status);
        $this->assertSame('failed', $receipt->fresh()->intake_state);
        $this->assertStringNotContainsString('provider-secret', $receipt->fresh()->intake_error);
        $receipt->update(['intake_request_id' => (string) Str::uuid(), 'intake_state' => 'queued', 'intake_error' => null]);
        $before = $receipt->fresh()->getRawOriginal();
        $job->failed(new RuntimeException('old failure'));
        $this->assertSame($before, $receipt->fresh()->getRawOriginal());
    }

    public function test_frozen_deadline_and_three_attempt_limit_survive_serialization(): void
    {
        $receipt = $this->queued();
        $job = $this->job($receipt);
        $deadline = $job->deadlineAt;
        $this->assertSame(now()->addHours(3)->timestamp, $deadline);
        $this->travel(5)->minutes();
        $redelivered = unserialize(serialize($job));
        $this->assertSame($deadline, $redelivered->deadlineAt);
        $this->assertSame(3, $redelivered->tries);
        $this->assertSame(600, $redelivered->timeout);
        $this->assertSame([60, 300], $redelivered->backoff);
        $this->assertFalse($redelivered->failOnTimeout);
        $this->assertFalse(method_exists($redelivered, 'retryUntil'));
        $this->assertSame('document-analysis', $redelivered->connection);
        $this->assertSame('chat-files', $redelivered->queue);
        $this->assertFalse($redelivered->afterCommit);
        $redelivered->withFakeQueueInteractions();
        $redelivered->job->attempts = 4;
        $redelivered->handle($this->service());
        $redelivered->assertFailed()->assertNotReleased();
        $this->assertSame([], $this->reads);
        $this->assertSame('failed', $receipt->fresh()->intake_state);
        Http::assertNothingSent();
    }

    public function test_expired_job_fails_only_its_generation_without_provider_reads(): void
    {
        $receipt = $this->queued();
        $job = $this->job($receipt)->withFakeQueueInteractions();
        $this->travel(3)->hours();
        $job->handle($this->service());
        $job->assertFailed()->assertNotReleased();
        $this->assertSame('failed', $receipt->fresh()->intake_state);
        $this->assertSame('queued', $receipt->fresh()->status);
        $this->assertSame([], $this->reads);
        Http::assertNothingSent();
    }

    private function queued(): SlackOriginalArchive
    {
        $receipt = $this->service()->reservePinned(self::ANCHOR, $this->connection, $this->owner, $this->target);
        $receipt->update(['intake_feed_id' => $this->feed->id, 'intake_request_id' => (string) Str::uuid(),
            'intake_state' => 'queued', 'intake_requested_at' => now()]);

        return $receipt;
    }

    private function job(SlackOriginalArchive $receipt): ArchiveSlackOriginalJob
    {
        return new ArchiveSlackOriginalJob($receipt->id, $receipt->intake_request_id);
    }

    private function service(): SlackThreadArchive
    {
        return app(SlackThreadArchive::class);
    }

    private function key(): string
    {
        return 'slack-original-archive:'.hash('sha256', implode(':', [$this->owner->id, 'TTEST', 'DTEST', self::ANCHOR]));
    }

    private function safeFailure(callable $action): void
    {
        $caught = null;
        try {
            $action();
        } catch (RuntimeException $error) {
            $caught = $error;
        }
        $this->assertNotNull($caught);
        $this->assertNull($caught->getPrevious());
        $this->assertStringNotContainsString('provider-secret', $caught->getMessage());
    }

    private function fakeGraph(): void
    {
        Http::fake(function ($request) {
            $base = MicrosoftFileClient::GRAPH.'/drives/personal-drive/items/';
            if (! str_starts_with($request->url(), $base)) {
                throw new RuntimeException('Unexpected Graph destination.');
            }
            $relative = substr($request->url(), strlen($base));
            if (str_ends_with($relative, '/permissions')) {
                return Http::response(['value' => [['grantedToV2' => ['user' => ['id' => 'personal-owner']], 'roles' => ['owner']]]]);
            }
            if ($relative === 'folder-a') {
                return Http::response(['id' => 'folder-a', 'folder' => [], 'parentReference' => ['driveId' => 'personal-drive']]);
            }
            if (str_starts_with($relative, 'folder-a:/')) {
                $name = rawurldecode(explode(':/content', substr($relative, strlen('folder-a:/')))[0]);
                if ($request->method() === 'PUT') {
                    if ($this->failUpload) {
                        return Http::response(['error' => 'provider-secret'], 503);
                    }
                    if (isset($this->remote[$name])) {
                        return Http::response([], 409);
                    }
                    $this->remote[$name] = ['id' => 'remote-'.count($this->remote), 'name' => $name, 'bytes' => $request->body()];

                    return Http::response($this->remoteItem($this->remote[$name]), 201);
                }

                return isset($this->remote[$name]) ? Http::response($this->remoteItem($this->remote[$name])) : Http::response([], 404);
            }
            $remote = collect($this->remote)->firstWhere('id', explode('/', $relative)[0]);
            if ($remote) {
                return Http::response(str_ends_with($relative, '/content') ? $remote['bytes'] : $this->remoteItem($remote));
            }
            throw new RuntimeException('Unexpected Graph request.');
        });
    }

    private function remoteItem(array $remote): array
    {
        return ['id' => $remote['id'], 'name' => $remote['name'], 'file' => [], 'size' => strlen($remote['bytes']),
            'parentReference' => ['driveId' => 'personal-drive'], 'webUrl' => 'https://onedrive.live.com/?id='.$remote['id']];
    }
}
