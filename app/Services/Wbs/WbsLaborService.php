<?php

namespace App\Services\Wbs;

use App\Models\Employee;
use App\Models\PayrollTimesheet;
use App\Models\Payslip;
use App\Models\SafetyWorkItem;
use App\Models\SafetyWorkSignature;
use App\Models\WbsItem;
use App\Models\WbsLaborAllocation;
use Illuminate\Support\Facades\Schema;

/**
 * 공정 ↔ 인원 ↔ 급여를 잇는 지점.
 *
 * 사슬:
 *   WBS SubTask ← 안전카드(work_date) ← 서명(employee_id) → 타임시트(employee_id, 같은 날)
 *
 * 안전카드가 "그날 그 작업에 누가 투입됐는가"를 알고, 타임시트가 "그 사람이 그날 몇 시간
 * 일했는가"를 안다. 여러 작업에 서명한 날은 배분 근거 없이 공정별 시간을 확정할 수 없다.
 *
 * 계획(crew_size × 공기 × 8h)과 실적(타임시트 실근무)을 대비하면 공정별 생산성이 보인다.
 */
class WbsLaborService
{
    /**
     * 서명란에 직원을 배정한다. 이름은 서명 당시 기록으로 복사해 둔다(법적 기록 보존).
     *
     * @return array<string, mixed>
     */
    public function assignEmployee(int $signatureId, ?int $employeeId): array
    {
        $sig = SafetyWorkSignature::query()->with('workItem')->find($signatureId);
        if (! $sig) {
            return ['success' => false, 'error' => '서명란을 찾을 수 없습니다.'];
        }

        // 이미 서명된 칸은 사람을 바꿀 수 없다 — 서명은 법적 기록이다.
        if ($sig->signed) {
            return ['success' => false, 'error' => '이미 서명이 완료된 칸은 배정을 변경할 수 없습니다.'];
        }

        if ($employeeId === null) {
            $sig->employee_id = null;
            $sig->name = '';
            $sig->save();

            return ['success' => true, 'signature_id' => $sig->id, 'employee_id' => null];
        }

        $employee = Employee::query()->find($employeeId);
        if (! $employee) {
            return ['success' => false, 'error' => "직원을 찾을 수 없습니다: {$employeeId}"];
        }

        $sig->employee_id = $employee->id;
        $sig->name = $this->displayName($employee);
        $sig->save();

        return [
            'success' => true,
            'signature_id' => $sig->id,
            'employee_id' => $employee->id,
            'name' => $sig->name,
        ];
    }

    /**
     * 공정 하나의 계획 대비 실투입.
     *
     * @return array<string, mixed>
     */
    public function laborFor(string $wbsCode): array
    {
        $item = WbsItem::query()->where('wbs_code', $wbsCode)->first();
        if (! $item) {
            return ['success' => false, 'error' => "WBS 항목을 찾을 수 없습니다: {$wbsCode}"];
        }

        $cards = SafetyWorkItem::query()
            ->where('wbs_code', $wbsCode)
            ->with(['signatures.employee'])
            ->orderBy('work_date')
            ->get();

        $explicit = Schema::hasTable('wbs_labor_allocations') ? WbsLaborAllocation::with(['timesheet.employee', 'lines'])
            ->whereIn('status', ['approved', 'draft'])->whereHas('lines', fn ($q) => $q->where('wbs_item_id', $item->id))->get() : collect();
        // Any explicit attribution replaces signature inference for that employee/day, including zero allocation to this task.
        $explicitSheets = Schema::hasTable('wbs_labor_allocations') ? WbsLaborAllocation::with('timesheet')
            ->whereIn('status', ['approved', 'draft'])
            ->whereHas('timesheet', fn ($q) => $q->whereIn('employee_id', $cards->flatMap(fn ($c) => $c->signatures->pluck('employee_id'))->filter()->unique())
                ->whereIn('work_date', $cards->map(fn ($c) => $c->work_date?->toDateString())->filter()->unique()))
            ->get()->pluck('timesheet')->filter() : collect();
        $ignored = $explicitSheets->map(fn ($s) => $s->employee_id.'|'.$s->work_date->toDateString())->all();
        $days = $cards->map(fn (SafetyWorkItem $card) => $this->dayLabor($card, $ignored))->all();
        foreach ($explicit->groupBy('payroll_timesheet_id') as $allocations) {
            $allocation = $allocations->firstWhere('status', 'approved') ?? $allocations->sortByDesc('revision')->first();
            // A draft targeting this WBS must not replace an approved revision targeting another WBS.
            if ($allocation->status === 'draft' && WbsLaborAllocation::where('payroll_timesheet_id', $allocation->payroll_timesheet_id)->where('status', 'approved')->exists()) {
                continue;
            }
            $sheet = $allocation->timesheet;
            $line = $allocation->lines->firstWhere('wbs_item_id', $item->id);
            $valid = app(WbsTimeAllocationService::class)->isCurrent($allocation);
            $hours = $valid ? round(($line->regular_minutes + $line->overtime_minutes) / 60, 2) : null;
            $cost = $valid ? (float) $line->amount : null;
            $person = ['employeeId' => $sheet->employee_id, 'name' => $sheet->employee?->name, 'role' => '', 'hours' => $hours,
                'timesheetStatus' => $sheet->status, 'allocationStatus' => $valid ? 'allocated' : 'unallocated',
                'allocationReason' => $valid ? null : '공수 배분 승인 또는 급여 정정 재검토 필요',
                'dailyPayableHours' => round($sheet->payable_minutes / 60, 2), 'cost' => $cost,
                'costReason' => $valid ? null : '확정 배분 근거 확인 필요', 'allocationId' => $allocation->id];
            $days[] = ['date' => $sheet->work_date->toDateString(), 'workCode' => '배분 #'.$allocation->id,
                'tbmCleared' => false, 'signedCount' => 0, 'slotCount' => 0, 'people' => [$person],
                'knownHours' => $hours ?? 0, 'hours' => $hours, 'cost' => $cost];
        }

        $hoursComplete = ! collect($days)->contains(fn ($day) => $day['hours'] === null);
        $knownHours = array_sum(array_column($days, 'knownHours'));
        $actualHours = $hoursComplete ? $knownHours : null;
        $plannedHours = (float) $item->manhours;
        // 공정 원가는 확정 급여의 현장별 REG/OT 단가를 재사용한다. 근거가 없으면 미확정이다.
        $costComplete = ! collect($days)->contains(fn ($day) => $day['cost'] === null);
        $actualCost = $costComplete ? round(array_sum(array_column($days, 'cost')), 2) : null;

        return [
            'success' => true,
            'wbs_id' => $wbsCode,
            'name' => $item->name,
            'plannedCrew' => $item->crew_size !== null ? (float) $item->crew_size : null,
            'plannedHours' => $plannedHours,
            'actualHours' => $actualHours === null ? null : round($actualHours, 1),
            'knownHours' => round($knownHours, 1),
            'hoursComplete' => $hoursComplete,
            'costComplete' => $costComplete,
            // 계획 대비 실적. 100% 초과면 예상보다 인시가 더 들어갔다는 뜻.
            'consumedPct' => $plannedHours > 0 && $actualHours !== null ? (int) round($actualHours / $plannedHours * 100) : null,
            'plannedCost' => $item->planned_cost !== null ? (float) $item->planned_cost : null,
            'actualLaborCost' => $actualCost,
            'days' => $days,
        ];
    }

    /**
     * 프로젝트 공정별 확정 노무원가 합. 미배분·미확정 항목이 있으면 전체도 미확정이다.
     */
    public function actualLaborCostFor(string $projectCode): ?float
    {
        $codes = WbsItem::query()
            ->where('project_code', $projectCode)
            ->where('level', WbsItem::LEVEL_SUBTASK)
            ->pluck('wbs_code');

        $total = 0.0;
        foreach ($codes as $code) {
            $labor = $this->laborFor((string) $code);
            if (($labor['actualLaborCost'] ?? null) === null) {
                return null;
            }
            $total += $labor['actualLaborCost'];
        }

        return round($total, 2);
    }

    /**
     * 하루치: 그날 서명한 사람들과 그들의 실근무 시간.
     *
     * @return array<string, mixed>
     */
    private function dayLabor(SafetyWorkItem $card, array $ignored = []): array
    {
        $date = $card->work_date?->toDateString();

        // A signature proves participation, not how the employee's day was split.
        // Reusing a whole-day timesheet on every signed card inflated both hours and cost.
        $signed = $card->signatures->filter(fn (SafetyWorkSignature $s) => $s->signed && $s->employee_id !== null
            && ! in_array($s->employee_id.'|'.$date, $ignored, true))->unique('employee_id');
        $timesheets = PayrollTimesheet::whereIn('employee_id', $signed->pluck('employee_id'))->whereDate('work_date', $date)->get()->groupBy('employee_id');
        $assignments = SafetyWorkSignature::query()->where('signed', true)->whereIn('employee_id', $signed->pluck('employee_id'))
            ->whereHas('workItem', fn ($q) => $q->whereDate('work_date', $date))->get()->groupBy('employee_id');
        $people = $signed->map(function (SafetyWorkSignature $signature) use ($timesheets, $assignments, $date): array {
            $sheets = $timesheets->get($signature->employee_id, collect());
            $cards = $assignments->get($signature->employee_id, collect())->pluck('safety_work_item_id')->unique();
            $reason = $sheets->count() !== 1 ? '출퇴근 기록 확인 필요' : ($cards->count() !== 1 ? '여러 작업에 참여 · 작업별 공수 배분 필요' : null);
            $sheet = $sheets->count() === 1 ? $sheets->first() : null;
            $hours = $reason === null ? round((int) $sheet->payable_minutes / 60, 2) : null;
            $cost = $reason === null ? $this->snapshotCost($sheet, $date) : ['cost' => null, 'reason' => $reason];

            return [
                'employeeId' => $signature->employee_id, 'name' => $signature->name, 'role' => $signature->role,
                'hours' => $hours, 'timesheetStatus' => $sheet?->status,
                'allocationStatus' => $reason === null ? 'allocated' : 'unallocated',
                'allocationReason' => $reason, 'dailyPayableHours' => $sheet ? round($sheet->payable_minutes / 60, 2) : null,
                'cost' => $cost['cost'], 'costReason' => $cost['reason'],
            ];
        })->values()->all();
        $knownHours = round(array_sum(array_column($people, 'hours')), 2);

        return [
            'date' => $date, 'workCode' => $card->work_code, 'tbmCleared' => $card->isTbmCleared(),
            'signedCount' => $signed->count(), 'slotCount' => $card->signatures->count(), 'people' => $people,
            'knownHours' => $knownHours,
            'hours' => collect($people)->contains(fn ($p) => $p['hours'] === null) ? null : $knownHours,
            'cost' => collect($people)->contains(fn ($p) => $p['cost'] === null) ? null : round(array_sum(array_column($people, 'cost')), 2),
        ];
    }

    /** Actual cost uses a frozen payroll snapshot, never today's editable employee rate. */
    private function snapshotCost(PayrollTimesheet $sheet, string $date): array
    {
        $unknown = fn (string $reason) => ['cost' => null, 'reason' => $reason];
        if ($sheet->status !== 'approved') {
            return $unknown('근무시간 승인 확인 필요');
        }
        $slips = Payslip::with('lines')->where('employee_id', $sheet->employee_id)
            ->whereHas('run', fn ($q) => $q->whereIn('status', ['approved', 'paid'])->whereDate('period_start', '<=', $date)->whereDate('period_end', '>=', $date))->get();
        if ($slips->count() !== 1) {
            return $unknown('확정 급여 원가 기록 확인 필요');
        }
        $slip = $slips->first();
        if ($slip->snap_pay_type !== 'hourly') {
            return $unknown('일당·연봉 급여의 작업별 원가 배분 필요');
        }
        $lines = $slip->lines->filter(fn ($line) => (int) $line->site_id === (int) $sheet->site_id);
        $cost = 0.0;
        foreach (['REG' => $sheet->regular_minutes, 'OT' => $sheet->overtime_minutes] as $type => $minutes) {
            if ((int) $minutes <= 0) {
                continue;
            }
            $matching = $lines->where('hour_type', $type);
            if ($matching->count() !== 1 || (float) $matching->first()->hours * 60 + 0.01 < (int) $minutes) {
                return $unknown('해당 현장·시간 유형의 급여 명세 확인 필요');
            }
            $cost += ((int) $minutes / 60) * (float) $matching->first()->rate_applied;
        }
        if ((int) $sheet->regular_minutes + (int) $sheet->overtime_minutes !== (int) $sheet->payable_minutes) {
            return $unknown('타임시트 지급시간과 정규·초과시간 대조 필요');
        }

        return ['cost' => round($cost, 2), 'reason' => null];
    }

    private function displayName(Employee $e): string
    {
        foreach ([$e->name, trim((string) $e->last_name.' '.(string) $e->first_name)] as $candidate) {
            if (trim((string) $candidate) !== '') {
                return trim((string) $candidate);
            }
        }

        return (string) ($e->employee_number ?? $e->badge_number ?? "EMP-{$e->id}");
    }
}
