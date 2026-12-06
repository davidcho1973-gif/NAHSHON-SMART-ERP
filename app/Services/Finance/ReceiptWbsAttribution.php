<?php

namespace App\Services\Finance;

use App\Models\MaterialReceipt;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

/** Cost identity comes from explicit purchase-line allocations, never name matching. */
final class ReceiptWbsAttribution
{
    public function resolve(MaterialReceipt $receipt): array
    {
        $allocations = DB::table('purchase_receipt_allocations as a')
            ->join('material_receipt_lines as r', 'r.id', '=', 'a.material_receipt_line_id')
            ->join('purchase_request_lines as p', 'p.id', '=', 'a.purchase_request_line_id')
            ->join('purchase_requests as request', 'request.id', '=', 'p.purchase_request_id')
            ->leftJoin('wbs_items as w', 'w.id', '=', 'p.wbs_item_id')
            ->where('r.material_receipt_id', $receipt->id)
            ->select(['a.id', 'a.quantity', 'a.material_receipt_line_id', 'a.purchase_request_line_id', 'p.wbs_item_id', 'r.unit', 'r.unit_price', 'w.wbs_code', 'w.project_code', 'w.site_id as wbs_site_id', 'request.site_id as request_site_id'])->orderBy('a.id')->get();
        $complete = $allocations->isNotEmpty();
        foreach ($receipt->lines as $line) {
            if (round((float) $allocations->where('material_receipt_line_id', $line->id)->sum('quantity'), 3) !== round((float) $line->quantity, 3)) {
                $complete = false;
            }
        }
        if ($allocations->contains(fn ($a) => ! $a->wbs_item_id || (int) $a->wbs_site_id !== (int) $receipt->site_id || (int) $a->request_site_id !== (int) $receipt->site_id)) {
            $complete = false;
        }
        $projects = Project::whereIn('project_code', $allocations->pluck('project_code')->filter()->unique())->get()->groupBy('project_code');
        $targets = [];
        foreach ($allocations->groupBy('wbs_item_id') as $group) {
            $first = $group->first();
            $matches = $projects->get($first->project_code, collect());
            $project = $matches->count() === 1 ? $matches->first() : null;
            if (! $first->wbs_item_id || ! $project || (int) $project->site_id !== (int) $receipt->site_id
                || ($project->company_id && $receipt->company_id && (int) $project->company_id !== (int) $receipt->company_id)) {
                $complete = false;

                continue;
            }
            $priced = $group->every(fn ($a) => $a->unit_price !== null);
            $targets[] = ['wbs_item_id' => (int) $first->wbs_item_id, 'project_id' => $project->id, 'wbs_code' => $first->wbs_code,
                'quantities' => $group->groupBy('unit')->map(fn ($rows, $unit) => ['unit' => $unit, 'quantity' => round((float) $rows->sum('quantity'), 3)])->values()->all(),
                'amount' => $priced ? round((float) $group->sum(fn ($a) => (float) $a->quantity * (float) $a->unit_price), 2) : null,
                'allocation_ids' => $group->pluck('id')->map(fn ($id) => (int) $id)->values()->all()];
        }
        $targets = collect($targets)->sortBy('wbs_item_id')->values();
        $projectIds = $targets->pluck('project_id')->unique();
        $assignable = $complete && $targets->isNotEmpty() && $projectIds->count() === 1;
        $priced = $receipt->lines->isNotEmpty() && $receipt->lines->every(fn ($line) => $line->amount() !== null);
        $costMatches = $assignable && $priced && $targets->every(fn ($t) => $t['amount'] !== null)
            && abs((float) $targets->sum('amount') - (float) $receipt->lines->sum(fn ($line) => $line->amount())) < 0.005;
        $warning = ! $assignable
            ? ($projectIds->count() > 1 ? '여러 프로젝트의 입고입니다. 프로젝트별 비용 배분 검토가 필요하여 자동 귀속하지 않았습니다.' : 'WBS 귀속 확인 필요: 입고 전체 수량의 현장·프로젝트·공정 연결을 확인하세요. 미연결 수량은 자동 배분하지 않았습니다.')
            : (! $priced ? '단가 미확인 품목이 있어 공정별 원가를 확정하지 않았습니다.' : (! $costMatches ? '공정별 금액 합계와 입고 금액의 반올림 차이를 재무 담당자가 확인하세요.' : null));

        return ['project_id' => $assignable ? $projectIds->first() : null, 'wbs_code' => $assignable && $targets->count() === 1 ? $targets->first()['wbs_code'] : null,
            'complete' => (bool) $assignable,
            'targets' => $targets->all(), 'pricing_complete' => $priced, 'cost_total_matches' => $costMatches,
            'warning' => $warning,
            'allocations' => $allocations->map(fn ($a) => ['id' => $a->id, 'receipt_line_id' => $a->material_receipt_line_id, 'request_line_id' => $a->purchase_request_line_id, 'wbs_item_id' => $a->wbs_item_id, 'quantity' => (float) $a->quantity])->all()];
    }
}
