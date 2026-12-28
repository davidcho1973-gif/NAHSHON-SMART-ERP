<?php

namespace App\Services\Finance;

use App\Models\BoqItem;
use App\Models\ClaimWorkRecord;
use App\Models\ContractBoqLine;
use App\Models\ContractChange;
use App\Models\MaterialReceiptLine;
use App\Models\MobileExpense;
use App\Models\Project;
use App\Models\ProjectContract;
use App\Models\User;
use App\Models\WbsItem;
use App\Models\WbsLaborAllocation;
use App\Services\Admin\BillingAdminService;
use App\Services\Wbs\WbsTimeAllocationService;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 현장 손익표 — 원청 계약 줄마다 «받을 돈» 과 «들어간 돈» 을 나란히 놓는다.
 *
 * 원인(2026-12-06): 기성(받을 돈)은 계약 줄에, 우리 견적은 BOQ 대장에, 노무비는 공정표(WBS)에
 * 따로 쌓였고 서로 잇는 칸이 없었다. 그래서 «이 줄에서 남았나, 손해 봤나» 를 ERP 가 답하지
 * 못했다. 기준 줄은 원청 계약 줄 하나다 — 기성이 그 단위로 나가기 때문이다.
 *
 *   계약·인정(기성)·청구  ← 기성 근거 대장(ClaimEvidenceService) 그대로
 *   우리 견적              ← 이 줄에 매단 BOQ 줄 금액 합(여러 줄 → 한 계약 줄)
 *   실투입 자재            ← 이 줄로 연결된 송장 입고(ReceiptClaimConnector 의 반입 기록) × 송장 단가
 *   실투입 노무            ← 승인된 노무 배분(WBS 줄) 을, 그 공정에 매달린 BOQ 금액 비율로 나눔.
 *                           근거가 없으면 나누지 않고 «미배분» 으로 따로 보인다(지어내지 않는다).
 *
 * 숫자를 새로 저장하지 않는다. 매번 원장에서 다시 계산한다 — 손익표가 또 하나의 장부가 되면
 * 원장과 어긋나는 순간 아무도 어느 쪽을 믿을지 모른다.
 */
class SiteCostLedger
{
    private const STOP = ['and', 'the', 'with', 'for', 'one', 'side', 'both', 'type', 'new', 'existing', 'per', 'all', 'install', 'installation'];

    /** 같은 양을 다르게 쓰는 단위 — 이름 대조 점수에만 쓰고 수량 환산에는 쓰지 않는다. */
    private const UNIT_FAMILY = [
        'lf' => 'length', 'ft' => 'length', 'm' => 'length',
        'sf' => 'area', 'lf2' => 'area', 'sqft' => 'area', 'm2' => 'area',
        'cy' => 'volume', 'yd3' => 'volume', 'm3' => 'volume',
        'ea' => 'count', 'set' => 'count', 'pc' => 'count', 'pcs' => 'count', 'unit' => 'count',
        'ls' => 'lump', 'lot' => 'lump',
        'ton' => 'weight', 'lb' => 'weight',
    ];

    public function __construct(
        private readonly BillingAdminService $billing,
        private readonly ClaimEvidenceService $claims,
    ) {}

    /**
     * BOQ 줄마다 이 계약의 어느 줄에 붙일지 — 지금 연결과 이름이 닮은 후보(최대 3).
     * 후보는 제안일 뿐이다. 연결은 사람이 고른다(703K 대조: 이름만으로 확실한 짝은 13%).
     *
     * @return array<string, mixed>
     */
    public function links(int $contractId): array
    {
        $contract = $this->contract($contractId, false);
        if (is_array($contract)) {
            return $contract;
        }
        $lines = ContractBoqLine::where('project_contract_id', $contract->id)->orderBy('id')->get();
        $lineTokens = $lines->mapWithKeys(fn (ContractBoqLine $l) => [$l->id => $this->tokens($l->description.' '.$l->spec.' '.$l->group_label)]);

        $rows = $this->boqFor($contract)->map(function (BoqItem $b) use ($lines, $lineTokens): array {
            $tokens = $this->tokens($b->name_en.' '.$b->name_kr.' '.$b->spec);
            $candidates = $lines->map(fn (ContractBoqLine $l) => ['line' => $l, 'score' => $this->score($tokens, $lineTokens[$l->id], $b->unit, $l->unit)])
                ->filter(fn (array $c) => $c['score'] >= 0.34)->sortByDesc('score')->take(3)
                ->map(fn (array $c) => ['lineId' => $c['line']->id, 'lineNo' => $c['line']->line_no, 'description' => $c['line']->description,
                    'unit' => $c['line']->unit, 'score' => round($c['score'], 2)])->values()->all();

            return ['id' => $b->id, 'seq' => $b->seq, 'discipline' => $b->discipline, 'name' => $b->name_kr ?: $b->name_en,
                'nameEn' => $b->name_en, 'unit' => $b->unit, 'qty' => (float) $b->qty, 'amount' => (float) $b->amount,
                'wbsActivityId' => $b->wbs_activity_id, 'linkedLineId' => $b->contract_boq_line_id, 'candidates' => $candidates];
        })->values();

        return ['success' => true, 'canManage' => $this->billing->canManage(), 'contract' => $this->contractRow($contract),
            'lines' => $lines->map(fn (ContractBoqLine $l) => ['id' => $l->id, 'lineNo' => $l->line_no, 'description' => $l->description, 'unit' => $l->unit])->all(),
            'rows' => $rows->all(),
            'summary' => ['boqCount' => $rows->count(), 'linkedCount' => $rows->whereNotNull('linkedLineId')->count(),
                'suggestedCount' => $rows->whereNull('linkedLineId')->filter(fn ($r) => $r['candidates'] !== [])->count()]];
    }

    /**
     * BOQ 줄 하나를 계약 줄에 붙이거나(lineId) 뗀다(null). 같은 현장의 수주 계약 줄만 받는다.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function link(array $input): array
    {
        if (! $this->billing->canManage()) {
            return ['success' => false, 'error' => '기성 근거 관리 권한이 없습니다.'];
        }
        $boq = BoqItem::find((int) ($input['boqItemId'] ?? 0));
        $lineId = ($input['contractLineId'] ?? null) ? (int) $input['contractLineId'] : null;
        if (! $boq) {
            return ['success' => false, 'error' => 'BOQ 줄을 찾을 수 없습니다.'];
        }
        if ($lineId !== null) {
            $line = ContractBoqLine::find($lineId);
            $contract = $line ? $this->billing->findAccessibleContract((int) $line->project_contract_id) : null;
            if (! $contract || $contract->direction !== 'receivable') {
                return ['success' => false, 'error' => '접근 가능한 수주 계약 줄이 아닙니다.'];
            }
            if ((int) $this->boqSite($boq) !== (int) $contract->site_id) {
                return ['success' => false, 'error' => '다른 현장의 계약 줄에는 붙일 수 없습니다.'];
            }
        }
        $boq->forceFill(['contract_boq_line_id' => $lineId])->save();

        return ['success' => true, 'boqItemId' => $boq->id, 'contractLineId' => $lineId];
    }

    /**
     * 계약 줄마다 받을 돈 대 들어간 돈.
     *
     * @return array<string, mixed>
     */
    public function report(int $contractId, ?User $actor = null): array
    {
        $actor ??= auth()->user();
        $contract = $this->contract($contractId, false);
        if (is_array($contract)) {
            return $contract;
        }
        $ledger = $this->claims->getLedger($contract->id);
        if (! ($ledger['success'] ?? false)) {
            return $ledger;
        }

        $boq = $this->boqFor($contract);
        $estimate = $boq->whereNotNull('contract_boq_line_id')->groupBy('contract_boq_line_id')->map(fn ($g) => round((float) $g->sum('amount'), 2));
        $material = $this->materialByLine($contract);
        [$labor, $laborNote] = $this->laborByLine($contract, $boq, $actor);

        $rows = [];
        $totals = ['contract' => 0.0, 'earned' => 0.0, 'billed' => 0.0, 'estimate' => 0.0, 'material' => 0.0, 'labor' => 0.0];
        foreach ($ledger['lines'] as $line) {
            $id = (int) $line['id'];
            $row = [
                'lineId' => $id, 'lineNo' => $line['lineNo'], 'description' => $line['description'], 'unit' => $line['unit'],
                'contractQty' => (float) $line['contractQty'], 'contract' => (float) ($line['contractAmount'] ?? 0),
                'earned' => (float) ($line['verifiedAmount'] ?? 0), 'billed' => (float) ($line['allocatedAmount'] ?? 0),
                'estimate' => $estimate[$id] ?? null, 'boqCount' => $boq->where('contract_boq_line_id', $id)->count(),
                'material' => $material['amounts'][$id] ?? 0.0, 'materialUnpriced' => $material['unpriced'][$id] ?? 0,
                'labor' => $labor === null ? null : ($labor['lines'][$id] ?? 0.0),
            ];
            $actual = $row['material'] + ($row['labor'] ?? 0.0);
            // 손익은 «인정된 기성» 기준이다. 아직 인정 안 된 줄은 들어간 돈만 있고 손익은 비워 둔다.
            $row['margin'] = $row['earned'] > 0 || $actual > 0 ? round($row['earned'] - $actual, 2) : null;
            $row['flags'] = array_values(array_filter([
                $row['estimate'] !== null && $actual > $row['estimate'] ? '실투입이 우리 견적을 넘었습니다' : null,
                $row['margin'] !== null && $row['margin'] < 0 ? '인정 기성보다 많이 들어갔습니다' : null,
                $row['materialUnpriced'] > 0 ? '단가 없는 송장 줄 '.$row['materialUnpriced'].'개(금액 미포함)' : null,
            ]));
            foreach (['contract', 'earned', 'billed', 'estimate', 'material', 'labor'] as $k) {
                $totals[$k] += (float) ($row[$k] ?? 0);
            }
            $rows[] = $row;
        }
        $totals = array_map(fn ($v) => round($v, 2), $totals);
        $totals['margin'] = round($totals['earned'] - $totals['material'] - $totals['labor'], 2);

        $unlinked = $boq->whereNull('contract_boq_line_id');
        $dedup = app(TransactionCostDeduplicator::class);
        $projectCode = $contract->project_id ? Project::query()->whereKey($contract->project_id)->value('project_code') : null;
        $poMetrics = $contract->site_id
            ? $dedup->openPoCommitment((int) $contract->site_id, $contract->project_id, $projectCode)
            : ['openPoCommitment' => 0.0, 'totalPoAmount' => 0.0, 'postedAgainstPo' => 0.0, 'openPoCount' => 0];
        $canonicalExpenses = $contract->site_id
            ? $dedup->canonicalCostTotal((int) $contract->site_id, $contract->project_id)
            : 0.0;
        $submittedChangeIds = ContractChange::query()
            ->where('project_contract_id', $contract->id)
            ->where('status', 'submitted')
            ->pluck('id')->all();
        $unapprovedCoCost = $submittedChangeIds !== []
            ? round((float) MobileExpense::query()->canonicalCost()
                ->whereIn('contract_change_id', $submittedChangeIds)
                ->whereIn('status', ['pending', 'approved', 'paid'])
                ->sum('amount'), 2)
            : 0.0;
        $approvedContract = round((float) ($contract->current_amount ?? $totals['contract']), 2);
        $eacSummary = ClaimToCashControlService::calculateEac(
            $approvedContract,
            max($canonicalExpenses, round($totals['material'] + $totals['labor'], 2)),
            $poMetrics['openPoCommitment'],
            0.0,
            $contract->markup_percent !== null ? (float) $contract->markup_percent : null,
        );

        return [
            'success' => true,
            'contract' => $this->contractRow($contract),
            'rows' => $rows,
            'totals' => $totals,
            'eac' => $eacSummary + [
                'canonicalExpenseTotal' => $canonicalExpenses,
                'unapprovedCoCost' => $unapprovedCoCost,
                'openPoCount' => $poMetrics['openPoCount'],
            ],
            'gaps' => [
                'boqUnlinkedCount' => $unlinked->count(),
                'boqUnlinkedAmount' => round((float) $unlinked->sum('amount'), 2),
                'boqWithoutWbs' => $boq->whereNotNull('contract_boq_line_id')->filter(fn ($b) => blank($b->wbs_activity_id))->count(),
                'laborUnassigned' => $labor === null ? null : round($labor['unassigned'], 2),
                'laborVisible' => $labor !== null,
                'laborNote' => $laborNote,
            ],
        ];
    }

    /** 송장 입고 → 계약 줄 반입 기록(반려 제외) × 그 송장 줄 단가. */
    private function materialByLine(ProjectContract $contract): array
    {
        $records = ClaimWorkRecord::query()
            ->whereHas('line', fn ($q) => $q->where('project_contract_id', $contract->id))
            ->where('source_ref', 'like', ReceiptClaimConnector::PREFIX.'%')
            ->where('status', '!=', 'rejected')
            ->get(['id', 'contract_boq_line_id', 'source_ref']);

        $amounts = [];
        $unpriced = [];
        $receiptLines = MaterialReceiptLine::whereIn('id', $records->map(fn ($r) => (int) (explode(':', (string) $r->source_ref)[2] ?? 0))->filter()->unique()->all())
            ->get(['id', 'quantity', 'unit_price'])->keyBy('id');
        // 같은 송장 줄이 여러 기록(정정 회차)으로 남을 수 있다 — 송장 줄 하나는 한 번만 센다.
        foreach ($records->unique(fn ($r) => (int) $r->contract_boq_line_id.'|'.(explode(':', (string) $r->source_ref)[2] ?? '')) as $r) {
            $lineId = (int) $r->contract_boq_line_id;
            $receiptLine = $receiptLines->get((int) (explode(':', (string) $r->source_ref)[2] ?? 0));
            if (! $receiptLine) {
                continue;
            }
            if ($receiptLine->unit_price === null) {
                $unpriced[$lineId] = ($unpriced[$lineId] ?? 0) + 1;

                continue;
            }
            $amounts[$lineId] = round(($amounts[$lineId] ?? 0) + (float) $receiptLine->quantity * (float) $receiptLine->unit_price, 2);
        }

        return ['amounts' => $amounts, 'unpriced' => $unpriced];
    }

    /**
     * 승인된 노무 배분(WBS 줄 단위)을 계약 줄로. 한 공정에 BOQ 줄이 여럿이면 그 BOQ 금액 비율로 나눈다.
     * 공정에 계약 줄로 이어진 BOQ 가 없으면 나누지 않고 «미배분» 에 남긴다.
     *
     * @return array{0: array{lines: array<int, float>, unassigned: float}|null, 1: string}
     */
    private function laborByLine(ProjectContract $contract, Collection $boq, ?User $actor): array
    {
        $time = app(WbsTimeAllocationService::class);
        if (! $actor || ! $time->canMoney($actor)) {
            return [null, '노무비는 급여 금액 권한이 있어야 보입니다.'];
        }
        $wbs = WbsItem::where('site_id', $contract->site_id)->where('level', WbsItem::LEVEL_SUBTASK)->get(['id', 'activity_id']);
        $byWbs = [];
        foreach (WbsLaborAllocation::with(['lines', 'timesheet'])->where('status', 'approved')
            ->whereHas('lines', fn ($q) => $q->whereIn('wbs_item_id', $wbs->pluck('id')))->get() as $allocation) {
            try {
                $time->authorize($actor, $allocation->timesheet);
            } catch (HttpException $e) {
                if ($e->getStatusCode() !== 403) {
                    throw $e;
                }

                continue;
            }
            if (! $time->isCurrent($allocation)) {
                continue; // 급여가 바뀌어 낡은 배분은 세지 않는다(노무 요약과 같은 규칙)
            }
            foreach ($allocation->lines as $l) {
                $byWbs[(int) $l->wbs_item_id] = ($byWbs[(int) $l->wbs_item_id] ?? 0) + (float) $l->amount;
            }
        }

        $activityOf = $wbs->pluck('activity_id', 'id');
        $linked = $boq->whereNotNull('contract_boq_line_id')->filter(fn ($b) => filled($b->wbs_activity_id));
        $out = ['lines' => [], 'unassigned' => 0.0];
        foreach ($byWbs as $wbsId => $amount) {
            $activity = strtoupper((string) ($activityOf[$wbsId] ?? ''));
            $shares = $linked->filter(fn ($b) => strtoupper((string) $b->wbs_activity_id) === $activity && $activity !== '');
            $base = (float) $shares->sum('amount');
            if ($shares->isEmpty() || $base <= 0) {
                $out['unassigned'] += $amount;

                continue;
            }
            foreach ($shares as $b) {
                $id = (int) $b->contract_boq_line_id;
                $out['lines'][$id] = round(($out['lines'][$id] ?? 0) + $amount * (float) $b->amount / $base, 2);
            }
        }

        return [$out, '노무비는 공정 단위로 기록되어, 그 공정에 묶인 BOQ 금액 비율로 계약 줄에 나눴습니다(추정 배분).'];
    }

    /** 이 계약 현장의 BOQ 줄 — BOQ 의 현장 칸이 비어 있으면 프로젝트의 현장으로 본다. */
    private function boqFor(ProjectContract $contract): Collection
    {
        $projects = Project::where('site_id', $contract->site_id)->pluck('id');

        return BoqItem::query()
            ->where(fn ($q) => $q->where('site_id', $contract->site_id)
                ->orWhere(fn ($p) => $p->whereNull('site_id')->whereIn('project_id', $projects)))
            ->orderBy('project_id')->orderBy('seq')->get();
    }

    private function boqSite(BoqItem $boq): ?int
    {
        return $boq->site_id ?: Project::whereKey($boq->project_id)->value('site_id');
    }

    /** @return ProjectContract|array<string, mixed> */
    private function contract(int $id, bool $write)
    {
        if ($write ? ! $this->billing->canManage() : ! $this->billing->canView()) {
            return ['success' => false, 'error' => '기성 근거 관리 권한이 없습니다.'];
        }
        $contract = $this->billing->findAccessibleContract($id);
        if (! $contract || $contract->direction !== 'receivable') {
            return ['success' => false, 'error' => '접근 가능한 수주 계약을 찾을 수 없습니다.'];
        }

        return $contract;
    }

    private function contractRow(ProjectContract $c): array
    {
        return ['id' => $c->id, 'title' => $c->title, 'siteId' => $c->site_id];
    }

    /** @return array<string, true> */
    private function tokens(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [];

        return array_fill_keys(array_filter($words, fn ($w) => mb_strlen($w) > 2 && ! in_array($w, self::STOP, true) && ! ctype_digit($w)), true);
    }

    /** 겹치는 낱말 비율(짧은 쪽 기준) + 같은 종류 단위면 가산. */
    private function score(array $a, array $b, ?string $unitA, ?string $unitB): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }
        $overlap = count(array_intersect_key($a, $b)) / min(count($a), count($b));
        $fa = self::UNIT_FAMILY[mb_strtolower(trim((string) $unitA))] ?? null;
        $fb = self::UNIT_FAMILY[mb_strtolower(trim((string) $unitB))] ?? null;

        return min(1.0, $overlap + ($fa !== null && $fa === $fb ? 0.1 : 0.0));
    }
}
