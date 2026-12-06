<?php

namespace App\Services\WorkFollowup;

use App\Models\MobileExpense;
use App\Models\PurchaseRequest;
use App\Services\Finance\PurchaseFinanceReconciliation;
use App\Services\Finance\ReceiptWbsAttribution;

/** Receiving is one milestone. Closure also needs process attribution and reviewed finance. */
final class PurchaseClosureEvidence
{
    public function inspect(PurchaseRequest $request): array
    {
        $request->loadMissing('lines.allocations.receiptLine.receipt');
        $receipts = $request->lines->flatMap(fn ($line) => $line->allocations)
            ->map(fn ($a) => $a->receiptLine?->receipt)->filter(fn ($r) => $r?->isConfirmed())->unique('id');
        $mapped = $request->lines->isNotEmpty() && $request->lines->every(fn ($l) => $l->wbs_item_id !== null);
        $priced = $receipts->isNotEmpty();
        $reviewed = $receipts->isNotEmpty();
        $evidence = [];
        foreach ($receipts as $receipt) {
            $receipt->loadMissing('lines');
            $allocation = app(ReceiptWbsAttribution::class)->resolve($receipt);
            $expense = MobileExpense::where('site_id', $request->site_id)->where('company_id', $request->company_id)
                ->where('source_ref', 'material-receipt:'.$receipt->id)->first();
            $linked = $expense ? null : app(PurchaseFinanceReconciliation::class)->linkedEvidence($receipt);
            $expense ??= $linked['expense'] ?? null;
            $snapshot = $linked['snapshot'] ?? data_get($expense?->ocr_data, 'wbs_attribution', []);
            $mappingMatches = $allocation['complete'] && (! $expense || (
                (int) $expense->project_id === (int) $allocation['project_id'] && $expense->wbs_code === $allocation['wbs_code']
                && is_array($snapshot) && ($snapshot['complete'] ?? null) === true
                && (int) ($snapshot['project_id'] ?? 0) === (int) $allocation['project_id']
                && ($snapshot['wbs_code'] ?? null) === $allocation['wbs_code']
                && $this->allocationKey($snapshot['allocations'] ?? []) === $this->allocationKey($allocation['allocations'])
                && $this->targetKey($snapshot['targets'] ?? []) === $this->targetKey($allocation['targets'])));
            $mapped = $mapped && $mappingMatches;
            $amount = $receipt->lines->sum(fn ($line) => $line->amount() ?? 0);
            $pricingMatches = $expense && ($linked || data_get($expense->ocr_data, 'pricing_complete') === true)
                && $allocation['cost_total_matches'] === true && ($snapshot['cost_total_matches'] ?? null) === true
                && $receipt->lines->every(fn ($line) => $line->amount() !== null)
                && abs((float) $expense->amount - $amount) < 0.01;
            $priced = $priced && $pricingMatches;
            $reviewed = $reviewed && $expense && in_array($expense->status, ['approved', 'paid'], true)
                && $expense->reviewed_by_user_id && $expense->reviewed_at;
            $evidence[] = [$receipt->id, $allocation, $expense?->only(['id', 'status', 'amount', 'project_id', 'wbs_code', 'reviewed_by_user_id', 'reviewed_at']), $mappingMatches, $pricingMatches];
        }
        $stage = ! $mapped ? 'allocation_required' : (! $priced ? 'finance_reconciliation' : (! $reviewed ? 'finance_review' : 'completed'));
        $action = match ($stage) {
            'allocation_required' => '입고는 확인했습니다. 품목별 사용 공정과 재무 원가 귀속을 연결·대조하세요.',
            'finance_reconciliation' => '입고는 확인했습니다. 누락 단가·통화·경비 연결·금액 차이를 재무 담당자가 대조하세요.',
            'finance_review' => '입고와 공정 귀속은 연결됐습니다. 재무 담당자가 비용 초안을 확인·확정해야 전체 업무가 종료됩니다.',
            default => '입고 수량·사용 공정·재무 확정 기록을 모두 대조했습니다.',
        };

        return ['complete' => $stage === 'completed', 'stage' => $stage, 'action' => $action,
            'fingerprint' => hash('sha256', json_encode([$request->lines->pluck('wbs_item_id'), $evidence]))];
    }

    private function allocationKey(mixed $allocations): string
    {
        return json_encode(collect(is_array($allocations) ? $allocations : [])->filter(fn ($a) => is_array($a))
            ->map(fn ($a) => [(int) ($a['id'] ?? 0), (int) ($a['receipt_line_id'] ?? 0), (int) ($a['request_line_id'] ?? 0), (int) ($a['wbs_item_id'] ?? 0), round((float) ($a['quantity'] ?? 0), 3)])
            ->sortBy(fn ($a) => $a[0])->values()->all());
    }

    private function targetKey(mixed $targets): string
    {
        return json_encode(collect(is_array($targets) ? $targets : [])->filter(fn ($t) => is_array($t))
            ->map(fn ($t) => [(int) ($t['wbs_item_id'] ?? 0), (int) ($t['project_id'] ?? 0), $t['wbs_code'] ?? null,
                isset($t['amount']) ? round((float) $t['amount'], 2) : null,
                collect($t['allocation_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all()])
            ->sortBy(fn ($t) => $t[0])->values()->all());
    }
}
