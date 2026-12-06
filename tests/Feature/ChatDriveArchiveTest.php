<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeIntelligentDocumentJob;
use App\Jobs\ArchiveChatAttachmentJob;
use App\Jobs\ProcessChatAttachmentJob;
use App\Jobs\ProvisionSiteChatWorkspaceJob;
use App\Models\ChatDriveDestination;
use App\Models\CommunicationMessage;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\IntelligentDocument;
use App\Models\MailboxConnection;
use App\Models\MobileExpense;
use App\Models\Site;
use App\Models\User;
use App\Services\Communication\ChatAttachmentService;
use App\Services\Communication\ChatDriveArchive;
use App\Services\Communication\ChatReceiptStatus;
use App\Services\Communication\CommunicationService;
use App\Services\Documents\DocumentIntake;
use App\Services\Documents\DocumentIntelligenceAnalyzer;
use App\Services\Finance\DocumentExpenseConnector;
use App\Services\Mail\MailAiModelPolicy;
use App\Support\AccessPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChatDriveArchiveTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Company $company;

    private MailboxConnection $connection;

    private ChatDriveDestination $destination;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        config(['document-intelligence.disk' => 'local']);
        Http::preventStrayRequests();
        $this->company = Company::create(['name' => 'Chat Drive', 'code' => 'DRIVE', 'status' => 'active']);
        $this->owner = User::factory()->create(['access_role' => 'super_admin', 'account_status' => 'active']);
        $this->connection = MailboxConnection::create(['user_id' => $this->owner->id, 'company_id' => $this->company->id,
            'provider' => 'microsoft', 'email' => 'owner@example.com', 'status' => 'active', 'granted_scopes' => 'Files.ReadWrite',
            'access_token' => 'fake-test-only', 'token_expires_at' => now()->addHour()]);
        $this->destination = ChatDriveDestination::create(['company_id' => $this->company->id, 'mailbox_connection_id' => $this->connection->id,
            'created_by' => $this->owner->id, 'drive_id' => 'drive', 'folder_id' => 'shared', 'folder_name' => '회사 공용', 'enabled' => true]);
    }

    public function test_new_site_provisions_rooms_and_upload_paths_before_any_employee_or_file(): void
    {
        $site = Site::create(['company_id' => $this->company->id, 'code' => 'NEW704',
            'name' => 'Synthetic Site', 'timezone' => 'America/New_York', 'status' => 'active']);
        Queue::assertPushed(ProvisionSiteChatWorkspaceJob::class, fn ($job) => $job->siteId === $site->id
            && $job->afterCommit && $job->queue === 'chat-files');
        Http::assertNothingSent();
        $folders = [];
        Http::fake(function ($request) use (&$folders) {
            if ($request->method() === 'PUT') {
                return Http::response(['id' => 'archived'], 201);
            }
            if (str_ends_with($request->url(), '/content')) {
                return Http::response('original receipt bytes');
            }
            if ($request->method() === 'POST') {
                $id = 'folder-'.count($folders);
                $item = ['id' => $id, 'folder' => new \stdClass];
                $folders[str_replace('/children', '', $request->url()).':/'.rawurlencode($request['name'])] = $item;

                return Http::response($item, 201);
            }

            return isset($folders[$request->url()]) ? Http::response($folders[$request->url()]) : Http::response([], 404);
        });
        $job = new ProvisionSiteChatWorkspaceJob($site->id);
        $job->handle(app(CommunicationService::class), app(ChatDriveArchive::class));
        $job->handle(app(CommunicationService::class), app(ChatDriveArchive::class));
        $this->assertSame(3, $site->communicationRooms()->count());
        $this->assertCount(5, $folders, 'Retry reuses the general and receipt site folders.');
        Queue::assertNotPushed(AnalyzeIntelligentDocumentJob::class);

        $room = $site->communicationRooms()->where('type', CommunicationRoom::TYPE_SITE_CHAT)->firstOrFail();
        $message = CommunicationMessage::create(['communication_room_id' => $room->id, 'company_id' => $site->company_id,
            'sender_user_id' => $this->owner->id, 'body' => 'synthetic receipt', 'kind' => 'message', 'status' => 'active',
            'payload' => ['receipt_intake' => true]]);
        $file = app(ChatAttachmentService::class)->attach($message,
            UploadedFile::fake()->createWithContent('receipt.pdf', 'original receipt bytes'), $this->owner);
        $this->assertSame($this->destination->id, $file->chat_drive_destination_id);
        $this->assertSame(['영수증접수', '현장자료', 'NEW704-Synthetic Site'],
            array_slice(app(ChatDriveArchive::class)->segments($file), 0, 3));
        Queue::assertNotPushed(ProcessChatAttachmentJob::class);
        (new ArchiveChatAttachmentJob($file->id))->handle(app(ChatDriveArchive::class));
        $this->assertSame('verified', $file->fresh()->cloud_archive['status']);
        Queue::assertPushed(ProcessChatAttachmentJob::class, fn ($job) => $job->attachmentId === $file->id);
        (new ProcessChatAttachmentJob($file->id))->handle(app(DocumentIntake::class));
        $this->assertSame($site->id, $file->fresh()->document->site_id);
        Queue::assertPushed(AnalyzeIntelligentDocumentJob::class);
    }

    public function test_connecting_storage_later_provisions_only_active_sites_of_that_company(): void
    {
        $site = Site::create(['company_id' => $this->company->id, 'code' => 'LATE', 'name' => 'Late', 'status' => 'active']);
        Site::create(['company_id' => $this->company->id, 'code' => 'CLOSED', 'name' => 'Closed', 'status' => 'inactive']);
        $other = Company::create(['code' => 'OTHER', 'name' => 'Other']);
        Site::create(['company_id' => $other->id, 'code' => 'OTHER', 'name' => 'Other', 'status' => 'active']);
        Queue::fake();
        $this->destination->update(['enabled' => false]);
        Queue::assertNotPushed(ProvisionSiteChatWorkspaceJob::class);
        $this->destination->update(['enabled' => true]);
        Queue::assertPushed(ProvisionSiteChatWorkspaceJob::class, 1);
        Queue::assertPushed(ProvisionSiteChatWorkspaceJob::class, fn ($job) => $job->siteId === $site->id);
        Http::assertNothingSent();
    }

    public function test_site_without_storage_still_gets_rooms_and_disabled_or_foreign_storage_is_untouched(): void
    {
        $site = Site::create(['company_id' => $this->company->id, 'code' => 'WAIT', 'name' => 'Waiting', 'status' => 'active']);
        $this->destination->update(['enabled' => false]);
        (new ProvisionSiteChatWorkspaceJob($site->id))->handle(app(CommunicationService::class), app(ChatDriveArchive::class));
        $this->assertSame(3, $site->communicationRooms()->count());
        $this->destination->update(['enabled' => true, 'company_id' => Company::create(['code' => 'OTHER', 'name' => 'Other'])->id]);
        app(ChatDriveArchive::class)->initializeSite($this->destination, $site);
        Http::assertNothingSent();
    }

    private function file(string $type = 'company'): CommunicationMessageFile
    {
        $room = CommunicationRoom::create(['company_id' => $this->company->id, 'type' => $type, 'name' => 'Company', 'status' => 'active']);
        $message = CommunicationMessage::create(['communication_room_id' => $room->id, 'company_id' => $this->company->id,
            'sender_user_id' => $this->owner->id, 'body' => 'file', 'kind' => 'message', 'status' => 'active']);

        return app(ChatAttachmentService::class)->attach($message, UploadedFile::fake()->createWithContent('receipt.pdf', 'original receipt bytes'), $this->owner);
    }

    private function document(CommunicationMessageFile $file, string $status = 'ready'): IntelligentDocument
    {
        $document = IntelligentDocument::create(['uuid' => Str::uuid(), 'company_id' => $this->company->id, 'source' => 'chat',
            'disk' => 'local', 'file_path' => $file->path, 'original_file_name' => $file->original_name,
            'stored_file_name' => $file->original_name, 'extension' => 'pdf', 'mime_type' => 'application/pdf',
            'sha256' => hash('sha256', 'original receipt bytes'), 'ai_status' => $status,
            'document_type' => 'receipt', 'document_date' => '2026-11-30', 'category' => 'finance']);
        $file->update(['intelligent_document_id' => $document->id]);
        $file->unsetRelation('document');

        return $document;
    }

    private function graph(string $remoteBytes = 'original receipt bytes'): void
    {
        $folder = 0;
        Http::fake(function ($request) use (&$folder, $remoteBytes) {
            if (str_ends_with($request->url(), '/content') && $request->method() === 'GET') {
                return Http::response($remoteBytes, 200);
            }
            if ($request->method() === 'PUT') {
                return Http::response(['id' => 'archived', 'size' => strlen($remoteBytes)], 201);
            }
            if ($request->method() === 'POST') {
                return Http::response(['id' => 'folder-'.++$folder, 'folder' => new \stdClass], 201);
            }

            return Http::response([], 404);
        });
    }

    public function test_receipt_intake_requires_shared_destination_and_marks_the_canonical_upload(): void
    {
        $file = $this->file();
        $room = $file->message->room;
        app(CommunicationService::class)->addMember($room, $this->owner);
        $this->actingAsPersonalAppUser($this->owner);
        $response = $this->postJson(route('communication.store', $room), ['receipt_intake' => true,
            'files' => [UploadedFile::fake()->createWithContent('receipt.pdf', '%PDF-1.4 synthetic receipt')]])->assertOk();
        $message = CommunicationMessage::findOrFail($response->json('id'));
        $this->assertTrue($message->payload['receipt_intake']);
        $attachment = $message->files()->firstOrFail();
        $this->assertSame($this->destination->id, $attachment->chat_drive_destination_id);
        $this->assertSame('영수증접수', app(ChatDriveArchive::class)->segments($attachment)[0]);
        $this->destination->update(['enabled' => false]);
        $this->postJson(route('communication.store', $room), ['receipt_intake' => true,
            'files' => [UploadedFile::fake()->createWithContent('receipt.pdf', '%PDF-1.4 synthetic receipt')]])->assertUnprocessable();
    }

    public function test_receipt_status_follows_the_actual_pending_expense_and_verified_onedrive_copy(): void
    {
        $file = $this->file();
        $file->message->update(['payload' => ['receipt_intake' => true]]);
        $document = $this->document($file);
        $document->update(['access_level' => 'scope', 'ai_payload' => ['money' => ['flow' => 'out', 'amount' => 108.25,
            'currency' => 'USD', 'tax' => 8.25, 'subtotal' => 100, 'paid_on' => '2026-11-30',
            'accounting_account' => '5403 Small Tools & Consumables', 'category_hint' => 'equipment',
            'payee' => 'Synthetic Tools', 'payment_type' => 'corporate']]]);
        app(DocumentExpenseConnector::class)->sync($document);
        app(DocumentExpenseConnector::class)->sync($document);
        $expense = MobileExpense::where('source_ref', 'document:'.$document->id)->sole();
        $this->assertSame('pending', $expense->status);
        $this->assertNull($expense->reviewed_at);
        $this->assertSame('5403 Small Tools & Consumables', $expense->accounting_account);
        $this->graph();
        app(ChatDriveArchive::class)->store($file->fresh());
        $this->assertSame('verified', $file->fresh()->cloud_archive['status']);
        $this->assertSame('영수증접수', $file->fresh()->cloud_archive['segments'][0]);
        $status = app(ChatReceiptStatus::class);
        $messages = CommunicationMessage::whereKey($file->communication_message_id)->with('files')->get();
        $card = $status->forMessages($messages, $file->message->room, $this->owner)[$file->id];
        $this->assertStringContainsString('ERP 초안', $card['label']);
        $this->assertSame('/mobile-expense/'.$expense->id.'/edit', $card['reviewUrl']);
        $this->assertArrayNotHasKey('amount', $card);
        $expense->update(['status' => 'approved']);
        $this->assertStringContainsString('승인 완료', $status->forMessages($messages, $file->message->room, $this->owner)[$file->id]['label']);
        $document->update(['access_level' => 'private']);
        $this->assertNull($status->forMessages($messages, $file->message->room, $this->owner)[$file->id]['reviewUrl']);
    }

    public function test_send_snapshots_destination_and_defers_intake_without_graph_or_ai_calls(): void
    {
        $file = $this->file();
        $this->assertSame($this->destination->id, $file->chat_drive_destination_id);
        $this->assertNull($file->intelligent_document_id);
        Queue::assertPushed(ArchiveChatAttachmentJob::class, fn ($job) => $job->attachmentId === $file->id && $job->queue === 'chat-files');
        Queue::assertNotPushed(ProcessChatAttachmentJob::class);
        Queue::assertNotPushed(AnalyzeIntelligentDocumentJob::class);
        Http::assertNothingSent();
    }

    public function test_only_verified_archive_releases_document_intake(): void
    {
        $file = $this->file();
        (new ProcessChatAttachmentJob($file->id))->handle(app(DocumentIntake::class));
        $this->assertNull($file->fresh()->intelligent_document_id);
        Queue::assertNotPushed(AnalyzeIntelligentDocumentJob::class);
        Queue::assertNotPushed(ProcessChatAttachmentJob::class);
        $this->graph();
        (new ArchiveChatAttachmentJob($file->id))->handle(app(ChatDriveArchive::class));
        $this->assertSame('verified', $file->fresh()->cloud_archive['status']);
        Queue::assertPushed(ProcessChatAttachmentJob::class);
        (new ProcessChatAttachmentJob($file->id))->handle(app(DocumentIntake::class));
        $this->assertNotNull($file->fresh()->intelligent_document_id);
        Queue::assertPushed(AnalyzeIntelligentDocumentJob::class);
    }

    public function test_paused_archive_never_releases_analysis(): void
    {
        $file = $this->file();
        $this->destination->update(['enabled' => false]);
        (new ArchiveChatAttachmentJob($file->id))->handle(app(ChatDriveArchive::class));
        $this->assertSame('paused', $file->fresh()->cloud_archive['status']);
        Queue::assertNotPushed(ProcessChatAttachmentJob::class);
        Queue::assertNotPushed(AnalyzeIntelligentDocumentJob::class);
        Http::assertNothingSent();
    }

    public function test_receipt_is_filed_by_date_and_verified_from_remote_bytes_once(): void
    {
        $file = $this->file();
        $this->document($file);
        $this->graph();
        $archive = app(ChatDriveArchive::class);
        $archive->store($file);
        $this->assertSame('verified', $file->fresh()->cloud_archive['status']);
        $this->assertSame(['회사공통', '영수증·청구서', '2026', '11'], $file->cloud_archive['segments']);
        $this->assertSame(hash('sha256', 'original receipt bytes'), $file->cloud_archive['sha256']);
        $count = count(Http::recorded());
        $archive->store($file->fresh());
        $this->assertCount($count, Http::recorded(), 'A verified retry must not upload another copy.');
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request->body() === 'original receipt bytes');
    }

    public function test_upload_first_classification_is_metadata_and_never_claims_the_original_was_moved(): void
    {
        $file = $this->file();
        $this->graph();
        app(ChatDriveArchive::class)->store($file);
        $before = $file->fresh()->cloud_archive;
        $this->assertNotContains('영수증·청구서', $before['segments']);
        $this->document($file);
        $count = count(Http::recorded());
        ChatDriveArchive::queueWhenReady($file->fresh());
        $after = $file->fresh()->cloud_archive;
        $this->assertSame($before['segments'], $after['segments']);
        $this->assertSame($before['sha256'], $after['sha256']);
        $this->assertSame($before['item_id'], $after['item_id']);
        $this->assertContains('영수증·청구서', $after['classification']['segments']);
        $this->assertTrue($after['classification']['original_location_preserved']);
        $this->assertCount($count, Http::recorded());
    }

    public function test_private_rooms_never_enter_the_company_archive_even_with_a_forged_destination(): void
    {
        foreach (CommunicationRoom::MEMBERS_ONLY as $type) {
            $file = $this->file($type);
            $this->assertNull($file->chat_drive_destination_id);
            $file->update(['chat_drive_destination_id' => $this->destination->id]);
            app(ChatDriveArchive::class)->store($file);
            $this->assertSame('paused', $file->fresh()->cloud_archive['status']);
        }
        Queue::assertNotPushed(ProcessChatAttachmentJob::class);
        Http::assertNothingSent();
    }

    public function test_uncertain_receipt_goes_to_review_and_never_guesses_the_receipt_date(): void
    {
        $file = $this->file();
        $this->document($file, 'review_required');
        $this->assertSame(['회사공통', '확인필요', $file->created_at->format('Y'), $file->created_at->format('m')], app(ChatDriveArchive::class)->segments($file));
    }

    public function test_archiving_does_not_wait_for_analysis_completion(): void
    {
        $file = $this->file();
        $document = $this->document($file, 'queued');
        ChatDriveArchive::queueWhenReady($file);
        Queue::assertPushed(ArchiveChatAttachmentJob::class);
        $document->update(['ai_status' => 'ready']);
        Queue::assertPushed(ArchiveChatAttachmentJob::class, fn ($job) => $job->attachmentId === $file->id);
        Http::assertNothingSent();
    }

    public function test_disabling_or_changing_company_stops_queued_external_uploads(): void
    {
        $file = $this->file();
        $this->destination->update(['enabled' => false]);
        app(ChatDriveArchive::class)->store($file);
        $this->assertSame('paused', $file->cloud_archive['status']);
        $this->destination->update(['enabled' => true]);
        $other = Company::create(['name' => 'Other', 'code' => 'OTHER']);
        $file->message->room->update(['company_id' => $other->id]);
        app(ChatDriveArchive::class)->store($file->fresh());
        Http::assertNothingSent();
    }

    public function test_bad_remote_checksum_is_never_reported_as_saved_and_keeps_original(): void
    {
        $file = $this->file();
        $this->document($file);
        $this->graph('wrong bytes');
        try {
            app(ChatDriveArchive::class)->store($file);
            $this->fail('Expected checksum mismatch');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('checksum', $e->getMessage());
        }
        $this->assertNotSame('verified', $file->fresh()->cloud_archive['status']);
        $this->assertSame('original receipt bytes', Storage::disk('local')->get($file->path));
        $job = new ArchiveChatAttachmentJob($file->id);
        $job->failed(new \RuntimeException('secret provider URL'));
        $this->assertSame($file->cloud_archive['segments'], $file->fresh()->cloud_archive['segments']);
        $this->assertStringNotContainsString('secret', json_encode($file->fresh()->cloud_archive));
    }

    public function test_queued_archive_rechecks_the_connection_owners_current_company_scope(): void
    {
        $file = $this->file();
        $other = Company::create(['name' => 'Reassigned', 'code' => 'REASSIGNED']);
        $this->owner->forceFill(['access_role' => 'admin', 'job_role' => 'office', 'job_permissions' => ['system' => ['edit']],
            'access_scope' => 'company', 'allowed_company_id' => $other->id])->save();
        $this->assertTrue(AccessPolicy::canManageSystem($this->owner->fresh()));
        $this->assertFalse($this->owner->fresh()->canAccessCompany($this->company->id));
        try {
            app(ChatDriveArchive::class)->store($file);
            $this->fail('Expected revoked company access to stop the upload');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('회사 권한', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_nonadmin_cannot_configure_destination_and_admin_cannot_use_someone_elses_connection(): void
    {
        $other = User::factory()->create(['access_role' => 'foreman', 'account_status' => 'active']);
        $this->actingAsPersonalAppUser($other)->getJson(route('communication.drive.folders', ['connection_id' => $this->connection->id]))->assertForbidden();
        $other->update(['access_role' => 'super_admin']);
        $this->actingAsPersonalAppUser($other)->getJson(route('communication.drive.folders', ['connection_id' => $this->connection->id]))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_setting_up_a_folder_creates_structure_without_changing_sharing_and_is_idempotent(): void
    {
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/items/new-shared')) {
                return Http::response(['id' => 'new-shared', 'name' => '나손 직원자료', 'folder' => new \stdClass]);
            }
            if ($request->method() === 'POST') {
                return Http::response(['id' => 'child', 'folder' => new \stdClass], 201);
            }

            return Http::response([], 404);
        });
        $payload = ['connection_id' => $this->connection->id, 'drive_id' => 'drive', 'folder_id' => 'new-shared'];
        for ($i = 0; $i < 2; $i++) {
            $this->actingAsPersonalAppUser($this->owner)->postJson(route('communication.drive.store'), $payload)->assertOk()->assertJsonPath('success', true);
        }
        $this->assertSame(1, ChatDriveDestination::where('enabled', true)->count());
        $this->assertSame(2, ChatDriveDestination::count());
        $this->assertFalse($this->destination->fresh()->enabled);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/permissions') || str_contains($request->url(), '/invite'));
    }

    public function test_chat_document_analysis_uses_the_verified_openai_model(): void
    {
        config(['services.openai.api_key' => 'test-only']);
        $this->mock(MailAiModelPolicy::class)->shouldReceive('model')->once()->andReturn('gpt-test');
        Http::fake(['*/v1/chat/completions' => Http::response(['model' => 'gpt-test', 'choices' => [['message' => ['content' => '{"category":"finance","document_type":"receipt"}']]]])]);
        $document = new IntelligentDocument(['source' => 'chat', 'extension' => 'txt', 'mime_type' => 'text/plain', 'original_file_name' => 'receipt.txt']);
        $result = app(DocumentIntelligenceAnalyzer::class)->analyze($document, 'SYNTHETIC receipt: total USD 12.00, December 1, 2026.');
        $this->assertSame('openai', $result['engine']);
        Http::assertSent(fn ($request) => $request['model'] === 'gpt-test');
    }

    public function test_analysis_failure_still_archives_the_source_into_review(): void
    {
        $file = $this->file();
        $document = $this->document($file, 'analyzing');
        $job = new AnalyzeIntelligentDocumentJob($document->id);
        $document->update(['ai_payload' => ['analysis_run_token' => $job->analysisToken]]);
        $job->failed(new \RuntimeException('Synthetic provider failure'));
        $this->assertSame('failed', $document->fresh()->ai_status);
        Queue::assertPushed(ArchiveChatAttachmentJob::class, fn ($queued) => $queued->attachmentId === $file->id);
        $this->assertSame('확인필요', app(ChatDriveArchive::class)->segments($file->fresh())[1]);
    }

    public function test_reused_pending_document_keeps_its_source_but_uses_the_active_chat_worker(): void
    {
        $file = $this->file();
        $document = $this->document($file, 'queued');
        $document->update(['source' => 'dropzone']);
        $this->graph();
        (new ArchiveChatAttachmentJob($file->id))->handle(app(ChatDriveArchive::class));
        (new ProcessChatAttachmentJob($file->id))->handle(app(DocumentIntake::class));
        Queue::assertPushed(AnalyzeIntelligentDocumentJob::class, fn ($job) => $job->documentId === $document->id && $job->queue === 'chat-analysis');
        $this->assertSame('dropzone', $document->fresh()->source);
    }
}
