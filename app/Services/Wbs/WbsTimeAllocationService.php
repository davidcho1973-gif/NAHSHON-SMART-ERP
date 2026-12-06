<?php

namespace App\Services\Wbs;

use App\Models\MobileExpense;
use App\Models\PayrollTimesheet;
use App\Models\Payslip;
use App\Models\Site;
use App\Models\User;
use App\Models\WbsItem;
use App\Models\WbsLaborAllocation;
use App\Support\AccessPolicy;
use App\Support\AiInformationAccess;
use App\Support\JobAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Approved time -> reviewed attribution -> canonical payroll -> existing finance entry. */
class WbsTimeAllocationService
{
    public function canAccess(?User $actor): bool
    {
        if (! $actor || $actor->account_status !== 'active') {
            return false;
        }

        return $this->canMoney($actor) || (JobAccess::managed($actor) ? JobAccess::can($actor, 'progress', 'edit') : AccessPolicy::canManageSite($actor));
    }

    public function canMoney(User $actor, string $action = 'view'): bool
    {
        return $actor->account_status === 'active' && (JobAccess::managed($actor)
            ? JobAccess::can($actor, 'payroll', $action)
            : in_array($actor->access_role, AccessPolicy::MONEY_ROLES, true));
    }

    public function authorize(User $actor, ?PayrollTimesheet $sheet = null, bool $approve = false): void
    {
        abort_unless($actor->account_status === 'active', 403);
        $time = JobAccess::managed($actor) ? JobAccess::can($actor, 'progress', 'edit') : AccessPolicy::canManageSite($actor);
        abort_unless($approve ? $this->canMoney($actor, 'approve') : ($time || $this->canMoney($actor)), 403);
        if ($sheet) {
            $site = Site::find($sheet->site_id);
            abort_unless($site && AiInformationAccess::canUseSite($actor, $site), 403);
            abort_unless(AccessPolicy::canSeeCompany($actor, $sheet->company_id), 403);
            if ($actor->access_scope === 'company' && $actor->access_role !== 'super_admin') {
                abort_unless((int) $sheet->company_id === (int) ($actor->allowed_company_id ?: $actor->employee?->company_id), 403);
            }
            if ($actor->allowed_company_id && $actor->access_role !== 'super_admin' && $actor->access_scope !== 'all_sites') {
                abort_unless((int) $sheet->company_id === (int) $actor->allowed_company_id, 403);
            }
            if ($actor->access_scope === 'team' && $actor->access_role !== 'super_admin') {
                abort_unless((int) $sheet->team_id === (int) $actor->allowed_team_id, 403);
            }
            if ($actor->access_scope === 'self' && $actor->access_role !== 'super_admin') {
                abort_unless((int) $sheet->employee_id === (int) $actor->employee_id, 403);
            }
        }
    }

    public function saveDraft(User $actor, int $sheetId, array $input): WbsLaborAllocation
    {
        abort_unless($this->canMoney($actor, 'edit') || (JobAccess::managed($actor)
            ? JobAccess::can($actor, 'progress', 'edit') : AccessPolicy::canManageSite($actor)), 403);
        Validator::make($input, [
            'basis' => 'required|string|min:8|max:2000', 'expected_revision' => 'required|integer|min:0',
            'cost_basis' => 'nullable|in:explicit_amount,approved_time',
            'lines' => 'required|array|min:1|max:100', 'lines.*.wbs_item_id' => 'required|integer|distinct',
            'lines.*.regular_minutes' => 'required|integer|min:0', 'lines.*.overtime_minutes' => 'required|integer|min:0',
            'lines.*.amount' => 'nullable|numeric|min:0|max:999999999|decimal:0,2',
        ])->validate();

        return DB::transaction(function () use ($actor, $sheetId, $input) {
            $sheet = PayrollTimesheet::lockForUpdate()->findOrFail($sheetId);
            $this->authorize($actor, $sheet);
            $this->validateTime($sheet, $input['lines']);
            $revision = (int) WbsLaborAllocation::where('payroll_timesheet_id', $sheetId)->max('revision');
            abort_unless($revision === (int) $input['expected_revision'], 409, '다른 사람이 변경했습니다. 새로고침 후 다시 확인하세요.');
            // Every edit is a new immutable revision; the current approved revision remains effective until approval.
            $row = WbsLaborAllocation::create(['payroll_timesheet_id' => $sheetId, 'revision' => $revision + 1,
                'company_id' => $sheet->company_id, 'site_id' => $sheet->site_id, 'employee_id' => $sheet->employee_id,
                'basis' => $input['basis'], 'cost_basis' => $input['cost_basis'] ?? 'explicit_amount', 'created_by_id' => $actor->id, 'status' => 'draft']);
            foreach ($input['lines'] as $line) {
                if (isset($line['amount'])) {
                    abort_unless($this->canMoney($actor, 'edit'), 403);
                }
                $row->lines()->create(['wbs_item_id' => $line['wbs_item_id'], 'regular_minutes' => $line['regular_minutes'],
                    'overtime_minutes' => $line['overtime_minutes'], 'amount' => $line['amount'] ?? null]);
            }

            return $row->load('lines');
        });
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['allocation' => $message]);
    }

    private function validateTime(PayrollTimesheet $sheet, array $lines): void
    {
        if ($sheet->status !== 'approved') {
            $this->fail('승인된 근무시간만 배분할 수 있습니다.');
        }
        if ((int) $sheet->regular_minutes + (int) $sheet->overtime_minutes !== (int) $sheet->payable_minutes) {
            $this->fail('정규·초과시간과 지급시간이 다릅니다. 근태를 먼저 정정하세요.');
        }
        // Multiple canonical rows for one person/day/site need upstream correction, not multiple hour budgets.
        if (PayrollTimesheet::where('employee_id', $sheet->employee_id)->whereDate('work_date', $sheet->work_date)
            ->where('site_id', $sheet->site_id)->where('status', 'approved')->whereKeyNot($sheet->id)->exists()) {
            $this->fail('같은 직원·현장·날짜의 승인 근태가 중복됩니다. 근태 정정이 필요합니다.');
        }
        foreach (['regular_minutes', 'overtime_minutes'] as $type) {
            if (array_sum(array_column($lines, $type)) > (int) $sheet->$type) {
                $this->fail('배분시간이 승인 근무시간을 초과합니다. REG/OT 각각 확인하세요.');
            }
        }
        foreach ($lines as $line) {
            $wbs = WbsItem::find($line['wbs_item_id']);
            if (! $wbs || (int) $wbs->site_id !== (int) $sheet->site_id || $wbs->level !== WbsItem::LEVEL_SUBTASK
                || ($wbs->company_id && $sheet->company_id && (int) $wbs->company_id !== (int) $sheet->company_id)) {
                $this->fail('근무 현장·회사에 속한 세부 공정을 선택하세요.');
            }
            if ((int) $line['regular_minutes'] + (int) $line['overtime_minutes'] <= 0) {
                $this->fail('공정별 실제 근무시간을 입력하세요.');
            }
        }
    }

    public function payroll(PayrollTimesheet $sheet): ?Payslip
    {
        // Internal canonical reconciliation after the timesheet authorization. A caller's narrower
        // site view must not hide another date/site and manufacture spare payroll budget.
        $rows = Payslip::withoutGlobalScopes()->with(['run' => fn ($q) => $q->withoutGlobalScopes(), 'lines' => fn ($q) => $q->withoutGlobalScopes()])->where('employee_id', $sheet->employee_id)
            ->where('company_id', $sheet->company_id)
            ->whereHas('run', fn ($q) => $q->withoutGlobalScopes()->whereIn('status', ['approved', 'paid'])
                ->whereDate('period_start', '<=', $sheet->work_date)->whereDate('period_end', '>=', $sheet->work_date))->get();

        return $rows->count() === 1 ? $rows->first() : null;
    }

    private function snapshot(PayrollTimesheet $sheet, Payslip $slip, WbsLaborAllocation $allocation): array
    {
        return ['timesheet' => $sheet->only(['id', 'employee_id', 'company_id', 'site_id', 'work_date', 'regular_minutes', 'overtime_minutes', 'payable_minutes', 'status']),
            'payroll' => $slip->only(['id', 'payroll_run_id', 'employee_id', 'company_id', 'snap_pay_type', 'gross_pay', 'currency']),
            // approved -> paid is not a cost correction; loss of canonical approval still invalidates below.
            'period' => [$slip->run->period_start->toDateString(), $slip->run->period_end->toDateString()],
            'lines' => $slip->lines->sortBy('id')->map(fn ($l) => $l->only(['id', 'site_id', 'project_id', 'hour_type', 'hours', 'rate_applied', 'amount']))->values()->all(),
            'wbs_scope' => WbsItem::withoutGlobalScopes()->whereIn('id', $allocation->lines->pluck('wbs_item_id'))->orderBy('id')->get(['id', 'site_id', 'company_id', 'project_id', 'project_code', 'level'])->toArray(),
            'period_time' => PayrollTimesheet::withoutGlobalScopes()->where('employee_id', $sheet->employee_id)->where('company_id', $sheet->company_id)
                ->whereBetween('work_date', [$slip->run->period_start->toDateString(), $slip->run->period_end->toDateString()])->orderBy('id')
                ->get(['id', 'site_id', 'status', 'regular_minutes', 'overtime_minutes', 'payable_minutes'])->toArray()];
    }

    public function isCurrent(WbsLaborAllocation $allocation): bool
    {
        $sheet = $allocation->timesheet;
        $slip = $this->payroll($sheet);
        $wbsValid = $allocation->lines->every(fn ($line) => ($wbs = WbsItem::find($line->wbs_item_id))
            && (int) $wbs->site_id === (int) $sheet->site_id && $wbs->level === WbsItem::LEVEL_SUBTASK
            && (! $wbs->company_id || ! $sheet->company_id || (int) $wbs->company_id === (int) $sheet->company_id));

        return $allocation->status === 'approved' && $sheet->status === 'approved' && $slip && $wbsValid
            && (int) $slip->id === (int) $allocation->payslip_id
            && hash_equals((string) $allocation->source_hash, hash('sha256', json_encode($this->snapshot($sheet, $slip, $allocation))));
    }

    public function approve(User $actor, int $id): WbsLaborAllocation
    {
        return DB::transaction(function () use ($actor, $id) {
            $allocation = WbsLaborAllocation::with('lines')->findOrFail($id);
            $sheet = PayrollTimesheet::lockForUpdate()->findOrFail($allocation->payroll_timesheet_id);
            $this->authorize($actor, $sheet, true);
            if ($allocation->status === 'approved' && $this->isCurrent($allocation)) {
                return $allocation;
            }
            abort_unless($allocation->status === 'draft', 409, '새 정정 초안을 작성하세요.');
            abort_unless((int) WbsLaborAllocation::where('payroll_timesheet_id', $sheet->id)->max('revision') === (int) $allocation->revision, 409, '최신 초안만 승인할 수 있습니다.');
            $lines = $allocation->lines->toArray();
            $this->validateTime($sheet, $lines);
            $slip = $this->payroll($sheet);
            if (! $slip) {
                $this->fail('직원·기간·회사에 맞는 확정 급여가 한 건이어야 합니다.');
            }
            if ($slip->currency !== 'USD') {
                $this->fail('공정 원가의 기준 통화 USD와 급여 통화를 확인하세요. 근거 없는 외화 환산은 하지 않습니다.');
            }
            // Serialize every allocation against the same canonical payslip budget (including other dates).
            $lockedSlipId = $slip->id;
            Payslip::withoutGlobalScopes()->whereKey($slip->id)->lockForUpdate()->firstOrFail();
            $slip = $this->payroll($sheet);
            if (! $slip || $slip->id !== $lockedSlipId) {
                $this->fail('급여 상태가 변경되었습니다. 다시 확인하세요.');
            }
            $others = WbsLaborAllocation::withoutGlobalScopes()->with(['lines' => fn ($q) => $q->withoutGlobalScopes(), 'timesheet' => fn ($q) => $q->withoutGlobalScopes()])->where('payslip_id', $slip->id)->where('status', 'approved')
                ->where('payroll_timesheet_id', '!=', $sheet->id)->get();
            // Stale sibling amounts remain reserved until corrected; they never count as verified WBS cost.
            $total = 0;
            foreach ($allocation->lines as $line) {
                if ($slip->snap_pay_type === 'hourly') {
                    $amount = 0;
                    foreach (['REG' => $line->regular_minutes, 'OT' => $line->overtime_minutes] as $type => $minutes) {
                        if (! $minutes) {
                            continue;
                        }
                        $match = $slip->lines->where('site_id', $sheet->site_id)->where('hour_type', $type);
                        if ($match->count() !== 1) {
                            $this->fail('현장별 REG/OT 확정 급여 단가가 유일하지 않습니다.');
                        }
                        $payLine = $match->first();
                        $key = $type === 'REG' ? 'regular_minutes' : 'overtime_minutes';
                        $used = $others->filter(fn ($a) => (int) $a->timesheet->site_id === (int) $sheet->site_id)->sum(fn ($a) => $a->lines->sum($key));
                        if ($used + $allocation->lines->sum($key) > round((float) $payLine->hours * 60)) {
                            $this->fail('배분 합계가 확정 급여의 REG/OT 시간을 초과합니다.');
                        }
                        $amount += $minutes / 60 * (float) $payLine->rate_applied;
                    }
                    $line->amount = round($amount, 2);
                } elseif (in_array($slip->snap_pay_type, ['daily', 'salary'], true)) {
                    if ($allocation->cost_basis === 'approved_time') {
                        $period = PayrollTimesheet::withoutGlobalScopes()->where('employee_id', $sheet->employee_id)->where('company_id', $sheet->company_id)
                            ->whereBetween('work_date', [$slip->run->period_start->toDateString(), $slip->run->period_end->toDateString()])->get();
                        if ($period->contains(fn ($s) => $s->status !== 'approved') || $period->sum('payable_minutes') <= 0) {
                            $this->fail('기간의 모든 근무시간을 승인한 뒤 시간 비중 배분을 검토하세요.');
                        }
                        // Explicitly chosen allocation of the fixed amount; not a manufactured hourly wage.
                        $line->amount = floor((float) $slip->gross_pay * 100 * ($line->regular_minutes + $line->overtime_minutes) / $period->sum('payable_minutes')) / 100;
                    }
                    if ($line->amount === null) {
                        $this->fail('일당·연봉은 확정 급여 총액에서 배분할 명시적 금액과 근거가 필요합니다. 자동 시급 환산하지 않습니다.');
                    }
                } else {
                    $this->fail('급여 유형의 배분 기준을 확인하세요.');
                }
                $total += (int) round((float) $line->amount * 100);
                $line->save();
            }
            $usedCents = $others->sum(fn ($a) => $a->lines->sum(fn ($l) => (int) round((float) $l->amount * 100)));
            if ($usedCents + $total > (int) round((float) $slip->gross_pay * 100)) {
                $this->fail('공정 배분 금액 합계가 확정 급여 총액을 초과합니다.');
            }
            WbsLaborAllocation::where('payroll_timesheet_id', $sheet->id)->where('status', 'approved')->update(['status' => 'superseded']);
            $snapshot = $this->snapshot($sheet, $slip, $allocation);
            $allocation->update(['status' => 'approved', 'payslip_id' => $slip->id, 'source_snapshot' => $snapshot,
                'source_hash' => hash('sha256', json_encode($snapshot)), 'approved_by_id' => $actor->id, 'approved_at' => now()]);

            return $allocation->fresh('lines');
        });
    }

    public function present(User $actor, PayrollTimesheet $sheet): array
    {
        $this->authorize($actor, $sheet);
        $money = $this->canMoney($actor);
        $all = WbsLaborAllocation::with(['lines.wbsItem'])->where('payroll_timesheet_id', $sheet->id)->orderByDesc('revision')->get();
        $approved = $all->firstWhere('status', 'approved');
        $current = $approved && $this->isCurrent($approved);
        $reg = $current ? (int) $approved->lines->sum('regular_minutes') : 0;
        $ot = $current ? (int) $approved->lines->sum('overtime_minutes') : 0;
        $slip = $this->payroll($sheet);
        $used = $slip ? WbsLaborAllocation::withoutGlobalScopes()->with(['lines' => fn ($q) => $q->withoutGlobalScopes()])->where('payslip_id', $slip->id)->where('status', 'approved')->get()->sum(fn ($a) => $a->lines->sum('amount')) : 0;
        $costUnallocated = $slip && in_array($slip->snap_pay_type, ['daily', 'salary'], true) && round((float) $slip->gross_pay - $used, 2) !== 0.0;
        $row = ['timesheet_id' => $sheet->id, 'employee_name' => $sheet->employee?->name, 'date' => $sheet->work_date->toDateString(),
            'site_id' => $sheet->site_id, 'regular_minutes' => $sheet->regular_minutes, 'overtime_minutes' => $sheet->overtime_minutes,
            'status' => $sheet->status, 'latest_revision' => $all->first()?->revision ?? 0,
            'allocation_status' => $approved && ! $current ? 'stale' : (($reg + $ot) < $sheet->payable_minutes ? 'unallocated' : ($costUnallocated ? 'cost_unallocated' : 'allocated')),
            'remaining_regular_minutes' => max(0, $sheet->regular_minutes - $reg), 'remaining_overtime_minutes' => max(0, $sheet->overtime_minutes - $ot),
            'revisions' => $all->map(fn ($a) => ['id' => $a->id, 'revision' => $a->revision, 'status' => $a->status,
                'basis' => $money ? $a->basis : null, 'cost_basis' => $a->cost_basis, 'created_by_id' => $a->created_by_id, 'approved_by_id' => $a->approved_by_id, 'approved_at' => $a->approved_at?->toIso8601String(),
                'lines' => $a->lines->map(fn ($l) => array_filter(['wbs_item_id' => $l->wbs_item_id, 'wbs_name' => $l->wbsItem?->name,
                    'regular_minutes' => $l->regular_minutes, 'overtime_minutes' => $l->overtime_minutes, 'amount' => $money ? $l->amount : null], fn ($v, $k) => $money || $k !== 'amount', ARRAY_FILTER_USE_BOTH))->all()])->all()];
        if ($money) {
            $row['payroll'] = $slip ? ['id' => $slip->id, 'run_id' => $slip->payroll_run_id, 'pay_type' => $slip->snap_pay_type,
                'gross_pay' => $slip->gross_pay, 'currency' => $slip->currency, 'status' => $slip->run->status,
                'allocated_amount' => round($used, 2), 'unallocated_amount' => round((float) $slip->gross_pay - $used, 2),
                'rates' => $slip->lines->where('site_id', $sheet->site_id)->map(fn ($l) => ['type' => $l->hour_type, 'rate' => $l->rate_applied, 'hours' => $l->hours])->values()->all(),
                'expenses' => MobileExpense::where('payroll_run_id', $slip->payroll_run_id)->where('site_id', $sheet->site_id)
                    ->where('company_id', $sheet->company_id)->where('payment_type', '!=', 'personal')
                    ->get(['id', 'accounting_account', 'amount', 'status'])->toArray()] : null;
        }

        return $row;
    }

    public function followupState(User $actor, int $timesheetId): array
    {
        $sheet = PayrollTimesheet::findOrFail($timesheetId);
        $row = $this->present($actor, $sheet);
        $complete = $sheet->status === 'approved' && $row['allocation_status'] === 'allocated';
        $cancelled = $sheet->status === 'rejected' && ! WbsLaborAllocation::where('payroll_timesheet_id', $sheet->id)->where('status', 'approved')->exists();

        return ['company_id' => $sheet->company_id, 'site_id' => $sheet->site_id, 'owner_id' => $sheet->approved_by_id,
            'title' => '공정 근무시간 배분 확인 #'.$sheet->id, 'stage' => $cancelled ? 'cancelled' : $row['allocation_status'],
            'next_action' => $cancelled ? '반려된 근태 · 배분 대상 아님' : ($complete ? '확정 배분 유지' : ($row['allocation_status'] === 'stale' ? '정정된 근태·급여 근거를 다시 검토하세요.' : '실제 공정별 근무시간을 배분하고 담당자 승인을 받으세요.')),
            'complete' => $complete, 'cancelled' => $cancelled, 'fingerprint' => hash('sha256', json_encode([$row['allocation_status'], $row['latest_revision'], $row['remaining_regular_minutes'], $row['remaining_overtime_minutes'], $sheet->status])),
            'source_url' => '/attendance-app/labor-allocations?site_id='.$sheet->site_id.'&date='.$row['date'], 'due_at' => null];
    }

    public function followupCandidates(User $actor, int $siteId, int $afterId, int $limit = 50): array
    {
        $this->authorize($actor);
        abort_unless(AiInformationAccess::canUseSite($actor, Site::findOrFail($siteId)), 403);

        $query = PayrollTimesheet::where('site_id', $siteId)->where('status', 'approved')->where('id', '>', $afterId);
        // Apply the same legacy actor boundary before LIMIT. Post-filtering an unauthorized
        // first page would return no cursor and permanently starve later authorized records.
        AccessPolicy::applyCompanyLock($query, $actor);
        if ($actor->access_role !== 'super_admin') {
            if ($actor->access_scope === 'company') {
                $query->where('company_id', $actor->allowed_company_id ?: $actor->employee?->company_id ?: 0);
            }
            if ($actor->allowed_company_id && $actor->access_scope !== 'all_sites') {
                $query->where('company_id', $actor->allowed_company_id);
            }
            if ($actor->access_scope === 'team') {
                $query->where('team_id', $actor->allowed_team_id ?: 0);
            }
            if ($actor->access_scope === 'self') {
                $query->where('employee_id', $actor->employee_id ?: 0);
            }
        }

        return $query->orderBy('id')->limit(max(1, min(100, $limit)))->get()
            ->filter(function ($sheet) use ($actor) {
                try {
                    $this->authorize($actor, $sheet);

                    return true;
                } catch (HttpException $e) {
                    if ($e->getStatusCode() !== 403) {
                        throw $e;
                    }

                    return false;
                }
            })->pluck('id')->all();
    }

    /** Root follow-up integration: scoped, non-monetary unresolved facts; never creates reminders/payments here. */
    public function issuesFor(User $actor, int $siteId): array
    {
        $this->authorize($actor);
        $site = Site::findOrFail($siteId);
        abort_unless(AiInformationAccess::canUseSite($actor, $site), 403);

        return PayrollTimesheet::where('site_id', $siteId)->where('status', 'approved')->get()->map(function ($sheet) use ($actor) {
            try {
                $r = $this->present($actor, $sheet);
            } catch (HttpException $e) {
                return null;
            }

            return $r['allocation_status'] === 'allocated' ? null : ['timesheet_id' => $sheet->id, 'employee_id' => $sheet->employee_id,
                'work_date' => $r['date'], 'status' => $r['allocation_status'], 'remaining_regular_minutes' => $r['remaining_regular_minutes'],
                'remaining_overtime_minutes' => $r['remaining_overtime_minutes'], 'url' => '/attendance-app/labor-allocations?site_id='.$siteId.'&date='.$r['date']];
        })->filter()->values()->all();
    }
}
