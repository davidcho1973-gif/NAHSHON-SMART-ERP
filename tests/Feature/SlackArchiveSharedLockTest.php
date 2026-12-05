<?php

namespace Tests\Feature;

use App\Models\MicrosoftFileConnection;
use App\Models\SlackOriginalArchive;
use App\Models\User;
use App\Services\Slack\SlackOriginalClient;
use App\Services\Slack\SlackThreadArchive;
use App\Services\Storage\MicrosoftFileClient;
use App\Services\Storage\OneDriveVerifiedStorage;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SlackArchiveSharedLockTest extends TestCase
{
    // Real competing PostgreSQL connections must not share a RefreshDatabase
    // transaction: a duplicate lock INSERT would abort that outer transaction.
    use DatabaseMigrations;

    private const ANCHOR = '1796500000.000001';

    private User $owner;

    private MicrosoftFileConnection $connection;

    private SlackThreadArchive $archive;

    private array $providerCalls = [];

    private ?string $failAt = null;

    private mixed $onProviderCall = null;

    private string $localCachePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame(0, DB::connection()->transactionLevel());
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->localCachePath = storage_path('framework/testing/slack-shared-lock-'.Str::uuid());
        $defaultConnection = (string) config('database.default');
        config([
            'database.connections.slack_lock_peer' => config('database.connections.'.$defaultConnection),
            'cache.default' => 'slack_local_host',
            'cache.prefix' => 'slack-shared-lock-test:',
            'cache.stores.slack_local_host' => ['driver' => 'file', 'path' => $this->localCachePath],
            'cache.stores.database' => ['driver' => 'database', 'connection' => $defaultConnection,
                'table' => 'cache', 'lock_connection' => $defaultConnection, 'lock_table' => 'cache_locks'],
            'cache.stores.slack_lock_peer' => ['driver' => 'database', 'connection' => 'slack_lock_peer',
                'table' => 'cache', 'lock_connection' => 'slack_lock_peer', 'lock_table' => 'cache_locks'],
            'document-intelligence.disk' => 'local', 'filesystems.disks.local.visibility' => 'private',
            'slack-intake.enabled' => true, 'slack-intake.team_id' => 'TTEST',
            'slack-intake.user_id' => 'UOWNER', 'slack-intake.peer_user_id' => 'UPEER',
            'slack-intake.channel_id' => 'DTEST',
        ]);
        Cache::forgetDriver('database');
        $this->assertNotSame(DB::connection()->getPdo(), DB::connection('slack_lock_peer')->getPdo());
        $this->owner = User::factory()->create(['account_status' => 'active']);
        config(['slack-intake.owner_user_id' => $this->owner->id]);
        $this->connection = MicrosoftFileConnection::create([
            'user_id' => $this->owner->id, 'provider_user_id' => 'personal-owner', 'drive_id' => 'personal-drive',
            'client_id' => 'synthetic-client', 'status' => 'active',
            'selected_folder_id' => 'folder-a', 'selected_folder_name' => 'Original folder',
        ]);

        $slack = Mockery::mock(SlackOriginalClient::class);
        $slack->shouldReceive('thread')->andReturnUsing(function (string $channel, string $anchor): array {
            $this->providerCall('slack');

            return [['type' => 'message', 'ts' => $anchor, 'user' => 'UPEER', 'text' => 'Synthetic source.']];
        });
        $slack->shouldNotReceive('file');
        $graph = Mockery::mock(MicrosoftFileClient::class);
        $graph->shouldReceive('configured')->andReturnTrue();
        $graph->shouldReceive('folder')->andReturnUsing(function (): array {
            $this->providerCall('graph');

            return ['id' => 'folder-a', 'folder' => [], 'parentReference' => ['driveId' => 'personal-drive']];
        });
        $graph->shouldReceive('assertPrivate')->andReturnUsing(function (): void {
            $this->providerCall('graph');
        });
        $storage = Mockery::mock(OneDriveVerifiedStorage::class);
        $storage->shouldReceive('store')->andReturnUsing(function (): array {
            $this->providerCall('onedrive');

            return ['id' => 'synthetic-remote', 'webUrl' => 'https://onedrive.live.com/?id=synthetic'];
        });
        $this->archive = new SlackThreadArchive($slack, $graph, $storage);
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('slack_lock_peer');
            parent::tearDown();
        } finally {
            if (isset($this->localCachePath)) {
                (new Filesystem)->deleteDirectory($this->localCachePath);
            }
            $this->onProviderCall = null;
            $this->providerCalls = [];
            unset($this->archive, $this->connection, $this->owner);
        }
    }

    public static function archiveMethods(): array
    {
        return ['fresh Slack read' => ['archive'], 'received originals only' => ['retryStored']];
    }

    #[DataProvider('archiveMethods')]
    public function test_another_connection_lock_blocks_both_paths_despite_an_independent_default_cache(string $method): void
    {
        $receipt = $this->storedReceipt(self::ANCHOR);
        $before = $receipt->getRawOriginal();
        $peerLock = Cache::store('slack_lock_peer')->lock($this->key(self::ANCHOR), 3600);
        $this->assertTrue($peerLock->get());
        // A host-local default can acquire this name even while the database
        // lease is held. Neither archive entry point may rely on that store.
        $localLock = Cache::lock($this->key(self::ANCHOR), 3600);
        $this->assertTrue($localLock->get());
        $this->assertTrue($localLock->release());

        try {
            $this->assertSafeFailure(fn () => $this->runArchive($method));
            $this->assertSame([], $this->providerCalls);
            $this->assertSame($before, $receipt->fresh()->getRawOriginal());
            $this->assertDatabaseCount('slack_original_archives', 1);
            $this->assertDatabaseCount('slack_original_archive_items', 1);
            $this->assertTrue($peerLock->isOwnedByCurrentProcess());
        } finally {
            $peerLock->release();
        }
        Http::assertNothingSent();
    }

    #[DataProvider('archiveMethods')]
    public function test_provider_exception_releases_only_the_acquired_database_lock(string $method): void
    {
        if ($method === 'retryStored') {
            $this->storedReceipt(self::ANCHOR);
        }
        $this->failAt = $method === 'archive' ? 'slack' : 'graph';
        $heldDuringProvider = null;
        $this->onProviderCall = function () use (&$heldDuringProvider): void {
            $contender = Cache::store('slack_lock_peer')->lock($this->key(self::ANCHOR), 3600);
            $acquired = $contender->get();
            if ($acquired) {
                $contender->release();
            }
            $heldDuringProvider = ! $acquired;
        };

        $this->assertSafeFailure(fn () => $this->runArchive($method));
        $this->assertTrue($heldDuringProvider, 'The provider call must run under the shared database lease.');
        $this->assertSame([$this->failAt], $this->providerCalls);
        $this->assertSame('failed', SlackOriginalArchive::firstOrFail()->status);
        $next = Cache::store('slack_lock_peer')->lock($this->key(self::ANCHOR), 3600);
        $this->assertTrue($next->get(), 'An ordinary exception must release its database lease.');
        $next->release();
    }

    #[DataProvider('archiveMethods')]
    public function test_unavailable_database_lock_storage_never_falls_back_to_local_cache(string $method): void
    {
        $receipt = $method === 'retryStored' ? $this->storedReceipt(self::ANCHOR) : null;
        $before = $receipt?->getRawOriginal();
        // Real PostgreSQL errors exercise the lock failure path while the
        // application connection remains usable for assertions in autocommit.
        config(['cache.stores.database.lock_table' => 'missing_slack_lock_table']);
        Cache::forgetDriver('database');

        $this->assertSafeFailure(fn () => $this->runArchive($method));
        $this->assertSame([], $this->providerCalls);
        $this->assertDatabaseCount('slack_original_archives', $receipt ? 1 : 0);
        if ($receipt) {
            $this->assertSame($before, $receipt->fresh()->getRawOriginal());
        }
        Http::assertNothingSent();
    }

    #[DataProvider('archiveMethods')]
    public function test_a_different_anchor_does_not_block_and_does_not_release_the_other_lease(string $method): void
    {
        $other = '1796500001.000001';
        if ($method === 'retryStored') {
            $this->storedReceipt($other);
        }
        $held = Cache::store('slack_lock_peer')->lock($this->key(self::ANCHOR), 3600);
        $this->assertTrue($held->get());

        try {
            $result = $this->runArchive($method, $other);
            $this->assertSame($method === 'archive' ? 'verified' : 'stored_verified', $result['status']);
            $this->assertNotEmpty($this->providerCalls);
            $this->assertTrue($held->isOwnedByCurrentProcess());
            $this->assertSame(1, DB::connection('slack_lock_peer')->table('cache_locks')->count());
        } finally {
            $held->release();
        }
    }

    #[DataProvider('archiveMethods')]
    public function test_expired_leases_can_be_replaced_without_the_previous_owner_releasing_the_new_lease(string $method): void
    {
        if ($method === 'retryStored') {
            $this->storedReceipt(self::ANCHOR);
        }
        $expired = Cache::store('slack_lock_peer')->lock($this->key(self::ANCHOR), 3600);
        $this->assertTrue($expired->get());
        DB::connection('slack_lock_peer')->table('cache_locks')->update(['expiration' => now()->subSecond()->timestamp]);
        $this->onProviderCall = function () use ($expired): void {
            $this->assertFalse($expired->release());
            $lease = DB::connection('slack_lock_peer')->table('cache_locks')->sole();
            $this->assertNotSame($expired->owner(), $lease->owner);
            $this->assertGreaterThanOrEqual(now()->addSeconds(3590)->timestamp, (int) $lease->expiration);
        };

        $result = $this->runArchive($method);
        $this->assertSame($method === 'archive' ? 'verified' : 'stored_verified', $result['status']);
        $this->assertDatabaseCount('cache_locks', 0);
    }

    private function providerCall(string $provider): void
    {
        $this->providerCalls[] = $provider;
        if ($this->onProviderCall !== null) {
            $callback = $this->onProviderCall;
            $this->onProviderCall = null;
            $callback();
        }
        if ($this->failAt === $provider) {
            throw new RuntimeException('synthetic-provider-secret');
        }
    }

    private function runArchive(string $method, string $anchor = self::ANCHOR): array
    {
        return $this->archive->{$method}($anchor, $this->connection, $this->owner);
    }

    private function key(string $anchor): string
    {
        return 'slack-original-archive:'.hash('sha256', implode(':', [$this->owner->id, 'TTEST', 'DTEST', $anchor]));
    }

    private function storedReceipt(string $anchor): SlackOriginalArchive
    {
        $receipt = SlackOriginalArchive::create([
            'uuid' => (string) Str::uuid(), 'owner_user_id' => $this->owner->id,
            'team_id' => 'TTEST', 'slack_user_id' => 'UOWNER', 'peer_user_id' => 'UPEER',
            'channel_id' => 'DTEST', 'anchor_ts' => $anchor,
            'microsoft_file_connection_id' => $this->connection->id, 'provider_user_id' => 'personal-owner',
            'drive_id' => 'personal-drive', 'folder_id' => 'folder-a', 'folder_name' => 'Original folder',
            'status' => 'partial', 'error' => 'Unchanged stored receipt',
        ]);
        $bytes = 'Synthetic stored original.';
        $uuid = (string) Str::uuid();
        $path = 'slack-lock-test/'.$uuid;
        Storage::disk('local')->put($path, $bytes, ['visibility' => 'private']);
        $receipt->items()->create([
            'uuid' => $uuid, 'kind' => 'file', 'external_id' => 'FSTORED', 'sha256' => hash('sha256', $bytes),
            'original_name' => 'stored.bin', 'mime_type' => 'application/octet-stream', 'file_size' => strlen($bytes),
            'disk' => 'local', 'file_path' => $path, 'stored_file_name' => $uuid.'-stored.bin',
            'source_metadata' => [], 'status' => 'local',
        ]);

        return $receipt->refresh();
    }

    private function assertSafeFailure(callable $action): void
    {
        $failure = null;
        try {
            $action();
        } catch (RuntimeException $error) {
            $failure = $error;
        }
        $this->assertNotNull($failure, 'An unavailable shared lock must stop the archive operation.');
        $this->assertNull($failure->getPrevious());
        foreach (['synthetic-provider-secret', 'missing_slack_lock_table', 'SQLSTATE', 'pgsql'] as $secret) {
            $this->assertStringNotContainsString($secret, $failure->getMessage());
        }
    }
}
