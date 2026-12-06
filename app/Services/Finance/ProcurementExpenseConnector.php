<?php

namespace App\Services\Finance;

use App\Models\MobileExpense;
use App\Models\ProcurementItem;
use App\Models\Project;
use App\Models\Site;
use App\Models\Vendor;
use App\Support\FinanceChartOfAccounts;
use Illuminate\Support\Facades\DB;

/**
 * 입고된 자재의 발주 금액을 원가(경비 원장)로 넘긴다.
 *
 * 발주 금액(procurement_items.amount)을 읽는 곳은 조달 화면·대시보드·마감 보고뿐이었고
 * 원가로 넘어가는 경로가 없었다 — <b>자재를 $50만어치 발주해도 프로젝트 원가에는
 * 0원이었다.</b> 장비 임대료(RentalExpenseConnector)·급여(PayrollExpenseConnector)는
 * 이미 자동 원장으로 이어 놓고 자재만 빠져 있던 것이다.
 *
 * 넘기는 시점은 <b>입고완료</b>다. 발주 시점에 잡으면 취소·감액될 수 있는 금액이
 * 원가에 앉고, 입고는 물건이 실제로 현장에 온 것이므로 비용의 근거가 선다.
 *
 * 원칙(다른 커넥터와 동일):
 *  - 멱등: source_ref("procurement:{id}")가 같으면 다시 만들지 않는다.
 *  - 자동 생성 건은 'pending' — 사람이 승인해야 장부에 확정된다.
 *  - 이미 승인/지급된 건은 절대 덮어쓰지 않는다.
 */
class ProcurementExpenseConnector
{
    /** 입고완료가 아니면 아무것도 하지 않는다. 금액이 없어도 넘길 것이 없다. */
    public function sync(ProcurementItem $item): ?string
    {
        return DB::transaction(function () use ($item): ?string {
            app(MaterialCostSources::class)->lock($item);

            return $this->syncLocked($item);
        });
    }

    private function syncLocked(ProcurementItem $item): ?string
    {
        $sourceRef = "procurement:{$item->id}";
        $existing = MobileExpense::query()->where('source_ref', $sourceRef)->lockForUpdate()->first();

        // The expense ledger has no currency/rate column. A description suffix
        // cannot turn a foreign amount into USD; require finance review instead.
        if (filled($item->currency) && strtoupper(trim($item->currency)) !== 'USD') {
            return "{$item->currency} 발주 금액은 환산 근거가 없어 USD 회계 대기에 자동 반영하지 않았습니다. 환율·기준일·환산 금액을 재무 담당자가 확인하세요.".($existing ? " 기존 회계 내역 #{$existing->id}는 변경하지 않았습니다." : '');
        }

        // 사람이 이미 승인/지급한 건은 손대지 않는다 — 장부 확정 후 소급 변경 금지.
        if ($existing && $existing->status !== 'pending') {
            return null;
        }

        // A reversed receipt must not remain in pending costs. Finalized entries
        // above remain untouched and require the existing finance review process.
        if ($item->status !== '입고완료' || $item->amount === null || (float) $item->amount <= 0) {
            $existing?->delete();

            return null;
        }

        if (! $existing && ($twin = app(MaterialCostSources::class)->oppositeExpense($item))) {
            return "PO {$item->po_no} 는 자재 입고에서 이미 회계 내역으로 넘어가 있어 두 번 넣지 않았습니다(#{$twin->id}). 기존 금액을 변경하지 않았습니다. 분할 납품·금액 차이는 입고 내역과 대조하세요.";
        }

        $label = $item->item?->name
            ?: ($item->wbsItem?->name ?: ($item->po_no ? "PO {$item->po_no}" : '자재 조달'));
        $currencyNote = ($item->currency && strtoupper((string) $item->currency) !== 'USD')
            ? " ({$item->currency})" : '';

        // 계정과목은 정본(FinanceChartOfAccounts)을 지나서 넣는다 — 목록에 없는 문구를
        // 직접 적으면 같은 자재비가 화면·집계에서 다른 칸으로 갈라진다.
        $account = FinanceChartOfAccounts::normalize('5201 Job Materials', (string) $item->vendor);

        $project = Project::query()->where('project_code', $item->project_code)->first();

        $attributes = [
            // 회사 스코프 계정(협력사 관리자)은 company_id 로 거른다 — 없으면 그 화면에서 자재비가 안 보인다.
            'company_id' => $project?->company_id
                ?? ($item->site_id ? Site::query()->whereKey($item->site_id)->value('company_id') : null),
            // AP·1099 의 근거 — 발주의 벤더 연결을 그대로, 없으면 이름 매칭(유일할 때만).
            'vendor_id' => $item->vendor_id ?: Vendor::matchByName($item->vendor),
            'site_id' => $item->site_id,
            'project_id' => $project?->id,
            'wbs_code' => $item->wbs_code,
            'payment_type' => 'corporate',
            'category' => $account,
            'accounting_account' => $account,
            'description' => "[자동] 자재 입고 · {$label}"
                .($item->vendor ? " · {$item->vendor}" : '')
                .($item->po_no ? " · PO {$item->po_no}" : '')
                .$currencyNote,
            'amount' => (float) $item->amount,
            'expense_date' => now()->toDateString(),
        ];

        if (! $existing) {
            MobileExpense::query()->create($attributes + ['source_ref' => $sourceRef, 'status' => 'pending']);

            return null;
        }

        // Vendor/project/site links can change even when amount and label do not.
        // Keep the original receipt date while synchronizing every source field.
        unset($attributes['expense_date']);
        $existing->fill($attributes);
        if ($existing->isDirty()) {
            $existing->save();
        }

        return null;
    }
}
