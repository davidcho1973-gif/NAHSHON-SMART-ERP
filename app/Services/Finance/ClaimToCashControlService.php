<?php

namespace App\Services\Finance;

use App\Models\BillingReceipt;
use App\Models\ClaimWorkRecord;
use App\Models\ContractBoqLine;
use App\Models\ContractChange;
use App\Models\MaterialReceipt;
use App\Models\MobileExpense;
use App\Models\PayApplication;
use App\Models\Project;
use App\Models\ProjectContract;
use App\Models\User;
use App\Services\Admin\BillingAdminService;
use Illuminate\Support\Carbon;

/**
 * Claim-to-Cash 6-Lock Control Gate & EAC/Margin Evaluator.
 *
 * Unifies all 6 logical invariants on top of existing canonical ledgers without creating
 * any duplicate task, cost, or billing ledger:
 *  - Lock #0: Contract Baseline Gate (pricing_model, contract amount > 0, confirmed ClaimProfile, accepted BOQ lines)
 *  - Lock #1: Receipt != Installed Work & Cost != Claimable Revenue + Deferred Foreman Receipt Queue
 *  - Lock #2: Stored Material (F) Continuity Gate (D = prevG - prevF, zero double-billing)
 *  - Lock #3: Unapproved CO Cost Separation (cost included immediately, revenue locked until approval) + NTE/GMP Cap Guard
 *  - Lock #4: Multi-Channel Cost Deduplication + Open PO Commitment Reduction + EAC / Margin (markup vs margin separated)
 *  - Lock #5: Intake-Day Source Hash & Required Evidence Readiness (prevents month-end packet failure)
 *  - Lock #6: Collection Completion Gate (partial payment, retainage separation, GC shortfall, disputed deductions, overdue AR)
 */
final class ClaimToCashControlService
{
    public function __construct(
        private readonly BillingAdminService $billing,
        private readonly TransactionCostDeduplicator $deduplicator,
        private readonly ReceiptClaimConnector $receiptClaims,
    ) {}

    /**
     * Pure deterministic EAC & Margin calculator (exact formula from 2027 Priorities spec).
     *
     *  - EAC = actualCost + openPoCommitment + remainingEtc
     *  - Projected Profit = approvedContractAmount - EAC
     *  - Margin % = (Projected Profit / approvedContractAmount) * 100 (null -> '산정 대기' when contract <= 0)
     *  - Separates cost markup % (e.g., 20%) from revenue margin % (16.67%).
     *
     * @return array<string, mixed>
     */
    public static function calculateEac(
        float $approvedContractAmount,
        float $actualCost,
        float $openPoCommitment,
        float $remainingEtc,
        ?float $markupPercent = null,
    ): array {
        $eac = round($actualCost + $openPoCommitment + $remainingEtc, 2);
        $hasContract = $approvedContractAmount > 0.004;
        $projectedProfit = $hasContract ? round($approvedContractAmount - $eac, 2) : null;
        $projectedMarginPercent = $hasContract ? round(($projectedProfit / $approvedContractAmount) * 100, 2) : null;

        return [
            'approvedContractAmount' => round($approvedContractAmount, 2),
            'actualCost' => round($actualCost, 2),
            'openPoCommitment' => round($openPoCommitment, 2),
            'remainingEtc' => round($remainingEtc, 2),
            'eac' => $eac,
            'projectedProfit' => $projectedProfit,
            'projectedMarginPercent' => $projectedMarginPercent,
            'marginStatus' => $hasContract ? 'calculated' : 'pending_contract',
            'marginLabel' => $hasContract ? number_format($projectedMarginPercent, 2).'%' : '산정 대기',
            'markupPercent' => $markupPercent !== null ? round($markupPercent, 2) : null,
            'impliedRevenueMarginFromMarkup' => $markupPercent !== null ? self::markupToMargin($markupPercent) : null,
        ];
    }

    /** Convert cost markup % (e.g. 20%) to revenue margin % (16.67%). */
    public static function markupToMargin(float $markupPercent): float
    {
        if ($markupPercent <= -100.0) {
            return 0.0;
        }

        return round(($markupPercent / (100.0 + $markupPercent)) * 100.0, 2);
    }

    /**
     * Evaluate all 6 Claim-to-Cash locks for a receivable contract.
     *
     * @return array<string, mixed>
     */
    public function evaluateContract(int $contractId, float $remainingEtc = 0.0, ?User $actor = null): array
    {
        $actor ??= auth()->user();
        if (! $this->billing->canView()) {
            return ['success' => false, 'error' => '기성·원가 점검 권한이 없습니다.'];
        }

        $contract = $this->billing->findAccessibleContract($contractId);
        if (! $contract || $contract->direction !== 'receivable') {
            return ['success' => false, 'error' => '접근 가능한 수주 계약을 찾을 수 없습니다.'];
        }

        $profile = ContractClaimProfile::read($contract);
        $pricingModel = (string) ($contract->pricing_model ?: 'lump_sum');
        $approvedContractAmount = round((float) ($contract->current_amount ?? 0), 2);

        // ── Lock #0: Baseline Readiness ──────────────────────────────────
        $acceptedLines = ContractBoqLine::query()
            ->where('project_contract_id', $contract->id)
            ->where('status', 'accepted')
            ->get();
        $baselineIssues = [];
        if ($approvedContractAmount <= 0.0) {
            $baselineIssues[] = '계약 금액이 미입력($0)입니다. 이익률은 산정 대기로 표시됩니다.';
        }
        if (! ContractClaimProfile::confirmed($contract)) {
            $baselineIssues[] = '계약 청구 조건(반입자재 인정·제출일·필수 서류)이 아직 확정되지 않았습니다.';
        }
        if (in_array($pricingModel, ['lump_sum', 'unit_price', 'milestone'], true) && $acceptedLines->isEmpty()) {
            $baselineIssues[] = '확정된 계약 내역(BOQ/SOV) 줄이 없습니다.';
        }

        // ── Lock #1: Deferred Foreman Receipts & Pricing Entitlement ───────
        $deferredReceipts = $contract->site_id
            ? MaterialReceipt::query()
                ->where('site_id', $contract->site_id)
                ->where('status', 'confirmed')
                ->orderBy('received_on')
                ->orderBy('id')
                ->get(['id', 'received_on', 'vendor', 'po_no', 'analysis'])
                ->filter(fn (MaterialReceipt $r): bool => blank(data_get($r->analysis, 'claimMatchedAt')))
                ->map(fn (MaterialReceipt $r): array => [
                    'receiptId' => $r->id,
                    'receivedOn' => $r->received_on?->toDateString(),
                    'vendor' => $r->vendor,
                    'poNo' => $r->po_no,
                ])->values()->all()
            : [];

        $storedAllowed = (bool) ($profile['stored_materials'] ?? false);
        $costIsClaimBasis = in_array($pricingModel, ['time_and_material', 'gmp_nte'], true);

        // ── Lock #2: Stored Material Continuity Chain ────────────────────
        $applications = PayApplication::query()
            ->where('project_contract_id', $contract->id)
            ->with(['receipts', 'collectionOwner:id,name'])
            ->orderBy('application_no')
            ->get();

        $continuityViolations = [];
        $prevG = 0.0;
        $prevF = 0.0;
        foreach ($applications as $app) {
            if (! BillingCalculator::continuityHolds((float) $app->previous_billed_amount, $prevG, $prevF)) {
                $continuityViolations[] = [
                    'applicationId' => $app->id,
                    'applicationNo' => $app->application_no,
                    'recordedPreviousBilled' => (float) $app->previous_billed_amount,
                    'expectedPreviousBilled' => BillingCalculator::previousBilled($prevG, $prevF),
                ];
            }
            $prevG = (float) $app->cumulative_amount;
            $prevF = (float) $app->stored_materials_amount;
        }

        // ── Lock #3: Unapproved CO Cost Separation & NTE Cap Guard ───────
        $changes = ContractChange::query()->where('project_contract_id', $contract->id)->orderBy('id')->get();
        $submittedChangeIds = $changes->where('status', 'submitted')->pluck('id')->all();
        $approvedChangeIds = $changes->where('status', 'approved')->pluck('id')->all();

        $unapprovedCoCost = $submittedChangeIds !== []
            ? round((float) MobileExpense::query()->canonicalCost()
                ->whereIn('contract_change_id', $submittedChangeIds)
                ->whereIn('status', ['pending', 'approved', 'paid'])
                ->sum('amount'), 2)
            : 0.0;

        $approvedCoCost = $approvedChangeIds !== []
            ? round((float) MobileExpense::query()->canonicalCost()
                ->whereIn('contract_change_id', $approvedChangeIds)
                ->whereIn('status', ['pending', 'approved', 'paid'])
                ->sum('amount'), 2)
            : 0.0;

        $unapprovedCoRequestedAmount = round((float) $changes->where('status', 'submitted')->sum('amount'), 2);

        // ── Lock #4: Deduplicated Actual Cost, Open PO Commitment & EAC ──
        $projectCode = $contract->project_id ? Project::query()->whereKey($contract->project_id)->value('project_code') : null;
        $actualCost = $contract->site_id
            ? $this->deduplicator->canonicalCostTotal((int) $contract->site_id, $contract->project_id)
            : 0.0;
        $poMetrics = $contract->site_id
            ? $this->deduplicator->openPoCommitment((int) $contract->site_id, $contract->project_id, $projectCode)
            : ['openPoCommitment' => 0.0, 'totalPoAmount' => 0.0, 'postedAgainstPo' => 0.0, 'openPoCount' => 0];
        $duplicateSuspects = $contract->site_id
            ? $this->deduplicator->findDuplicateSuspects((int) $contract->site_id)
            : [];

        $eac = self::calculateEac(
            $approvedContractAmount,
            $actualCost,
            $poMetrics['openPoCommitment'],
            $remainingEtc,
            $contract->markup_percent !== null ? (float) $contract->markup_percent : null,
        );

        // NTE / GMP Cap burn check (applies to gmp_nte contracts or any contract with explicit nte_cap_amount)
        $nteAlerts = [];
        $nteCap = $contract->nte_cap_amount !== null ? (float) $contract->nte_cap_amount : null;
        if ($nteCap !== null && $nteCap > 0) {
            $billableBurn = $costIsClaimBasis && $contract->markup_percent !== null
                ? round(($actualCost + $poMetrics['openPoCommitment']) * (1 + (float) $contract->markup_percent / 100), 2)
                : round($actualCost + $poMetrics['openPoCommitment'], 2);
            $burnPct = round(($billableBurn / $nteCap) * 100, 1);
            if ($burnPct >= 100.0) {
                $nteAlerts[] = ['level' => 'block', 'burnPercent' => $burnPct, 'message' => sprintf('NTE/GMP 상한($%s)을 %.1f%% 도달·초과했습니다. 추가공사(CO) 승인 전 추가 청구가 차단됩니다.', number_format($nteCap, 2), $burnPct)];
            } elseif ($burnPct >= 80.0) {
                $nteAlerts[] = ['level' => 'warning', 'burnPercent' => $burnPct, 'message' => sprintf('NTE/GMP 상한($%s)의 %.1f%%에 도달했습니다. 원청과 상한 증액을 사전 협의하세요.', number_format($nteCap, 2), $burnPct)];
            }
        }

        // ── Lock #5: Intake-Day Proof Hash & Evidence Readiness ──────────
        $missingProofRecords = [];
        $missingHashRecords = [];
        $activeRecords = ClaimWorkRecord::query()
            ->whereIn('contract_boq_line_id', $acceptedLines->pluck('id')->all() ?: [0])
            ->where('record_kind', 'actual')
            ->whereIn('status', ['pending', 'verified'])
            ->get(['id', 'contract_boq_line_id', 'stage', 'status', 'work_date', 'evidence']);

        foreach ($activeRecords as $rec) {
            $proofs = is_array($rec->evidence) ? $rec->evidence : [];
            if ($proofs === []) {
                $missingProofRecords[] = ['recordId' => $rec->id, 'lineId' => $rec->contract_boq_line_id, 'stage' => $rec->stage];

                continue;
            }
            foreach ($proofs as $proof) {
                $hash = $proof['verifiedTextSha256'] ?? $proof['verifiedFileSha256'] ?? $proof['originalSha256'] ?? $proof['sha256'] ?? null;
                if (! is_string($hash) || ! preg_match('/^[a-f0-9]{64}$/iD', $hash)) {
                    $missingHashRecords[] = ['recordId' => $rec->id, 'lineId' => $rec->contract_boq_line_id, 'proofType' => (string) ($proof['type'] ?? '')];
                }
            }
        }

        // ── Lock #6: Collection Completion Gate ──────────────────────────
        $today = Carbon::today();
        $billedTotal = 0.0;
        $retainageHeld = 0.0;
        $shortfallTotal = 0.0;
        $overdueApplications = [];
        $missingWaivers = [];

        foreach ($applications as $app) {
            $expected = (float) ($app->approved_amount ?? $app->amount_due);
            $isBilled = in_array($app->status, ['approved', 'paid'], true);
            $outstanding = $isBilled ? BillingCalculator::outstanding($expected, $app->receipts->all()) : null;

            if ($isBilled) {
                $billedTotal += $expected;
                $retainageHeld = (float) $app->retainage_held;
            }
            if ($app->approved_amount !== null && (float) $app->amount_due > (float) $app->approved_amount + 0.004) {
                $shortfallTotal += round((float) $app->amount_due - (float) $app->approved_amount, 2);
            }
            if ($contract->lien_notice_required && in_array($app->status, ['submitted', 'approved'], true) && ! $app->conditional_waiver_on) {
                $missingWaivers[] = ['applicationId' => $app->id, 'applicationNo' => $app->application_no, 'type' => 'conditional'];
            }
            if ($contract->lien_notice_required && $app->status === 'paid' && ! $app->unconditional_waiver_on) {
                $missingWaivers[] = ['applicationId' => $app->id, 'applicationNo' => $app->application_no, 'type' => 'unconditional'];
            }
            if ($app->status === 'approved' && $outstanding !== null && ! BillingCalculator::isSettled($outstanding) && $app->due_on && $app->due_on->lt($today)) {
                $overdueApplications[] = [
                    'applicationId' => $app->id,
                    'applicationNo' => $app->application_no,
                    'dueOn' => $app->due_on->toDateString(),
                    'overdueDays' => (int) $app->due_on->diffInDays($today),
                    'outstanding' => $outstanding,
                    'collectionOwnerUserId' => $app->collection_owner_user_id ?: $contract->collection_owner_user_id,
                    'collectionOwnerName' => $app->collectionOwner?->name,
                    'nextCollectionActionOn' => $app->next_collection_action_on?->toDateString(),
                ];
            }
        }

        $allReceipts = $contract->billingReceipts()->get(['id', 'pay_application_id', 'amount', 'deduction_amount', 'deduction_accepted']);
        $receivedTotal = round((float) $allReceipts->sum(fn (BillingReceipt $r): float => (float) $r->amount), 2);
        $arOutstanding = BillingCalculator::outstanding(round($billedTotal, 2), $allReceipts->all());
        $disputedDeductions = BillingCalculator::disputedDeductions($allReceipts->all());
        $unassignedReceiptCount = $allReceipts->whereNull('pay_application_id')->count();

        return [
            'success' => true,
            'contract' => [
                'id' => $contract->id,
                'title' => $contract->title,
                'pricingModel' => $pricingModel,
                'pricingModelLabel' => ProjectContract::PRICING_MODEL_OPTIONS[$pricingModel] ?? $pricingModel,
                'costIsClaimBasis' => $costIsClaimBasis,
                'storedMaterialsAllowed' => $storedAllowed,
                'approvedContractAmount' => $approvedContractAmount,
                'nteCapAmount' => $nteCap,
                'markupPercent' => $contract->markup_percent !== null ? (float) $contract->markup_percent : null,
            ],
            'locks' => [
                'baseline' => [
                    'passed' => $baselineIssues === [],
                    'issues' => $baselineIssues,
                ],
                'receiptEntitlement' => [
                    'passed' => $deferredReceipts === [],
                    'deferredReceiptCount' => count($deferredReceipts),
                    'deferredReceipts' => $deferredReceipts,
                    'storedMaterialsAllowed' => $storedAllowed,
                    'costIsClaimBasis' => $costIsClaimBasis,
                ],
                'storedContinuity' => [
                    'passed' => $continuityViolations === [],
                    'violations' => $continuityViolations,
                ],
                'changeOrderSeparation' => [
                    'passed' => $nteAlerts === [] || collect($nteAlerts)->every(fn ($a) => $a['level'] !== 'block'),
                    'approvedChangeAmount' => round((float) ($contract->approved_change_amount ?? 0), 2),
                    'unapprovedCoRequestedAmount' => $unapprovedCoRequestedAmount,
                    'unapprovedCoCost' => $unapprovedCoCost,
                    'approvedCoCost' => $approvedCoCost,
                    'nteAlerts' => $nteAlerts,
                ],
                'costDeduplication' => [
                    'passed' => $duplicateSuspects === [],
                    'duplicateSuspectCount' => count($duplicateSuspects),
                    'duplicateSuspects' => $duplicateSuspects,
                    'openPoCommitment' => $poMetrics['openPoCommitment'],
                    'postedAgainstPo' => $poMetrics['postedAgainstPo'],
                    'openPoCount' => $poMetrics['openPoCount'],
                ],
                'evidenceReadiness' => [
                    'passed' => $missingProofRecords === [] && $missingHashRecords === [],
                    'missingProofCount' => count($missingProofRecords),
                    'missingHashCount' => count($missingHashRecords),
                    'missingProofRecords' => $missingProofRecords,
                    'missingHashRecords' => $missingHashRecords,
                ],
                'collectionCompletion' => [
                    'passed' => $overdueApplications === [] && $missingWaivers === [] && $disputedDeductions <= 0.0 && $unassignedReceiptCount === 0,
                    'billedTotal' => round($billedTotal, 2),
                    'receivedTotal' => $receivedTotal,
                    'arOutstanding' => $arOutstanding,
                    'retainageHeld' => round($retainageHeld, 2),
                    'shortfallTotal' => round($shortfallTotal, 2),
                    'disputedDeductions' => $disputedDeductions,
                    'unassignedReceiptCount' => $unassignedReceiptCount,
                    'overdueApplications' => $overdueApplications,
                    'missingWaivers' => $missingWaivers,
                ],
            ],
            'eac' => $eac,
        ];
    }

    /**
     * Batch-sync deferred foreman-confirmed receipts into pending stored-material claim candidates.
     * Requires billing manage permissions; never auto-verifies quantities.
     *
     * @return array<string, mixed>
     */
    public function syncDeferredReceipts(int $contractId): array
    {
        if (! $this->billing->canManage()) {
            return ['success' => false, 'error' => '기성 반입 후보를 연결할 권한이 없습니다.'];
        }
        $contract = $this->billing->findAccessibleContract($contractId);
        if (! $contract || $contract->direction !== 'receivable' || ! $contract->site_id) {
            return ['success' => false, 'error' => '접근 가능한 현장 수주 계약을 찾을 수 없습니다.'];
        }

        $receipts = MaterialReceipt::query()
            ->where('site_id', $contract->site_id)
            ->where('status', 'confirmed')
            ->orderBy('id')
            ->get()
            ->filter(fn (MaterialReceipt $r): bool => blank(data_get($r->analysis, 'claimMatchedAt')));

        $processed = 0;
        $created = 0;
        $unmatched = 0;
        foreach ($receipts as $receipt) {
            $res = $this->receiptClaims->sync($receipt);
            $processed++;
            $created += (int) ($res['created'] ?? 0);
            $unmatched += (int) ($res['unmatched'] ?? 0);
        }

        return [
            'success' => true,
            'processedReceipts' => $processed,
            'createdRecords' => $created,
            'unmatchedLines' => $unmatched,
        ];
    }
}
