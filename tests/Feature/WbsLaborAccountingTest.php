<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeePayrollProfile;
use App\Models\PayrollRun;
use App\Models\PayrollTimesheet;
use App\Models\SafetyWorkItem;
use App\Models\SafetyWorkSignature;
use App\Models\Site;
use App\Models\WbsItem;
use App\Services\Wbs\WbsLaborService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WbsLaborAccountingTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $site = Site::create(['code' => 'LAB-AUDIT', 'name' => 'Labor audit', 'status' => 'active']);
        $e = Employee::create(['name' => 'Synthetic worker', 'employee_number' => 'LAB-AUDIT-1', 'site_id' => $site->id]);
        EmployeePayrollProfile::updateOrCreate(['employee_id' => $e->id], ['pay_type' => 'hourly', 'base_rate' => 25, 'overtime_multiplier' => 1.5]);
        $ts = PayrollTimesheet::create(['employee_id' => $e->id, 'site_id' => $site->id, 'work_date' => '2026-12-01', 'regular_minutes' => 480, 'overtime_minutes' => 120, 'payable_minutes' => 600, 'status' => 'approved', 'source' => 'attendance_logs']);
        $card = $this->card($e, 'A');

        return [$e, $ts, $card];
    }

    private function card(Employee $e, string $suffix): SafetyWorkItem
    {
        WbsItem::create(['project_code' => 'LAB-AUDIT', 'level' => 'subtask', 'wbs_code' => 'LAB-AUDIT-'.$suffix, 'name' => $suffix, 'manhours' => 10]);
        $card = SafetyWorkItem::create(['work_code' => 'LAB-AUDIT-'.$suffix, 'wbs_code' => 'LAB-AUDIT-'.$suffix, 'title' => $suffix, 'work_date' => '2026-12-01']);
        SafetyWorkSignature::create(['safety_work_item_id' => $card->id, 'employee_id' => $e->id, 'name' => $e->name, 'signed' => true, 'signed_at' => now()]);

        return $card;
    }

    private function payroll(Employee $e, PayrollTimesheet $ts, string $status = 'approved')
    {
        $run = PayrollRun::create(['code' => 'LAB-AUDIT-'.PayrollRun::count(), 'period_start' => '2026-12-01', 'period_end' => '2026-12-14', 'status' => $status, 'site_scope' => 'ALL']);
        $slip = $run->payslips()->create(['employee_id' => $e->id, 'snap_pay_type' => 'hourly', 'snap_base_rate' => 25, 'regular_hours' => 8, 'overtime_hours' => 2, 'gross_pay' => 275, 'status' => $status]);
        $slip->lines()->create(['site_id' => $ts->site_id, 'hour_type' => 'REG', 'hours' => 8, 'rate_applied' => 25, 'amount' => 200]);
        $slip->lines()->create(['site_id' => $ts->site_id, 'hour_type' => 'OT', 'hours' => 2, 'rate_applied' => 37.5, 'amount' => 75]);

        return $slip;
    }

    public function test_multiple_signed_tasks_do_not_duplicate_the_employee_day_or_invent_allocation(): void
    {
        [$e,$ts] = $this->fixture();
        $this->payroll($e, $ts);
        $this->card($e, 'B');
        foreach (['A', 'B'] as $suffix) {
            $labor = app(WbsLaborService::class)->laborFor('LAB-AUDIT-'.$suffix);
            $this->assertNull($labor['actualHours']);
            $this->assertNull($labor['actualLaborCost']);
            $this->assertSame('unallocated', $labor['days'][0]['people'][0]['allocationStatus']);
            $this->assertSame(10.0, $labor['days'][0]['people'][0]['dailyPayableHours']);
        }
        $this->assertNull(app(WbsLaborService::class)->actualLaborCostFor('LAB-AUDIT'));
        $this->assertSame(600, $ts->fresh()->payable_minutes);
    }

    public function test_confirmed_payroll_ot_snapshot_preserves_historical_cost_when_profile_changes(): void
    {
        [$e,$ts] = $this->fixture();
        $this->payroll($e, $ts);
        $svc = app(WbsLaborService::class);
        $this->assertSame(275.0, $svc->laborFor('LAB-AUDIT-A')['actualLaborCost']);
        EmployeePayrollProfile::where('employee_id', $e->id)->update(['base_rate' => 30, 'overtime_multiplier' => 2]);
        $this->assertSame(275.0, $svc->laborFor('LAB-AUDIT-A')['actualLaborCost']);
        $this->assertSame(10.0, $svc->laborFor('LAB-AUDIT-A')['actualHours']);
    }

    public function test_missing_draft_or_ambiguous_payroll_is_unknown_not_zero_or_current_rate(): void
    {
        [$e,$ts] = $this->fixture();
        $svc = app(WbsLaborService::class);
        $this->assertNull($svc->laborFor('LAB-AUDIT-A')['actualLaborCost']);
        $draft = $this->payroll($e, $ts, 'calculated');
        $this->assertNull($svc->laborFor('LAB-AUDIT-A')['actualLaborCost']);
        $draft->run->update(['status' => 'approved']);
        $this->payroll($e, $ts);
        $this->assertNull($svc->laborFor('LAB-AUDIT-A')['actualLaborCost']);
    }

    public function test_duplicate_signature_slots_do_not_duplicate_hours_and_foreign_site_rates_are_not_used(): void
    {
        [$e,$ts,$card] = $this->fixture();
        $slip = $this->payroll($e, $ts);
        SafetyWorkSignature::create(['safety_work_item_id' => $card->id, 'employee_id' => $e->id, 'name' => $e->name, 'signed' => true, 'signed_at' => now()]);
        $labor = app(WbsLaborService::class)->laborFor('LAB-AUDIT-A');
        $this->assertSame(10.0, $labor['actualHours']);
        $this->assertSame(275.0, $labor['actualLaborCost']);
        $this->assertSame(1, $labor['days'][0]['signedCount']);
        $other = Site::create(['code' => 'LAB-OTHER', 'name' => 'Other', 'status' => 'active']);
        $slip->lines()->update(['site_id' => $other->id]);
        $this->assertNull(app(WbsLaborService::class)->laborFor('LAB-AUDIT-A')['actualLaborCost']);
    }

    public function test_daily_salary_and_unapproved_time_require_explicit_cost_allocation(): void
    {
        [$e,$ts] = $this->fixture();
        $slip = $this->payroll($e, $ts);
        foreach (['daily', 'salary'] as $payType) {
            $slip->update(['snap_pay_type' => $payType]);
            $this->assertNull(app(WbsLaborService::class)->laborFor('LAB-AUDIT-A')['actualLaborCost']);
        }
        $slip->update(['snap_pay_type' => 'hourly']);
        $ts->update(['status' => 'pending']);
        $this->assertNull(app(WbsLaborService::class)->laborFor('LAB-AUDIT-A')['actualLaborCost']);
    }
}
