<?php

namespace Tests\Feature;

use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\Item;
use App\Models\MaterialReceipt;
use App\Models\MobileExpense;
use App\Models\ProcurementItem;
use App\Models\Project;
use App\Models\PurchaseRequest;
use App\Models\Site;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WbsItem;
use App\Models\WorkFollowup;
use App\Services\Finance\ExpenseReviewService;
use App\Services\Finance\ProcurementExpenseConnector;
use App\Services\Finance\PurchaseFinanceReconciliation;
use App\Services\Inventory\MaterialReceiptService;
use App\Services\WorkFollowup\PurchaseClosureEvidence;
use App\Services\WorkFollowup\WorkFollowupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class WorkFollowupOperationalBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private User $buyer;

    private User $requester;

    private User $creator;

    private CommunicationRoom $room;

    private Vendor $vendor;

    private WbsItem $wbs;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Storage::fake('local');
        config(['filesystems.wbs_photos_disk' => 'local', 'work_followup.enabled' => true]);
        $company = Company::create(['code' => 'BOUNDARY', 'name' => 'Synthetic boundary', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $company->id, 'code' => 'BOUNDARY', 'name' => 'Synthetic boundary', 'status' => 'active']);
        $this->requester = $this->user();
        $this->creator = $this->user();
        $this->buyer = $this->user(['access_role' => 'admin', 'purchase_buy_enabled' => true]);
        $project = Project::create(['company_id' => $company->id, 'site_id' => $this->site->id, 'project_code' => 'BOUNDARY', 'name' => 'Boundary', 'construction_type' => 'mechanical']);
        $this->wbs = WbsItem::create(['site_id' => $this->site->id, 'project_code' => $project->project_code, 'wbs_code' => 'PIPE-01', 'name' => 'Pipe', 'level' => WbsItem::LEVEL_SUBTASK]);
        $this->vendor = Vendor::create(['name' => 'Synthetic supplier', 'company_id' => $company->id, 'status' => 'active']);
        $this->room = CommunicationRoom::create(['company_id' => $company->id, 'site_id' => $this->site->id, 'type' => CommunicationRoom::TYPE_TOPIC, 'status' => 'active', 'name' => 'Purchase room', 'created_by_id' => $this->creator->id,
            'payload' => ['work_followup_enabled' => true, 'work_followup_enabled_by' => $this->creator->id, 'work_followup_started_at' => now()->subDay()->toIso8601String()]]);
    }

    private function user(array $extra = []): User
    {
        return User::factory()->create($extra + ['access_role' => 'site_manager', 'account_status' => 'active', 'access_scope' => 'site', 'allowed_company_id' => $this->site->company_id, 'allowed_site_id' => $this->site->id, 'purchase_request_enabled' => true, 'purchase_buy_enabled' => false]);
    }

    private function purchase(?User $requester = null): array
    {
        $requester ??= $this->requester;
        $this->room->members()->firstOrCreate(['user_id' => $requester->id], ['role' => 'member', 'status' => 'active']);

        return $this->actingAsPurchaseUser($requester)->postJson('/purchase-requests', ['site_id' => $this->site->id, 'communication_room_id' => $this->room->id, 'request_key' => (string) Str::uuid(), 'lines' => [['name' => 'Reducer', 'quantity' => 10, 'unit' => 'EA', 'wbs_item_id' => $this->wbs->id]]])->assertOk()->json('request');
    }

    private function received(?ProcurementItem $procurement = null, float $unitPrice = 5): array
    {
        $row = $this->purchase();
        $row = $this->actingAsPurchaseUser($this->buyer)->postJson('/purchase-requests/'.$row['id'].'/attachments', ['purpose' => 'order', 'file' => UploadedFile::fake()->createWithContent('proof.pdf', "%PDF-1.4\nsynthetic order")])->assertOk()->json('request');
        $row = $this->postJson('/purchase-requests/'.$row['id'].'/action', ['action' => 'order', 'version' => $row['version'], 'request_key' => (string) Str::uuid(), 'vendor' => $this->vendor->name, 'order_number' => 'PO-BOUNDARY', 'amount' => 50, 'currency' => 'USD'])->assertOk()->json('request');
        if (! $procurement) {
            $procurement = ProcurementItem::create(['project_code' => $this->wbs->project_code, 'wbs_code' => $this->wbs->wbs_code, 'site_id' => $this->site->id, 'vendor_id' => $this->vendor->id, 'vendor' => $this->vendor->name, 'po_no' => 'PO-BOUNDARY', 'status' => '입고완료', 'amount' => 50, 'currency' => 'USD']);
            app(ProcurementExpenseConnector::class)->sync($procurement);
            $expense = MobileExpense::where('source_ref', 'procurement:'.$procurement->id)->firstOrFail();
            $this->assertTrue(app(ExpenseReviewService::class)->review($expense, 'approved', $this->buyer)['success']);
        }
        $expense = MobileExpense::where('source_ref', 'procurement:'.$procurement->id)->firstOrFail();
        $receiving = app(MaterialReceiptService::class);
        $saved = $receiving->save(['site_id' => $this->site->id, 'received_on' => '2026-12-05', 'vendor' => $this->vendor->name, 'po_no' => 'PO-BOUNDARY', 'lines' => [['name' => 'Reducer', 'quantity' => 10, 'unit' => 'EA', 'unit_price' => $unitPrice]]]);
        $this->assertTrue($saved['success']);
        $this->assertFalse($receiving->confirm($saved['id'])['finance']['posted']);
        $receipt = MaterialReceipt::findOrFail($saved['id']);
        $this->postJson('/purchase-requests/'.$row['id'].'/action', ['action' => 'receive', 'version' => $row['version'], 'receipt_id' => $receipt->id, 'allocations' => [['request_line_id' => $row['lines'][0]['id'], 'receipt_line_id' => $receipt->lines()->first()->id, 'quantity' => 10]]])->assertOk();
        $work = app(WorkFollowupService::class)->track($this->buyer, ['source_type' => 'purchase_request', 'source_id' => (string) $row['id'], 'site_id' => $this->site->id, 'title' => 'Purchase boundary']);

        return [$work, $receipt, $expense, $procurement];
    }

    private function link(WorkFollowup $work, MaterialReceipt $receipt, MobileExpense $expense, string $token)
    {
        return $this->postJson('/work-followups/'.$work->id.'/finance-reconciliation', ['receipt_id' => $receipt->id, 'expense_id' => $expense->id, 'preview_token' => $token, 'note' => '공급사 원문과 실제 납품 수량 및 USD 금액을 대조했습니다.', 'currency_confirmed' => 'USD']);
    }

    public function test_scheduler_tracks_each_requester_without_giving_room_creator_purchase_access(): void
    {
        $first = $this->purchase();
        $secondUser = $this->user();
        $second = $this->purchase($secondUser);
        $this->actingAsPurchaseUser($this->creator)->getJson('/purchase-requests/'.$first['id'])->assertNotFound();
        auth()->logout();
        $this->artisan('work:follow-up')->assertExitCode(0);
        $this->assertDatabaseHas('work_followups', ['source_type' => 'purchase_request', 'source_id' => (string) $first['id'], 'owner_id' => $this->requester->id]);
        $this->assertDatabaseHas('work_followups', ['source_type' => 'purchase_request', 'source_id' => (string) $second['id'], 'owner_id' => $secondUser->id]);
        $revoked = $this->user();
        $third = $this->purchase($revoked);
        $revoked->forceFill(['purchase_request_enabled' => false])->save();
        auth()->logout();
        $this->artisan('work:follow-up')->assertExitCode(0);
        $this->assertDatabaseMissing('work_followups', ['source_type' => 'purchase_request', 'source_id' => (string) $third['id']]);
    }

    public function test_explicit_finance_reconciliation_closes_without_modifying_existing_approved_cost(): void
    {
        [$work, $receipt, $expense] = $this->received();
        $this->assertSame('finance_reconciliation', $work->stage);
        $before = $expense->fresh()->getRawOriginal();
        $preview = $this->getJson('/work-followups/'.$work->id.'/finance-reconciliation')->assertOk()->json();
        $candidate = $preview['receipts'][0]['candidates'][0];
        $this->assertTrue($candidate['eligible']);
        $this->assertSame('Reducer', $preview['receipts'][0]['lines'][0]['name']);
        $this->link($work, $receipt, $expense, $candidate['preview_token'])->assertOk()->assertJsonPath('row.status', 'completed');
        $this->link($work, $receipt, $expense, $candidate['preview_token'])->assertOk();
        $this->assertSame($before, $expense->fresh()->getRawOriginal());
        $this->assertDatabaseCount('mobile_expenses', 1);
        $this->assertNotEmpty($receipt->fresh()->analysis['verified_expense_link']['signature']);
        $this->assertTrue(app(ExpenseReviewService::class)->review($expense->fresh(), 'rejected', $this->buyer)['success']);
        auth()->logout();
        $this->artisan('work:follow-up')->assertExitCode(0);
        $this->assertSame('verification', $work->fresh()->status);
        $this->assertSame('finance_reconciliation', $work->fresh()->stage);
        $this->assertNull($work->fresh()->completed_at);
    }

    public function test_changed_approval_preview_is_rejected_and_requester_cannot_view_money(): void
    {
        [$work, $receipt, $expense] = $this->received();
        $token = $this->getJson('/work-followups/'.$work->id.'/finance-reconciliation')->assertOk()->json('receipts.0.candidates.0.preview_token');
        $expense->update(['reviewed_at' => now()->addMinute()]);
        $this->link($work, $receipt, $expense, $token)->assertStatus(409);
        $this->assertArrayNotHasKey('verified_expense_link', $receipt->fresh()->analysis ?? []);
        $this->actingAsPurchaseUser($this->requester)->getJson('/work-followups/'.$work->id.'/finance-reconciliation')->assertForbidden();
        $this->link($work, $receipt, $expense, $token)->assertForbidden();
    }

    public function test_payment_preserves_attested_approval_but_reapproval_requires_new_reconciliation(): void
    {
        [$work, $receipt, $expense, $procurement] = $this->received();
        $item = Item::create(['company_id' => $this->site->company_id, 'code' => 'BOUNDARY-REDUCER', 'name' => 'Reducer master', 'unit' => 'EA', 'status' => 'active']);
        $procurement->update(['item_id' => $item->id]);
        $this->getJson('/work-followups/'.$work->id.'/finance-reconciliation')->assertOk()
            ->assertJsonPath('receipts.0.candidates.0.lines.0.name', 'Reducer master')
            ->assertJsonPath('receipts.0.candidates.0.lines.0.quantity', null)
            ->assertJsonPath('receipts.0.candidates.0.lines.0.unit', 'EA');
        $token = $this->getJson('/work-followups/'.$work->id.'/finance-reconciliation')->assertOk()->json('receipts.0.candidates.0.preview_token');
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $this->link($work, $receipt, $expense, $token)->assertOk();
        $sourceLock = $poLock = $expenseLock = null;
        foreach ($queries as $i => $sql) {
            if (str_contains($sql, 'procurement_items') && str_contains($sql, 'for update')) {
                $sourceLock ??= $i;
            }
            if (str_contains($sql, 'pg_advisory_xact_lock')) {
                $poLock ??= $i;
            }
            if (str_contains($sql, 'mobile_expenses') && str_contains($sql, 'for update')) {
                $expenseLock ??= $i;
            }
        }
        $this->assertNotNull($sourceLock);
        $this->assertNotNull($poLock);
        $this->assertNotNull($expenseLock);
        $this->assertTrue($sourceLock < $poLock && $poLock < $expenseLock);
        $approval = $expense->fresh()->only(['reviewed_by_user_id', 'reviewed_at']);
        $payer = $this->user(['access_role' => 'admin', 'purchase_buy_enabled' => true]);
        $this->travel(1)->minutes();
        $this->assertTrue(app(ExpenseReviewService::class)->review($expense, 'paid', $payer)['success']);
        $this->assertEquals($approval, $expense->fresh()->only(['reviewed_by_user_id', 'reviewed_at']));
        $this->assertSame($payer->id, $expense->fresh()->paid_by_user_id);
        $this->assertNotNull($expense->fresh()->paid_at);
        $paid = $expense->fresh()->only(['paid_by_user_id', 'paid_at']);
        $this->travel(1)->minutes();
        $this->assertTrue(app(ExpenseReviewService::class)->review($expense, 'paid', $this->buyer)['success']);
        $this->assertEquals($paid, $expense->fresh()->only(['paid_by_user_id', 'paid_at']));
        $finance = app(PurchaseFinanceReconciliation::class);
        $this->assertNotNull($finance->linkedEvidence($receipt->fresh()));
        $this->travel(1)->minutes();
        $this->assertTrue(app(ExpenseReviewService::class)->review($expense, 'approved', $this->buyer)['success']);
        $this->assertNull($finance->linkedEvidence($receipt->fresh()));
        $this->assertFalse(app(PurchaseClosureEvidence::class)->inspect(PurchaseRequest::findOrFail($work->source_id))['complete']);
        $token = $this->getJson('/work-followups/'.$work->id.'/finance-reconciliation')->assertOk()->json('receipts.0.candidates.0.preview_token');
        $this->link($work, $receipt, $expense, $token)->assertOk()->assertJsonPath('row.status', 'completed');
    }

    public function test_amount_mismatch_and_foreign_expense_cannot_be_linked(): void
    {
        [$work, $receipt, $expense] = $this->received(unitPrice: 4);
        $this->getJson('/work-followups/'.$work->id.'/finance-reconciliation')->assertOk()->assertJsonPath('receipts.0.candidates.0.eligible', false);
        $this->link($work, $receipt, $expense, str_repeat('a', 64))->assertUnprocessable();
        $other = Site::create(['code' => 'BOUNDARY-OTHER', 'name' => 'Other', 'status' => 'active']);
        $foreign = $expense->replicate(['source_ref']);
        $foreign->site_id = $other->id;
        $foreign->source_ref = 'procurement:999999';
        $foreign->save();
        $this->link($work, $receipt, $foreign, str_repeat('a', 64))->assertNotFound();
    }

    public function test_existing_cost_cannot_be_reused_for_a_second_receipt_and_forged_attestation_is_rejected(): void
    {
        [$work, $receipt, $expense, $procurement] = $this->received();
        $token = $this->getJson('/work-followups/'.$work->id.'/finance-reconciliation')->assertOk()->json('receipts.0.candidates.0.preview_token');
        $this->link($work, $receipt, $expense, $token)->assertOk();
        [$second, $otherReceipt] = $this->received($procurement);
        $this->getJson('/work-followups/'.$second->id.'/finance-reconciliation')->assertOk()->assertJsonPath('receipts.0.candidates.0.eligible', false);
        $this->link($second, $otherReceipt, $expense, $token)->assertUnprocessable();
        $metadata = $receipt->fresh()->analysis;
        $metadata['verified_expense_link']['note'] = 'forged';
        $receipt->update(['analysis' => $metadata]);
        $this->assertFalse(app(PurchaseClosureEvidence::class)->inspect(PurchaseRequest::findOrFail($work->source_id))['complete']);
    }

    public function test_explicit_foreign_receipt_is_blocked_and_unknown_currency_requires_human_usd_attestation(): void
    {
        [$work, $receipt, $expense] = $this->received();
        $preview = $this->getJson('/work-followups/'.$work->id.'/finance-reconciliation')->assertOk()->json();
        $this->assertNull($preview['receipts'][0]['currency']);
        $token = $preview['receipts'][0]['candidates'][0]['preview_token'];
        $this->postJson('/work-followups/'.$work->id.'/finance-reconciliation', ['receipt_id' => $receipt->id, 'expense_id' => $expense->id, 'preview_token' => $token, 'note' => '통화 확인 없이 연결 요청'])->assertUnprocessable();
        $receipt->update(['analysis' => ['currency' => 'EUR']]);
        $this->getJson('/work-followups/'.$work->id.'/finance-reconciliation')->assertOk()->assertJsonPath('receipts.0.currency', 'EUR')->assertJsonPath('receipts.0.candidates.0.eligible', false);
        $this->link($work, $receipt, $expense, $token)->assertUnprocessable();
    }
}
