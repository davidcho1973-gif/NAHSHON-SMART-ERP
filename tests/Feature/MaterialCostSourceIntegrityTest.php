<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\MaterialReceipt;
use App\Models\MobileExpense;
use App\Models\ProcurementItem;
use App\Models\Project;
use App\Models\PurchaseReceiptAllocation;
use App\Models\PurchaseRequest;
use App\Models\Site;
use App\Models\User;
use App\Models\WbsItem;
use App\Services\Finance\MaterialReceiptExpenseConnector;
use App\Services\Finance\ProcurementExpenseConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MaterialCostSourceIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function receipt(float $amount = 50, ?MaterialReceipt $same = null): MaterialReceipt
    {
        if (! $same) {
            $company = Company::create(['code' => 'COST', 'name' => 'Synthetic cost', 'status' => 'active']);
            $site = Site::create(['company_id' => $company->id, 'code' => 'COST', 'name' => 'Synthetic cost', 'status' => 'active']);
        }
        $receipt = MaterialReceipt::create(['company_id' => $same?->company_id ?? $company->id, 'site_id' => $same?->site_id ?? $site->id, 'status' => 'confirmed', 'received_on' => '2026-12-05', 'vendor' => 'Synthetic supplier', 'po_no' => 'PO-77', 'confirmed_at' => now()]);
        $receipt->lines()->create(['name' => 'Reducer', 'quantity' => 1, 'unit' => 'EA', 'unit_price' => $amount]);

        return $receipt;
    }

    private function procurement(MaterialReceipt $receipt, array $extra = []): ProcurementItem
    {
        return ProcurementItem::create($extra + ['project_code' => 'SYNTHETIC', 'wbs_code' => 'W-1', 'site_id' => $receipt->site_id, 'status' => '입고완료', 'vendor' => $receipt->vendor, 'po_no' => ' po-77 ', 'amount' => 50, 'currency' => 'USD']);
    }

    public function test_receipt_first_prevents_second_cost_and_keeps_split_deliveries(): void
    {
        $first = $this->receipt(20);
        app(MaterialReceiptExpenseConnector::class)->sync($first);
        $item = $this->procurement($first);
        $warning = app(ProcurementExpenseConnector::class)->sync($item);
        $this->assertStringContainsString('분할 납품', $warning);
        $this->assertDatabaseCount('mobile_expenses', 1);
        $this->assertSame(20.0, (float) MobileExpense::sum('amount'));
        $second = $this->receipt(30, $first);
        app(MaterialReceiptExpenseConnector::class)->sync($second);
        app(ProcurementExpenseConnector::class)->sync($item);
        $this->assertDatabaseCount('mobile_expenses', 2);
        $this->assertSame(50.0, (float) MobileExpense::sum('amount'));
        $this->assertDatabaseMissing('mobile_expenses', ['source_ref' => 'procurement:'.$item->id]);
    }

    public function test_procurement_first_skips_receipt_but_different_supplier_same_po_is_distinct(): void
    {
        $receipt = $this->receipt();
        $item = $this->procurement($receipt);
        app(ProcurementExpenseConnector::class)->sync($item);
        $this->assertFalse(app(MaterialReceiptExpenseConnector::class)->sync($receipt)['posted']);
        $this->assertDatabaseCount('mobile_expenses', 1);
        $receipt->update(['vendor' => 'Different supplier']);
        $this->assertTrue(app(MaterialReceiptExpenseConnector::class)->sync($receipt)['posted']);
        $this->assertDatabaseCount('mobile_expenses', 2);
    }

    public function test_approved_receipt_amount_is_untouched_when_larger_po_is_registered(): void
    {
        $receipt = $this->receipt(20);
        app(MaterialReceiptExpenseConnector::class)->sync($receipt);
        $expense = MobileExpense::firstOrFail();
        $expense->update(['status' => 'approved']);
        $before = $expense->fresh()->getRawOriginal();
        $warning = app(ProcurementExpenseConnector::class)->sync($this->procurement($receipt));
        $this->assertNotEmpty($warning);
        $this->assertSame($before, $expense->fresh()->getRawOriginal());
        $this->assertDatabaseCount('mobile_expenses', 1);
    }

    public function test_partial_prices_remain_pending_with_visible_warning_and_missing_line_evidence(): void
    {
        $receipt = $this->receipt();
        $line = $receipt->lines()->create(['name' => 'Unknown tape', 'quantity' => 3, 'unit' => 'EA']);
        $result = app(MaterialReceiptExpenseConnector::class)->sync($receipt);
        $this->assertSame(50.0, $result['amount']);
        $this->assertStringContainsString('전체 금액이 아닙니다', $result['note']);
        $expense = MobileExpense::firstOrFail();
        $this->assertSame('pending', $expense->status);
        $this->assertStringContainsString('확인된 소계', $expense->description);
        $this->assertFalse($expense->ocr_data['pricing_complete']);
        $this->assertSame($line->id, $expense->ocr_data['unpriced_lines'][0]['id']);
    }

    public function test_complete_same_project_wbs_split_is_attributed_but_partial_and_cross_project_are_not(): void
    {
        $receipt = $this->receipt();
        $receipt->lines()->first()->update(['quantity' => 6, 'unit_price' => 5]);
        $project = Project::create(['site_id' => $receipt->site_id, 'company_id' => $receipt->company_id, 'project_code' => 'MIXED', 'name' => 'Mixed WBS', 'construction_type' => 'mechanical']);
        $user = User::factory()->create();
        $request = PurchaseRequest::create(['site_id' => $receipt->site_id, 'company_id' => $receipt->company_id, 'requested_by_id' => $user->id, 'request_key' => 'mixed', 'request_fingerprint' => str_repeat('a', 64)]);
        foreach (['W-A', 'W-B'] as $code) {
            $wbs = WbsItem::create(['site_id' => $receipt->site_id, 'project_code' => $project->project_code, 'wbs_code' => $code, 'name' => $code, 'level' => WbsItem::LEVEL_SUBTASK]);
            $line = $request->lines()->create(['name' => 'Reducer', 'quantity' => 3, 'unit' => 'EA', 'wbs_item_id' => $wbs->id]);
            PurchaseReceiptAllocation::create(['purchase_request_line_id' => $line->id, 'material_receipt_line_id' => $receipt->lines()->first()->id, 'quantity' => 3, 'allocated_by_id' => $user->id]);
            $result = app(MaterialReceiptExpenseConnector::class)->sync($receipt);
            $expense = MobileExpense::firstOrFail();
            if ($code === 'W-A') {
                $this->assertStringContainsString('WBS 귀속 확인 필요', $result['note']);
                $this->assertNull($expense->project_id);
            } else {
                $this->assertNull($result['note']);
                $this->assertSame($project->id, $expense->project_id);
                $this->assertSame([15.0, 15.0], array_map(fn ($t) => (float) $t['amount'], $expense->ocr_data['wbs_attribution']['targets']));
            }
            $this->assertNull($expense->wbs_code);
            $this->assertSame(30.0, (float) $expense->amount);
        }
        $this->assertDatabaseCount('mobile_expenses', 1);
        $other = Project::create(['site_id' => $receipt->site_id, 'company_id' => $receipt->company_id, 'project_code' => 'OTHER-MIXED', 'name' => 'Other project', 'construction_type' => 'mechanical']);
        $wbs->update(['project_code' => $other->project_code]);
        $result = app(MaterialReceiptExpenseConnector::class)->sync($receipt);
        $this->assertStringContainsString('여러 프로젝트', $result['note']);
        $this->assertNull(MobileExpense::firstOrFail()->project_id);
    }

    public function test_foreign_procurement_amount_is_not_posted_as_dollars_or_overwritten(): void
    {
        $receipt = $this->receipt();
        $item = $this->procurement($receipt, ['currency' => 'KRW', 'amount' => 100000]);
        $warning = app(ProcurementExpenseConnector::class)->sync($item);
        $this->assertStringContainsString('환산 근거', $warning);
        $this->assertDatabaseCount('mobile_expenses', 0);
        $item->update(['currency' => 'USD', 'amount' => 50]);
        app(ProcurementExpenseConnector::class)->sync($item);
        $expense = MobileExpense::firstOrFail();
        $before = $expense->getRawOriginal();
        $item->update(['currency' => 'EUR', 'amount' => 100]);
        $this->assertStringContainsString('변경하지 않았습니다', app(ProcurementExpenseConnector::class)->sync($item));
        $this->assertSame($before, $expense->fresh()->getRawOriginal());
    }
}
