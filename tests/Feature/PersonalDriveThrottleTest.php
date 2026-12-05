<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeIntelligentDocumentJob;
use App\Jobs\ArchivePersonalDocumentJob;
use App\Jobs\SyncMailboxJob;
use App\Models\Company;
use App\Models\EmailThread;
use App\Models\IntelligentDocument;
use App\Models\MailboxConnection;
use App\Models\MicrosoftFileConnection;
use App\Models\User;
use App\Services\Storage\MicrosoftFileClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PersonalDriveThrottleTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Company $company;

    private MicrosoftFileConnection $connection;

    private IntelligentDocument $document;

    private array $driveOwners = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        Bus::fake();
        Storage::fake('local');
        config(['app.url' => 'https://erp.example.test', 'document-intelligence.disk' => 'local',
            'services.microsoft_files.client_id' => 'file-client', 'services.microsoft_files.client_secret' => 'synthetic-client-secret']);
        $this->owner = $this->activeOwner();
        $this->company = Company::create(['code' => 'DRIVETHROTTLE', 'name' => 'Synthetic throttle company', 'status' => 'active']);
        $this->connection = $this->fileConnection($this->owner);
        $this->document = $this->privateDocument($this->owner);
        $this->fakeFolders();
        Bus::fake();
    }

    public static function endpoints(): array
    {
        return [
            'connect' => ['connect', 10, 302],
            'browse' => ['folders', 30, 200],
            'select' => ['folder', 10, 200],
            'archive' => ['archive', 20, 202],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_each_endpoint_keeps_its_original_per_minute_limit(string $endpoint, int $limit, int $success): void
    {
        for ($attempt = 1; $attempt <= $limit; $attempt++) {
            $this->requestEndpoint($endpoint)->assertStatus($success)->assertHeader('X-RateLimit-Limit', (string) $limit);
        }
        $requests = Http::recorded()->count();
        $jobs = Bus::dispatched(ArchivePersonalDocumentJob::class)->count();
        $blocked = $this->requestEndpoint($endpoint)->assertStatus(429)->assertHeader('X-RateLimit-Remaining', '0');
        $this->assertGreaterThan(0, (int) $blocked->headers->get('Retry-After'));
        $this->assertLessThanOrEqual(60, (int) $blocked->headers->get('Retry-After'));
        $this->assertSame($requests, Http::recorded()->count(), 'A throttled request must not call Graph.');
        $this->assertSame($jobs, Bus::dispatched(ArchivePersonalDocumentJob::class)->count());
        Bus::assertNotDispatched(AnalyzeIntelligentDocumentJob::class);
        Bus::assertNotDispatched(SyncMailboxJob::class);

        $this->travel(61)->seconds();
        $this->requestEndpoint($endpoint)->assertStatus($success);
    }

    public function test_other_erp_numeric_limit_does_not_block_personal_drive_actions(): void
    {
        $this->actingAs($this->owner);
        // Exercise an existing harmless ERP endpoint using the ordinary numeric limiter.
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->get(route('password.setup'))->assertOk();
        }
        $this->get(route('password.setup'))->assertStatus(429);
        foreach (self::endpoints() as [$endpoint, $limit, $success]) {
            $this->requestEndpoint($endpoint)->assertStatus($success);
        }
        // Personal-drive success must not clear or replace the unrelated ERP bucket.
        $this->get(route('password.setup'))->assertStatus(429);
    }

    public function test_folder_browsing_and_selection_do_not_consume_each_others_limits_or_erp_budget(): void
    {
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->requestEndpoint('folders')->assertOk();
        }
        $this->requestEndpoint('folders')->assertStatus(429);
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->requestEndpoint('folder')->assertOk();
        }
        $this->requestEndpoint('folder')->assertStatus(429);
        $this->requestEndpoint('connect')->assertRedirect();
        $this->requestEndpoint('archive')->assertStatus(202);
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->get(route('password.setup'))->assertOk();
        }
        $this->get(route('password.setup'))->assertStatus(429);
    }

    #[DataProvider('endpoints')]
    public function test_each_user_has_a_separate_endpoint_budget(string $endpoint, int $limit, int $success): void
    {
        for ($attempt = 0; $attempt < $limit; $attempt++) {
            $this->requestEndpoint($endpoint)->assertStatus($success);
        }
        $this->requestEndpoint($endpoint)->assertStatus(429);
        $other = $this->activeOwner();
        $connection = $this->fileConnection($other);
        $document = $this->privateDocument($other);
        $this->requestEndpoint($endpoint, $other, $connection, $document)->assertStatus($success);
        $this->requestEndpoint($endpoint)->assertStatus(429);
    }

    public function test_switching_connections_does_not_reset_the_same_users_selection_budget(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->requestEndpoint('folder')->assertOk();
        }
        $anotherConnection = $this->fileConnection($this->owner, '-another');
        $requests = Http::recorded()->count();
        $this->requestEndpoint('folder', connection: $anotherConnection)->assertStatus(429);
        $this->assertSame($requests, Http::recorded()->count());
    }

    private function requestEndpoint(string $endpoint, ?User $actor = null, ?MicrosoftFileConnection $connection = null, ?IntelligentDocument $document = null): TestResponse
    {
        $this->actingAs($actor ?? $this->owner);
        $connection ??= $this->connection;
        $document ??= $this->document;

        return match ($endpoint) {
            'connect' => $this->post(route('personal-drive.connect'), ['connection_id' => $connection->id]),
            'folders' => $this->getJson(route('personal-drive.folders', $connection).'?folder=private-folder'),
            'folder' => $this->postJson(route('personal-drive.folder', $connection), ['folder_id' => 'private-folder']),
            'archive' => $this->postJson(route('personal-drive.archive', $document), ['connection_id' => $connection->id]),
            default => throw new LogicException('Unexpected endpoint fixture.'),
        };
    }

    private function activeOwner(): User
    {
        return User::factory()->create(['account_status' => 'active', 'access_role' => 'super_admin', 'access_scope' => 'all_sites']);
    }

    private function fileConnection(User $owner, string $suffix = ''): MicrosoftFileConnection
    {
        $identity = 'file-owner-'.$owner->id.$suffix;
        $drive = 'personal-drive-'.$owner->id.$suffix;
        $this->driveOwners[$drive] = $identity;

        return MicrosoftFileConnection::create([
            'user_id' => $owner->id, 'provider_user_id' => $identity, 'drive_id' => $drive,
            'email' => 'files-'.$owner->id.$suffix.'@example.test', 'client_id' => 'file-client',
            'access_token' => 'synthetic-file-access', 'refresh_token' => 'synthetic-file-refresh',
            'token_expires_at' => now()->addHour(), 'status' => 'active', 'granted_scopes' => 'User.Read Files.ReadWrite',
            'selected_folder_id' => 'private-folder', 'selected_folder_name' => 'Synthetic private archive',
        ]);
    }

    private function privateDocument(User $owner): IntelligentDocument
    {
        $mailbox = MailboxConnection::create(['user_id' => $owner->id, 'company_id' => $this->company->id,
            'provider' => 'microsoft', 'provider_user_id' => 'mail-owner-'.$owner->id, 'email' => 'mail-'.$owner->id.'@example.test',
            'access_token' => 'synthetic-mail-access', 'refresh_token' => 'synthetic-mail-refresh', 'status' => 'active']);
        $thread = EmailThread::create(['mailbox_connection_id' => $mailbox->id, 'owner_user_id' => $owner->id,
            'company_id' => $this->company->id, 'provider_thread_id' => (string) Str::uuid(), 'visibility' => 'private']);
        $id = (string) Str::uuid();
        $bytes = 'Synthetic private original '.$id;
        $document = IntelligentDocument::create([
            'uuid' => $id, 'company_id' => $this->company->id, 'owner_user_id' => $owner->id,
            'source' => 'email', 'email_thread_id' => $thread->id, 'access_level' => 'private',
            'disk' => 'local', 'file_path' => 'private/'.$id.'.eml', 'original_file_name' => $id.'.eml',
            'stored_file_name' => $id.'.eml', 'mime_type' => 'message/rfc822', 'file_size' => strlen($bytes),
            'sha256' => hash('sha256', $bytes), 'ai_status' => 'uploaded',
        ]);
        Storage::disk('local')->put($document->file_path, $bytes);

        return $document;
    }

    private function fakeFolders(): void
    {
        Http::fake(function ($request) {
            foreach ($this->driveOwners as $drive => $owner) {
                $base = MicrosoftFileClient::GRAPH.'/drives/'.$drive.'/items/private-folder';
                if (str_starts_with($request->url(), $base.'/children?')) {
                    return Http::response(['value' => []]);
                }
                if ($request->url() === $base.'/permissions') {
                    return Http::response(['value' => [['roles' => ['owner'], 'grantedToV2' => ['user' => ['id' => $owner]]]]]);
                }
                if ($request->url() === $base) {
                    return Http::response(['id' => 'private-folder', 'name' => 'Synthetic private archive', 'folder' => [],
                        'webUrl' => 'https://onedrive.live.com/?id=synthetic-folder', 'parentReference' => ['driveId' => $drive]]);
                }
            }
            throw new LogicException('Unexpected provider request in throttle test.');
        });
    }
}
