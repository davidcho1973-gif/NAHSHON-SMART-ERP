<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\MaterialReceipt;
use App\Models\MaterialReturnCredit;
use App\Models\MobileExpense;
use App\Models\Project;
use App\Models\PurchaseReceiptAllocation;
use App\Models\PurchaseRequestLine;
use App\Models\Site;
use App\Models\User;
use App\Models\WbsItem;
use App\Services\Finance\ExpenseReviewService;
use App\Services\Inventory\MaterialReceiptService;
use App\Services\Inventory\MaterialReturnFinanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class MaterialStockWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Site $site;

    private Site $other;

    private WbsItem $wbs;

    private MaterialReceipt $receipt;

    private MobileExpense $expense;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Storage::fake('local');
        $company = Company::create(['code' => 'STOCK', 'name' => 'Synthetic stock', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $company->id, 'code' => 'STOCK-A', 'name' => 'Stock A', 'status' => 'active']);
        $this->other = Site::create(['company_id' => $company->id, 'code' => 'STOCK-B', 'name' => 'Stock B', 'status' => 'active']);
        $this->actor = User::factory()->create(['access_role' => 'admin', 'account_status' => 'active', 'access_scope' => 'company', 'allowed_company_id' => $company->id, 'purchase_request_enabled' => true, 'purchase_buy_enabled' => true]);
        $project = Project::create(['company_id' => $company->id, 'site_id' => $this->site->id, 'project_code' => 'STOCK-P', 'name' => 'Stock project', 'construction_type' => 'mechanical']);
        $this->wbs = WbsItem::create(['site_id' => $this->site->id, 'project_code' => $project->project_code, 'wbs_code' => 'STOCK-PIPE', 'name' => 'Pipe', 'level' => WbsItem::LEVEL_SUBTASK, 'progress' => 0]);
        $this->actingAsPurchaseUser($this->actor);
        $request = $this->postJson('/purchase-requests', ['site_id' => $this->site->id, 'request_key' => (string) Str::uuid(),
            'lines' => [['name' => 'Reducer', 'quantity' => 10, 'unit' => 'EA', 'wbs_item_id' => $this->wbs->id]]])->assertOk()->json('request');
        $request = $this->postJson('/purchase-requests/'.$request['id'].'/attachments', ['purpose' => 'order', 'file' => UploadedFile::fake()->createWithContent('order.pdf', "%PDF-1.4\nsynthetic order")])->assertOk()->json('request');
        $request = $this->postJson('/purchase-requests/'.$request['id'].'/action', ['action' => 'order', 'version' => $request['version'], 'request_key' => (string) Str::uuid(), 'vendor' => 'Synthetic Stock Supplier', 'order_number' => 'STOCK-PO', 'amount' => 50, 'currency' => 'USD'])->assertOk()->json('request');
        $receiving = app(MaterialReceiptService::class);
        $saved = $receiving->save(['site_id' => $this->site->id, 'received_on' => now()->toDateString(), 'vendor' => 'Synthetic Stock Supplier', 'po_no' => 'STOCK-PO', 'analysis' => ['currency' => 'USD'],
            'lines' => [['name' => 'Reducer', 'quantity' => 10, 'unit' => 'EA', 'unit_price' => 5]]]);
        $this->assertTrue($saved['success']);
        $this->assertTrue($receiving->confirm($saved['id'])['success']);
        $this->receipt = MaterialReceipt::findOrFail($saved['id']);
        $this->postJson('/purchase-requests/'.$request['id'].'/action', ['action' => 'receive', 'version' => $request['version'], 'receipt_id' => $this->receipt->id,
            'allocations' => [['request_line_id' => $request['lines'][0]['id'], 'receipt_line_id' => $this->receipt->lines->first()->id, 'quantity' => 10]]])->assertOk();
        $this->expense = MobileExpense::where('source_ref', 'material-receipt:'.$this->receipt->id)->firstOrFail();
        $this->assertTrue(app(ExpenseReviewService::class)->review($this->expense, 'approved', $this->actor)['success']);
    }

    private function movement(string $kind, float $quantity, array $extra = []): array
    {
        return $extra + ['line_id' => $this->receipt->lines->first()->id, 'site_id' => $this->site->id, 'kind' => $kind, 'quantity' => $quantity,
            'occurred_on' => now()->toDateString(), 'note' => 'Synthetic physical evidence', 'request_key' => (string) Str::uuid()];
    }

    private function credit(int $movementId, float $quantity = 1, float $amount = 5, string $reference = 'CREDIT-1', ?string $key = null)
    {
        return $this->post('/material-stock/movements/'.$movementId.'/credits', ['supplier_reference' => $reference, 'currency' => 'USD', 'quantity' => $quantity,
            'amount' => $amount, 'note' => 'USD supplier credit original and quantities checked', 'request_key' => $key ?? (string) Str::uuid(),
            'evidence' => UploadedFile::fake()->createWithContent('credit.pdf', "%PDF-1.4\nsynthetic supplier credit")], ['Accept' => 'application/json']);
    }

    public function test_ten_received_six_used_one_returned_three_remaining_and_single_signed_credit(): void
    {
        $original = $this->expense->fresh()->getRawOriginal();
        $this->postJson('/material-stock/movements', $this->movement('use', 6, ['wbs_item_id' => $this->wbs->id]))->assertOk();
        $returnId = $this->postJson('/material-stock/movements', $this->movement('return', 1))->assertOk()->json('movement_id');
        $this->getJson('/material-stock?site_id='.$this->site->id)->assertOk()->assertJsonPath('rows.0.balance', 3)
            ->assertJsonPath('rows.0.cost.used_reference', 30)->assertJsonPath('rows.0.cost.remaining_reference', 15)->assertJsonPath('rows.0.cost.returned_reference', 5);
        $this->assertDatabaseCount('mobile_expenses', 1);
        $key = (string) Str::uuid();
        $creditId = $this->credit($returnId, key: $key)->assertOk()->json('credit_id');
        $this->credit($returnId, key: $key)->assertOk()->assertJsonPath('credit_id', $creditId);
        $this->assertDatabaseCount('mobile_expenses', 2);
        $credit = MaterialReturnCredit::findOrFail($creditId);
        $this->assertSame('-5.00', MobileExpense::find($credit->expense_id)->amount);
        $this->assertSame($this->wbs->wbs_code, MobileExpense::find($credit->expense_id)->wbs_code);
        $this->assertFalse(app(MaterialReturnFinanceService::class)->followupState($this->actor, $returnId)['complete']);
        $this->postJson('/material-stock/credits/'.$creditId.'/review', ['decision' => 'approved'])->assertOk();
        $this->assertTrue(app(MaterialReturnFinanceService::class)->followupState($this->actor, $returnId)['complete']);
        $this->assertSame(45.0, (float) MobileExpense::where('status', 'approved')->sum('amount'));
        $this->assertSame($original, $this->expense->fresh()->getRawOriginal());
        $this->assertSame(0, $this->wbs->fresh()->progress);
        $this->get('/attendance-app/material-stock')->assertOk()->assertSee('자재 사용·이동·반품');
        $this->get('/material-stock/credits/'.$creditId.'/evidence')->assertOk();
    }

    public function test_transfer_conservation_shortage_and_append_only_reversal(): void
    {
        $payload = $this->movement('transfer', 4, ['to_site_id' => $this->other->id]);
        $id = $this->postJson('/material-stock/movements', $payload)->assertOk()->json('movement_id');
        $this->postJson('/material-stock/movements', $payload)->assertOk()->assertJsonPath('movement_id', $id);
        $this->postJson('/material-stock/movements', array_replace($payload, ['quantity' => 3]))->assertStatus(409);
        $this->postJson('/material-stock/movements', $this->movement('return', 7))->assertUnprocessable();
        $this->getJson('/material-stock?site_id='.$this->site->id)->assertOk()->assertJsonPath('rows.0.balance', 6);
        $this->getJson('/material-stock?site_id='.$this->other->id)->assertOk()->assertJsonPath('rows.0.balance', 4);
        $this->postJson('/material-stock/movements', $this->movement('reversal', 4, ['reversal_of_id' => $id]))->assertOk();
        $this->getJson('/material-stock?site_id='.$this->site->id)->assertOk()->assertJsonPath('rows.0.balance', 10);
        $this->assertDatabaseCount('material_stock_movements', 2);
        $this->assertFalse(app(MaterialReceiptService::class)->confirm($this->receipt->id, false)['success']);
    }

    public function test_partial_credit_and_approved_correction_require_financial_offset_before_physical_reversal(): void
    {
        $returnId = $this->postJson('/material-stock/movements', $this->movement('return', 2))->assertOk()->json('movement_id');
        $first = $this->credit($returnId, 1, 4.5, 'PART-A')->assertOk()->json('credit_id');
        $this->postJson('/material-stock/credits/'.$first.'/review', ['decision' => 'approved'])->assertOk();
        $this->assertFalse(app(MaterialReturnFinanceService::class)->followupState($this->actor, $returnId)['complete']);
        $second = $this->credit($returnId, 1, 5.2, 'PART-B')->assertOk()->json('credit_id');
        $this->postJson('/material-stock/credits/'.$second.'/review', ['decision' => 'approved'])->assertOk();
        $this->assertTrue(app(MaterialReturnFinanceService::class)->followupState($this->actor, $returnId)['complete']);
        $this->postJson('/material-stock/movements', $this->movement('reversal', 2, ['reversal_of_id' => $returnId]))->assertUnprocessable();
        foreach ([$first, $second] as $id) {
            $this->postJson('/material-stock/credits/'.$id.'/cancel', ['reason' => 'Supplier revoked credit and returned stock'])->assertOk();
            $this->postJson('/material-stock/credits/'.$id.'/review', ['decision' => 'approved'])->assertUnprocessable();
            $this->postJson('/material-stock/credits/'.$id.'/review', ['decision' => 'approved', 'reversal' => true])->assertOk();
        }
        $this->postJson('/material-stock/movements', $this->movement('reversal', 2, ['reversal_of_id' => $returnId]))->assertOk();
        $this->assertSame(50.0, (float) MobileExpense::where('status', 'approved')->sum('amount'));
        $this->assertTrue(app(MaterialReturnFinanceService::class)->followupState($this->actor, $returnId)['cancelled']);
        $this->getJson('/material-stock?site_id='.$this->site->id)->assertOk()->assertJsonPath('rows.0.balance', 10);
    }

    public function test_site_scope_financial_privacy_duplicate_credit_and_wrong_wbs(): void
    {
        $returnId = $this->postJson('/material-stock/movements', $this->movement('return', 2))->assertOk()->json('movement_id');
        $this->credit($returnId)->assertOk();
        $this->credit($returnId)->assertStatus(409);
        $foreignWbs = WbsItem::create(['site_id' => $this->other->id, 'project_code' => 'OTHER', 'wbs_code' => 'OTHER', 'name' => 'Other']);
        $this->postJson('/material-stock/movements', $this->movement('use', 1, ['wbs_item_id' => $foreignWbs->id]))->assertUnprocessable();
        $field = User::factory()->create(['access_role' => 'site_manager', 'account_status' => 'active', 'access_scope' => 'site', 'allowed_company_id' => $this->site->company_id, 'allowed_site_id' => $this->site->id]);
        $this->actingAsPurchaseUser($field);
        $this->getJson('/material-stock?site_id='.$this->site->id)->assertOk()->assertJsonMissingPath('rows.0.cost')->assertJsonMissingPath('rows.0.movements.0.finance.credits');
        $this->getJson('/material-stock?site_id='.$this->other->id)->assertForbidden();
        $this->postJson('/material-stock/movements', $this->movement('transfer', 1, ['to_site_id' => $this->other->id]))->assertForbidden();
        $this->credit($returnId, reference: 'FIELD')->assertForbidden();
        $this->assertSame([$returnId], app(MaterialReturnFinanceService::class)->followupCandidates($field, $this->site->id, 0));
    }

    public function test_actual_use_in_a_different_process_is_visible_without_rewriting_purchase_cost(): void
    {
        $otherWbs = WbsItem::create(['site_id' => $this->site->id, 'project_code' => $this->wbs->project_code, 'wbs_code' => 'STOCK-OTHER', 'name' => 'Actual different process', 'level' => 'subtask', 'progress' => 0]);
        $this->postJson('/material-stock/movements', $this->movement('use', 3, ['wbs_item_id' => $otherWbs->id]))->assertOk();
        $this->getJson('/material-stock?site_id='.$this->site->id)->assertOk()
            ->assertJsonPath('rows.0.usage_by_wbs.0.wbs_code', 'STOCK-OTHER')->assertJsonPath('rows.0.usage_by_wbs.0.reference_cost', 15)
            ->assertJsonPath('rows.0.usage_by_wbs.0.planned_process_matches', false);
        $this->assertSame($this->wbs->wbs_code, $this->expense->fresh()->wbs_code);
        $this->assertDatabaseCount('mobile_expenses', 1);
        $this->assertSame(0, $otherWbs->fresh()->progress);
    }

    public function test_private_persistent_credit_evidence_is_verified_and_rejected_offset_can_be_resubmitted(): void
    {
        Storage::fake('private');
        config(['document-intelligence.disk' => 'private']);
        $returnId = $this->postJson('/material-stock/movements', $this->movement('return', 1))->assertOk()->json('movement_id');
        $id = $this->credit($returnId)->assertOk()->json('credit_id');
        $credit = MaterialReturnCredit::findOrFail($id);
        $this->assertSame('private', $credit->evidence_disk);
        $this->get('/material-stock/credits/'.$id.'/evidence')->assertOk();
        $this->postJson('/material-stock/credits/'.$id.'/review', ['decision' => 'approved'])->assertOk();
        $this->postJson('/material-stock/credits/'.$id.'/cancel', ['reason' => 'Supplier rescinded the credit document'])->assertOk();
        $oldOffset = $credit->fresh()->reversal_expense_id;
        $this->postJson('/material-stock/credits/'.$id.'/review', ['decision' => 'rejected', 'reversal' => true])->assertOk();
        $this->postJson('/material-stock/credits/'.$id.'/cancel', ['reason' => 'Updated supplier confirmation supports offset'])->assertOk();
        $this->assertNotSame($oldOffset, $credit->fresh()->reversal_expense_id);
        $this->assertSame('rejected', MobileExpense::find($oldOffset)->status);
        $this->postJson('/material-stock/credits/'.$id.'/review', ['decision' => 'approved', 'reversal' => true])->assertOk();
        $this->postJson('/material-stock/movements', $this->movement('reversal', 1, ['reversal_of_id' => $returnId]))->assertOk();
        $this->assertSame(50.0, (float) MobileExpense::where('status', 'approved')->sum('amount'));
        Storage::disk('private')->put($credit->evidence_path, 'changed original');
        $this->getJson('/material-stock/credits/'.$id.'/evidence')->assertStatus(409);
    }

    public function test_changed_original_process_or_account_reopens_review_without_rewriting_approved_credit(): void
    {
        $returnId = $this->postJson('/material-stock/movements', $this->movement('return', 1))->assertOk()->json('movement_id');
        $id = $this->credit($returnId)->assertOk()->json('credit_id');
        $this->postJson('/material-stock/credits/'.$id.'/review', ['decision' => 'approved'])->assertOk();
        $finance = app(MaterialReturnFinanceService::class);
        $before = $finance->followupState($this->actor, $returnId);
        $this->assertTrue($before['complete']);
        $credit = MobileExpense::find(MaterialReturnCredit::find($id)->expense_id);
        $snapshot = $credit->getRawOriginal();
        $this->expense->update(['wbs_code' => 'RECLASSIFIED-PROCESS']);
        $after = $finance->followupState($this->actor, $returnId);
        $this->assertFalse($after['complete']);
        $this->assertNotSame($before['fingerprint'], $after['fingerprint']);
        $this->postJson('/material-stock/credits/'.$id.'/review', ['decision' => 'approved'])->assertUnprocessable();
        $this->expense->update(['wbs_code' => $this->wbs->wbs_code, 'accounting_account' => 'Changed account']);
        $this->assertFalse($finance->followupState($this->actor, $returnId)['complete']);
        $this->assertSame($snapshot, $credit->fresh()->getRawOriginal());
    }

    public function test_header_without_single_wbs_rechecks_current_returned_line_allocation(): void
    {
        // Mixed-process receipt headers have no single WBS; the returned lot's allocation is authoritative.
        $this->expense->update(['wbs_code' => null]);
        $returnId = $this->postJson('/material-stock/movements', $this->movement('return', 1))->assertOk()->json('movement_id');
        $id = $this->credit($returnId)->assertOk()->json('credit_id');
        $this->postJson('/material-stock/credits/'.$id.'/review', ['decision' => 'approved'])->assertOk();
        $service = app(MaterialReturnFinanceService::class);
        $before = $service->followupState($this->actor, $returnId);
        $this->assertTrue($before['complete']);
        $otherWbs = WbsItem::create(['site_id' => $this->site->id, 'project_code' => $this->wbs->project_code, 'wbs_code' => 'CORRECTED-WBS', 'name' => 'Corrected process', 'level' => 'subtask']);
        $allocation = PurchaseReceiptAllocation::where('material_receipt_line_id', $this->receipt->lines->first()->id)->firstOrFail();
        PurchaseRequestLine::whereKey($allocation->purchase_request_line_id)->update(['wbs_item_id' => $otherWbs->id]);
        $after = $service->followupState($this->actor, $returnId);
        $this->assertFalse($after['complete']);
        $this->assertNotSame($before['fingerprint'], $after['fingerprint']);
        $this->postJson('/material-stock/credits/'.$id.'/review', ['decision' => 'approved'])->assertUnprocessable();
    }

    public function test_destination_only_managed_materials_user_can_use_transferred_lot_without_reading_source_receipt_or_money(): void
    {
        $this->postJson('/material-stock/movements', $this->movement('transfer', 4, ['to_site_id' => $this->other->id]))->assertOk();
        $project = Project::create(['company_id' => $this->site->company_id, 'site_id' => $this->other->id, 'project_code' => 'DEST-P', 'name' => 'Destination', 'construction_type' => 'mechanical']);
        $wbs = WbsItem::create(['site_id' => $this->other->id, 'project_code' => $project->project_code, 'wbs_code' => 'DEST-USE', 'name' => 'Destination use', 'level' => 'subtask']);
        $untransferred = MaterialReceipt::create(['company_id' => $this->site->company_id, 'site_id' => $this->site->id, 'status' => 'confirmed', 'received_on' => now()->toDateString(), 'confirmed_at' => now(), 'confirmed_by_id' => $this->actor->id]);
        $untransferredLine = $untransferred->lines()->create(['name' => 'Untransferred confidential lot', 'quantity' => 3, 'unit' => 'EA']);
        $actor = User::factory()->create(['access_role' => 'site_manager', 'account_status' => 'active', 'access_scope' => 'site', 'allowed_site_id' => $this->other->id, 'allowed_company_id' => $this->site->company_id]);
        $actor->forceFill(['job_role' => 'office', 'job_site_ids' => [$this->other->id], 'job_permissions' => ['materials' => ['view', 'edit']]])->save();
        $lineId = $this->receipt->lines->first()->id;
        $this->actingAsPurchaseUser($actor);
        $this->getJson('/material-stock?site_id='.$this->other->id)->assertOk()->assertJsonPath('rows.0.balance', 4)
            ->assertJsonMissingPath('rows.0.cost')->assertJsonCount(1, 'rows.0.holdings');
        $this->getJson('/material-stock?site_id='.$this->site->id)->assertForbidden();
        $this->assertNull(MaterialReceipt::find($this->receipt->id));
        $this->postJson('/material-stock/movements', ['site_id' => $this->other->id, 'line_id' => $lineId, 'kind' => 'use', 'quantity' => 2,
            'wbs_item_id' => $wbs->id, 'occurred_on' => now()->toDateString(), 'note' => 'Destination crew used materials', 'request_key' => (string) Str::uuid()])->assertOk();
        $this->getJson('/material-stock?site_id='.$this->other->id)->assertOk()->assertJsonPath('rows.0.balance', 2)->assertJsonPath('rows.0.used_quantity', 2);
        $foreignLine = $untransferredLine->id;
        $this->postJson('/material-stock/movements', ['site_id' => $this->other->id, 'line_id' => $foreignLine, 'kind' => 'return', 'quantity' => 1,
            'occurred_on' => now()->toDateString(), 'note' => 'Unrelated lot probe', 'request_key' => (string) Str::uuid()])->assertNotFound();
    }

    public function test_same_supplier_credit_can_be_explicitly_reconciled_again_after_approved_offset(): void
    {
        $returnId = $this->postJson('/material-stock/movements', $this->movement('return', 1))->assertOk()->json('movement_id');
        $oldId = $this->credit($returnId)->assertOk()->json('credit_id');
        $this->postJson('/material-stock/credits/'.$oldId.'/review', ['decision' => 'approved'])->assertOk();
        $newWbs = WbsItem::create(['site_id' => $this->site->id, 'project_code' => $this->wbs->project_code, 'wbs_code' => 'RECLASSIFIED', 'name' => 'Reclassified process', 'level' => 'subtask']);
        $this->expense->update(['wbs_code' => $newWbs->wbs_code]);
        $this->postJson('/material-stock/credits/'.$oldId.'/cancel', ['reason' => 'Original cost process reclassified; offset old attribution'])->assertOk();
        $this->postJson('/material-stock/credits/'.$oldId.'/review', ['decision' => 'approved', 'reversal' => true])->assertOk();
        $newId = $this->post('/material-stock/movements/'.$returnId.'/credits', ['supplier_reference' => 'CREDIT-1', 'currency' => 'USD', 'quantity' => 1, 'amount' => 5,
            'replaces_credit_id' => $oldId, 'note' => 'Same supplier original rechecked against corrected process', 'request_key' => (string) Str::uuid(),
            'evidence' => UploadedFile::fake()->createWithContent('credit.pdf', "%PDF-1.4\nsynthetic supplier credit")], ['Accept' => 'application/json'])->assertOk()->json('credit_id');
        $this->assertNotSame($oldId, $newId);
        $this->postJson('/material-stock/credits/'.$newId.'/review', ['decision' => 'approved'])->assertOk();
        $this->assertTrue(app(MaterialReturnFinanceService::class)->followupState($this->actor, $returnId)['complete']);
        $this->assertSame(45.0, (float) MobileExpense::where('status', 'approved')->sum('amount'));
        $this->assertSame($newWbs->wbs_code, MobileExpense::find(MaterialReturnCredit::find($newId)->expense_id)->wbs_code);
    }
}
