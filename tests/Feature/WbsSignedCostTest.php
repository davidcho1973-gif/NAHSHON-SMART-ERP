<?php

namespace Tests\Feature;

use App\Models\MobileExpense;
use App\Models\Project;
use App\Models\User;
use App\Services\Finance\ExpenseReportWorkbook;
use App\Services\Wbs\WbsService;
use App\Support\SmartCompanyData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WbsSignedCostTest extends TestCase
{
    use RefreshDatabase;

    public function test_negative_credit_and_zero_net_history_remain_visible(): void
    {
        $project = Project::create(['project_code' => 'SIGNED', 'name' => 'Synthetic return', 'construction_type' => 'mechanical']);
        $credit = MobileExpense::create(['project_id' => $project->id, 'description' => 'Supplier credit', 'amount' => -5, 'expense_date' => '2026-12-05', 'status' => 'pending', 'payment_type' => 'corporate', 'category' => 'Materials']);
        $cost = fn () => app(WbsService::class)->progressSummary('SIGNED')['cost'];
        $this->assertSame(['planned' => 0.0, 'actual' => 0.0, 'pending' => -5.0], $cost());
        $credit->update(['status' => 'approved']);
        $this->assertSame(['planned' => 0.0, 'actual' => -5.0, 'pending' => 0.0], $cost());
        MobileExpense::create(['project_id' => $project->id, 'description' => 'Corrective offset', 'amount' => 5, 'expense_date' => '2026-12-05', 'status' => 'approved', 'payment_type' => 'corporate', 'category' => 'Materials']);
        $this->assertSame(['planned' => 0.0, 'actual' => 0.0, 'pending' => 0.0], $cost());
        $this->assertSame('-5.00', $credit->fresh()->amount);
    }

    public function test_no_ledger_is_distinct_from_zero_net_and_other_project_is_excluded(): void
    {
        Project::create(['project_code' => 'EMPTY', 'name' => 'Empty', 'construction_type' => 'mechanical']);
        $other = Project::create(['project_code' => 'OTHER', 'name' => 'Other', 'construction_type' => 'mechanical']);
        MobileExpense::create(['project_id' => $other->id, 'description' => 'Other credit', 'amount' => -8, 'expense_date' => '2026-12-05', 'status' => 'approved', 'payment_type' => 'corporate', 'category' => 'Materials']);
        $this->assertNull(app(WbsService::class)->progressSummary('EMPTY')['cost']);
        $this->assertSame(-8.0, app(WbsService::class)->progressSummary('OTHER')['cost']['actual']);
    }

    public function test_finance_dashboard_and_export_preserve_signed_credit_and_pending_separation(): void
    {
        $this->actingAs(User::factory()->create(['access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active']));
        $defaults = ['expense_date' => now()->toDateString(), 'payment_type' => 'corporate', 'category' => 'Materials'];
        MobileExpense::create($defaults + ['description' => 'Original purchase', 'amount' => 50, 'status' => 'approved']);
        $credit = MobileExpense::create($defaults + ['description' => 'Supplier credit', 'amount' => -5, 'status' => 'pending']);
        $stats = SmartCompanyData::financeStats();
        $this->assertSame(50.0, $stats['totalSpend']);
        $this->assertSame(-5.0, $stats['pendingSpend']);
        $credit->update(['status' => 'approved']);
        $stats = SmartCompanyData::financeStats();
        $this->assertSame(45.0, $stats['totalSpend']);
        $this->assertSame(0.0, $stats['pendingSpend']);
        $book = app(ExpenseReportWorkbook::class)->build('ALL', ['status' => 'approved']);
        $sheet = $book->getSheetByName('비용 상세');
        $amounts = [(float) $sheet->getCell('F7')->getValue(), (float) $sheet->getCell('F8')->getValue()];
        sort($amounts);
        $this->assertSame([-5.0, 50.0], $amounts);
        $this->assertSame(45.0, array_sum($amounts));
        $book->disconnectWorksheets();
    }
}
