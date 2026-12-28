<?php

namespace App\Services\Finance;

use App\Models\MobileExpense;
use App\Models\ProcurementItem;
use App\Models\User;
use App\Support\AccessPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Lock #4 — Single-Transaction Cost Deduplicator & Committed PO Balance Tracker.
 *
 * Cause:
 *  The same economic transaction frequently enters the ERP through 2-3 channels:
 *   1) Equipment rental auto-accrual (equipment:{id}:{YYYY-MM}) + corporate card receipt / vendor invoice
 *   2) Purchase order (procurement:{id}) + field delivery invoice photo (material-receipt:{id}) + email PDF (document:{id})
 *  Previously DuplicateExpenseSentry only appended a text warning, so both rows stayed in actual cost
 *  totals and open PO commitments were never reduced when partial receipts/invoices posted.
 *
 * Invariant:
 *  - Every merged transaction group has exactly ONE canonical MobileExpense row (cost_dedup_role = 'canonical').
 *  - Secondary proofs stay preserved on disk/DB with cost_dedup_role = 'supporting_evidence' and
 *    canonical_expense_id = $canonical->id, contributing $0 additional actual cost.
 *  - Open PO commitment decreases dollar-for-dollar by posted canonical costs linked to the PO.
 */
final class TransactionCostDeduplicator
{
    private const MATCH_DAY_WINDOW = 7;

    /**
     * Canonical active cost query — excludes rejected rows and supporting_evidence proofs.
     */
    public function canonicalCostQuery(int $siteId, ?int $projectId = null, array $statuses = ['pending', 'approved', 'paid']): Builder
    {
        return MobileExpense::query()
            ->canonicalCost()
            ->where('site_id', $siteId)
            ->when($projectId !== null, fn (Builder $q) => $q->where('project_id', $projectId))
            ->whereIn('status', $statuses);
    }

    /**
     * Sum canonical actual costs for a site/project without double-counting supporting proofs.
     */
    public function canonicalCostTotal(int $siteId, ?int $projectId = null, array $statuses = ['pending', 'approved', 'paid']): float
    {
        return round((float) $this->canonicalCostQuery($siteId, $projectId, $statuses)->sum('amount'), 2);
    }

    /**
     * Merge a duplicate/supporting proof expense into a single canonical expense under a PostgreSQL lock.
     *
     * Both original records and attachments are preserved for auditability, while actual cost counts
     * the canonical row once.
     *
     * @return array<string, mixed>
     */
    public function linkAsSupportingEvidence(
        int $canonicalExpenseId,
        int $supportingExpenseId,
        ?string $transactionGroupKey = null,
        ?string $note = null,
        ?User $actor = null,
    ): array {
        $actor ??= auth()->user();
        if (! $actor || ! AccessPolicy::canManageMoney($actor)) {
            return ['success' => false, 'error' => '비용 중복 병합 권한이 없습니다.'];
        }
        if ($canonicalExpenseId <= 0 || $supportingExpenseId <= 0 || $canonicalExpenseId === $supportingExpenseId) {
            return ['success' => false, 'error' => '서로 다른 두 비용 기록을 선택하세요.'];
        }

        try {
            return DB::transaction(function () use ($canonicalExpenseId, $supportingExpenseId, $transactionGroupKey, $note, $actor): array {
                // Lock in ascending primary-key order to prevent deadlocks across concurrent merges.
                $ids = [$canonicalExpenseId, $supportingExpenseId];
                sort($ids);
                $locked = MobileExpense::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                /** @var MobileExpense|null $canonical */
                $canonical = $locked->get($canonicalExpenseId);
                /** @var MobileExpense|null $supporting */
                $supporting = $locked->get($supportingExpenseId);

                if (! $canonical || ! $supporting) {
                    throw new InvalidArgumentException('병합할 비용 기록을 찾을 수 없습니다.');
                }
                if (! $actor->canAccessCompany($canonical->company_id) || ! $actor->canAccessCompany($supporting->company_id)) {
                    throw new InvalidArgumentException('접근 권한이 없는 회사의 비용 기록입니다.');
                }
                if ((int) $canonical->company_id !== (int) $supporting->company_id || (int) $canonical->site_id !== (int) $supporting->site_id) {
                    throw new InvalidArgumentException('같은 회사·같은 현장의 거래만 하나로 병합할 수 있습니다.');
                }
                if ($canonical->status === 'rejected' || $supporting->status === 'rejected') {
                    throw new InvalidArgumentException('반려된 비용은 병합 대상이 아닙니다.');
                }
                if ($canonical->cost_dedup_role === MobileExpense::DEDUP_SUPPORTING) {
                    throw new InvalidArgumentException('이미 보조 증빙으로 묶인 항목을 기준(canonical)으로 지정할 수 없습니다.');
                }
                if (MobileExpense::query()->where('canonical_expense_id', $supporting->id)->exists()) {
                    throw new InvalidArgumentException('다른 보조 증빙이 매달린 기준 항목은 보조로 내릴 수 없습니다. 방향을 반대로 선택하세요.');
                }

                $groupKey = trim((string) $transactionGroupKey);
                if ($groupKey === '') {
                    $groupKey = $canonical->transaction_group_key
                        ?: $supporting->transaction_group_key
                        ?: sprintf('TXN-S%d-%d', (int) $canonical->site_id, $canonical->id);
                }
                $groupKey = mb_substr($groupKey, 0, 120);

                // Inherit contract_change_id if only one side was already attributed to a CO.
                $coId = $canonical->contract_change_id ?: $supporting->contract_change_id;

                $canonical->forceFill([
                    'transaction_group_key' => $groupKey,
                    'cost_dedup_role' => MobileExpense::DEDUP_CANONICAL,
                    'canonical_expense_id' => null,
                    'contract_change_id' => $coId,
                ])->save();

                $supportingOcr = is_array($supporting->ocr_data) ? $supporting->ocr_data : [];
                $supportingOcr['dedup_merged_at'] = now()->toIso8601String();
                $supportingOcr['dedup_merged_by'] = $actor->id;
                if (filled($note)) {
                    $supportingOcr['dedup_note'] = mb_substr(trim((string) $note), 0, 500);
                }

                $supporting->forceFill([
                    'transaction_group_key' => $groupKey,
                    'cost_dedup_role' => MobileExpense::DEDUP_SUPPORTING,
                    'canonical_expense_id' => $canonical->id,
                    'contract_change_id' => $coId,
                    'ocr_data' => $supportingOcr,
                ])->save();

                return [
                    'success' => true,
                    'transactionGroupKey' => $groupKey,
                    'canonicalExpenseId' => $canonical->id,
                    'supportingExpenseId' => $supporting->id,
                    'effectiveAmount' => round((float) $canonical->amount, 2),
                ];
            });
        } catch (InvalidArgumentException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Detect unmerged cross-channel duplicate suspects on a site (e.g., equipment invoice + card receipt).
     *
     * @return array<int, array<string, mixed>>
     */
    public function findDuplicateSuspects(int $siteId): array
    {
        $rows = $this->canonicalCostQuery($siteId)
            ->orderBy('expense_date')
            ->orderBy('id')
            ->get(['id', 'vendor_id', 'amount', 'expense_date', 'source_ref', 'accounting_account', 'category', 'description', 'payment_type', 'ocr_data']);

        $pairs = [];
        $seen = [];
        $count = $rows->count();

        for ($i = 0; $i < $count; $i++) {
            $a = $rows[$i];
            if ((float) $a->amount <= 0 || ! $a->expense_date) {
                continue;
            }
            for ($j = $i + 1; $j < $count; $j++) {
                $b = $rows[$j];
                if ((float) $b->amount <= 0 || ! $b->expense_date) {
                    continue;
                }
                if (abs((float) $a->amount - (float) $b->amount) > 0.01) {
                    continue;
                }
                $dayDiff = abs((int) Carbon::parse($a->expense_date)->diffInDays(Carbon::parse($b->expense_date), false));
                if ($dayDiff > self::MATCH_DAY_WINDOW) {
                    continue;
                }
                if (! $this->sameEconomicChannelSuspect($a, $b)) {
                    continue;
                }
                $pairKey = $a->id.':'.$b->id;
                if (isset($seen[$pairKey])) {
                    continue;
                }
                $seen[$pairKey] = true;
                $pairs[] = [
                    'primaryExpenseId' => $a->id,
                    'duplicateExpenseId' => $b->id,
                    'amount' => round((float) $a->amount, 2),
                    'dayDiff' => $dayDiff,
                    'primarySource' => $a->source_ref ?: 'manual',
                    'duplicateSource' => $b->source_ref ?: 'manual',
                    'account' => $a->accounting_account ?: $a->category,
                    'reason' => sprintf(
                        '같은 현장·동일 금액($%s)·%d일 이내 교차 채널 증빙 — 동일 거래라면 하나로 병합하세요.',
                        number_format((float) $a->amount, 2),
                        $dayDiff,
                    ),
                ];
            }
        }

        return $pairs;
    }

    /**
     * Compute open (unposted) PO commitment for a site/project so EAC never double-counts posted PO invoices.
     *
     * For each active ProcurementItem with amount > 0:
     *   open_balance = max(0, po_amount - posted_canonical_cost_for_that_po)
     *
     * @return array{openPoCommitment: float, totalPoAmount: float, postedAgainstPo: float, openPoCount: int}
     */
    public function openPoCommitment(int $siteId, ?int $projectId = null, ?string $projectCode = null): array
    {
        $poQuery = ProcurementItem::query()
            ->where('site_id', $siteId)
            ->whereNotIn('status', ['취소', 'cancelled', 'rejected'])
            ->whereNotNull('amount')
            ->where('amount', '>', 0);

        if ($projectCode !== null && $projectCode !== '') {
            $poQuery->where(function (Builder $q) use ($projectCode): void {
                $q->where('project_code', $projectCode)->orWhereNull('project_code');
            });
        }

        /** @var Collection<int, ProcurementItem> $pos */
        $pos = $poQuery->get(['id', 'po_no', 'amount', 'vendor_id', 'vendor']);
        if ($pos->isEmpty()) {
            return ['openPoCommitment' => 0.0, 'totalPoAmount' => 0.0, 'postedAgainstPo' => 0.0, 'openPoCount' => 0];
        }

        $canonicalExpenses = $this->canonicalCostQuery($siteId, $projectId)
            ->get(['id', 'source_ref', 'transaction_group_key', 'amount', 'description', 'vendor_id']);

        $totalPo = 0.0;
        $totalPosted = 0.0;
        $totalOpen = 0.0;
        $openCount = 0;

        foreach ($pos as $po) {
            $poAmount = round((float) $po->amount, 2);
            $totalPo += $poAmount;

            $poNo = mb_strtoupper(trim((string) $po->po_no));
            $posted = round((float) $canonicalExpenses->filter(function (MobileExpense $e) use ($po, $poNo): bool {
                if ($e->source_ref === 'procurement:'.$po->id) {
                    return true;
                }
                if ($poNo !== '' && $e->transaction_group_key !== null && str_contains(mb_strtoupper($e->transaction_group_key), $poNo)) {
                    return true;
                }
                if ($poNo !== '' && str_starts_with((string) $e->source_ref, 'material-receipt:') && str_contains(mb_strtoupper((string) $e->description), 'PO '.$poNo)) {
                    return true;
                }

                return false;
            })->sum('amount'), 2);

            $applied = min($poAmount, $posted);
            $open = round(max(0.0, $poAmount - $applied), 2);
            $totalPosted += $applied;
            $totalOpen += $open;
            if ($open > 0.0) {
                $openCount++;
            }
        }

        return [
            'openPoCommitment' => round($totalOpen, 2),
            'totalPoAmount' => round($totalPo, 2),
            'postedAgainstPo' => round($totalPosted, 2),
            'openPoCount' => $openCount,
        ];
    }

    private function sameEconomicChannelSuspect(MobileExpense $a, MobileExpense $b): bool
    {
        if ($a->vendor_id && $b->vendor_id && (int) $a->vendor_id === (int) $b->vendor_id) {
            return true;
        }

        $acctA = mb_strtolower(trim((string) ($a->accounting_account ?: $a->category)));
        $acctB = mb_strtolower(trim((string) ($b->accounting_account ?: $b->category)));
        $isEquipA = str_starts_with((string) $a->source_ref, 'equipment:') || str_contains($acctA, '5401') || str_contains($acctA, 'equipment');
        $isEquipB = str_starts_with((string) $b->source_ref, 'equipment:') || str_contains($acctB, '5401') || str_contains($acctB, 'equipment');
        if ($isEquipA && $isEquipB) {
            return true;
        }

        $vendorA = mb_strtolower(trim((string) data_get($a->ocr_data, 'vendor_name', '')));
        $vendorB = mb_strtolower(trim((string) data_get($b->ocr_data, 'vendor_name', '')));
        $textA = mb_strtolower((string) $a->description.' '.$vendorA);
        $textB = mb_strtolower((string) $b->description.' '.$vendorB);

        if ($vendorA !== '' && str_contains($textB, $vendorA)) {
            return true;
        }
        if ($vendorB !== '' && str_contains($textA, $vendorB)) {
            return true;
        }

        return false;
    }
}
