<?php

namespace App\Services\Inventory;

use App\Models\MaterialReceipt;
use App\Models\MaterialReceiptLine;
use App\Models\MaterialStockMovement;
use App\Models\Project;
use App\Models\Scopes\JobDataScope;
use App\Models\Site;
use App\Models\User;
use App\Models\WbsItem;
use App\Support\MaterialReceiptAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class MaterialStockService
{
    /** A transferred lot is visible at its destination, without exposing its original receipt. */
    private function lotsFor(User $actor, Site $site)
    {
        return MaterialReceiptLine::withoutGlobalScope(JobDataScope::class)
            ->with(['receipt' => fn ($q) => $q->withoutGlobalScope(JobDataScope::class)])
            ->whereHas('receipt', fn ($q) => $q->withoutGlobalScope(JobDataScope::class)->where('company_id', $site->company_id))
            ->where(fn ($q) => $q->whereHas('receipt', fn ($r) => $r->withoutGlobalScope(JobDataScope::class)->where('site_id', $site->id))
                ->orWhereIn('id', MaterialStockMovement::withoutGlobalScope(JobDataScope::class)->where('company_id', $site->company_id)
                    ->where(fn ($m) => $m->where('from_site_id', $site->id)->orWhere('to_site_id', $site->id))->select('material_receipt_line_id')));
    }

    public function visibleMovement(User $actor, int $id): MaterialStockMovement
    {
        $movement = MaterialStockMovement::withoutGlobalScope(JobDataScope::class)->findOrFail($id);
        $site = $this->site($actor, (int) ($movement->from_site_id ?: $movement->to_site_id));
        $line = $this->lotsFor($actor, $site)->findOrFail($movement->material_receipt_line_id);
        $movement->setRelation('line', $line);

        return $movement;
    }

    public function site(User $actor, int $id, bool $write = false): Site
    {
        abort_unless($write ? MaterialReceiptAccess::canManage($actor) : MaterialReceiptAccess::canView($actor), 403);
        $site = MaterialReceiptAccess::site($actor, $id, false);
        abort_unless($site, 403, '이 현장의 자재 권한이 없습니다.');

        return $site;
    }

    /** Integer thousandths avoid cumulative floating-point stock drift. */
    private function milli(mixed $quantity): int
    {
        return (int) round((float) $quantity * 1000);
    }

    public function balances(MaterialReceiptLine $line): array
    {
        $result = [(int) $line->receipt->site_id => $this->milli($line->quantity)];
        foreach (MaterialStockMovement::withoutGlobalScope(JobDataScope::class)->where('material_receipt_line_id', $line->id)->orderBy('id')->get() as $movement) {
            $quantity = $this->milli($movement->quantity);
            if ($movement->from_site_id) {
                $result[$movement->from_site_id] = ($result[$movement->from_site_id] ?? 0) - $quantity;
            }
            if ($movement->to_site_id) {
                $result[$movement->to_site_id] = ($result[$movement->to_site_id] ?? 0) + $quantity;
            }
        }

        return $result;
    }

    public function move(User $actor, array $input): MaterialStockMovement
    {
        $data = Validator::make($input, [
            'line_id' => 'required|integer|min:1', 'site_id' => 'required|integer|min:1',
            'kind' => 'required|in:use,transfer,return,reversal', 'quantity' => 'required|numeric|min:0.001|max:999999999.999|decimal:0,3',
            'to_site_id' => 'nullable|integer|min:1', 'wbs_item_id' => 'nullable|integer|min:1',
            'reversal_of_id' => 'nullable|integer|min:1', 'occurred_on' => 'required|date_format:Y-m-d|before_or_equal:today',
            'note' => 'required|string|min:3|max:2000', 'request_key' => 'required|uuid',
        ])->validate();
        $site = $this->site($actor, $data['site_id'], true);
        $line = $this->lotsFor($actor, $site)->findOrFail($data['line_id']);
        abort_unless((int) $line->receipt->company_id === (int) $site->company_id, 403);
        $key = $actor->id.':'.strtolower($data['request_key']);
        $hash = hash('sha256', json_encode(collect($data)->except('request_key')->sortKeys()->all()));

        return DB::transaction(function () use ($actor, $data, $site, $line, $key, $hash): MaterialStockMovement {
            // Receipt lock is also held by receipt rewrite/unconfirm and purchase allocation.
            $receipt = MaterialReceipt::withoutGlobalScope(JobDataScope::class)->where('company_id', $site->company_id)->whereKey($line->material_receipt_id)->lockForUpdate()->firstOrFail();
            abort_unless($receipt->isConfirmed(), 422, '확정된 입고에서만 출고할 수 있습니다.');
            $line = $this->lotsFor($actor, $site)->findOrFail($line->id);
            // Actor lock serializes the same request key even across different lots.
            User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $previous = MaterialStockMovement::where('request_key', $key)->first();
            if ($previous) {
                abort_unless(hash_equals($previous->request_hash, $hash), 409, '같은 요청 번호의 내용이 달라졌습니다. 새 요청으로 제출하세요.');

                return $previous;
            }
            abort_if($data['occurred_on'] < $receipt->received_on->toDateString(), 422, '입고일 이전의 수불은 기록할 수 없습니다.');
            $from = $site->id;
            $to = null;
            $wbs = null;
            $original = null;
            if ($data['kind'] === 'transfer') {
                $target = $this->site($actor, (int) ($data['to_site_id'] ?? 0), true);
                abort_unless($site->company_id && $target->id !== $site->id && (int) $target->company_id === (int) $site->company_id, 422, '같은 회사의 다른 현장을 선택하세요.');
                $to = $target->id;
            } elseif ($data['kind'] === 'use') {
                $wbs = WbsItem::findOrFail($data['wbs_item_id'] ?? 0);
                $projects = Project::where('project_code', $wbs->project_code)->where('site_id', $site->id)->get();
                abort_unless((int) $wbs->site_id === $site->id && $projects->count() === 1 && (int) $projects->first()->company_id === (int) $site->company_id, 422, '사용 현장의 명확한 프로젝트·공정을 선택하세요.');
            } elseif ($data['kind'] === 'reversal') {
                $original = MaterialStockMovement::whereKey($data['reversal_of_id'] ?? 0)->firstOrFail();
                abort_unless($original->material_receipt_line_id === $line->id && $original->kind !== 'reversal'
                    && $this->milli($original->quantity) === $this->milli($data['quantity']) && $original->from_site_id === $site->id, 422, '원거래 전체 수량을 같은 출발 현장에서 역거래하세요.');
                abort_if(MaterialStockMovement::where('reversal_of_id', $original->id)->exists(), 409, '이미 역거래한 기록입니다.');
                abort_if($data['occurred_on'] < $original->occurred_on->toDateString(), 422, '원거래 이전 날짜로 취소할 수 없습니다.');
                if ($original->kind === 'return') {
                    app(MaterialReturnFinanceService::class)->assertReversible($original);
                }
                if ($original->to_site_id) {
                    $this->site($actor, $original->to_site_id, true);
                }
                $from = $original->to_site_id;
                $to = $original->from_site_id;
                $wbs = $original->wbs_item_id ? WbsItem::find($original->wbs_item_id) : null;
            }
            if ($from !== null) {
                abort_if(($this->balances($line)[$from] ?? 0) < $this->milli($data['quantity']), 422, '재고가 부족합니다. 현재 잔량을 다시 확인하세요.');
            }

            return MaterialStockMovement::create(['material_receipt_line_id' => $line->id, 'company_id' => $site->company_id,
                'from_site_id' => $from, 'to_site_id' => $to, 'kind' => $data['kind'], 'quantity' => $data['quantity'],
                'wbs_item_id' => $wbs?->id, 'reversal_of_id' => $original?->id, 'created_by_id' => $actor->id,
                'occurred_on' => $data['occurred_on'], 'note' => $data['note'], 'request_key' => $key, 'request_hash' => $hash]);
        });
    }

    public function listing(User $actor, int $siteId): array
    {
        $site = $this->site($actor, $siteId);
        $finance = app(MaterialReturnFinanceService::class);
        $canMoney = $finance->canViewMoney($actor);
        $visibleSites = MaterialReceiptAccess::sites($actor)->keyBy('id');
        $lines = $this->lotsFor($actor, $site)->whereHas('receipt', fn ($q) => $q->withoutGlobalScope(JobDataScope::class)->where('status', 'confirmed'))
            ->orderByDesc('id')->limit(500)->get();
        $rows = [];
        foreach ($lines as $line) {
            $movements = MaterialStockMovement::withoutGlobalScope(JobDataScope::class)->where('material_receipt_line_id', $line->id)->orderByDesc('id')->get();
            $atSite = $movements->filter(fn ($m) => $m->from_site_id === $siteId || $m->to_site_id === $siteId);
            $active = $movements->whereNotIn('id', $movements->pluck('reversal_of_id')->filter()->all())->where('kind', '!=', 'reversal');
            $used = (float) $active->where('from_site_id', $siteId)->where('kind', 'use')->sum('quantity');
            $returned = (float) $active->where('from_site_id', $siteId)->where('kind', 'return')->sum('quantity');
            $balance = ($this->balances($line)[$siteId] ?? 0) / 1000;
            $plannedWbs = DB::table('purchase_receipt_allocations as a')->join('purchase_request_lines as p', 'p.id', '=', 'a.purchase_request_line_id')
                ->where('a.material_receipt_line_id', $line->id)->pluck('p.wbs_item_id')->filter()->unique();
            $usage = $active->where('from_site_id', $siteId)->where('kind', 'use')->groupBy('wbs_item_id')->map(function ($group, $wbsId) use ($line, $canMoney, $plannedWbs): array {
                $wbs = WbsItem::find($wbsId);
                $quantity = round((float) $group->sum('quantity'), 3);
                $row = ['wbs_item_id' => (int) $wbsId, 'wbs_code' => $wbs?->wbs_code, 'name' => $wbs?->name, 'quantity' => $quantity,
                    'planned_process_matches' => $plannedWbs->isEmpty() ? null : $plannedWbs->contains((int) $wbsId),
                    'note' => $plannedWbs->isEmpty() ? '구매 계획 공정 미배분' : ($plannedWbs->contains((int) $wbsId) ? '계획 공정과 일치' : '실제 사용 공정이 구매 계획과 다릅니다. 원경비 귀속은 변경하지 않았습니다.')];
                if ($canMoney) {
                    $row['reference_cost'] = $line->unit_price === null ? null : round($quantity * (float) $line->unit_price, 2);
                }

                return $row;
            })->values()->all();
            $row = ['line_id' => $line->id, 'receipt_id' => $line->material_receipt_id, 'name' => $line->name, 'unit' => $line->unit,
                'received_quantity' => $line->receipt->site_id === $siteId ? (float) $line->quantity : 0, 'balance' => $balance,
                'used_quantity' => $used, 'returned_quantity' => $returned,
                'usage_by_wbs' => $usage,
                'holdings' => collect($this->balances($line))->filter(fn ($quantity, $id) => $visibleSites->has($id))
                    ->map(fn ($quantity, $id) => ['site_id' => (int) $id, 'name' => $visibleSites->get($id)->name, 'quantity' => $quantity / 1000])->values()->all(),
                'movements' => $atSite->map(fn ($m) => ['id' => $m->id, 'kind' => $m->kind, 'quantity' => (float) $m->quantity,
                    'occurred_on' => $m->occurred_on->toDateString(), 'note' => $m->note, 'wbs_item_id' => $m->wbs_item_id,
                    'wbs_label' => $m->wbs_item_id ? WbsItem::find($m->wbs_item_id)?->name : null,
                    'reversed' => $movements->contains('reversal_of_id', $m->id), 'can_reverse' => $m->kind !== 'reversal' && $m->from_site_id === $siteId && ! $movements->contains('reversal_of_id', $m->id),
                    'finance' => $m->kind === 'return' ? $finance->status($m->setRelation('line', $line), $canMoney && $visibleSites->has($line->receipt->site_id))
                        + ['can_credit_finance' => $finance->canManage($actor) && $visibleSites->has($line->receipt->site_id)] : null])->values()->all()];
            if ($canMoney) {
                $row['cost'] = ['unit_price' => $line->unit_price === null ? null : (float) $line->unit_price,
                    'receipt_amount' => $line->receipt->site_id === $siteId ? $line->amount() : null,
                    'used_reference' => $line->unit_price === null ? null : round($used * (float) $line->unit_price, 2),
                    'remaining_reference' => $line->unit_price === null ? null : round($balance * (float) $line->unit_price, 2),
                    'returned_reference' => $line->unit_price === null ? null : round($returned * (float) $line->unit_price, 2),
                    'currency' => data_get($line->receipt->analysis, 'currency'),
                    'note' => '사용·잔량은 입고 단가 참조액이며 추가 경비가 아닙니다. 반품 차감은 공급사 증빙과 승인 금액을 따릅니다.'];
            }
            $rows[] = $row;
        }

        return ['rows' => $rows, 'can_manage' => MaterialReceiptAccess::canManage($actor), 'can_finance' => $finance->canManage($actor), 'can_review' => $finance->canReview($actor),
            'sites' => MaterialReceiptAccess::siteOptions($actor), 'wbs_choices' => WbsItem::where('site_id', $siteId)->orderBy('wbs_code')->get(['id', 'name', 'wbs_code'])->toArray()];
    }

    public function pendingExceptions(int $siteId): array
    {
        return MaterialStockMovement::where('kind', 'return')->where('from_site_id', $siteId)->get()->filter(fn ($m) => ! MaterialStockMovement::where('reversal_of_id', $m->id)->exists())
            ->map(fn ($m) => ['movement_id' => $m->id, 'receipt_id' => $m->line->material_receipt_id] + app(MaterialReturnFinanceService::class)->status($m, false))
            ->filter(fn ($row) => $row['stage'] !== 'completed')->values()->all();
    }
}
