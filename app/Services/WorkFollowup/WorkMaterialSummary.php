<?php

namespace App\Services\WorkFollowup;

use App\Models\MobileExpense;
use App\Models\PurchaseReceiptAllocation;
use App\Models\User;
use App\Services\Finance\PurchaseFinanceReconciliation;
use App\Services\Procurement\PurchaseRequestService;
use App\Support\PurchaseAccess;

/** Read the existing purchase/receipt records. Never turn delivery into installed progress. */
final class WorkMaterialSummary
{
    public function forSite(User $actor, int $siteId): array
    {
        // PurchaseRequestService reads the authenticated actor; do not mix identities.
        abort_unless((int) auth()->id() === (int) $actor->id, 403);
        if (! PurchaseAccess::canRequest($actor) && ! PurchaseAccess::canBuy($actor)) {
            return ['available' => false, 'groups' => [], 'has_more' => false];
        }
        PurchaseAccess::assertSite($actor, $siteId);
        $buyer = PurchaseAccess::canBuy($actor);
        $source = app(PurchaseRequestService::class)->index($buyer, $siteId);
        $lines = [];
        foreach ($source['rows'] as $request) {
            if ($request['status'] === 'cancelled') {
                continue;
            }
            foreach ($request['lines'] as $line) {
                $lines[$line['id']] = $line + ['request_id' => $request['id'], 'form_number' => $request['form_number']];
            }
        }
        $receipts = [];
        if ($buyer && $lines) {
            $allocations = PurchaseReceiptAllocation::whereIn('purchase_request_line_id', array_keys($lines))
                ->with('receiptLine.receipt')->get();
            $ids = $allocations->map(fn ($a) => $a->receiptLine?->material_receipt_id)->filter()->unique();
            $expenses = MobileExpense::where('site_id', $siteId)->whereIn('source_ref', $ids->map(fn ($id) => 'material-receipt:'.$id))
                ->select(['id', 'source_ref', 'status'])->get()->keyBy('source_ref');
            foreach ($allocations as $allocation) {
                $receiptLine = $allocation->receiptLine;
                $receipt = $receiptLine?->receipt;
                if (! $receipt?->isConfirmed() || (int) $receipt->site_id !== $siteId) {
                    continue;
                }
                $expense = $expenses->get('material-receipt:'.$receipt->id);
                $expense ??= app(PurchaseFinanceReconciliation::class)->linkedEvidence($receipt)['expense'] ?? null;
                $currency = strtoupper((string) data_get($receipt->analysis, 'currency', ''));
                $receipts[$allocation->purchase_request_line_id][] = [
                    'receipt_id' => $receipt->id, 'received_on' => $receipt->received_on?->toDateString(),
                    'quantity' => (float) $allocation->quantity,
                    'known_line_amount' => $receiptLine->unit_price === null ? null : round((float) $allocation->quantity * (float) $receiptLine->unit_price, 2),
                    'currency' => preg_match('/^[A-Z]{3}$/D', $currency) ? $currency : null,
                    'finance_status' => $expense?->status ?? 'reconciliation_required',
                ];
            }
        }
        $groups = [];
        foreach ($lines as $line) {
            $key = (string) ($line['wbs_item_id'] ?? 'unassigned');
            $groups[$key] ??= ['wbs_item_id' => $line['wbs_item_id'] ?? null,
                'label' => $line['wbs_label'] ?? '공정 미지정 · 배분 확인 필요', 'lines' => []];
            $groups[$key]['lines'][] = [
                'request_id' => $line['request_id'], 'form_number' => $line['form_number'], 'line_id' => $line['id'],
                'name' => $line['name'], 'unit' => $line['unit'], 'requested' => $line['quantity'],
                'ordered' => $line['ordered_quantity'], 'received' => $line['received_quantity'],
                'remaining' => $line['quantity'] === null ? null : max(0, round($line['quantity'] - $line['received_quantity'], 3)),
                'receipts' => $receipts[$line['id']] ?? [],
            ];
        }

        return ['available' => true, 'buyer_view' => $buyer, 'has_more' => (bool) $source['has_more'], 'groups' => array_values($groups)];
    }
}
