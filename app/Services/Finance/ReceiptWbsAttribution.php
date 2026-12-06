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
            ->select(['a.id', 'a.quantity', 'a.material_receipt_line_id', 'a.purchase_request_line_id', 'p.wbs_item_id', 'w.wbs_code', 'w.project_code', 'w.site_id as wbs_site_id', 'request.site_id as request_site_id'])->get();
        $complete = $allocations->isNotEmpty();
        foreach ($receipt->lines as $line) {
            if (round((float) $allocations->where('material_receipt_line_id', $line->id)->sum('quantity'), 3) !== round((float) $line->quantity, 3)) {
                $complete = false;
            }
        }
        if ($allocations->contains(fn ($a) => ! $a->wbs_item_id || (int) $a->wbs_site_id !== (int) $receipt->site_id || (int) $a->request_site_id !== (int) $receipt->site_id)) {
            $complete = false;
        }
        $wbsIds = $allocations->pluck('wbs_item_id')->filter()->unique();
        $target = $allocations->first();
        $projects = $target?->project_code ? Project::where('project_code', $target->project_code)->get() : collect();
        $project = $projects->count() === 1 ? $projects->first() : null;
        $assignable = $complete && $wbsIds->count() === 1 && $project && (int) $project->site_id === (int) $receipt->site_id
            && (! $project->company_id || ! $receipt->company_id || (int) $project->company_id === (int) $receipt->company_id);

        return ['project_id' => $assignable ? $project->id : null, 'wbs_code' => $assignable ? $target->wbs_code : null,
            'complete' => (bool) $assignable,
            'warning' => $assignable ? null : 'WBS 귀속 확인 필요: 입고 전체를 하나의 현장·프로젝트 WBS로 확인하지 못했습니다. 미연결 수량 또는 여러 WBS를 확인하세요. 자동 배분하지 않았습니다.',
            'allocations' => $allocations->map(fn ($a) => ['id' => $a->id, 'receipt_line_id' => $a->material_receipt_line_id, 'request_line_id' => $a->purchase_request_line_id, 'wbs_item_id' => $a->wbs_item_id, 'quantity' => (float) $a->quantity])->all()];
    }
}
