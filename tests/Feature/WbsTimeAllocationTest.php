<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\MobileExpense;
use App\Models\PayrollRun;
use App\Models\PayrollTimesheet;
use App\Models\Project;
use App\Models\Site;
use App\Models\User;
use App\Models\WbsItem;
use App\Services\Payroll\PayrollExpenseConnector;
use App\Services\Wbs\WbsLaborService;
use App\Services\Wbs\WbsService;
use App\Services\Wbs\WbsTimeAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WbsTimeAllocationTest extends TestCase
{
    use RefreshDatabase;

    private function sample(string $type = 'hourly'): array
    {
        $company = Company::create(['code' => 'ALLOC', 'name' => 'Synthetic company', 'status' => 'active']);
        $site = Site::create(['company_id' => $company->id, 'code' => 'ALLOC', 'name' => 'Synthetic site', 'status' => 'active']);
        $actor = User::factory()->create(['access_role' => 'payroll', 'account_status' => 'active', 'access_scope' => 'company', 'allowed_company_id' => $company->id]);
        $employee = Employee::create(['name' => 'Sample employee', 'company_id' => $company->id, 'site_id' => $site->id]);
        $sheet = PayrollTimesheet::create(['employee_id' => $employee->id, 'company_id' => $company->id, 'site_id' => $site->id, 'work_date' => '2026-12-01', 'status' => 'approved', 'regular_minutes' => 480, 'overtime_minutes' => 120, 'payable_minutes' => 600]);
        $a = WbsItem::create(['company_id' => $company->id, 'site_id' => $site->id, 'project_code' => 'ALLOC', 'wbs_code' => 'ALLOC-A', 'name' => 'Pipe', 'level' => 'subtask']);
        $b = WbsItem::create(['company_id' => $company->id, 'site_id' => $site->id, 'project_code' => 'ALLOC', 'wbs_code' => 'ALLOC-B', 'name' => 'Weld', 'level' => 'subtask']);
        $run = PayrollRun::create(['code' => 'ALLOC', 'period_start' => '2026-12-01', 'period_end' => '2026-12-14', 'status' => 'approved']);
        $slip = $run->payslips()->create(['employee_id' => $employee->id, 'company_id' => $company->id, 'snap_pay_type' => $type, 'snap_base_rate' => 25, 'gross_pay' => 275, 'currency' => 'USD']);
        $slip->lines()->create(['site_id' => $site->id, 'hour_type' => 'REG', 'hours' => 8, 'rate_applied' => 25, 'amount' => 200]);
        $slip->lines()->create(['site_id' => $site->id, 'hour_type' => 'OT', 'hours' => 2, 'rate_applied' => 37.5, 'amount' => 75]);
        $this->actingAsPersonalAppUser($actor);

        return [$actor, $sheet, $a, $b, $slip];
    }

    private function draft($sheet, $a, $b, array $extra = [])
    {
        return $this->postJson('/labor-allocations/'.$sheet->id.'/draft', array_replace(['expected_revision' => 0, 'basis' => '작업일보와 현장 담당자가 확인한 실제 작업시간', 'lines' => [
            ['wbs_item_id' => $a->id, 'regular_minutes' => 300, 'overtime_minutes' => 0],
            ['wbs_item_id' => $b->id, 'regular_minutes' => 180, 'overtime_minutes' => 120],
        ]], $extra));
    }

    public function test_actual_hours_flow_into_wbs_using_frozen_reg_ot_cost_without_new_expense(): void
    {
        [$actor,$sheet,$a,$b,$slip] = $this->sample();
        $row = $this->draft($sheet, $a, $b)->assertCreated()->json('row');
        $id = $row['revisions'][0]['id'];
        $this->postJson('/labor-allocations/'.$id.'/approve')->assertOk()->assertJsonPath('row.allocation_status', 'allocated');
        $this->postJson('/labor-allocations/'.$id.'/approve')->assertOk();
        $this->assertSame(125.0, app(WbsLaborService::class)->laborFor($a->wbs_code)['actualLaborCost']);
        $this->assertSame(150.0, app(WbsLaborService::class)->laborFor($b->wbs_code)['actualLaborCost']);
        $this->assertSame(275.0, app(WbsLaborService::class)->actualLaborCostFor('ALLOC'));
        $this->assertDatabaseCount('mobile_expenses', 0);
        $this->assertTrue(app(WbsTimeAllocationService::class)->followupState($actor, $sheet->id)['complete']);
        $slip->lines()->where('hour_type', 'REG')->update(['rate_applied' => 30, 'amount' => 240]);
        $this->assertFalse(app(WbsTimeAllocationService::class)->followupState($actor, $sheet->id)['complete']);
        $this->assertNull(app(WbsLaborService::class)->laborFor($a->wbs_code)['actualLaborCost']);
    }

    public function test_daily_and_salary_explicit_amounts_and_time_share_require_review_and_respect_gross(): void
    {
        [$actor,$sheet,$a,$b,$slip] = $this->sample('salary');
        $row = $this->draft($sheet, $a, $b)->assertCreated()->json('row');
        $this->postJson('/labor-allocations/'.$row['revisions'][0]['id'].'/approve')->assertUnprocessable();
        $row = $this->draft($sheet, $a, $b, ['expected_revision' => 1, 'cost_basis' => 'approved_time'])->assertCreated()->json('row');
        $this->postJson('/labor-allocations/'.$row['revisions'][0]['id'].'/approve')->assertOk();
        $this->assertSame(137.5, app(WbsLaborService::class)->laborFor($a->wbs_code)['actualLaborCost']);
        $this->assertSame(137.5, app(WbsLaborService::class)->laborFor($b->wbs_code)['actualLaborCost']);
        $slip->update(['snap_pay_type' => 'daily']);
        $lines = [['wbs_item_id' => $a->id, 'regular_minutes' => 300, 'overtime_minutes' => 0, 'amount' => 100], ['wbs_item_id' => $b->id, 'regular_minutes' => 180, 'overtime_minutes' => 120, 'amount' => 176]];
        $row = $this->draft($sheet, $a, $b, ['expected_revision' => 2, 'lines' => $lines])->assertCreated()->json('row');
        $this->postJson('/labor-allocations/'.$row['revisions'][0]['id'].'/approve')->assertUnprocessable();
        $lines[1]['amount'] = 175;
        $row = $this->draft($sheet, $a, $b, ['expected_revision' => 3, 'lines' => $lines])->assertCreated()->json('row');
        $this->postJson('/labor-allocations/'.$row['revisions'][0]['id'].'/approve')->assertOk();
        $this->assertSame(175.0, app(WbsLaborService::class)->laborFor($b->wbs_code)['actualLaborCost']);
        $this->assertDatabaseHas('wbs_labor_allocations', ['revision' => 2, 'status' => 'superseded']);
    }

    public function test_overallocation_cross_site_and_unapproved_time_are_rejected(): void
    {
        [$actor,$sheet,$a,$b] = $this->sample();
        $this->draft($sheet, $a, $b, ['lines' => [['wbs_item_id' => $a->id, 'regular_minutes' => 481, 'overtime_minutes' => 0]]])->assertUnprocessable();
        $b->update(['site_id' => null]);
        $this->draft($sheet, $a, $b)->assertUnprocessable();
        $sheet->update(['status' => 'pending']);
        $this->draft($sheet, $a, $a)->assertUnprocessable();
        $this->assertDatabaseCount('wbs_labor_allocations', 0);
    }

    public function test_site_time_manager_cannot_view_or_submit_salary_or_approve(): void
    {
        [$actor,$sheet,$a,$b] = $this->sample();
        $manager = User::factory()->create(['access_role' => 'site_manager', 'account_status' => 'active', 'access_scope' => 'site', 'allowed_site_id' => $sheet->site_id]);
        $this->actingAsPersonalAppUser($manager);
        $row = $this->draft($sheet, $a, $b)->assertCreated()->json('row');
        $this->assertArrayNotHasKey('payroll', $row);
        $this->assertArrayNotHasKey('amount', $row['revisions'][0]['lines'][0]);
        $this->postJson('/labor-allocations/'.$row['revisions'][0]['id'].'/approve')->assertForbidden();
        $this->draft($sheet, $a, $b, ['expected_revision' => 1, 'lines' => [['wbs_item_id' => $a->id, 'regular_minutes' => 480, 'overtime_minutes' => 120, 'amount' => 275]]])->assertForbidden();
        $manager->update(['allowed_site_id' => null]);
        $this->getJson('/labor-allocations?site_id='.$sheet->site_id)->assertForbidden();
    }

    public function test_revision_conflict_correction_and_payment_transition_keep_single_attribution(): void
    {
        [$actor,$sheet,$a,$b,$slip] = $this->sample();
        $row = $this->draft($sheet, $a, $b)->assertCreated()->json('row');
        $this->draft($sheet, $a, $b)->assertConflict();
        $this->postJson('/labor-allocations/'.$row['revisions'][0]['id'].'/approve')->assertOk();
        $slip->run->update(['status' => 'paid']);
        $this->assertTrue(app(WbsTimeAllocationService::class)->followupState($actor, $sheet->id)['complete']);
        $row = $this->draft($sheet, $a, $b, ['expected_revision' => 1, 'lines' => [['wbs_item_id' => $a->id, 'regular_minutes' => 480, 'overtime_minutes' => 120]]])->assertCreated()->json('row');
        $this->assertSame(125.0, app(WbsLaborService::class)->laborFor($a->wbs_code)['actualLaborCost']);
        $this->postJson('/labor-allocations/'.$row['revisions'][0]['id'].'/approve')->assertOk();
        $this->assertSame(275.0, app(WbsLaborService::class)->laborFor($a->wbs_code)['actualLaborCost']);
        $this->assertSame(0.0, app(WbsLaborService::class)->laborFor($b->wbs_code)['actualLaborCost']);
        $this->assertSame([$sheet->id], app(WbsTimeAllocationService::class)->followupCandidates($actor, $sheet->site_id, 0));
    }

    public function test_existing_paid_payroll_expense_is_referenced_not_duplicated(): void
    {
        [$actor,$sheet,$a,$b,$slip] = $this->sample();
        $slip->run->update(['status' => 'paid']);
        app(PayrollExpenseConnector::class)->syncExpense($slip->run);
        $before = MobileExpense::where('payroll_run_id', $slip->payroll_run_id)->get(['id', 'amount'])->toArray();
        $row = $this->draft($sheet, $a, $b)->assertCreated()->json('row');
        $response = $this->postJson('/labor-allocations/'.$row['revisions'][0]['id'].'/approve')->assertOk();
        $this->assertSame($before, MobileExpense::where('payroll_run_id', $slip->payroll_run_id)->get(['id', 'amount'])->toArray());
        $this->assertSame($before[0]['id'], $response->json('row.payroll.expenses.0.id'));
        $this->assertSame('275.00', $response->json('row.payroll.expenses.0.amount'));
    }

    public function test_fixed_pay_cannot_be_spent_again_on_another_date_and_partial_money_stays_open(): void
    {
        [$actor,$sheet,$a,$b,$slip] = $this->sample('daily');
        $second = $sheet->replicate();
        $second->work_date = '2026-12-02';
        $second->save();
        $lines = [['wbs_item_id' => $a->id, 'regular_minutes' => 480, 'overtime_minutes' => 120, 'amount' => 200]];
        $row = $this->draft($sheet, $a, $b, ['lines' => $lines])->assertCreated()->json('row');
        $this->postJson('/labor-allocations/'.$row['revisions'][0]['id'].'/approve')->assertOk()->assertJsonPath('row.allocation_status', 'cost_unallocated');
        $this->assertFalse(app(WbsTimeAllocationService::class)->followupState($actor, $sheet->id)['complete']);
        $lines[0]['amount'] = 100;
        $row = $this->draft($second, $a, $b, ['lines' => $lines])->assertCreated()->json('row');
        $this->postJson('/labor-allocations/'.$row['revisions'][0]['id'].'/approve')->assertUnprocessable();
        $lines[0]['amount'] = 75;
        $row = $this->draft($second, $a, $b, ['expected_revision' => 1, 'lines' => $lines])->assertCreated()->json('row');
        $this->postJson('/labor-allocations/'.$row['revisions'][0]['id'].'/approve')->assertOk();
        $this->assertTrue(app(WbsTimeAllocationService::class)->followupState($actor, $sheet->id)['complete']);
        $this->assertSame(275.0, app(WbsLaborService::class)->actualLaborCostFor('ALLOC'));
    }

    public function test_source_hour_correction_and_foreign_company_scope_remain_fail_closed(): void
    {
        [$actor,$sheet,$a,$b] = $this->sample();
        $row = $this->draft($sheet, $a, $b)->assertCreated()->json('row');
        $this->postJson('/labor-allocations/'.$row['revisions'][0]['id'].'/approve')->assertOk();
        $sheet->update(['regular_minutes' => 420, 'payable_minutes' => 540]);
        $state = app(WbsTimeAllocationService::class)->followupState($actor, $sheet->id);
        $this->assertSame('stale', $state['stage']);
        $this->assertFalse($state['complete']);
        $this->assertStringNotContainsString('275', json_encode($state));
        $foreign = Company::create(['code' => 'FOREIGN', 'name' => 'Foreign', 'status' => 'active']);
        $actor->update(['allowed_company_id' => $foreign->id]);
        $this->getJson('/labor-allocations?site_id='.$sheet->site_id.'&date=2026-12-01')->assertForbidden();
        $this->draft($sheet, $a, $b, ['expected_revision' => 1])->assertForbidden();
    }

    public function test_managed_job_permissions_separate_time_edit_payroll_read_and_approval(): void
    {
        [$actor,$sheet,$a,$b] = $this->sample();
        $actor->forceFill(['job_role' => 'office', 'job_site_ids' => [$sheet->site_id], 'job_permissions' => ['payroll' => ['view']]])->save();
        $this->getJson('/labor-allocations?site_id='.$sheet->site_id.'&date=2026-12-01')->assertOk()->assertJsonPath('can_approve', false);
        $this->draft($sheet, $a, $b)->assertForbidden();
        $actor->forceFill(['job_permissions' => ['progress' => ['edit']]])->save();
        $row = $this->draft($sheet, $a, $b)->assertCreated()->json('row');
        $this->assertArrayNotHasKey('payroll', $row);
        $this->postJson('/labor-allocations/'.$row['revisions'][0]['id'].'/approve')->assertForbidden();
        $actor->forceFill(['job_permissions' => ['payroll' => ['view', 'approve']]])->save();
        $this->getJson('/labor-allocations?site_id='.$sheet->site_id.'&date=2026-12-01')->assertOk()->assertJsonPath('can_approve', true);
        $this->postJson('/labor-allocations/'.$row['revisions'][0]['id'].'/approve')->assertOk();
        $actor->forceFill(['job_permissions' => ['finance' => ['view', 'approve']]])->save();
        $this->getJson('/labor-allocations?site_id='.$sheet->site_id.'&date=2026-12-01')->assertForbidden();
    }

    public function test_narrow_site_view_cannot_hide_existing_allocation_to_reuse_fixed_pay_budget(): void
    {
        [$actor,$sheet,$a,$b,$slip] = $this->sample('salary');
        $site2 = Site::create(['company_id' => $sheet->company_id, 'code' => 'ALLOC-2', 'name' => 'Second site', 'status' => 'active']);
        $b->update(['site_id' => $site2->id]);
        $second = $sheet->replicate();
        $second->site_id = $site2->id;
        $second->work_date = '2026-12-02';
        $second->save();
        $row = $this->draft($sheet, $a, $b, ['lines' => [['wbs_item_id' => $a->id, 'regular_minutes' => 480, 'overtime_minutes' => 120, 'amount' => 200]]])->assertCreated()->json('row');
        $this->postJson('/labor-allocations/'.$row['revisions'][0]['id'].'/approve')->assertOk();
        $sheet->employee->update(['site_id' => $site2->id]);
        $actor->forceFill(['job_role' => 'office', 'job_site_ids' => [$site2->id], 'job_permissions' => ['payroll' => ['view', 'edit', 'approve']]])->save();
        $row = $this->draft($second, $a, $b, ['lines' => [['wbs_item_id' => $b->id, 'regular_minutes' => 480, 'overtime_minutes' => 120, 'amount' => 100]]])->assertCreated()->json('row');
        $this->postJson('/labor-allocations/'.$row['revisions'][0]['id'].'/approve')->assertUnprocessable();
        $this->assertEquals(75.0, $this->getJson('/labor-allocations?site_id='.$site2->id.'&date=2026-12-02')->assertOk()->json('rows.0.payroll.unallocated_amount'));
    }

    public function test_candidate_limit_applies_after_legacy_self_scope_and_ignores_unapproved_time(): void
    {
        [$actor, $sheet] = $this->sample();
        $other = Employee::create(['name' => 'Other employee', 'company_id' => $sheet->company_id, 'site_id' => $sheet->site_id]);
        for ($i = 0; $i < 55; $i++) {
            $foreign = $sheet->replicate();
            $foreign->employee_id = $other->id;
            $foreign->work_date = $sheet->work_date->copy()->addDays($i);
            $foreign->save();
        }
        $visible = $sheet->replicate();
        $visible->work_date = '2026-12-02';
        $visible->save();
        $pending = $sheet->replicate();
        $pending->work_date = '2026-12-03';
        $pending->status = 'pending';
        $pending->save();
        $rejected = $sheet->replicate();
        $rejected->work_date = '2026-12-04';
        $rejected->status = 'rejected';
        $rejected->save();
        $actor->update(['access_scope' => 'self', 'employee_id' => $sheet->employee_id, 'allowed_site_id' => $sheet->site_id]);
        $service = app(WbsTimeAllocationService::class);
        $this->assertSame([$visible->id], $service->followupCandidates($actor, $sheet->site_id, $sheet->id, 50));
        $this->assertSame([], $service->followupCandidates($actor, $sheet->site_id, $visible->id, 50));
        $this->assertTrue($service->followupState($actor, $rejected->id)['cancelled']);
    }

    public function test_project_payroll_breakdown_exposes_125_and_150_without_adding_to_ledger_actual(): void
    {
        [$actor,$sheet,$a,$b,$slip] = $this->sample();
        $p1 = Project::create(['project_code' => 'ALLOC', 'name' => 'Project A', 'construction_type' => '신축', 'company_id' => $sheet->company_id, 'site_id' => $sheet->site_id]);
        $p2 = Project::create(['project_code' => 'ALLOC-B', 'name' => 'Project B', 'construction_type' => '신축', 'company_id' => $sheet->company_id, 'site_id' => $sheet->site_id]);
        $a->update(['project_id' => $p1->id]);
        $b->update(['project_id' => $p2->id, 'project_code' => $p2->project_code]);
        $row = $this->draft($sheet, $a, $b)->assertCreated()->json('row');
        $this->postJson('/labor-allocations/'.$row['revisions'][0]['id'].'/approve')->assertOk();
        $wbs = app(WbsService::class);
        $first = $wbs->progressSummary('ALLOC');
        $this->assertSame(0.0, ($first['cost']['actual'] ?? 0.0));
        $this->assertSame(125.0, $first['labor_attribution']['amount']);
        $this->assertSame(125.0, $first['labor_attribution']['payroll_approved_unpaid_amount']);
        $this->assertSame(1, $first['labor_attribution']['ledger_unlinked_allocation_count']);
        $this->postJson('/smart-company-api/api_getProjectProgressSummary', ['args' => ['ALLOC'], 'siteId' => (string) $sheet->site_id])
            ->assertOk()->assertJsonPath('labor_attribution.amount', 125);
        $slip->run->update(['status' => 'paid']);
        app(PayrollExpenseConnector::class)->syncExpense($slip->run);
        $this->assertNull(MobileExpense::where('payroll_run_id', $slip->payroll_run_id)->first()->project_id);
        $first = $wbs->progressSummary('ALLOC');
        $second = $wbs->progressSummary('ALLOC-B');
        $this->assertSame(0.0, ($first['cost']['actual'] ?? 0.0));
        $this->assertSame(0.0, ($second['cost']['actual'] ?? 0.0));
        $this->assertSame(125.0, $first['labor_attribution']['amount']);
        $this->assertSame(150.0, $second['labor_attribution']['amount']);
        $this->assertSame(125.0, $first['labor_attribution']['payroll_marked_paid_amount']);
        $this->assertSame(1, $first['labor_attribution']['ledger_linked_allocation_count']);
        MobileExpense::where('payroll_run_id', $slip->payroll_run_id)->update(['project_id' => $p1->id]);
        $first = $wbs->progressSummary('ALLOC');
        $this->assertSame(275.0, ($first['cost']['actual'] ?? 0.0)); // Must not become 400 by adding attribution again.
        $this->assertSame(125.0, $first['labor_attribution']['amount']);
        $slip->lines()->where('hour_type', 'REG')->update(['rate_applied' => 30, 'amount' => 240]);
        $first = $wbs->progressSummary('ALLOC');
        $this->assertSame(275.0, ($first['cost']['actual'] ?? 0.0));
        $this->assertSame(0.0, $first['labor_attribution']['amount']);
        $this->assertSame(1, $first['labor_attribution']['stale_allocation_count']);
        $this->assertFalse($first['labor_attribution']['complete']);
        $manager = User::factory()->create(['access_role' => 'site_manager', 'account_status' => 'active', 'access_scope' => 'site', 'allowed_site_id' => $sheet->site_id]);
        $this->actingAsPersonalAppUser($manager);
        $this->assertArrayNotHasKey('labor_attribution', $wbs->progressSummary('ALLOC'));
        $actor->forceFill(['job_role' => 'office', 'job_site_ids' => [$sheet->site_id], 'job_permissions' => ['finance' => ['view'], 'progress' => ['view']]])->save();
        $this->actingAsPersonalAppUser($actor);
        $this->assertArrayNotHasKey('labor_attribution', $wbs->progressSummary('ALLOC'));
        $this->postJson('/smart-company-api/api_getProjectProgressSummary', ['args' => ['ALLOC'], 'siteId' => (string) $sheet->site_id])
            ->assertOk()->assertJsonMissingPath('labor_attribution');
    }
}
