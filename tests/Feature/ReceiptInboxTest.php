<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeIntelligentDocumentJob;
use App\Jobs\ArchiveChatAttachmentJob;
use App\Jobs\ProcessReceiptInboxItemJob;
use App\Models\ChatDriveDestination;
use App\Models\CommunicationMessage;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\MailboxConnection;
use App\Models\MobileExpense;
use App\Models\ReceiptInbox;
use App\Models\ReceiptInboxItem;
use App\Models\Site;
use App\Models\User;
use App\Services\Communication\CommunicationService;
use App\Services\Documents\DocumentCrossCheck;
use App\Services\Documents\DocumentIntake;
use App\Services\Documents\DocumentIntelligenceAnalyzer;
use App\Services\Documents\KnowledgeKeeper;
use App\Services\ReceiptInbox\ReceiptInboxAccess;
use App\Services\ReceiptInbox\ReceiptInboxException;
use App\Services\ReceiptInbox\ReceiptInboxGraph;
use App\Services\ReceiptInbox\ReceiptInboxProcessor;
use App\Services\ReceiptInbox\ReceiptInboxService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReceiptInboxTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private ReceiptInbox $inbox;

    private string $base = 'https://graph.microsoft.com/v1.0/drives/drive/items/';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        config(['document-intelligence.disk' => 'local']);
        Http::preventStrayRequests();
        $company = Company::create(['name' => 'Inbox sample company', 'code' => 'RINBOX', 'status' => 'active']);
        $this->owner = User::factory()->create(['access_role' => 'super_admin', 'account_status' => 'active']);
        $site = Site::create(['company_id' => $company->id, 'code' => 'INBOX', 'name' => 'Synthetic inbox site', 'timezone' => 'America/New_York', 'status' => 'active']);
        $room = CommunicationRoom::create(['company_id' => $company->id, 'site_id' => $site->id, 'name' => 'Receipt room', 'type' => 'site', 'status' => 'active']);
        app(CommunicationService::class)->addMember($room, $this->owner);
        $connection = MailboxConnection::create(['user_id' => $this->owner->id, 'company_id' => $company->id, 'provider' => 'microsoft', 'email' => 'inbox@example.com', 'status' => 'active', 'granted_scopes' => 'Files.ReadWrite', 'access_token' => 'fake-only', 'token_expires_at' => now()->addHour()]);
        $destination = ChatDriveDestination::create(['company_id' => $company->id, 'mailbox_connection_id' => $connection->id, 'created_by' => $this->owner->id, 'drive_id' => 'drive', 'folder_id' => 'shared', 'folder_name' => 'Company shared', 'enabled' => true]);
        $this->inbox = ReceiptInbox::create(['company_id' => $company->id, 'site_id' => $site->id, 'communication_room_id' => $room->id, 'chat_drive_destination_id' => $destination->id, 'created_by' => $this->owner->id, 'folder_id' => 'inbox', 'folder_name' => 'Receipt inbox', 'enabled' => true, 'status' => 'active', 'cursor' => $this->base.'inbox/delta?token=start', 'started_at' => now()]);
    }

    private function remote(string $id = 'receipt', string $version = 'v1', string $name = 'receipt.pdf', ?string $bytes = null): array
    {
        $bytes ??= '%PDF-1.4 SYNTHETIC receipt USD 108.25';

        return ['id' => $id, 'name' => $name, 'eTag' => $version, 'size' => strlen($bytes), 'file' => ['mimeType' => 'application/pdf'], 'parentReference' => ['driveId' => 'drive', 'id' => 'inbox'], 'webUrl' => 'https://example.sharepoint.com/receipt'];
    }

    private function scan(array $items, string $token = 'next'): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([$this->base.'inbox/delta*' => Http::response(['value' => $items, '@odata.deltaLink' => $this->base.'inbox/delta?token='.$token])]);
        app(ReceiptInboxService::class)->scan($this->inbox->id);
    }

    private function item(array $remote): ReceiptInboxItem
    {
        $this->scan([$remote]);

        return ReceiptInboxItem::where('remote_item_id', $remote['id'])->latest('id')->firstOrFail();
    }

    private function download(array $remote, string $bytes = '%PDF-1.4 SYNTHETIC receipt USD 108.25'): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([$this->base.$remote['id'].'/content' => Http::response($bytes), $this->base.$remote['id'] => Http::response($remote)]);
    }

    private function analysis(): void
    {
        $this->mock(DocumentCrossCheck::class)->shouldReceive('check')->andReturnNull();
        $this->mock(KnowledgeKeeper::class)->shouldReceive('harvest')->andReturnNull();
        $this->mock(DocumentIntelligenceAnalyzer::class)->shouldReceive('analyze')->andReturn([
            'data' => ['category' => 'finance', 'document_type' => 'receipt', 'confidence' => 0.99, 'title' => 'SYNTHETIC receipt', 'summary' => 'Test only receipt', 'document_date' => '2026-12-05', 'money' => ['flow' => 'out', 'amount' => 108.25, 'currency' => 'USD', 'paid_on' => '2026-12-05', 'payee' => 'SYNTHETIC supplier', 'payment_type' => 'corporate', 'category_hint' => 'materials'], 'action_items' => []],
            'extracted_text' => 'SYNTHETIC receipt', 'engine' => 'openai', 'model' => 'test-model', 'image_derivative' => null]);
    }

    public function test_activation_uses_latest_watermark_without_historical_intake(): void
    {
        $this->inbox->update(['cursor' => null, 'enabled' => false, 'started_at' => null]);
        Http::fake([$this->base.'inbox' => Http::response(['id' => 'inbox', 'name' => 'Receipt inbox', 'folder' => [], 'parentReference' => ['id' => 'shared', 'driveId' => 'drive']]), $this->base.'inbox/delta?token=latest' => Http::response(['value' => [], '@odata.deltaLink' => $this->base.'inbox/delta?token=new'])]);
        app(ReceiptInboxService::class)->activate($this->inbox, $this->owner);
        $this->assertTrue($this->inbox->fresh()->enabled);
        $this->assertNotNull($this->inbox->fresh()->started_at);
        $this->assertDatabaseCount('receipt_inbox_items', 0);
    }

    public function test_pages_and_versions_are_committed_once_with_dedicated_queue(): void
    {
        Http::fake([$this->base.'inbox/delta?token=start' => Http::response(['value' => [$this->remote()], '@odata.nextLink' => $this->base.'inbox/delta?token=page2']), $this->base.'inbox/delta?token=page2' => Http::response(['value' => [$this->remote(), $this->remote('second')], '@odata.deltaLink' => $this->base.'inbox/delta?token=end'])]);
        app(ReceiptInboxService::class)->scan($this->inbox->id);
        $this->assertDatabaseCount('receipt_inbox_items', 2);
        $this->assertSame($this->base.'inbox/delta?token=end', $this->inbox->fresh()->cursor);
        Queue::assertPushed(ProcessReceiptInboxItemJob::class, 2);
        Queue::assertPushed(ProcessReceiptInboxItemJob::class, fn ($j) => $j->queue === 'receipt-inbox' && $j->connection === 'document-analysis');
    }

    public function test_invalid_cursor_never_sends_token_to_foreign_host(): void
    {
        $this->inbox->update(['cursor' => 'https://attacker.example/delta']);
        try {
            app(ReceiptInboxService::class)->scan($this->inbox->id);
            $this->fail('Rejected cursor expected');
        } catch (\RuntimeException $e) {
        }
        Http::assertNothingSent();
        $this->assertSame('failed', $this->inbox->fresh()->status);
    }

    public function test_expired_cursor_is_preserved_and_not_rebaselined(): void
    {
        Http::fake([$this->base.'inbox/delta*' => Http::response([], 410)]);
        try {
            app(ReceiptInboxService::class)->scan($this->inbox->id);
            $this->fail();
        } catch (RequestException $e) {
        }
        $this->assertSame($this->base.'inbox/delta?token=start', $this->inbox->fresh()->cursor);
        $this->assertStringContainsString('만료', $this->inbox->fresh()->last_error);
    }

    public function test_permission_revocation_stops_graph_before_read(): void
    {
        $this->owner->update(['account_status' => 'inactive']);
        try {
            app(ReceiptInboxService::class)->scan($this->inbox->id);
            $this->fail();
        } catch (AuthorizationException $e) {
        }
        Http::assertNothingSent();
        $this->assertSame('failed', $this->inbox->fresh()->status);
    }

    public function test_unsupported_and_deleted_files_do_not_remove_originals(): void
    {
        $item = $this->item($this->remote('heic', 'v1', 'photo.heic'));
        $this->assertSame('unsupported', $item->status);
        $this->scan([['id' => 'heic', 'deleted' => []]], 'deleted');
        $this->assertNotNull($item->fresh()->remote_deleted_at);
        Queue::assertNotPushed(ProcessReceiptInboxItemJob::class);
    }

    public function test_nested_folder_is_opt_in(): void
    {
        $remote = $this->remote();
        $remote['parentReference']['id'] = 'nested';
        $this->scan([$remote]);
        $this->assertDatabaseCount('receipt_inbox_items', 0);
        $this->inbox->update(['include_children' => true]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([$this->base.'nested' => Http::response(['id' => 'nested', 'folder' => [], 'parentReference' => ['id' => 'inbox']]), $this->base.'inbox/delta*' => Http::response(['value' => [$remote], '@odata.deltaLink' => $this->base.'inbox/delta?token=end'])]);
        app(ReceiptInboxService::class)->scan($this->inbox->id);
        $this->assertDatabaseCount('receipt_inbox_items', 1);
    }

    public function test_sample_preserves_exact_original_and_real_analyzer_contract_without_ledgers(): void
    {
        $this->inbox->update(['is_sample' => true]);
        $remote = $this->remote();
        $item = $this->item($remote);
        $this->download($remote);
        $this->analysis();
        app(ReceiptInboxProcessor::class)->process($item->id);
        $item->refresh();
        $this->assertSame('review_required', $item->status);
        $this->assertSame('openai', $item->analysis_preview['engine']);
        $this->assertSame(hash('sha256', '%PDF-1.4 SYNTHETIC receipt USD 108.25'), $item->sha256);
        $this->assertSame($item->sha256, hash('sha256', Storage::disk($item->disk)->get($item->path)));
        $this->assertDatabaseCount('mobile_expenses', 0);
        $this->assertDatabaseCount('intelligent_documents', 0);
        $this->assertDatabaseCount('document_action_items', 0);
        $this->assertSame([], app(ReceiptInboxService::class)->followupCandidates($this->owner, $this->inbox->site_id, 0));
    }

    public function test_normal_receipt_reuses_canonical_analysis_and_finance_draft_once(): void
    {
        $this->freezeSecond();
        $remote = $this->remote();
        $item = $this->item($remote);
        $this->travel(17)->seconds();
        $this->download($remote);
        $this->analysis();
        app(ReceiptInboxProcessor::class)->process($item->id);
        $firstTimings = $item->fresh()->metadata['processing_timings'];
        $this->travel(8)->seconds();
        app(ReceiptInboxProcessor::class)->process($item->id);
        $item->refresh();
        $this->assertSame('ready', $item->status, $item->error ?? '');
        $this->assertDatabaseCount('mobile_expenses', 1);
        $expense = MobileExpense::sole();
        $timings = $item->metadata['processing_timings'];
        $this->assertSame($firstTimings, $timings, 'Duplicate delivery must not rewrite observed latency.');
        $this->assertCount(1, $timings);
        $this->assertSame($item->created_at->addSeconds(17)->toISOString(), $timings[1]['processing_started_at']);
        $this->assertSame($expense->created_at->toISOString(), $timings[1]['finance_draft_created_at']);
        foreach (['original_stored_at', 'document_registered_at', 'analysis_started_at', 'analysis_completed_at', 'processing_finished_at'] as $phase) {
            $this->assertNotEmpty($timings[1][$phase]);
        }
        $this->assertSame($remote['eTag'], $item->metadata['eTag']);
        $this->assertNotEmpty($item->metadata['_analysis_run_token']);
        $this->assertSame('pending', $expense->status);
        $this->assertSame('document:'.$item->intelligent_document_id, $expense->source_ref);
        $this->assertNull($expense->reviewed_at);
        $this->assertTrue($item->file->message->payload['receipt_intake']);
        // Exercise the actual room feed, not only the persisted source linkage:
        // an unsupported message status hid the original while its AI reply appeared.
        $messages = $this->actingAsPersonalAppUser($this->owner)
            ->getJson(route('communication.stream', ['room' => $this->inbox->communication_room_id, 'after' => 0]))
            ->assertOk()->json('messages');
        $source = collect($messages)->firstWhere('id', $item->file->communication_message_id);
        $this->assertNotNull($source, 'The receipt original must appear in the same room as its analysis.');
        $this->assertSame('OneDrive 영수증 접수: '.$remote['name'], $source['body']);
        $this->assertCount(1, $source['files']);
        $this->assertSame($item->file->id, $source['files'][0]['id']);
        $this->assertSame($remote['name'], $source['files'][0]['name']);
        $this->assertSame(route('communication.file', ['room' => $this->inbox->communication_room_id, 'file' => $item->file], false), $source['files'][0]['url']);
        Queue::assertNotPushed(AnalyzeIntelligentDocumentJob::class);
        Queue::assertNotPushed(ArchiveChatAttachmentJob::class);
        $state = app(ReceiptInboxService::class)->followupState($this->owner, $item->id);
        $this->assertSame('finance_review', $state['stage']);
        $this->assertFalse($state['complete']);
        $expense->update(['status' => 'approved']);
        $this->assertTrue(app(ReceiptInboxService::class)->followupState($this->owner, $item->id)['complete']);
    }

    public function test_changed_version_is_preview_only_and_keeps_prior_approved_expense(): void
    {
        $remote = $this->remote();
        $item = $this->item($remote);
        $this->download($remote);
        $this->analysis();
        app(ReceiptInboxProcessor::class)->process($item->id);
        $expense = MobileExpense::sole();
        $expense->update(['status' => 'approved']);
        $before = Arr::except($expense->fresh()->getAttributes(), ['receipt_file']);
        $bytes = '%PDF-1.4 changed synthetic receipt';
        $changed = $this->remote('receipt', 'v2', 'receipt.pdf', $bytes);
        $second = $this->item($changed);
        $this->download($changed, $bytes);
        app(ReceiptInboxProcessor::class)->process($second->id);
        $this->assertSame('review_required', $second->fresh()->status);
        $this->assertNotNull($second->fresh()->analysis_preview);
        $this->assertNull($second->fresh()->intelligent_document_id);
        $this->assertSame($item->id, $second->previous_item_id);
        $this->assertSame($before, Arr::except($expense->fresh()->getAttributes(), ['receipt_file']));
    }

    public function test_failed_analysis_preserves_original_for_retry(): void
    {
        $this->inbox->update(['is_sample' => true]);
        $remote = $this->remote();
        $item = $this->item($remote);
        $this->download($remote);
        $this->mock(DocumentIntelligenceAnalyzer::class)->shouldReceive('analyze')->once()->andThrow(new \RuntimeException('Synthetic AI failure'));
        try {
            app(ReceiptInboxProcessor::class)->process($item->id);
            $this->fail();
        } catch (\RuntimeException $e) {
        }
        $item->refresh();
        $this->assertSame('failed', $item->status);
        Storage::disk($item->disk)->assertExists($item->path);
        $this->assertDatabaseCount('mobile_expenses', 0);
    }

    public function test_settings_screen_requires_strong_personal_login_and_rejects_private_room(): void
    {
        $this->actingAsPersonalAppUser($this->owner);
        $this->get(route('receipt-inboxes.index'))->assertOk()->assertSee('OneDrive 영수증');
        $this->inbox->room->update(['type' => 'group']);
        $this->postJson(route('receipt-inboxes.store'), ['destination_id' => $this->inbox->chat_drive_destination_id, 'room_id' => $this->inbox->communication_room_id, 'folder_id' => 'other', 'is_sample' => true, 'include_children' => false])->assertForbidden();
    }

    public function test_existing_paused_document_is_linked_without_resuming_analysis(): void
    {
        $bytes = '%PDF-1.4 SYNTHETIC receipt USD 108.25';
        $result = app(DocumentIntake::class)->ingest(UploadedFile::fake()->createWithContent('receipt.pdf', $bytes), ['company_id' => $this->inbox->company_id, 'site_id' => $this->inbox->site_id], ['source' => 'email_attachment', 'uploaded_by' => $this->owner->id, 'defer_analysis' => true]);
        $this->assertSame('queued', $result['document']->ai_status);
        $remote = $this->remote();
        $item = $this->item($remote);
        $this->download($remote);
        $this->mock(DocumentIntelligenceAnalyzer::class)->shouldNotReceive('analyze');
        app(ReceiptInboxProcessor::class)->process($item->id);
        $this->assertSame('duplicate', $item->fresh()->status);
        $this->assertSame('queued', $result['document']->fresh()->ai_status);
        $this->assertDatabaseCount('mobile_expenses', 0);
        Queue::assertNotPushed(AnalyzeIntelligentDocumentJob::class);
    }

    public function test_ai_failure_retries_same_original_and_creates_only_one_draft(): void
    {
        $remote = $this->remote();
        $item = $this->item($remote);
        $this->download($remote);
        $this->mock(DocumentIntelligenceAnalyzer::class)->shouldReceive('analyze')->once()->andThrow(new \RuntimeException('Synthetic outage'));
        try {
            app(ReceiptInboxProcessor::class)->process($item->id);
            $this->fail();
        } catch (\RuntimeException $e) {
        }
        $item->refresh();
        $path = $item->path;
        $doc = $item->intelligent_document_id;
        $this->assertSame('failed', $item->status);
        $this->analysis();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        app(ReceiptInboxProcessor::class)->process($item->id);
        $this->assertSame('ready', $item->fresh()->status);
        $this->assertSame($path, $item->fresh()->path);
        $this->assertSame($doc, $item->fresh()->intelligent_document_id);
        $this->assertDatabaseCount('mobile_expenses', 1);
        $this->assertDatabaseCount('intelligent_documents', 1);
        Http::assertNothingSent();
    }

    public function test_exported_chat_archive_is_not_imported_again(): void
    {
        $message = CommunicationMessage::create(['communication_room_id' => $this->inbox->communication_room_id, 'company_id' => $this->inbox->company_id, 'site_id' => $this->inbox->site_id, 'sender_user_id' => $this->owner->id, 'kind' => 'message', 'body' => 'Existing receipt', 'sent_at' => now()]);
        CommunicationMessageFile::create(['communication_message_id' => $message->id, 'disk' => 'local', 'path' => 'existing', 'original_name' => 'receipt.pdf', 'mime_type' => 'application/pdf', 'extension' => 'pdf', 'file_size' => 10, 'kind' => 'document', 'cloud_archive' => ['status' => 'verified', 'drive_id' => 'drive', 'item_id' => 'export']]);
        $item = $this->item($this->remote('export'));
        $this->assertSame('export_ignored', $item->status);
        Queue::assertNotPushed(ProcessReceiptInboxItemJob::class);
    }

    public function test_failed_second_page_keeps_first_page_and_resumes_exact_cursor(): void
    {
        Http::fake([$this->base.'inbox/delta?token=start' => Http::response(['value' => [$this->remote()], '@odata.nextLink' => $this->base.'inbox/delta?token=second']), $this->base.'inbox/delta?token=second' => Http::response([], 500)]);
        try {
            app(ReceiptInboxService::class)->scan($this->inbox->id);
            $this->fail();
        } catch (RequestException $e) {
        }
        $this->assertDatabaseCount('receipt_inbox_items', 1);
        $this->assertSame($this->base.'inbox/delta?token=second', $this->inbox->fresh()->cursor);
        $this->scan([$this->remote('second')], 'done');
        $this->assertDatabaseCount('receipt_inbox_items', 2);
        $this->assertSame('active', $this->inbox->fresh()->status);
    }

    public function test_download_redirect_does_not_forward_microsoft_bearer_token(): void
    {
        $remote = $this->remote();
        Http::fake([$this->base.'receipt/content' => Http::response('', 302, ['Location' => 'https://tenant.sharepoint.com/download?signature=test']), $this->base.'receipt' => Http::response($remote), 'https://tenant.sharepoint.com/download*' => Http::response('%PDF-1.4 SYNTHETIC receipt USD 108.25')]);
        $bytes = app(ReceiptInboxGraph::class)->bytes($this->inbox, $remote);
        $this->assertNotEmpty($bytes);
        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://tenant.sharepoint.com/') && ! $r->hasHeader('Authorization'));
    }

    public function test_poisoned_download_redirect_is_rejected_without_request(): void
    {
        $remote = $this->remote();
        Http::fake([$this->base.'receipt/content' => Http::response('', 302, ['Location' => 'https://evil.example/file'])]);
        try {
            app(ReceiptInboxGraph::class)->bytes($this->inbox, $remote);
            $this->fail();
        } catch (ReceiptInboxException $e) {
        }
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'evil.example'));
    }

    public function test_duplicate_scheduled_jobs_cannot_exceed_automatic_retry_budget(): void
    {
        $item = $this->item($this->remote());
        $item->update(['status' => 'failed', 'attempts' => 3]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        app(ReceiptInboxProcessor::class)->process($item->id);
        Http::assertNothingSent();
        $this->assertSame(3, $item->fresh()->attempts);
    }

    public function test_forged_cross_company_mapping_is_rejected_before_graph(): void
    {
        $other = Company::create(['name' => 'Other', 'code' => 'OTHERINBOX', 'status' => 'active']);
        $this->inbox->update(['company_id' => $other->id]);
        try {
            app(ReceiptInboxService::class)->scan($this->inbox->id);
            $this->fail();
        } catch (AuthorizationException $e) {
        }
        Http::assertNothingSent();
    }

    public function test_revocation_during_ai_call_prevents_financial_commit(): void
    {
        $remote = $this->remote();
        $item = $this->item($remote);
        $this->download($remote);
        $this->mock(DocumentCrossCheck::class)->shouldReceive('check')->andReturnNull();
        $this->mock(DocumentIntelligenceAnalyzer::class)->shouldReceive('analyze')->once()->andReturnUsing(function () {
            $this->owner->update(['account_status' => 'inactive']);

            return ['data' => ['category' => 'finance', 'document_type' => 'receipt', 'confidence' => 0.99, 'money' => ['flow' => 'out', 'amount' => 50, 'currency' => 'USD']],
                'extracted_text' => 'Synthetic only', 'engine' => 'openai', 'model' => 'test-model', 'image_derivative' => null];
        });
        try {
            app(ReceiptInboxProcessor::class)->process($item->id);
            $this->fail();
        } catch (\RuntimeException $e) {
        }
        $this->assertDatabaseCount('mobile_expenses', 0);
        $this->assertSame('failed', $item->fresh()->status);
    }

    public function test_active_lease_blocks_duplicate_worker_without_graph_or_ai(): void
    {
        $item = $this->item($this->remote());
        $item->update(['lease_until' => now()->addMinutes(5)]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        app(ReceiptInboxProcessor::class)->process($item->id);
        Http::assertNothingSent();
        $this->assertSame(0, $item->fresh()->attempts);
    }

    public function test_explicit_exclusion_requires_reason_and_never_cancels_pending_finance(): void
    {
        $item = $this->item($this->remote('heic', 'v1', 'photo.heic'));
        $this->actingAsPersonalAppUser($this->owner);
        $this->postJson(route('receipt-inboxes.dismiss', $item), ['reason' => ''])->assertUnprocessable();
        $this->postJson(route('receipt-inboxes.dismiss', $item), ['reason' => '영수증이 아닌 테스트 파일 확인'])->assertOk();
        $this->assertSame($this->owner->id, $item->fresh()->metadata['resolution']['user_id']);
        $this->assertTrue(app(ReceiptInboxService::class)->followupState($this->owner, $item->id)['cancelled']);
        $remote = $this->remote();
        $normal = $this->item($remote);
        $this->download($remote);
        $this->analysis();
        app(ReceiptInboxProcessor::class)->process($normal->id);
        $this->postJson(route('receipt-inboxes.dismiss', $normal), ['reason' => '실제 재무행은 이 버튼에서 취소 못함'])->assertStatus(409);
        $this->assertSame('pending', MobileExpense::sole()->status);
        MobileExpense::sole()->delete();
        $normal->refresh();
        $this->assertSame('ready', $normal->status);
        $this->get(route('receipt-inboxes.index', ['item' => $normal->id]))->assertSee('업무 대상에서 제외');
        $this->postJson(route('receipt-inboxes.dismiss', $normal), ['reason' => '담당자가 철회한 합성 검증용 초안'])->assertOk();
        $this->assertTrue(app(ReceiptInboxService::class)->followupState($this->owner, $normal->id)['cancelled']);
        $this->assertNotNull($normal->fresh()->document);
        Storage::disk($normal->disk)->assertExists($normal->path);
    }

    public function test_room_notification_polling_does_not_consume_receipt_mutation_limit(): void
    {
        $this->freezeSecond();
        $item = $this->item($this->remote('heic', 'v1', 'photo.heic'));
        $this->actingAsPersonalAppUser($this->owner);
        for ($poll = 0; $poll < 11; $poll++) {
            $this->getJson(route('communication.notifications.poll'))->assertOk();
        }
        $this->postJson(route('receipt-inboxes.dismiss', $item), ['reason' => '합성 검증 자료를 업무 대상에서 제외'])
            ->assertOk();
        $this->assertSame('dismissed', $item->fresh()->status);
    }

    public function test_receipt_mutations_keep_shared_ten_per_minute_limit(): void
    {
        $this->freezeSecond();
        $item = $this->item($this->remote('heic', 'v1', 'photo.heic'));
        $this->actingAsPersonalAppUser($this->owner);
        for ($attempt = 0; $attempt < 9; $attempt++) {
            $this->postJson(route('receipt-inboxes.update', $this->inbox), ['action' => 'pause'])->assertOk();
        }
        $this->postJson(route('receipt-inboxes.dismiss', $item), ['reason' => '합성 검증 자료를 업무 대상에서 제외'])->assertOk();
        $this->postJson(route('receipt-inboxes.update', $this->inbox), ['action' => 'pause'])->assertStatus(429);
        $this->travel(61)->seconds();
        $this->postJson(route('receipt-inboxes.update', $this->inbox), ['action' => 'pause'])->assertOk();
    }

    public function test_receipt_folder_budget_is_separate_from_polling_and_mutations_and_still_limited(): void
    {
        $this->freezeSecond();
        $this->actingAsPersonalAppUser($this->owner);
        for ($poll = 0; $poll < 31; $poll++) {
            $this->getJson(route('communication.notifications.poll'))->assertOk();
        }
        Http::fake([
            $this->base.'shared' => Http::response(['id' => 'shared', 'name' => 'Company shared', 'folder' => []]),
            $this->base.'shared/children*' => Http::response(['value' => []]),
        ]);
        $url = route('receipt-inboxes.folders', ['destination_id' => $this->inbox->chat_drive_destination_id, 'room_id' => $this->inbox->communication_room_id]);
        for ($browse = 0; $browse < 30; $browse++) {
            $this->getJson($url)->assertOk()->assertJsonPath('folder.id', 'shared');
        }
        $this->getJson($url)->assertStatus(429);
        $this->postJson(route('receipt-inboxes.update', $this->inbox), ['action' => 'pause'])->assertOk();
    }

    public function test_graph_literal_bang_drive_id_cursor_matches_encoded_request_scope(): void
    {
        $this->inbox->destination->update(['drive_id' => 'b!companyDrive']);
        $cursor = 'https://graph.microsoft.com/v1.0/drives/b!companyDrive/items/inbox/delta?token=opaque';
        Http::fake([$cursor => Http::response(['value' => [], '@odata.deltaLink' => $cursor]), 'https://graph.microsoft.com/v1.0/drives/b!companyDrive/items/inbox/children?token=page' => Http::response(['value' => []])]);
        $this->assertSame([], app(ReceiptInboxGraph::class)->page($this->inbox, $cursor)['value']);
        $this->assertSame([], app(ReceiptInboxGraph::class)->children($this->inbox, 'inbox', 'https://graph.microsoft.com/v1.0/drives/b!companyDrive/items/inbox/children?token=page')['value']);
        foreach (['https://graph.microsoft.com/v1.0/drives/b!companyDrive/items/%2E%2E/delta',
            'https://graph.microsoft.com/v1.0/drives/b!companyDrive/items/inbox%2Fdelta/delta',
            'https://x@graph.microsoft.com/v1.0/drives/b!companyDrive/items/inbox/delta',
            'https://graph.microsoft.com:444/v1.0/drives/b!companyDrive/items/inbox/delta'] as $bad) {
            try {
                app(ReceiptInboxGraph::class)->page($this->inbox, $bad);
                $this->fail('Invalid cursor accepted');
            } catch (ReceiptInboxException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        Http::assertSentCount(2);
    }

    public function test_configuration_http_creates_a_new_active_mapping_after_watermark(): void
    {
        $this->actingAsPersonalAppUser($this->owner);
        Http::fake([$this->base.'new-inbox' => Http::response(['id' => 'new-inbox', 'name' => 'New receipt inbox', 'folder' => [], 'parentReference' => ['id' => 'shared', 'driveId' => 'drive']]),
            $this->base.'inbox' => Http::response(['id' => 'inbox', 'folder' => [], 'parentReference' => ['id' => 'shared', 'driveId' => 'drive']]),
            $this->base.'new-inbox/delta?token=latest' => Http::response(['value' => [], '@odata.deltaLink' => $this->base.'new-inbox/delta?token=baseline'])]);
        $this->postJson(route('receipt-inboxes.store'), ['destination_id' => $this->inbox->chat_drive_destination_id, 'room_id' => $this->inbox->communication_room_id, 'folder_id' => 'new-inbox', 'is_sample' => true, 'include_children' => false])->assertOk();
        $created = ReceiptInbox::where('folder_id', 'new-inbox')->sole();
        $this->assertTrue($created->enabled);
        $this->assertTrue($created->is_sample);
        $this->assertNotNull($created->started_at);
        $this->assertSame($this->base.'new-inbox/delta?token=baseline', $created->cursor);
    }

    public function test_followup_source_link_opens_exact_older_item(): void
    {
        $rows = [];
        for ($i = 1; $i <= 32; $i++) {
            $rows[] = $this->remote('file'.$i, 'v1', 'receipt-'.$i.'.heic');
        }
        $this->scan($rows);
        $first = ReceiptInboxItem::oldest('id')->firstOrFail();
        $this->actingAsPersonalAppUser($this->owner);
        $this->get(route('receipt-inboxes.index', ['item' => $first->id]))->assertOk()->assertSee('receipt-1.heic')->assertDontSee('receipt-32.heic');
    }

    public function test_connection_failure_is_trackable_before_any_file_and_recovers(): void
    {
        $service = app(ReceiptInboxService::class);
        $this->inbox->update(['status' => 'failed', 'last_error' => 'Connection unavailable']);
        $this->assertSame([$this->inbox->id], $service->followupInboxCandidates($this->owner, $this->inbox->site_id, 0));
        $failed = $service->followupInboxState($this->owner, $this->inbox->id);
        $this->assertFalse($failed['complete']);
        $this->inbox->update(['status' => 'active', 'last_error' => null, 'last_scanned_at' => now()]);
        $recovered = $service->followupInboxState($this->owner, $this->inbox->id);
        $this->assertTrue($recovered['complete']);
        $this->assertNotSame($failed['fingerprint'], $recovered['fingerprint']);
        $this->inbox->update(['last_scanned_at' => now()->addMinute()]);
        $this->assertSame($recovered['fingerprint'], $service->followupInboxState($this->owner, $this->inbox->id)['fingerprint']);
        $this->inbox->update(['last_scanned_at' => now()->subMinutes(20)]);
        $this->assertFalse($service->followupInboxState($this->owner, $this->inbox->id)['complete']);
        $this->assertNotSame($recovered['fingerprint'], $service->followupInboxState($this->owner, $this->inbox->id)['fingerprint']);
        $this->inbox->update(['enabled' => false, 'status' => 'paused']);
        $this->assertTrue($service->followupInboxState($this->owner, $this->inbox->id)['cancelled']);
        $this->assertDatabaseCount('receipt_inbox_items', 0);
    }

    public function test_new_reanalysis_token_does_not_bypass_inbox_revocation(): void
    {
        $remote = $this->remote();
        $item = $this->item($remote);
        $this->download($remote);
        $this->analysis();
        app(ReceiptInboxProcessor::class)->process($item->id);
        $item->refresh();
        $this->assertNotNull($item->intelligent_document_id);
        $this->inbox->update(['enabled' => false, 'status' => 'paused']);
        $this->expectException(AuthorizationException::class);
        app(ReceiptInboxAccess::class)->authorizeDocumentCommit($item->document, 'different-reanalysis-token');
    }
}
