<?php

namespace App\Services\Wbs;

use App\Models\MobileExpense;
use App\Models\PayrollTimesheet;
use App\Models\Project;
use App\Models\Site;
use App\Models\User;
use App\Models\WbsItem;
use App\Models\WbsLaborAllocation;
use App\Support\AiInformationAccess;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** A payroll attribution view, never another term added to the financial ledger total. */
final class WbsLaborProjectSummary
{
    public function forProject(?User $actor, Project $project): ?array
    {
        $service = app(WbsTimeAllocationService::class);
        $site = Site::find($project->site_id);
        if (! $actor || ! $service->canMoney($actor) || ! $site || ! AiInformationAccess::canUseSite($actor, $site)) {
            return null;
        }
        if ($actor->access_role !== 'super_admin' && $actor->access_scope === 'company'
            && (int) $project->company_id !== (int) ($actor->allowed_company_id ?: $actor->employee?->company_id)) {
            return null;
        }
        $ids = WbsItem::where('project_code', $project->project_code)->where('site_id', $project->site_id)
            ->where('level', WbsItem::LEVEL_SUBTASK)
            ->where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id', $project->id))->pluck('id');
        $allocations = WbsLaborAllocation::with(['lines', 'timesheet'])->where('status', 'approved')
            ->whereHas('lines', fn ($q) => $q->whereIn('wbs_item_id', $ids))->get();
        $amount = 0.0;
        $paid = 0.0;
        $stale = 0;
        $verified = 0;
        $linked = 0;
        $expenseIds = [];
        foreach ($allocations as $allocation) {
            try {
                $service->authorize($actor, $allocation->timesheet);
            } catch (HttpException $e) {
                if ($e->getStatusCode() !== 403) {
                    throw $e;
                }

                continue;
            }
            if (! $service->isCurrent($allocation)) {
                $stale++;

                continue;
            }
            $value = round((float) $allocation->lines->whereIn('wbs_item_id', $ids)->sum('amount'), 2);
            $amount += $value;
            $verified++;
            $slip = $service->payroll($allocation->timesheet);
            if ($slip->run->status === 'paid') {
                $paid += $value;
            }
            $expenses = MobileExpense::where('payroll_run_id', $slip->payroll_run_id)
                ->where('site_id', $allocation->timesheet->site_id)->where('company_id', $allocation->timesheet->company_id)
                ->where('payment_type', '!=', 'personal')->whereIn('status', ['approved', 'paid'])
                ->where(fn ($q) => $q->where('accounting_account', 'like', '5101%')->orWhere('accounting_account', 'like', '6101%'))->pluck('id');
            if ($expenses->isNotEmpty()) {
                $linked++;
                $expenseIds = array_merge($expenseIds, $expenses->all());
            }
        }
        // Unassigned time has no defensible project ID. Report it explicitly as a site-wide
        // warning, never invent a share of its money for this project.
        $unallocated = 0;
        $siteStale = 0;
        foreach (PayrollTimesheet::where('site_id', $site->id)->where('status', 'approved')->get() as $sheet) {
            try {
                $state = $service->present($actor, $sheet);
            } catch (HttpException $e) {
                if ($e->getStatusCode() !== 403) {
                    throw $e;
                }

                continue;
            }
            if ($state['allocation_status'] === 'stale') {
                $siteStale++;
            } elseif ($state['allocation_status'] !== 'allocated') {
                $unallocated++;
            }
        }

        return ['amount' => round($amount, 2), 'currency' => 'USD', 'verified_allocation_count' => $verified,
            'stale_allocation_count' => $stale, 'site_unallocated_timesheet_count' => $unallocated,
            'site_stale_timesheet_count' => $siteStale, 'complete' => $stale === 0 && $unallocated === 0 && $siteStale === 0,
            'payroll_marked_paid_amount' => round($paid, 2), 'payroll_approved_unpaid_amount' => round($amount - $paid, 2),
            'ledger_linked_allocation_count' => $linked, 'ledger_unlinked_allocation_count' => $verified - $linked,
            'ledger_expense_ids' => array_values(array_unique($expenseIds)),
            'note' => '검증된 gross 급여의 공정별 귀속입니다. 재무 원장 실적에 더하지 마세요. 지급 표시는 급여 원장 상태이며 은행 지급 확인이 아닙니다.',
            'unallocated_note' => '미배분·정정 경고는 이 현장에서 조회 가능한 근태 기준입니다. 어느 프로젝트의 원가인지 추정하지 않습니다.'];
    }
}
