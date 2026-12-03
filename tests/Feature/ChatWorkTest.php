<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeIntelligentDocumentJob;
use App\Models\CommunicationMessage;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\DocumentActionItem;
use App\Models\Employee;
use App\Models\IntelligentDocument;
use App\Models\MobileExpense;
use App\Models\Site;
use App\Models\User;
use App\Services\Communication\ChatAttachmentService;
use App\Services\Communication\CommunicationService;
use App\Services\Finance\DocumentExpenseConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChatWorkTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    private CommunicationRoom $room;

    private IntelligentDocument $document;

    private CommunicationMessageFile $file;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $company = Company::create(['code' => 'WORK', 'name' => 'Work test', 'status' => 'active']);
        $site = Site::create(['company_id' => $company->id, 'code' => 'WORK-SITE', 'name' => 'Test site', 'status' => 'active']);
        $this->viewer = User::factory()->create(['access_role' => 'site_manager', 'access_scope' => 'site',
            'allowed_company_id' => $company->id, 'allowed_site_id' => $site->id, 'account_status' => 'active']);
        $this->room = CommunicationRoom::create(['company_id' => $company->id, 'site_id' => $site->id,
            'type' => 'site_chat', 'name' => 'Work room', 'status' => 'active']);
        $message = CommunicationMessage::create(['communication_room_id' => $this->room->id,
            'company_id' => $company->id, 'site_id' => $site->id, 'sender_user_id' => $this->viewer->id,
            'kind' => 'message', 'body' => 'Receipt and context', 'status' => 'active']);
        $this->document = IntelligentDocument::create(['uuid' => (string) Str::uuid(), 'company_id' => $company->id,
            'site_id' => $site->id, 'source' => 'chat', 'access_level' => 'scope', 'uploaded_by' => $this->viewer->id,
            'title' => 'Receipt', 'file_path' => 'test/receipt.pdf', 'stored_file_name' => 'receipt.pdf', 'original_file_name' => 'receipt.pdf', 'ai_status' => 'review_required',
            'sha256' => hash('sha256', 'sample receipt'), 'summary' => 'Confirm quantity before ordering', 'document_type' => 'receipt']);
        $this->file = CommunicationMessageFile::create(['communication_message_id' => $message->id,
            'intelligent_document_id' => $this->document->id, 'original_name' => 'receipt.pdf', 'file_size' => 123,
            'kind' => 'document', 'processing_status' => 'analyzing', 'cloud_archive' => ['status' => 'failed']]);
    }

    public function test_room_work_reads_canonical_status_actions_and_separate_archive_status(): void
    {
        DocumentActionItem::create(['intelligent_document_id' => $this->document->id,
            'company_id' => $this->room->company_id, 'site_id' => $this->room->site_id,
            'title' => 'Confirm quantity', 'action_type' => 'review', 'status' => 'open', 'source_excerpt' => 'Two boxes', 'due_at' => '2026-12-05']);
        $this->actingAsPersonalAppUser($this->viewer)->getJson(route('communication.work', $this->room))
            ->assertOk()->assertJsonPath('items.0.state', 'review_required')
            ->assertJsonPath('items.0.archive_state', 'failed')
            ->assertJsonPath('items.0.actions.0.evidence', 'Two boxes')
            ->assertJsonPath('items.0.summary', 'Confirm quantity before ordering');
        $this->document->update(['ai_status' => 'ready', 'summary' => 'Updated analysis']);
        $this->getJson(route('communication.work', $this->room))->assertJsonPath('items.0.summary', 'Updated analysis');
    }

    public function test_private_or_moved_documents_do_not_leak_through_room_attachment(): void
    {
        foreach ([['access_level' => 'private', 'owner_user_id' => $this->viewer->id],
            ['access_level' => 'scope', 'owner_user_id' => null, 'site_id' => null]] as $change) {
            $this->document->update($change);
            $this->actingAsPersonalAppUser($this->viewer)->getJson(route('communication.work', $this->room))
                ->assertOk()->assertJsonPath('items.0.summary', null)->assertJsonPath('items.0.preview_url', null)
                ->assertJsonPath('items.0.actions', []);
            $this->postJson(route('communication.work.retry', ['room' => $this->room, 'file' => $this->file]))->assertForbidden();
        }
    }

    public function test_removed_sources_are_not_listed_and_other_rooms_cannot_be_read(): void
    {
        $this->file->message->update(['removed_at' => now()]);
        $this->actingAsPersonalAppUser($this->viewer)->getJson(route('communication.work', $this->room))
            ->assertOk()->assertJsonCount(0, 'items');
        $this->room->update(['type' => 'group']);
        $this->getJson(route('communication.work', $this->room))->assertForbidden();
    }

    public function test_failed_analysis_retry_is_idempotent_and_does_not_create_an_expense(): void
    {
        $this->document->update(['ai_status' => 'failed']);
        $url = route('communication.work.retry', ['room' => $this->room, 'file' => $this->file]);
        $this->actingAsPersonalAppUser($this->viewer)->postJson($url)->assertOk();
        $this->postJson($url)->assertStatus(409);
        Queue::assertPushed(AnalyzeIntelligentDocumentJob::class, 1);
        $this->assertDatabaseCount('mobile_expenses', 0);
    }

    public function test_chat_renders_integrated_work_and_private_expense_entry(): void
    {
        $this->actingAsPersonalAppUser($this->viewer)->get(route('communication.show', $this->room))
            ->assertOk()->assertSee('chat-work-open')->assertSee('내 정산')->assertSee('data-compose-menu', false)->assertDontSee('chat-purchase-entry', false)->assertSee('chat-work-config');
    }

    public function test_chat_receipt_asks_who_paid_and_registers_once_with_source_proof(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('test/receipt.pdf', 'sample receipt');
        $employee = Employee::create(['company_id' => $this->room->company_id, 'site_id' => $this->room->site_id,
            'first_name' => 'Receipt', 'last_name' => 'Tester', 'employment_status' => 'active']);
        $this->viewer->update(['employee_id' => $employee->id, 'access_role' => 'foreman']);
        $this->document->update(['ai_status' => 'ready', 'ai_payload' => ['money' => ['flow' => 'out', 'amount' => 23,
            'currency' => 'USD', 'category_hint' => 'unmapped', 'accounting_account' => '5201 Job Materials', 'payee' => 'Test Store', 'paid_on' => '2026-12-03']]]);
        app(DocumentExpenseConnector::class)->sync($this->document);
        $this->assertDatabaseCount('mobile_expenses', 0);
        $url = route('communication.work.receipt', ['room' => $this->room, 'file' => $this->file]);
        $this->actingAsPersonalAppUser($this->viewer)->getJson(route('communication.work', $this->room))
            ->assertOk()->assertJsonPath('items.0.can_read_analysis', true)->assertJsonPath('items.0.preview_url', null);
        $this->actingAsPersonalAppUser($this->viewer)->postJson($url, ['amount' => 23])->assertUnprocessable();
        $data = ['amount' => 24.50, 'payment_type' => 'personal', 'expense_date' => '2026-12-03', 'currency' => 'USD'];
        $first = $this->postJson($url, $data)->assertOk()->assertJsonPath('status', 'pending');
        $this->postJson($url, $data)->assertOk()->assertJsonPath('expense_id', $first->json('expense_id'));
        $expense = MobileExpense::findOrFail($first->json('expense_id'));
        $this->assertSame('personal', $expense->payment_type);
        $this->assertSame('24.50', $expense->amount);
        $this->assertSame('5201 Job Materials', $expense->accounting_account);
        $this->assertSame($employee->id, $expense->employee_id);
        $this->assertSame($this->document->id, $expense->ocr_data['document_id']);
        app(DocumentExpenseConnector::class)->sync($this->document);
        $this->assertSame('24.50', $expense->fresh()->amount, 'Reanalysis must not overwrite confirmed fields.');
        $this->assertDatabaseCount('mobile_expenses', 1);
        $this->getJson(route('communication.work', $this->room))->assertJsonPath('items.0.expense_status', 'pending')->assertJsonPath('items.0.receipt', null);
    }

    public function test_tampered_receipt_and_foreign_currency_cannot_be_registered_as_usd(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('test/receipt.pdf', 'changed bytes');
        $employee = Employee::create(['company_id' => $this->room->company_id, 'site_id' => $this->room->site_id,
            'first_name' => 'Proof', 'last_name' => 'Tester', 'employment_status' => 'active']);
        $this->viewer->update(['employee_id' => $employee->id]);
        $this->document->update(['ai_status' => 'ready']);
        $url = route('communication.work.receipt', ['room' => $this->room, 'file' => $this->file]);
        $data = ['amount' => 23, 'payment_type' => 'corporate', 'expense_date' => '2026-12-03', 'currency' => 'USD'];
        $this->actingAsPersonalAppUser($this->viewer)->postJson($url, $data)->assertUnprocessable();
        Storage::disk('local')->put('test/receipt.pdf', 'sample receipt');
        $this->document->update(['ai_payload' => ['money' => ['currency' => 'EUR']]]);
        $this->postJson($url, $data)->assertUnprocessable();
        $this->file->message->update(['sender_user_id' => null]);
        $this->postJson($url, $data)->assertForbidden();
        $this->assertDatabaseCount('mobile_expenses', 0);
    }

    public function test_purpose_selects_navigation_without_expanding_private_sharing(): void
    {
        $this->viewer->update(['access_role' => 'super_admin']);
        app(CommunicationService::class)->addMember($this->room, $this->viewer, 'owner');
        foreach (['자재구매 신청방' => ['purchasing', true, false], '공정운영방' => ['operations', false, true]] as $name => [$purpose, $purchase, $report]) {
            $this->room->update(['type' => 'topic', 'name' => $name, 'payload' => []]);
            $this->assertSame($purpose, $this->room->workPurpose());
            $response = $this->actingAsPersonalAppUser($this->viewer)->get(route('communication.show', $this->room))->assertOk();
            $purchase ? $response->assertSee('id="chat-purchase-new"', false) : $response->assertDontSee('id="chat-purchase-new"', false);
            $report ? $response->assertSee('data-work-screen="report"', false) : $response->assertDontSee('data-work-screen="report"', false);
            $response->assertDontSee('data-work-screen="receipt"', false)->assertDontSee('id="chat-work-upload"', false);
        }
        $this->room->update(['type' => 'group', 'payload' => ['work_purpose' => 'purchasing']]);
        $this->assertSame('purchasing', $this->room->workPurpose());
        $this->assertSame(['purchase'], $this->room->workFeatures());
        $this->assertFalse(ChatAttachmentService::shouldFileToHub($this->room));
    }

    public function test_purpose_update_preserves_payload_and_sharing_and_requires_room_editor(): void
    {
        $this->room->update(['payload' => ['keep' => 'original']]);
        $url = route('communication.about', $this->room);
        $this->actingAsPersonalAppUser($this->viewer)->patchJson($url, ['work_purpose' => 'operations'])->assertOk();
        $this->assertSame(['keep' => 'original', 'work_purpose' => 'operations'], $this->room->fresh()->payload);
        $this->assertSame('site_chat', $this->room->fresh()->type);
        $this->patchJson($url, ['work_purpose' => 'invalid'])->assertUnprocessable();
        $this->viewer->update(['access_role' => 'worker']);
        $this->patchJson($url, ['work_purpose' => 'purchasing'])->assertForbidden();
        $this->assertSame('operations', $this->room->fresh()->workPurpose());
    }
}
