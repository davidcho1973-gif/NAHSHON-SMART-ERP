<?php

namespace App\Services\Finance;

use App\Models\MaterialReceipt;
use App\Models\MobileExpense;
use App\Models\ProcurementItem;
use App\Models\Project;
use App\Models\PurchaseRequest;
use App\Models\User;
use App\Models\WorkFollowup;
use App\Services\Procurement\PurchaseRequestService;
use App\Support\AccessPolicy;
use App\Support\JobAccess;
use App\Support\PurchaseAccess;
use Illuminate\Support\Facades\DB;

/** Explicit finance attestation links an existing reviewed cost; it never edits that cost. */
final class PurchaseFinanceReconciliation
{
    public function canReconcile(?User $actor): bool
    {
        return $actor && PurchaseAccess::canBuy($actor) && AccessPolicy::canManageMoney($actor)
            && (! JobAccess::managed($actor) || $actor->access_role === 'super_admin' || JobAccess::can($actor, 'finance', 'approve'));
    }

    private function request(User $actor, WorkFollowup $work): PurchaseRequest
    {
        abort_unless($this->canReconcile($actor) && $work->source_type === 'purchase_request' && ! $work->is_sample, 403, '구매와 재무 승인 권한이 있는 담당자만 대조할 수 있습니다.');
        $request = app(PurchaseRequestService::class)->visible((int) $work->source_id, $actor);
        abort_unless((int) $request->site_id === (int) $work->site_id, 403);
        $request->load('lines.allocations.receiptLine.receipt');

        return $request;
    }

    private function receipts(PurchaseRequest $request)
    {
        return $request->lines->flatMap(fn ($line) => $line->allocations)->map(fn ($a) => $a->receiptLine?->receipt)
            ->filter(fn ($r) => $r && $r->isConfirmed() && (int) $r->site_id === (int) $request->site_id && (int) $r->company_id === (int) $request->company_id)->unique('id')->values();
    }

    public function preview(User $actor, WorkFollowup $work): array
    {
        $request = $this->request($actor, $work);
        $rows = [];
        foreach ($this->receipts($request) as $receipt) {
            $receipt->load('lines');
            $allocation = app(ReceiptWbsAttribution::class)->resolve($receipt);
            $sources = app(MaterialCostSources::class)->matchingOppositeSources($receipt)->keyBy('id');
            $expenses = MobileExpense::where('site_id', $receipt->site_id)->where('company_id', $receipt->company_id)
                ->whereIn('source_ref', $sources->keys()->map(fn ($id) => 'procurement:'.$id))->orderBy('id')->get();
            $candidates = [];
            foreach ($expenses as $expense) {
                $source = $sources->get((int) substr($expense->source_ref, 12));
                $reason = $this->reason($receipt, $expense, $source, $allocation);
                $candidates[] = ['id' => $expense->id, 'source_ref' => $expense->source_ref, 'amount' => (float) $expense->amount, 'description' => $expense->description,
                    'status' => $expense->status, 'currency' => $source?->currency, 'project_name' => Project::find($expense->project_id)?->name,
                    'lines' => $source?->item ? [['name' => $source->item->name, 'quantity' => null, 'unit' => $source->item->unit]] : [],
                    'wbs_code' => $expense->wbs_code, 'reviewed_by' => User::find($expense->reviewed_by_user_id)?->name,
                    'reviewed_at' => $expense->reviewed_at?->toIso8601String(), 'preview_token' => $reason ? null : $this->token($receipt, $expense, $source, $allocation),
                    'eligible' => $reason === null, 'reason' => $reason];
            }
            if (collect($candidates)->where('eligible', true)->count() > 1) {
                $candidates = array_map(fn ($c) => array_replace($c, ['eligible' => false, 'preview_token' => null, 'reason' => '조건이 같은 승인 경비가 여러 건입니다. 재무 원본의 중복 여부를 먼저 정리하세요.']), $candidates);
            }
            $rows[] = ['id' => $receipt->id, 'received_on' => $receipt->received_on?->toDateString(), 'vendor' => $receipt->vendor,
                'po_no' => $receipt->po_no, 'amount' => $receipt->lines->every(fn ($l) => $l->amount() !== null) ? round((float) $receipt->lines->sum(fn ($l) => $l->amount()), 2) : null,
                'currency' => data_get($receipt->analysis, 'currency'), 'wbs_label' => $allocation['wbs_code'], 'candidates' => $candidates];
            $rows[array_key_last($rows)]['lines'] = $receipt->lines->map(fn ($line) => ['name' => $line->name, 'quantity' => (float) $line->quantity, 'unit' => $line->unit])->all();
        }

        return ['can_reconcile' => true, 'receipts' => $rows];
    }

    public function link(User $actor, WorkFollowup $work, int $receiptId, int $expenseId, string $token, string $note, string $currencyConfirmed): void
    {
        $note = trim($note);
        abort_unless($currencyConfirmed === 'USD', 422, '원문에서 입고와 기존 경비가 모두 USD인지 직접 확인하세요.');
        abort_unless(mb_strlen($note) >= 8 && mb_strlen($note) <= 2000 && preg_match('/^[a-f0-9]{64}$/D', $token), 422, '원문을 대조한 근거를 8자 이상 기록하세요.');
        $request = $this->request($actor, $work);
        abort_unless($this->receipts($request)->contains('id', $receiptId), 422, '이 구매 요청에 연결된 확정 입고를 선택하세요.');
        DB::transaction(function () use ($actor, $request, $receiptId, $expenseId, $token, $note): void {
            PurchaseRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            $receipt = MaterialReceipt::whereKey($receiptId)->lockForUpdate()->firstOrFail();
            // Lock the canonical source before its PO/expense, matching source writers.
            $reference = MobileExpense::where('site_id', $request->site_id)->where('company_id', $request->company_id)->whereKey($expenseId)->value('source_ref');
            $source = preg_match('/^procurement:(\d+)$/', (string) $reference, $m) ? ProcurementItem::whereKey($m[1])->lockForUpdate()->first() : null;
            app(MaterialCostSources::class)->lock($receipt);
            $expense = MobileExpense::where('site_id', $request->site_id)->where('company_id', $request->company_id)->whereKey($expenseId)->lockForUpdate()->firstOrFail();
            $receipt->load('lines');
            $allocation = app(ReceiptWbsAttribution::class)->resolve($receipt);
            abort_unless($expense->source_ref === $reference, 409, '경비 출처가 변경되었습니다. 다시 대조하세요.');
            $reason = $this->reason($receipt, $expense, $source, $allocation);
            abort_if($reason, 422, $reason ?? '대조 근거를 확인하세요.');
            if ((int) data_get($receipt->analysis, 'verified_expense_link.expense_id') === $expense->id && $this->linkedEvidence($receipt)) {
                return;
            }
            $preview = $this->preview($actor, WorkFollowup::where('source_type', 'purchase_request')->where('source_id', (string) $request->id)->firstOrFail());
            $candidate = collect(collect($preview['receipts'])->firstWhere('id', $receipt->id)['candidates'] ?? [])->firstWhere('id', $expense->id);
            abort_unless($candidate && $candidate['eligible'], 422, '후보가 중복되거나 대조 조건이 바뀌었습니다. 목록을 다시 확인하세요.');
            abort_unless(hash_equals($this->token($receipt, $expense, $source, $allocation), $token), 409, '입고·경비 근거가 변경되었습니다. 다시 비교하고 확인하세요.');
            $analysis = $receipt->analysis ?? [];
            $analysis['verified_expense_link'] = ['expense_id' => $expense->id, 'confirmed_by_id' => $actor->id, 'confirmed_at' => now()->toIso8601String(), 'confirmed_currency' => 'USD',
                'note' => $note, 'receipt_key' => $this->receiptKey($receipt), 'expense_key' => $this->expenseKey($expense), 'source_key' => $this->sourceKey($source),
                'approved_by_id' => $expense->reviewed_by_user_id, 'approved_at' => $expense->reviewed_at?->toIso8601String(), 'allocation' => $allocation];
            $analysis['verified_expense_link']['signature'] = $this->signature($analysis['verified_expense_link']);
            $receipt->update(['analysis' => $analysis]);
        });
    }

    /** Trusted internal read: return evidence only while every attested source still matches. */
    public function linkedEvidence(MaterialReceipt $receipt): ?array
    {
        $link = data_get($receipt->analysis, 'verified_expense_link');
        if (! is_array($link) || ($link['confirmed_currency'] ?? null) !== 'USD' || empty($link['signature']) || ! hash_equals($this->signature($link), (string) $link['signature']) || empty($link['confirmed_by_id']) || empty($link['confirmed_at']) || empty($link['approved_by_id']) || empty($link['approved_at'])) {
            return null;
        }
        $expense = MobileExpense::where('site_id', $receipt->site_id)->where('company_id', $receipt->company_id)->find($link['expense_id'] ?? 0);
        if (! $expense || ! preg_match('/^procurement:(\d+)$/', (string) $expense->source_ref, $m)) {
            return null;
        }
        $source = ProcurementItem::find($m[1]);
        $receipt->loadMissing('lines');
        $allocation = app(ReceiptWbsAttribution::class)->resolve($receipt);
        if ($this->reason($receipt, $expense, $source, $allocation)
            || ($link['receipt_key'] ?? null) !== $this->receiptKey($receipt) || ($link['expense_key'] ?? null) !== $this->expenseKey($expense)
            || ($link['source_key'] ?? null) !== $this->sourceKey($source)
            || ($link['allocation'] ?? null) != $allocation) {
            return null;
        }

        return ['expense' => $expense, 'snapshot' => $link['allocation']];
    }

    private function reason(MaterialReceipt $receipt, MobileExpense $expense, ?ProcurementItem $source, array $allocation): ?string
    {
        if (! $receipt->isConfirmed() || ! $source || $source->status !== '입고완료' || ! app(MaterialCostSources::class)->matchingOppositeSources($receipt)->contains('id', $source->id)) {
            return '확정 입고와 같은 거래처·PO의 입고 완료 조달 근거가 필요합니다.';
        }
        if (! in_array($expense->status, ['approved', 'paid'], true) || ! $expense->reviewed_by_user_id || ! $expense->reviewed_at) {
            return '기존 경비를 재무 담당자가 먼저 승인하고 승인 기록을 확인해야 합니다.';
        }
        if (! $receipt->vendor_id || ! $source->vendor_id || (int) $receipt->vendor_id !== (int) $source->vendor_id || (int) $expense->vendor_id !== (int) $receipt->vendor_id) {
            return '입고·조달·승인 경비의 거래처 정본 연결이 일치하지 않습니다.';
        }
        if (strtoupper((string) $source->currency) !== 'USD' || ! in_array(strtoupper((string) data_get($receipt->analysis, 'currency', '')), ['', 'USD'], true)) {
            return 'USD 거래임을 확인할 수 없습니다. 통화와 환산 근거를 별도로 검토하세요.';
        }
        if (! $allocation['complete'] || ! $allocation['cost_total_matches'] || ! $allocation['wbs_code']) {
            return '모든 입고 수량·단가가 기존 경비와 같은 단일 WBS로 확인되어야 합니다.';
        }
        $project = Project::find($allocation['project_id']);
        $amount = round((float) $receipt->lines->sum(fn ($l) => $l->amount()), 2);
        if ((int) $expense->project_id !== (int) $allocation['project_id'] || $expense->wbs_code !== $allocation['wbs_code']
            || $source->project_code !== $project?->project_code || $source->wbs_code !== $allocation['wbs_code']
            || abs((float) $expense->amount - $amount) >= 0.005 || $source->amount === null || abs((float) $source->amount - $amount) >= 0.005) {
            return '승인된 금액·프로젝트·WBS와 입고 전체가 일치하지 않습니다. 기존 경비는 변경하지 않습니다.';
        }
        if (MobileExpense::where('source_ref', 'material-receipt:'.$receipt->id)->exists()) {
            return '이 입고에는 이미 별도 경비가 연결되어 있습니다. 중복 경비를 먼저 검토하세요.';
        }
        if (MaterialReceipt::withoutGlobalScopes()->where('analysis->verified_expense_link->expense_id', $expense->id)->where('id', '!=', $receipt->id)->exists()) {
            return '이 경비는 다른 입고에 이미 대조 연결되어 있습니다. 두 번 사용할 수 없습니다.';
        }

        return null;
    }

    private function receiptKey(MaterialReceipt $r): string
    {
        return hash('sha256', json_encode([$r->only(['id', 'site_id', 'company_id', 'vendor_id', 'po_no', 'status', 'confirmed_by_id', 'confirmed_at']), data_get($r->analysis, 'currency'), $r->lines->map->only(['id', 'name', 'quantity', 'unit', 'unit_price'])->all()]));
    }

    private function expenseKey(MobileExpense $e): string
    {
        return hash('sha256', json_encode($e->only(['id', 'source_ref', 'site_id', 'company_id', 'vendor_id', 'amount', 'project_id', 'wbs_code', 'accounting_account', 'reviewed_by_user_id', 'reviewed_at'])));
    }

    private function sourceKey(ProcurementItem $s): string
    {
        return hash('sha256', json_encode($s->only(['id', 'site_id', 'vendor_id', 'po_no', 'amount', 'currency', 'project_code', 'wbs_code', 'status', 'item_id', 'wbs_item_id'])));
    }

    private function token(MaterialReceipt $r, MobileExpense $e, ProcurementItem $s, array $allocation): string
    {
        return hash('sha256', json_encode([$this->receiptKey($r), $this->expenseKey($e), $this->sourceKey($s), $e->status, $e->reviewed_at?->toIso8601String(), $e->reviewed_by_user_id, $allocation]));
    }

    private function signature(array $link): string
    {
        unset($link['signature']);

        return hash_hmac('sha256', json_encode($this->canonical($link)), (string) config('app.key'));
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            $value[$key] = $this->canonical($item);
        }

        return $value;
    }
}
