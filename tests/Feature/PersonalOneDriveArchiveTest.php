<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeIntelligentDocumentJob;
use App\Jobs\ArchivePersonalDocumentJob;
use App\Jobs\ProcessChatAttachmentJob;
use App\Jobs\SyncMailboxJob;
use App\Models\ChatDriveDestination;
use App\Models\Company;
use App\Models\EmailThread;
use App\Models\IntelligentDocument;
use App\Models\MailboxConnection;
use App\Models\MicrosoftFileConnection;
use App\Models\User;
use App\Services\Storage\MicrosoftFileClient;
use App\Services\Storage\PersonalOneDriveArchive;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PersonalOneDriveArchiveTest extends TestCase
{
    use RefreshDatabase;

    private const BYTES = "Subject: Synthetic archive fixture\r\n\r\nOriginal message bytes.";

    private User $owner;
    private MicrosoftFileConnection $connection;
    private MailboxConnection $mail;
    private ChatDriveDestination $companyDestination;
    private IntelligentDocument $document;
    private PersonalOneDriveArchive $archive;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['services.microsoft_files.client_id' => 'files-client', 'services.microsoft_files.client_secret' => 'files-secret']);
        $this->owner = User::factory()->create(['access_role' => 'super_admin', 'account_status' => 'active']);
        $company = Company::create(['code' => 'PERSONAL-ARCHIVE', 'name' => 'Archive fixture', 'status' => 'active']);
        $this->mail = MailboxConnection::create([
            'user_id' => $this->owner->id, 'company_id' => $company->id, 'provider' => 'microsoft',
            'provider_user_id' => 'business-owner', 'email' => 'business@example.test', 'access_token' => 'business-token',
            'refresh_token' => 'business-refresh', 'status' => 'active', 'granted_scopes' => 'Mail.Read Files.ReadWrite.All',
            'token_expires_at' => now()->addHour(), 'selected_folders' => ['inbox'], 'sync_cursor' => ['inbox' => 'cursor'],
        ]);
        $this->companyDestination = ChatDriveDestination::create([
            'company_id' => $company->id, 'mailbox_connection_id' => $this->mail->id, 'created_by' => $this->owner->id,
            'drive_id' => 'company-drive', 'folder_id' => 'company-folder', 'folder_name' => 'Company archive', 'enabled' => true,
        ]);
        $thread = EmailThread::create([
            'mailbox_connection_id' => $this->mail->id, 'owner_user_id' => $this->owner->id,
            'company_id' => $company->id, 'provider_thread_id' => 'source-thread', 'visibility' => 'private',
        ]);
        Storage::disk('local')->put('originals/message.eml', self::BYTES);
        $this->document = IntelligentDocument::create([
            'uuid' => (string) Str::uuid(), 'company_id' => $company->id, 'owner_user_id' => $this->owner->id,
            'source' => 'email', 'email_thread_id' => $thread->id, 'access_level' => 'private',
            'disk' => 'local', 'file_path' => 'originals/message.eml', 'stored_file_name' => 'message.eml',
            'original_file_name' => 'message.eml', 'file_size' => strlen(self::BYTES), 'sha256' => hash('sha256', self::BYTES),
            'ai_status' => 'review_required', 'mail_archive' => ['status' => 'verified', 'item_id' => 'existing-business-copy'],
        ]);
        $this->connection = MicrosoftFileConnection::create([
            'user_id' => $this->owner->id, 'provider_user_id' => 'personal-owner', 'drive_id' => 'personal-drive',
            'client_id' => 'files-client', 'email' => 'personal@example.test', 'access_token' => 'personal-token',
            'refresh_token' => 'personal-refresh', 'token_expires_at' => now()->addHour(), 'status' => 'active',
            'granted_scopes' => MicrosoftFileClient::SCOPES, 'selected_folder_id' => 'folder-a',
            'selected_folder_name' => 'Personal archive', 'selected_folder_web_url' => 'https://onedrive.live.com/folder',
        ]);
        $this->archive = app(PersonalOneDriveArchive::class);
    }

    public function test_only_explicit_enqueue_dispatches_one_file_job_and_preserves_company_mail_and_analysis(): void
    {
        Bus::assertNothingDispatched();
        $mail = $this->mail->fresh()->getRawOriginal();
        $destination = $this->companyDestination->fresh()->getRawOriginal();
        $priorArchive = $this->document->mail_archive;
        $first = $this->enqueue();
        $second = $this->archive->enqueue($this->document->fresh(), $this->connection, $this->owner);
        $this->assertSame('queued', $second['status']);
        $this->assertSame($first, $this->document->fresh()->personal_archive['request_id']);
        Bus::assertDispatchedTimes(ArchivePersonalDocumentJob::class, 1);
        Bus::assertDispatched(ArchivePersonalDocumentJob::class, fn ($job) => $job->documentId === $this->document->id
            && $job->requestId === $first && $job->queue === 'chat-files' && $job->connection === 'document-analysis' && $job->afterCommit);
        Http::assertNothingSent();
        $this->fakeGraph();
        $this->job($first)->handle($this->archive);
        $this->assertSame('verified', $this->document->fresh()->personal_archive['status']);
        $this->assertSame($mail, $this->mail->fresh()->getRawOriginal());
        $this->assertSame($destination, $this->companyDestination->fresh()->getRawOriginal());
        $this->assertSame($priorArchive, $this->document->fresh()->mail_archive);
        $this->assertSame('review_required', $this->document->fresh()->ai_status);
        $this->assertNoAnalysis();
    }

    public function test_retry_uses_first_folder_and_filename_after_the_default_selection_changes(): void
    {
        $oldRequest = $this->enqueue();
        $frozen = $this->document->fresh()->personal_archive;
        $this->archive->markFailed($this->document->id, $oldRequest);
        $this->connection->update(['selected_folder_id' => 'folder-b', 'selected_folder_name' => 'New default']);
        $this->document->update(['original_file_name' => 'renamed.eml']);
        $newRequest = $this->enqueue();
        $this->assertNotSame($oldRequest, $newRequest);
        $this->fakeGraph();
        $this->job($oldRequest)->handle($this->archive);
        Http::assertNothingSent();
        $this->job($newRequest)->handle($this->archive);
        $receipt = $this->document->fresh()->personal_archive;
        $this->assertSame('folder-a', $receipt['folder_id']);
        $this->assertSame($frozen['file_name'], $receipt['file_name']);
        $this->assertSame('verified', $receipt['status']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'folder-b'));
    }

    public static function revocations(): array
    {
        return [
            'disconnected' => ['connection', ['status' => 'disconnected']],
            'revoked permission' => ['connection', ['granted_scopes' => 'User.Read']],
            'changed OAuth application' => ['connection', ['client_id' => 'other-app']],
            'inactive requester' => ['owner', ['account_status' => 'suspended']],
            'source no longer private' => ['document', ['access_level' => 'company']],
        ];
    }

    #[DataProvider('revocations')]
    public function test_revoked_access_stops_the_worker_before_any_provider_request(string $model, array $changes): void
    {
        $requestId = $this->enqueue();
        $this->$model->update($changes);
        $this->assertFailedJob($requestId);
        Http::assertNothingSent();
        $this->assertNoAnalysis();
    }

    public function test_modified_source_bytes_stop_before_any_provider_request(): void
    {
        $requestId = $this->enqueue();
        Storage::disk('local')->put($this->document->file_path, str_repeat('x', strlen(self::BYTES)));
        $this->assertFailedJob($requestId);
        Http::assertNothingSent();
        $this->assertSame('verified', $this->document->fresh()->mail_archive['status']);
        $this->assertNoAnalysis();
    }

    public function test_identical_remote_file_is_reused_without_put_and_is_verified_again(): void
    {
        $requestId = $this->enqueue();
        $this->fakeGraph(existing: true);
        $this->job($requestId)->handle($this->archive);
        $this->assertSame('verified', $this->document->fresh()->personal_archive['status']);
        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/remote-file/content'));
    }

    public function test_concurrent_upload_conflict_is_reloaded_and_verified_without_overwrite(): void
    {
        $requestId = $this->enqueue();
        $this->fakeGraph(conflict: true);
        $this->job($requestId)->handle($this->archive);
        $this->assertSame('verified', $this->document->fresh()->personal_archive['status']);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'PUT'));
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_contains($request->url(), 'conflictBehavior=fail'));
        $this->assertCount(2, Http::recorded(fn ($request) => $request->method() === 'GET' && str_contains($request->url(), '/folder-a:/')));
    }

    public function test_remote_hash_mismatch_never_claims_verified_or_changes_the_old_archive(): void
    {
        $requestId = $this->enqueue();
        $old = $this->document->mail_archive;
        $this->fakeGraph(existing: true, remoteBytes: 'different remote bytes');
        $this->assertFailedJob($requestId);
        $receipt = $this->document->fresh()->personal_archive;
        $this->assertArrayNotHasKey('verified_at', $receipt);
        $this->assertSame($old, $this->document->fresh()->mail_archive);
        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
    }

    public function test_shared_destination_folder_is_rejected_before_upload(): void
    {
        $requestId = $this->enqueue();
        $this->fakeGraph(sharedFolder: true);
        $this->assertFailedJob($requestId);
        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
    }

    public function test_existing_remote_file_sharing_is_checked_before_content_verification(): void
    {
        $requestId = $this->enqueue();
        $this->fakeGraph(existing: true, sharedFile: true);
        $this->assertFailedJob($requestId);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/remote-file/permissions'));
        Http::assertNotSent(fn ($request) => $request->method() === 'PUT' || str_ends_with($request->url(), '/remote-file/content'));
    }

    public function test_other_owner_cannot_enqueue_and_general_serialization_hides_personal_receipt(): void
    {
        $other = User::factory()->create(['access_role' => 'super_admin', 'account_status' => 'active']);
        try {
            $this->archive->enqueue($this->document, $this->connection, $other);
            $this->fail('Another administrator must not archive private source material.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        Bus::assertNothingDispatched();
        Http::assertNothingSent();
        $this->enqueue();
        $this->assertArrayNotHasKey('personal_archive', $this->document->fresh()->toArray());
        $status = $this->archive->publicStatus($this->document->fresh());
        $this->assertSame('queued', $status['status']);
        $this->assertArrayNotHasKey('provider_user_id', $status);
        $this->assertArrayNotHasKey('drive_id', $status);
        $this->assertArrayNotHasKey('request_id', $status);
    }

    public function test_verified_receipt_is_not_requeued_or_overwritten_by_an_old_failure(): void
    {
        $requestId = $this->enqueue();
        $this->fakeGraph();
        $this->job($requestId)->handle($this->archive);
        $verified = $this->document->fresh()->personal_archive;
        $this->archive->markFailed($this->document->id, $requestId);
        $this->archive->enqueue($this->document->fresh(), $this->connection, $this->owner);
        $this->assertSame($verified, $this->document->fresh()->personal_archive);
        Bus::assertDispatchedTimes(ArchivePersonalDocumentJob::class, 1);
        $this->assertNoAnalysis();
    }

    private function enqueue(): string
    {
        $this->archive->enqueue($this->document->fresh(), $this->connection->fresh(), $this->owner->fresh());
        return $this->document->fresh()->personal_archive['request_id'];
    }

    private function job(string $requestId): ArchivePersonalDocumentJob
    {
        return new ArchivePersonalDocumentJob($this->document->id, $requestId);
    }

    private function assertFailedJob(string $requestId): void
    {
        try {
            $this->job($requestId)->handle($this->archive);
            $this->fail('The worker must reject the unsafe archive.');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('Personal OneDrive archive failed (', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
        $this->assertSame('failed', $this->document->fresh()->personal_archive['status']);
    }

    private function assertNoAnalysis(): void
    {
        Bus::assertNotDispatched(AnalyzeIntelligentDocumentJob::class);
        Bus::assertNotDispatched(ProcessChatAttachmentJob::class);
        Bus::assertNotDispatched(SyncMailboxJob::class);
    }

    private function fakeGraph(bool $existing = false, bool $conflict = false, string $remoteBytes = self::BYTES,
        bool $sharedFolder = false, bool $sharedFile = false): void
    {
        Http::fake(function ($request) use (&$existing, $conflict, $remoteBytes, $sharedFolder, $sharedFile) {
            $url = $request->url();
            $base = MicrosoftFileClient::GRAPH.'/drives/personal-drive/items/';
            if (! str_starts_with($url, $base)) throw new RuntimeException('Unexpected provider destination in test.');
            if (str_ends_with($url, '/permissions')) {
                $shared = str_contains($url, '/remote-file/') ? $sharedFile : $sharedFolder;
                return Http::response(['value' => $shared ? [['link' => ['scope' => 'anonymous']]]
                    : [['grantedToV2' => ['user' => ['id' => 'personal-owner']], 'roles' => ['owner']]]]);
            }
            if ($request->method() === 'GET' && str_ends_with($url, '/content')) return Http::response($remoteBytes);
            $item = ['id' => 'remote-file', 'name' => 'message.eml', 'size' => strlen($remoteBytes),
                'file' => [], 'parentReference' => ['driveId' => 'personal-drive'], 'webUrl' => 'https://onedrive.live.com/file'];
            if ($request->method() === 'PUT') {
                $existing = true;
                return Http::response($item, $conflict ? 409 : 201);
            }
            if (str_contains($url, '/folder-a:/')) return $existing ? Http::response($item) : Http::response([], 404);
            if ($url === $base.'remote-file') return Http::response($item);
            if ($url === $base.'folder-a') return Http::response(['id' => 'folder-a', 'name' => 'Personal archive',
                'folder' => [], 'parentReference' => ['driveId' => 'personal-drive']]);
            throw new RuntimeException('Unexpected provider request in test.');
        });
    }
}
