<?php

namespace Tests\Feature;

use App\Models\MobileExpense;
use App\Models\Project;
use App\Services\Wbs\WbsService;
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
}
