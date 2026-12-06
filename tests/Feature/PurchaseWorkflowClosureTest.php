<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\MaterialReceipt;
use App\Models\MobileExpense;
use App\Models\Project;
use App\Models\PurchaseRequest;
use App\Models\Site;
use App\Models\User;
use App\Models\WbsItem;
use App\Models\WorkFollowup;
use App\Services\Finance\ExpenseReviewService;
use App\Services\Inventory\MaterialReceiptService;
use App\Services\Wbs\WbsService;
use App\Services\WorkFollowup\PurchaseClosureEvidence;
use App\Services\WorkFollowup\WorkFollowupService;
use App\Services\WorkFollowup\WorkMaterialSummary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PurchaseWorkflowClosureTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private User $requester;

    private User $buyer;

    private WbsItem $wbs;

    private array $request;

    private WorkFollowup $followup;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Storage::fake('local');
        config(['filesystems.wbs_photos_disk' => 'local']);
        $company = Company::create(['code' => 'CLOSE', 'name' => 'Closure audit', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $company->id, 'code' => 'CLOSE', 'name' => 'Closure audit', 'status' => 'active']);
        $common = ['account_status' => 'active', 'access_scope' => 'site', 'allowed_company_id' => $company->id, 'allowed_site_id' => $this->site->id];
        $this->requester = User::factory()->create($common + ['access_role' => 'site_manager', 'purchase_request_enabled' => true, 'purchase_buy_enabled' => false]);
        $this->buyer = User::factory()->create($common + ['access_role' => 'admin', 'purchase_request_enabled' => false, 'purchase_buy_enabled' => true]);
        $project = Project::create(['company_id' => $company->id, 'site_id' => $this->site->id, 'project_code' => 'CLOSE', 'name' => 'Closure', 'construction_type' => 'mechanical']);
        $this->wbs = WbsItem::create(['site_id' => $this->site->id, 'project_code' => $project->project_code, 'wbs_code' => 'PIPE-01', 'name' => 'Pipe', 'level' => WbsItem::LEVEL_SUBTASK, 'progress' => 0]);
        $this->request = $this->actingAsPurchaseUser($this->requester)->postJson('/purchase-requests', ['site_id' => $this->site->id, 'request_key' => (string) Str::uuid(), 'lines' => [['name' => 'Reducer', 'quantity' => 10, 'unit' => 'EA', 'wbs_item_id' => $this->wbs->id]]])->assertOk()->json('request');
        $this->request = $this->actingAsPurchaseUser($this->buyer)->postJson('/purchase-requests/'.$this->request['id'].'/attachments', ['purpose' => 'order', 'file' => UploadedFile::fake()->createWithContent('proof.pdf', "%PDF-1.4\nsynthetic order")])->assertOk()->json('request');
        $this->request = $this->postJson('/purchase-requests/'.$this->request['id'].'/action', ['action' => 'order', 'version' => $this->request['version'], 'request_key' => (string) Str::uuid(), 'vendor' => 'Synthetic supplier', 'order_number' => 'PO-CLOSE', 'amount' => 125.50, 'currency' => 'USD'])->assertOk()->json('request');
        $this->followup = app(WorkFollowupService::class)->track($this->buyer, ['site_id' => $this->site->id, 'source_type' => 'purchase_request', 'source_id' => (string) $this->request['id'], 'title' => 'Purchase closure']);
    }

    private function deliver(int $quantity, ?float $price = 5): MaterialReceipt
    {
        $this->actingAsPurchaseUser($this->buyer);
        $receiving = app(MaterialReceiptService::class);
        $saved = $receiving->save(['site_id' => $this->site->id, 'received_on' => '2026-12-05', 'vendor' => 'Synthetic supplier', 'lines' => [['name' => 'Reducer', 'quantity' => $quantity, 'unit' => 'EA', 'unit_price' => $price]]]);
        $this->assertTrue($saved['success']);
        $this->assertTrue($receiving->confirm($saved['id'])['success']);
        $receipt = MaterialReceipt::findOrFail($saved['id']);
        $this->request = $this->postJson('/purchase-requests/'.$this->request['id'].'/action', ['action' => 'receive', 'version' => $this->request['version'], 'receipt_id' => $receipt->id, 'allocations' => [['request_line_id' => $this->request['lines'][0]['id'], 'receipt_line_id' => $receipt->lines()->first()->id, 'quantity' => $quantity]]])->assertOk()->json('request');

        return $receipt;
    }

    private function approveAll(): void
    {
        $reviewer = User::factory()->create(['access_role' => 'super_admin', 'account_status' => 'active', 'access_scope' => 'all_sites']);
        foreach (MobileExpense::all() as $expense) {
            $this->assertTrue(app(ExpenseReviewService::class)->review($expense, 'approved', $reviewer)['success']);
        }
    }

    public function test_full_chain_waits_for_finance_review_then_stops_after_verified_approval(): void
    {
        $this->deliver(6);
        $summary = app(WorkMaterialSummary::class)->forSite($this->buyer, $this->site->id);
        $this->assertSame($this->wbs->id, $summary['groups'][0]['wbs_item_id']);
        $line = $summary['groups'][0]['lines'][0];
        $this->assertSame([10.0, 6.0, 4.0], [(float) $line['requested'], (float) $line['received'], (float) $line['remaining']]);
        $this->assertSame(30.0, $line['receipts'][0]['known_line_amount']);
        $this->assertSame('pending', $line['receipts'][0]['finance_status']);
        $this->assertSame('remaining_items', app(WorkFollowupService::class)->syncSource($this->followup)->stage);
        $this->deliver(4);
        $row = app(WorkFollowupService::class)->syncSource($this->followup);
        $this->assertSame('verification', $row->status);
        $this->assertSame('finance_review', $row->stage);
        $this->assertNull($row->completed_at);
        $this->approveAll();
        $row = app(WorkFollowupService::class)->syncSource($row);
        $this->assertSame('completed', $row->status);
        $this->assertNull($row->next_check_at);
        $this->assertSame(50.0, (float) MobileExpense::sum('amount'));
        $this->assertSame(0, $this->wbs->fresh()->progress);
    }

    public function test_requester_summary_has_quantities_but_no_financial_receipt_data(): void
    {
        $this->deliver(6);
        $this->actingAsPurchaseUser($this->requester);
        $summary = app(WorkMaterialSummary::class)->forSite($this->requester, $this->site->id);
        $this->assertFalse($summary['buyer_view']);
        $this->assertSame([], $summary['groups'][0]['lines'][0]['receipts']);
        $this->assertStringNotContainsString('known_line_amount', json_encode($summary));
        $this->assertStringNotContainsString('finance_status', json_encode($summary));
        $other = Site::create(['code' => 'OTHER-CLOSE', 'name' => 'Other', 'status' => 'active']);
        $this->expectException(HttpException::class);
        app(WorkMaterialSummary::class)->forSite($this->requester, $other->id);
    }

    public function test_missing_price_and_missing_mapping_never_close(): void
    {
        $this->deliver(10, null);
        $row = app(WorkFollowupService::class)->syncSource($this->followup);
        $this->assertSame('verification', $row->status);
        $this->assertSame('finance_reconciliation', $row->stage);
        $this->assertNull($row->completed_at);
        $this->assertDatabaseCount('mobile_expenses', 0);
        PurchaseRequest::findOrFail($this->request['id'])->lines()->update(['wbs_item_id' => null]);
        $this->assertFalse(app(PurchaseClosureEvidence::class)->inspect(PurchaseRequest::findOrFail($this->request['id']))['complete']);
    }

    public function test_approved_expense_without_attribution_snapshot_does_not_close(): void
    {
        $this->deliver(10);
        $before = app(PurchaseClosureEvidence::class)->inspect(PurchaseRequest::findOrFail($this->request['id']))['fingerprint'];
        $this->approveAll();
        $expense = MobileExpense::firstOrFail();
        $metadata = $expense->ocr_data;
        unset($metadata['wbs_attribution']);
        $expense->update(['ocr_data' => $metadata]);
        $this->assertFalse(app(PurchaseClosureEvidence::class)->inspect(PurchaseRequest::findOrFail($this->request['id']))['complete']);
        $row = app(WorkFollowupService::class)->syncSource($this->followup);
        $this->assertSame('allocation_required', $row->stage);
        $this->assertNull($row->completed_at);
        $this->assertNotSame($before, app(PurchaseClosureEvidence::class)->inspect(PurchaseRequest::findOrFail($this->request['id']))['fingerprint']);
    }

    public function test_summary_cannot_mix_supplied_actor_with_another_authenticated_buyer(): void
    {
        $this->deliver(6);
        $this->buyer->update(['purchase_request_enabled' => true]);
        $this->expectException(HttpException::class);
        app(WorkMaterialSummary::class)->forSite($this->requester, $this->site->id);
    }

    public function test_approved_snapshot_quantity_pricing_and_review_timestamp_must_all_match(): void
    {
        $this->deliver(10);
        $this->approveAll();
        $expense = MobileExpense::firstOrFail();
        $original = $expense->ocr_data;
        $inspect = fn () => app(PurchaseClosureEvidence::class)->inspect(PurchaseRequest::findOrFail($this->request['id']));
        $this->assertTrue($inspect()['complete']);
        $changed = $original;
        $changed['wbs_attribution']['allocations'][0]['quantity'] = 9;
        $expense->update(['ocr_data' => $changed]);
        $this->assertSame('allocation_required', $inspect()['stage']);
        $changed = $original;
        $changed['pricing_complete'] = false;
        $expense->update(['ocr_data' => $changed]);
        $this->assertSame('finance_reconciliation', $inspect()['stage']);
        $expense->update(['ocr_data' => $original, 'reviewed_at' => null]);
        $this->assertSame('finance_review', $inspect()['stage']);
    }

    public function test_two_explicit_wbs_lines_share_one_invoice_and_one_project_cost_without_progress(): void
    {
        $other = WbsItem::create(['site_id' => $this->site->id, 'project_code' => $this->wbs->project_code, 'wbs_code' => 'PIPE-02', 'name' => 'Other pipe', 'level' => WbsItem::LEVEL_SUBTASK, 'progress' => 0]);
        $row = $this->actingAsPurchaseUser($this->requester)->postJson('/purchase-requests', ['site_id' => $this->site->id, 'request_key' => (string) Str::uuid(), 'lines' => [
            ['name' => 'Reducer A', 'quantity' => 6, 'unit' => 'EA', 'wbs_item_id' => $this->wbs->id],
            ['name' => 'Reducer B', 'quantity' => 4, 'unit' => 'EA', 'wbs_item_id' => $other->id],
        ]])->assertOk()->json('request');
        $row = $this->actingAsPurchaseUser($this->buyer)->postJson('/purchase-requests/'.$row['id'].'/attachments', ['purpose' => 'order', 'file' => UploadedFile::fake()->createWithContent('mixed.pdf', "%PDF-1.4\nsynthetic order")])->assertOk()->json('request');
        $row = $this->postJson('/purchase-requests/'.$row['id'].'/action', ['action' => 'order', 'version' => $row['version'], 'request_key' => (string) Str::uuid(), 'vendor' => 'Synthetic supplier', 'order_number' => 'PO-MIXED', 'amount' => 50, 'currency' => 'USD'])->assertOk()->json('request');
        $receiving = app(MaterialReceiptService::class);
        $saved = $receiving->save(['site_id' => $this->site->id, 'received_on' => '2026-12-05', 'vendor' => 'Synthetic supplier', 'lines' => [
            ['name' => 'Reducer A', 'quantity' => 6, 'unit' => 'EA', 'unit_price' => 5],
            ['name' => 'Reducer B', 'quantity' => 4, 'unit' => 'EA', 'unit_price' => 5],
        ]]);
        $this->assertTrue($receiving->confirm($saved['id'])['success']);
        $receipt = MaterialReceipt::with('lines')->findOrFail($saved['id']);
        $this->postJson('/purchase-requests/'.$row['id'].'/action', ['action' => 'receive', 'version' => $row['version'], 'receipt_id' => $receipt->id, 'allocations' => [
            ['request_line_id' => $row['lines'][0]['id'], 'receipt_line_id' => $receipt->lines[0]->id, 'quantity' => 6],
            ['request_line_id' => $row['lines'][1]['id'], 'receipt_line_id' => $receipt->lines[1]->id, 'quantity' => 4],
        ]])->assertOk()->assertJsonPath('request.status', 'received');
        $this->assertDatabaseCount('mobile_expenses', 1);
        $expense = MobileExpense::firstOrFail();
        $this->assertSame(50.0, (float) $expense->amount);
        $this->assertNull($expense->wbs_code);
        $this->assertNotNull($expense->project_id);
        $targets = $expense->ocr_data['wbs_attribution']['targets'];
        $this->assertSame([30.0, 20.0], array_map(fn ($t) => (float) $t['amount'], $targets));
        $this->assertSame(50.0, app(WbsService::class)->progressSummary($this->wbs->project_code)['cost']['pending']);
        $this->approveAll();
        $request = PurchaseRequest::findOrFail($row['id']);
        $this->assertTrue(app(PurchaseClosureEvidence::class)->inspect($request)['complete']);
        $this->assertSame(50.0, app(WbsService::class)->progressSummary($this->wbs->project_code)['cost']['actual']);
        $this->assertSame(0, $this->wbs->fresh()->progress);
        $this->assertSame(0, $other->fresh()->progress);
        $metadata = $expense->fresh()->ocr_data;
        $metadata['wbs_attribution']['targets'][0]['amount'] = 29;
        $expense->update(['ocr_data' => $metadata]);
        $this->assertFalse(app(PurchaseClosureEvidence::class)->inspect($request->fresh())['complete']);
    }

    public function test_a_later_finance_correction_reopens_the_same_canonical_work(): void
    {
        $this->deliver(10);
        $this->approveAll();
        $service = app(WorkFollowupService::class);
        $done = $service->syncSource($this->followup);
        $this->assertSame('completed', $done->status);
        $expense = MobileExpense::firstOrFail();
        $reviewer = User::findOrFail($expense->reviewed_by_user_id);
        $this->assertTrue(app(ExpenseReviewService::class)->review($expense, 'rejected', $reviewer)['success']);
        $reopened = $service->track($this->buyer, ['site_id' => $this->site->id, 'source_type' => 'purchase_request', 'source_id' => (string) $this->request['id'], 'title' => 'Purchase closure']);
        $this->assertSame($done->id, $reopened->id);
        $this->assertSame('verification', $reopened->status);
        $this->assertSame('finance_review', $reopened->stage);
        $this->assertNull($reopened->completed_at);
        $this->assertNotNull($reopened->next_check_at);
        $this->assertDatabaseCount('work_followups', 1);
    }

    public function test_buyer_can_resolve_legacy_received_process_once_without_changing_purchase_or_approved_finance(): void
    {
        // Legacy fixture: the already ordered request predates process selection.
        $request = PurchaseRequest::findOrFail($this->request['id']);
        $request->lines()->update(['wbs_item_id' => null]);
        $this->deliver(10);
        $this->assertContains('assign_process', $this->request['actions']);
        $this->assertNull(MobileExpense::firstOrFail()->project_id);
        $line = $request->lines()->firstOrFail();
        $before = $line->only(['id', 'name', 'quantity', 'unit', 'specification']);
        $orderIds = $request->orders()->pluck('id')->all();
        $input = ['action' => 'assign_process', 'version' => $this->request['version'], 'request_key' => (string) Str::uuid(),
            'process_lines' => [['request_line_id' => $line->id, 'wbs_item_id' => $this->wbs->id]]];
        $result = $this->postJson('/purchase-requests/'.$request->id.'/action', $input)->assertOk()->json('request');
        $this->postJson('/purchase-requests/'.$request->id.'/action', $input)->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame($before, $line->fresh()->only(array_keys($before)));
        $this->assertSame($orderIds, $request->orders()->pluck('id')->all());
        $this->assertDatabaseCount('mobile_expenses', 1);
        $expense = MobileExpense::firstOrFail();
        $this->assertSame(50.0, (float) $expense->amount);
        $this->assertSame('PIPE-01', $expense->wbs_code);
        $this->assertSame('finance_review', app(WorkFollowupService::class)->syncSource($this->followup)->stage);
        $this->assertSame(1, $request->events()->where('action', 'assign_process')->count());
        $this->approveAll();
        $approved = $expense->fresh()->getRawOriginal();
        $input['version'] = $result['version'];
        $input['request_key'] = (string) Str::uuid();
        $this->postJson('/purchase-requests/'.$request->id.'/action', $input)->assertUnprocessable();
        $this->assertSame($approved, $expense->fresh()->getRawOriginal());
        $this->assertNotContains('assign_process', $this->getJson('/purchase-requests/'.$request->id)->assertOk()->json('request.actions'));
    }

    public function test_process_assignment_requires_buyer_exact_line_set_and_same_site_process(): void
    {
        $input = ['action' => 'assign_process', 'version' => $this->request['version'], 'process_lines' => [['request_line_id' => $this->request['lines'][0]['id'], 'wbs_item_id' => $this->wbs->id]]];
        $this->actingAsPurchaseUser($this->requester)->postJson('/purchase-requests/'.$this->request['id'].'/action', $input)->assertForbidden();
        $this->actingAsPurchaseUser($this->buyer);
        $wrongLine = $input;
        $wrongLine['process_lines'][0]['request_line_id'] += 1000;
        $this->postJson('/purchase-requests/'.$this->request['id'].'/action', $wrongLine)->assertUnprocessable();
        $other = Site::create(['code' => 'FOREIGN-ASSIGN', 'name' => 'Other', 'status' => 'active']);
        $project = Project::create(['site_id' => $other->id, 'project_code' => 'FOREIGN-ASSIGN', 'name' => 'Other', 'construction_type' => 'mechanical']);
        $foreign = WbsItem::create(['site_id' => $other->id, 'project_code' => $project->project_code, 'wbs_code' => 'OTHER', 'name' => 'Other', 'level' => WbsItem::LEVEL_SUBTASK]);
        $input['process_lines'][0]['wbs_item_id'] = $foreign->id;
        $this->postJson('/purchase-requests/'.$this->request['id'].'/action', $input)->assertUnprocessable();
        $this->assertSame($this->wbs->id, PurchaseRequest::findOrFail($this->request['id'])->lines()->first()->wbs_item_id);
    }

    public function test_assigning_process_does_not_create_missing_financial_records(): void
    {
        $this->deliver(10, null);
        $this->postJson('/purchase-requests/'.$this->request['id'].'/action', ['action' => 'assign_process', 'version' => $this->request['version'], 'process_lines' => [['request_line_id' => $this->request['lines'][0]['id'], 'wbs_item_id' => $this->wbs->id]]])->assertOk();
        $this->assertDatabaseCount('mobile_expenses', 0);
    }
}
