<?php

namespace App\Services\Ops;

use App\Jobs\WriteDailyClosingReportJob;
use App\Models\ClaimSubmission;
use App\Models\DailyClosingReport;
use App\Models\DailyCrewReport;
use App\Models\DailyTradeReport;
use App\Models\Equipment;
use App\Models\IntegratedDocument;
use App\Models\MaterialReceipt;
use App\Models\MaterialStockMovement;
use App\Models\OpsIntakeBatch;
use App\Models\OpsIntakeItem;
use App\Models\OpsLaborReport;
use App\Models\OpsMeeting;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestOrder;
use App\Models\ReportRecipient;
use App\Models\SafetyPermit;
use App\Models\SafetyWorkIssue;
use App\Models\SafetyWorkItem;
use App\Models\Site;
use App\Models\Submittal;
use App\Models\WbsItem;
use App\Models\WbsPhoto;
use App\Models\WorkFollowup;
use App\Services\Attendance\DailyHeadcountService;
use App\Services\Ocr\OcrEngine;
use App\Services\Wbs\WbsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 일일 마감 보고서 — 마감 버튼 한 번으로 그날 상황실에 올라온 모든 것을 정리한다.
 *
 * 설계 원칙: **숫자는 DB 에서, 문장은 AI 에서, 그리고 사람이 쓴 것은 사람 것 그대로.**
 *
 * 인원·진도·지출 같은 수치를 AI 에게 세게 하면 보고서의 숫자가 틀릴 수 있고, 숫자가 한 번
 * 틀리면 보고서 전체를 못 믿는다. 그래서 집계는 코드가 정확히 뽑고, AI 는 그 숫자를 근거로
 * 총평·이슈·내일 계획만 쓴다.
 *
 * 여기에 하나가 더 있다 — **현장소장이 현장앱에서 직접 쓴 보고**(`metrics.field`).
 * 예전에는 그게 `field_daily_reports` 라는 별도 표에 있어서 이 마감이 못 봤고, 그래서
 * AI 가 "오늘 한 일 / 내일 할 일" 을 처음부터 다시 썼다. 같은 것을 두 사람이 두 번 쓰고
 * 어긋나면 가릴 방법이 없는 상태였다. 2026-08-18 에 표를 하나로 합쳐서, 이제 사람이 쓴
 * 문장은 그대로 살리고 AI 는 거기에 집계가 드러낸 것만 덧붙인다.
 */
class DailyClosingService
{
    public function __construct(
        private readonly OcrEngine $engine,
        private readonly DailyHeadcountService $headcount,
        private readonly OpsActionService $actions,
    ) {}

    /**
     * 마감을 시작한다 — 보고서 레코드를 만들고 전용 DB 큐(daily-closing)로 넘긴다.
     *
     * @return array<string, mixed>
     */
    public function start(?int $siteId, ?string $date = null, ?int $userId = null): array
    {
        $site = $siteId ? Site::find($siteId) : null;
        $tz = $site?->timezone ?: config('app.timezone');
        $reportDate = $date ?: Carbon::now($tz)->toDateString();
        $closedAt = now()->startOfSecond();

        $report = DailyClosingReport::updateOrCreate(
            ['site_id' => $siteId, 'report_date' => $reportDate],
            ['status' => DailyClosingReport::WRITING, 'error' => null, 'closed_by_id' => $userId, 'closed_at' => $closedAt],
        );

        // 웹 요청 프로세스(->afterResponse)가 아니라 전용 DB 큐 워커에서 처리한다.
        // PHP-FPM 시간 제한이나 재시작으로 끊기면 status='writing' 에 영구 고착되는 원인을 없앤다.
        WriteDailyClosingReportJob::dispatch($report->id, $closedAt->timestamp);

        return [
            'success' => true,
            'status' => DailyClosingReport::WRITING,
            'reportId' => $report->id,
            'date' => $reportDate,
            'closedAtIso' => $closedAt->toIso8601String(),
        ];
    }

    /** 실제 작성(전용 큐 워커). 집계 → AI 서술 → 문서함 편철 → 완료. */
    public function write(int $reportId, ?int $expectedClosedAt = null): void
    {
        $report = DailyClosingReport::find($reportId);
        if (! $report) {
            return;
        }

        if ($expectedClosedAt !== null && $report->closed_at?->timestamp !== $expectedClosedAt) {
            return;
        }

        // 텍스트 요약만 요청하므로 모델당 300초씩 폴백 체인을 태우면 최대 30분까지 매달린다.
        // 60~90초로 제한하고 끝나면 원래 설정을 복원한다.
        $previousTimeout = config('services.gemini.timeout');
        config(['services.gemini.timeout' => max(60, min(90, (int) ($previousTimeout ?: 60)))]);

        try {
            $metrics = $this->metrics($report->site_id, $report->report_date->toDateString());
            $narrative = $this->narrate($report, $metrics);

            $current = DailyClosingReport::find($reportId);
            if (! $current || ($expectedClosedAt !== null && $current->closed_at?->timestamp !== $expectedClosedAt)) {
                return;
            }

            $current->update([
                'metrics' => $metrics,
                'narrative' => $narrative,
                'status' => DailyClosingReport::WRITING,
                'error' => null,
            ]);
            app(DailyReportArchive::class)->save(
                $current->fresh(), ReportRecipient::CLOSING,
                app(DailyReportComposer::class)->closing($current->fresh()),
            );

            $final = DailyClosingReport::find($reportId);
            if (! $final || ($expectedClosedAt !== null && $final->closed_at?->timestamp !== $expectedClosedAt)) {
                return;
            }

            $final->update(['status' => DailyClosingReport::DONE, 'error' => null]);
        } catch (\Throwable $e) {
            report($e);
            $current = DailyClosingReport::find($reportId);
            if ($current && ($expectedClosedAt === null || $current->closed_at?->timestamp === $expectedClosedAt)) {
                $current->update(['status' => DailyClosingReport::FAILED, 'error' => $e->getMessage()]);
            }
        } finally {
            config(['services.gemini.timeout' => $previousTimeout]);
        }
    }

    /**
     * "작성 중(writing)" 에 멈춘 마감 보고서를 실패로 정리한다 — 사용자가 [다시 마감] 으로 즉시 복구할 수 있게.
     *
     * - 큐에 잡이 아예 없는 고아 상태(배포 전 afterResponse 중단 등): 5분 경과 시 정리
     * - 큐에 잡이 있더라도 15분(워커 상한 600s + 여유) 초과 시 정리
     */
    public function reapStuck(int $minutes = 15): int
    {
        $maxMinutes = max(15, $minutes);
        $orphanMinutes = min(5, max(1, $minutes));
        $orphanCutoff = now()->subMinutes($orphanMinutes);
        $maxCutoff = now()->subMinutes($maxMinutes);

        $stuckIds = DailyClosingReport::query()
            ->where('status', DailyClosingReport::WRITING)
            ->where('updated_at', '<', $orphanCutoff)
            ->pluck('id');

        $failed = 0;

        foreach ($stuckIds as $id) {
            $changed = DB::transaction(function () use ($id, $orphanCutoff, $maxCutoff, $orphanMinutes, $maxMinutes): bool {
                $report = DailyClosingReport::query()->whereKey($id)->lockForUpdate()->first();
                if (! $report || $report->status !== DailyClosingReport::WRITING || $report->updated_at->gte($orphanCutoff)) {
                    return false;
                }

                $hasJob = $this->hasQueuedWriteJob($report->id);
                if ($hasJob && $report->updated_at->gte($maxCutoff)) {
                    return false;
                }

                $waited = $hasJob ? $maxMinutes : $orphanMinutes;
                $report->update([
                    'status' => DailyClosingReport::FAILED,
                    'error' => "마감 보고서 작성 요청 뒤 {$waited}분 넘게 완료되지 않아 중단했습니다. "
                        .'서버 작업이 중간에 종료되었을 수 있습니다 — [다시 마감]을 눌러 다시 시도해 주세요.',
                ]);

                return true;
            });

            if ($changed) {
                $failed++;
            }
        }

        return $failed;
    }

    private function hasQueuedWriteJob(int $reportId): bool
    {
        $config = config('queue.connections.'.WriteDailyClosingReportJob::CONNECTION, []);
        if (($config['driver'] ?? null) !== 'database') {
            return false;
        }

        return DB::connection($config['connection'] ?? null)
            ->table($config['table'] ?? 'jobs')
            ->where('queue', WriteDailyClosingReportJob::QUEUE)
            ->whereRaw("payload::jsonb->>'displayName' = ?", [WriteDailyClosingReportJob::class])
            ->whereRaw("payload::jsonb->'data'->>'command' LIKE ?", ['%"reportId";i:'.$reportId.';%'])
            ->exists();
    }

    /**
     * 그날의 확정 집계 — 전부 DB 에서 뽑는다.
     *
     * @return array<string, mixed>
     */
    public function metrics(?int $siteId, string $date): array
    {
        $site = $siteId ? Site::find($siteId) : null;

        // 현장이 직접 쓴 것. 같은 줄에 있으므로 다른 표를 찾아갈 필요가 없다.
        $report = DailyClosingReport::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId), fn ($q) => $q->whereNull('site_id'))
            ->whereDate('report_date', $date)
            ->first();

        // ── 인원: 상황실 보고 vs 게이트 QR 실적. 이 차이가 이 보고서의 핵심이다.
        $reports = OpsLaborReport::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->where('work_date', $date)->with('company')->get();

        $reportedByCompany = $reports->map(fn (OpsLaborReport $r): array => [
            'company' => $r->label(),
            'trade' => $r->trade,
            'headcount' => $r->headcount,
        ])->sortByDesc('headcount')->values()->all();

        $actual = $this->headcount->today($siteId, $date);
        $reportedTotal = (int) $reports->sum('headcount');

        // 상황실 인원 보고가 없는 날이면 <b>아침 작업계획서</b>의 투입 인원을 쓴다.
        // 계획서에 "나손 전기 6명" 이라고 적고 저녁 보고서에 "0명" 이 찍히면
        // 원청은 그 보고서를 못 믿는다. 같은 것을 두 번 입력시키지 않는 것이
        // 이 시스템의 원칙이므로, 아침에 쓴 것이 저녁에 자동으로 흘러가야 한다.
        if ($reportedByCompany === [] && $report && ($report->plan['crews'] ?? []) !== []) {
            foreach ($report->plan['crews'] as $c) {
                $head = (int) ($c['headcount'] ?? 0);
                if ($head <= 0) {
                    continue;
                }
                $reportedByCompany[] = [
                    'company' => (string) ($c['company'] ?? ''),
                    'trade' => (string) ($c['trade'] ?? ''),
                    'headcount' => $head,
                    // 어디서 온 숫자인지 밝힌다 — 출처가 없는 숫자는 나중에 설명하지 못한다.
                    'source' => '작업계획서',
                ];
                $reportedTotal += $head;
            }
        }
        $actualTotal = (int) ($actual['direct']['count'] + $actual['indirect']['count'] + $actual['other']['count']);

        $crew = $this->crewSummary($siteId, $date);

        // ── 상황실 활동
        //
        // 날짜 경계를 현장 시간대로 잡는다. created_at 은 앱 시간대의 벽시계로 저장되고
        // $date 는 현장 로컬 날짜라, whereDate 로 그냥 비교하면 시차가 있는 현장에서
        // 하루가 통째로 어긋난다 — 그날 올라온 보고가 마감 집계에서 사라지고,
        // 진척 목록의 «누가 말했는가» 도 함께 비어 버린다.
        [$from, $to] = $this->localDayWindow($site, $date);

        $batches = OpsIntakeBatch::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->where(function ($q) use ($from, $to, $date) {
                $q->where(fn ($ordinary) => $ordinary->where(fn ($s) => $s->whereNull('source')->orWhere('source', '!=', 'meeting'))->where('created_at', '>=', $from)->where('created_at', '<', $to))
                    ->orWhereIn('id', OpsMeeting::whereDate('meeting_on', $date)->whereNotNull('ops_intake_batch_id')->select('ops_intake_batch_id'));
            })
            ->get();

        $items = OpsIntakeItem::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->whereIn('ops_intake_batch_id', $batches->pluck('id'))
            ->get();

        $byCategory = $items->groupBy('category')->map->count();

        // 공종별 일일보고 — 마감의 뼈대. 각 반장이 낸 것이 여기 모이고, 안 낸 공종은
        // 안 낸 채로 드러난다. 이 블록이 없으면 마감보고서는 "누가 무엇을 말했는지"
        // 없이 숫자만 남고, 빠진 공종이 있어도 알 방법이 없다.
        $trades = $this->tradeReportSummary($siteId, $date, $batches, $items);
        $manHours = $this->headcount->manHoursSummary($siteId, $date);

        return [
            'date' => $date,
            'site' => ['id' => $siteId, 'name' => $site?->name, 'code' => $site?->code],
            'weather' => $this->weatherSummary($report),
            'labor' => [
                'reported' => $reportedTotal,
                'actualQr' => $actualTotal,
                'gap' => $reportedTotal - $actualTotal,
                'byCompany' => $reportedByCompany,
                'directHours' => $actual['direct']['workedHours'],
                'directAvgHours' => $actual['direct']['avgHours'],
                'todayHours' => $manHours['todayHours'],
                'cumulativeHours' => $manHours['cumulativeHours'],
                'workDays' => $manHours['workDays'],
                'openClockOut' => $actual['direct']['open'] + $actual['indirect']['open'],
                // 모바일 팀 마감이 남긴 것 — QR 에 안 잡히는 외부 인원과 수기 보정.
                'crew' => $crew,
                // 그날 최종 인원. QR 실적에 팀 마감의 외부인원·보정을 얹은 값이고,
                // 이 보고서가 그 정본이다. 예전에는 이 숫자가 팀별 daily_crew_reports 에
                // 흩어져 있어서 현장 단위 최종 인원을 아무도 갖고 있지 않았다.
                'final' => max(0, $actualTotal + $crew['external'] + $crew['adjustment']),
            ],
            'ops' => [
                'batches' => $batches->count(),
                'photos' => (int) $batches->sum('image_count'),
                'evidenceFiled' => (int) $batches->sum('evidence_filed'),
                'parsed' => $items->count(),
                'applied' => $items->where('status', 'applied')->count(),
                'pending' => $items->whereIn('status', ['pending', 'needs_input'])->count(),
                'byCategory' => $byCategory->all(),
            ],
            'progress' => $items->where('category', 'progress')->map(fn (OpsIntakeItem $i): array => [
                'target' => $i->target_name ?: $i->target_code,
                'summary' => $i->summary,
                'proposed' => $i->proposed,
                'status' => $i->status,
                // 누가 말한 숫자인지 붙인다. 출처 없는 진척률은 나중에 아무도 설명하지 못한다.
                'trade' => $trades['byBatch'][$i->ops_intake_batch_id]['trade'] ?? null,
                'reportedBy' => $trades['byBatch'][$i->ops_intake_batch_id]['by'] ?? null,
            ])->values()->all(),
            'procurement' => $items->where('category', 'procurement')->map(fn (OpsIntakeItem $i): array => [
                'target' => $i->target_name ?: $i->target_code,
                'summary' => $i->summary,
                'status' => $i->status,
            ])->values()->all(),
            'issues' => $items->where('category', 'issue')->map(fn (OpsIntakeItem $i): array => [
                'summary' => $i->summary,
                'status' => $i->status,
            ])->values()->all(),
            'expenses' => $items->where('category', 'expense')->map(fn (OpsIntakeItem $i): array => [
                'summary' => $i->summary,
                'amount' => (float) (($i->proposed['amount'] ?? 0)),
                'status' => $i->status,
            ])->values()->all(),
            // 공정·자재·인원 어디에도 안 들어가는 것들 — 원청 지시·승인·의사결정·준비물.
            // 이게 곧 "오늘 한 일 / 내일 할 일" 이다.
            'actions' => $this->actionSummary($siteId, $date),

            // ── 공종별 일일보고. 각 반장이 자기 몫으로 낸 것과, 안 낸 공종.
            'tradeReports' => $trades['board'],

            // ── 사무·관리자의 하루. 제출물·청구·인허가·인사·행정 — 현장의 «몇 % 했다» 와
            // 나란히 놓여야 «오늘 무엇이 막혔는가» 가 보인다(후드 샵드로잉 미제출은
            // 공정표의 K050 착수 위험이다). 이 블록이 없으면 보고서는 현장 절반이다.
            'office' => $this->officeSummary($items, $trades['byBatch']),

            // ── 공식 ERP 원장 직접 집계 — 대화방 메모에 의존하지 않고 정본 원장에서 뽑는다.
            // 입고는 자재 반입 사실이며 시공 완료와 분리해 표시한다.
            'materials' => $this->materialLedgerSummary($siteId, $date, $from, $to),
            'ledgers' => $this->canonicalLedgerSummary($siteId, $date, $from, $to),

            // 현장 공정률 — 공정표에서 계산한 값(진척률의 정본 산식). 현장이 손으로 적은
            // field.progressRate 와 <b>나란히</b> 둔다. 둘을 하나로 합치지 않는 이유는
            // 어긋날 때가 곧 관리 포인트이기 때문이다(보고 70% / 공정표 55%).
            'schedule' => $this->scheduleProgress($siteId),

            // ── 원청 제출용으로 새로 붙인 세 블록. 예전 보고서에는 없다.
            // 마감 화면만 볼 때는 없어도 그만이었지만, 원청에 내는 일보에는
            // 장비·안전·사진이 빠지면 반려된다.
            'equipment' => $this->equipmentSummary($siteId),
            'safety' => $this->safetySummary($siteId, $date),
            'photos' => $this->photoSummary($siteId, $date),

            // 현장소장이 현장앱에서 직접 쓴 것. 날씨·오늘 한 일·내일 할 일·진도율·TBM.
            // 사람이 본 것이라 이 보고서에서 가장 1차 사실에 가깝고, AI 서술은 이걸
            // 다시 쓰는 게 아니라 근거로 삼는다.
            'field' => $report && $report->hasFieldReport() ? $report->fieldReport() : null,
        ];
    }

    /**
     * 현장 날씨 정본 선택 — 현장앱 직접 입력이 우선이고, 비어 있으면 아침 작업계획서에서 승계한다.
     *
     * @return array{weather: string, temperature: string, source: ?string}
     */
    private function weatherSummary(?DailyClosingReport $report): array
    {
        if (! $report) {
            return ['weather' => '', 'temperature' => '', 'source' => null];
        }

        $fieldWeather = trim((string) ($report->weather ?? ''));
        $fieldTemp = trim((string) ($report->temperature ?? ''));
        if ($fieldWeather !== '' || $fieldTemp !== '') {
            return ['weather' => $fieldWeather, 'temperature' => $fieldTemp, 'source' => '현장 보고'];
        }

        $plan = $report->plan ?: [];
        $planWeather = trim((string) ($plan['weather'] ?? ''));
        $planTemp = trim((string) ($plan['temperature'] ?? ''));
        if ($planWeather !== '' || $planTemp !== '') {
            return ['weather' => $planWeather, 'temperature' => $planTemp, 'source' => '작업계획서'];
        }

        return ['weather' => '', 'temperature' => '', 'source' => null];
    }

    /**
     * 구매요청 · 발주 · 입고 · 자재수불 정식 원장 집계.
     *
     * 대화방 AI 메모(`procurement`)와 별도로 실제 DB 원장에서 당일 이동·반입·요청을 뽑는다.
     * 입고 확정 여부(`confirmed` vs `draft`)를 구분하고, 역거래된 수불은 제외한다.
     *
     * @return array<string, mixed>
     */
    private function materialLedgerSummary(?int $siteId, string $date, Carbon $from, Carbon $to): array
    {
        $empty = [
            'receipts' => [],
            'movements' => [],
            'requests' => [],
            'orders' => [],
            'receiptCount' => 0,
            'confirmedReceiptCount' => 0,
            'movementCount' => 0,
            'requestCount' => 0,
            'orderCount' => 0,
            'hasActivity' => false,
        ];

        try {
            $receiptModels = MaterialReceipt::query()
                ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
                ->whereDate('received_on', $date)
                ->with('lines')
                ->orderBy('id')
                ->limit(20)
                ->get();

            $receipts = $receiptModels->map(function (MaterialReceipt $r): array {
                $items = $r->lines->take(3)->map(function ($line): string {
                    $qty = rtrim(rtrim(number_format((float) $line->quantity, 3, '.', ''), '0'), '.');

                    return trim($line->name.' '.$qty.($line->unit ? ' '.$line->unit : ''));
                })->values()->all();

                return [
                    'id' => $r->id,
                    'vendor' => (string) ($r->vendor ?: '업체 미지정'),
                    'poNo' => (string) ($r->po_no ?? ''),
                    'deliveryNo' => (string) ($r->delivery_no ?? ''),
                    'status' => (string) $r->status,
                    'statusLabel' => $r->isConfirmed() ? '입고 확정' : '확인 대기',
                    'lineCount' => $r->lines->count(),
                    'items' => $items,
                ];
            })->values()->all();

            $reversedIds = MaterialStockMovement::query()
                ->whereNotNull('reversal_of_id')
                ->pluck('reversal_of_id')
                ->all();

            $movementModels = MaterialStockMovement::query()
                ->when($siteId, fn ($q) => $q->where(fn ($s) => $s->where('from_site_id', $siteId)->orWhere('to_site_id', $siteId)))
                ->whereDate('occurred_on', $date)
                ->where('kind', '!=', 'reversal')
                ->when($reversedIds !== [], fn ($q) => $q->whereNotIn('id', $reversedIds))
                ->with('line:id,name,unit')
                ->orderBy('id')
                ->limit(25)
                ->get();

            $wbsCodes = $movementModels->pluck('wbs_item_id')->filter()->unique()->isNotEmpty()
                ? WbsItem::query()->whereIn('id', $movementModels->pluck('wbs_item_id')->filter()->unique())->pluck('wbs_code', 'id')->all()
                : [];

            $kindLabels = ['use' => '사용', 'transfer' => '이동', 'return' => '반품'];
            $movements = $movementModels->map(function (MaterialStockMovement $m) use ($kindLabels, $wbsCodes): array {
                $qty = rtrim(rtrim(number_format((float) $m->quantity, 3, '.', ''), '0'), '.');

                return [
                    'id' => $m->id,
                    'kind' => (string) $m->kind,
                    'kindLabel' => $kindLabels[$m->kind] ?? (string) $m->kind,
                    'itemName' => (string) ($m->line?->name ?? '자재 #'.$m->material_receipt_line_id),
                    'quantity' => $qty,
                    'unit' => (string) ($m->line?->unit ?? ''),
                    'wbsCode' => $m->wbs_item_id ? (string) ($wbsCodes[$m->wbs_item_id] ?? '') : '',
                    'note' => (string) ($m->note ?? ''),
                ];
            })->values()->all();

            $requestModels = PurchaseRequest::query()
                ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
                ->where(fn ($q) => $q
                    ->where(fn ($c) => $c->where('created_at', '>=', $from)->where('created_at', '<', $to))
                    ->orWhere(fn ($u) => $u->where('updated_at', '>=', $from)->where('updated_at', '<', $to)))
                ->with('lines')
                ->orderBy('id')
                ->limit(20)
                ->get();

            $requests = $requestModels->map(function (PurchaseRequest $pr): array {
                $names = $pr->lines->take(2)->pluck('name')->filter()->all();
                $extra = max(0, $pr->lines->count() - count($names));
                $summary = $names !== []
                    ? implode(', ', $names).($extra > 0 ? " 외 {$extra}건" : '')
                    : (string) ($pr->note ?: '구매요청');

                return [
                    'id' => $pr->id,
                    'code' => sprintf('PR-%06d', $pr->id),
                    'status' => (string) $pr->status,
                    'statusLabel' => PurchaseRequest::STATUSES[$pr->status] ?? (string) $pr->status,
                    'lineCount' => $pr->lines->count(),
                    'summary' => $summary,
                    'needBy' => $pr->need_by?->toDateString(),
                    'eta' => $pr->eta?->toDateString(),
                ];
            })->values()->all();

            $orderModels = PurchaseRequestOrder::query()
                ->when($siteId, fn ($q) => $q->whereIn(
                    'purchase_request_id',
                    PurchaseRequest::query()->where('site_id', $siteId)->select('id'),
                ))
                ->where('ordered_at', '>=', $from)
                ->where('ordered_at', '<', $to)
                ->orderBy('id')
                ->limit(20)
                ->get();

            $orders = $orderModels->map(fn (PurchaseRequestOrder $o): array => [
                'id' => $o->id,
                'requestId' => $o->purchase_request_id,
                'orderNumber' => (string) ($o->order_number ?? ''),
                'vendor' => (string) ($o->vendor ?? ''),
                'amount' => $o->amount !== null ? (float) $o->amount : null,
                'currency' => (string) ($o->currency ?: 'USD'),
            ])->values()->all();

            $confirmedReceiptCount = $receiptModels->filter(fn (MaterialReceipt $r): bool => $r->isConfirmed())->count();

            return [
                'receipts' => $receipts,
                'movements' => $movements,
                'requests' => $requests,
                'orders' => $orders,
                'receiptCount' => count($receipts),
                'confirmedReceiptCount' => $confirmedReceiptCount,
                'movementCount' => count($movements),
                'requestCount' => count($requests),
                'orderCount' => count($orders),
                'hasActivity' => count($receipts) + count($movements) + count($requests) + count($orders) > 0,
            ];
        } catch (\Throwable $e) {
            report($e);

            return $empty;
        }
    }

    /**
     * 제출물(Submittal) · 기성 제출(ClaimSubmission) · 업무 후속추적(WorkFollowup) 정식 원장 집계.
     *
     * @return array<string, mixed>
     */
    private function canonicalLedgerSummary(?int $siteId, string $date, Carbon $from, Carbon $to): array
    {
        $empty = [
            'submittals' => [],
            'claims' => [],
            'followups' => [],
            'submittalCount' => 0,
            'overdueGateSubmittals' => 0,
            'claimCount' => 0,
            'followupAttentionCount' => 0,
            'followupCompletedToday' => 0,
            'hasActivity' => false,
        ];

        try {
            $fromIso = $from->toIso8601String();
            $toIso = $to->toIso8601String();

            $submittalModels = Submittal::query()
                ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
                ->where(function ($q) use ($date, $fromIso, $toIso): void {
                    $q->whereDate('submitted_on', $date)
                        ->orWhereDate('approved_on', $date)
                        ->orWhere(fn ($rej) => $rej->where('status', '반려')->where('updated_at', '>=', $fromIso)->where('updated_at', '<', $toIso))
                        ->orWhere(fn ($gate) => $gate->where('gate', true)
                            ->whereNotIn('status', ['승인', '조건부승인', '제출', '재제출'])
                            ->whereNull('submitted_on')
                            ->whereDate('planned_on', '<', $date));
                })
                ->orderByDesc('gate')
                ->orderBy('planned_on')
                ->orderBy('id')
                ->limit(20)
                ->get();

            $submittals = $submittalModels->map(function (Submittal $s) use ($date): array {
                // 당일 제출 완료('제출'/'재제출') 또는 승인 완료된 건은 지연으로 오표시하지 않는다.
                $submittedOrClosed = in_array($s->status, ['승인', '조건부승인', '제출', '재제출'], true)
                    || $s->submitted_on !== null;
                $overdue = ! $submittedOrClosed
                    && $s->planned_on !== null
                    && $s->planned_on->toDateString() < $date;

                return [
                    'id' => $s->id,
                    'csi' => (string) ($s->csi ?? ''),
                    'title' => (string) $s->title,
                    'status' => (string) $s->status,
                    'gate' => (bool) $s->gate,
                    'plannedOn' => $s->planned_on?->toDateString(),
                    'submittedOn' => $s->submitted_on?->toDateString(),
                    'approvedOn' => $s->approved_on?->toDateString(),
                    'overdue' => $overdue,
                ];
            })->values()->all();

            $overdueGateSubmittals = count(array_filter(
                $submittals,
                fn (array $s): bool => $s['gate'] && $s['overdue'],
            ));

            $claimModels = ClaimSubmission::query()
                ->when($siteId, fn ($q) => $q->whereHas('contract', fn ($c) => $c->where('site_id', $siteId)))
                ->where(function ($q) use ($date, $fromIso, $toIso): void {
                    $q->where(fn ($p) => $p->where('prepared_at', '>=', $fromIso)->where('prepared_at', '<', $toIso))
                        ->orWhereDate('sent_at', $date)
                        ->orWhereDate('received_at', $date)
                        ->orWhereDate('response_at', $date);
                })
                ->with('contract:id,title,contract_number')
                ->orderBy('id')
                ->limit(15)
                ->get();

            $claims = $claimModels->map(fn (ClaimSubmission $c): array => [
                'id' => $c->id,
                'revision' => (int) $c->revision,
                'status' => (string) $c->status,
                'reference' => (string) ($c->sent_reference ?: $c->reference ?: ''),
                'sentAt' => $c->sent_at?->toDateString(),
                'responseAt' => $c->response_at?->toDateString(),
                'contractTitle' => (string) ($c->contract?->title ?: $c->contract?->contract_number ?: '계약 #'.$c->project_contract_id),
            ])->values()->all();

            $followupModels = WorkFollowup::query()
                ->where('is_sample', false)
                ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
                ->whereNotIn('status', ['completed', 'cancelled'])
                ->where(function ($q) use ($toIso): void {
                    $q->whereIn('status', ['attention', 'verification'])
                        ->orWhere(fn ($d) => $d->whereNotNull('due_at')->where('due_at', '<=', $toIso));
                })
                ->orderByRaw("CASE WHEN status = 'attention' THEN 0 WHEN status = 'verification' THEN 1 ELSE 2 END")
                ->orderBy('due_at')
                ->limit(15)
                ->get();

            $followups = $followupModels->map(fn (WorkFollowup $w): array => [
                'id' => $w->id,
                'title' => (string) $w->title,
                'workflowKind' => (string) $w->workflow_kind,
                'status' => (string) $w->status,
                'stage' => (string) $w->stage,
                'nextAction' => (string) $w->next_action,
                'dueAt' => $w->due_at?->format('Y-m-d'),
                'overdue' => $w->due_at !== null && $w->due_at->lt($to),
            ])->values()->all();

            $followupCompletedToday = WorkFollowup::query()
                ->where('is_sample', false)
                ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
                ->where('status', 'completed')
                ->where('completed_at', '>=', $fromIso)
                ->where('completed_at', '<', $toIso)
                ->count();

            return [
                'submittals' => $submittals,
                'claims' => $claims,
                'followups' => $followups,
                'submittalCount' => count($submittals),
                'overdueGateSubmittals' => $overdueGateSubmittals,
                'claimCount' => count($claims),
                'followupAttentionCount' => count($followups),
                'followupCompletedToday' => $followupCompletedToday,
                'hasActivity' => count($submittals) + count($claims) + count($followups) + $followupCompletedToday > 0,
            ];
        } catch (\Throwable $e) {
            report($e);

            return $empty;
        }
    }

    /**
     * 사무·관리자가 오늘 올린 것 — 마감이 싣는 모양으로.
     *
     * 제출물 상태 변화는 ERP 로 넘어갔는지(반영)와 사람을 기다리는지(확인 대기)를
     * 함께 적고, 회의·인허가·인사처럼 어느 표로도 가지 않는 것은 «참고» 로 남긴다.
     * 어느 쪽이든 보고서에서 사라지면 안 된다 — 사무장이 올린 하루가 그것뿐이다.
     *
     * @param  Collection<int, OpsIntakeItem>  $items
     * @param  array<int, array{trade: string, by: ?string}>  $byBatch
     * @return array{total: int, applied: int, held: int, byCategory: array<string, int>, items: array<int, array<string, mixed>>}
     */
    private function officeSummary($items, array $byBatch): array
    {
        $office = $items->filter(fn (OpsIntakeItem $i): bool => in_array($i->category, OpsIntakeItem::OFFICE_CATEGORIES, true))
            ->sortBy('id')->values();

        $state = function (OpsIntakeItem $i): string {
            if ($i->status === 'applied') {
                return '반영';
            }
            // 제출물·청구는 사람이 눌러야 ERP 로 가는 것이 남아 있을 수 있다. 나머지는
            // 애초에 반영 대상이 아니라 «확인 대기» 로 부르면 영원히 대기다.
            if (in_array($i->category, ['submittal', 'billing'], true) && in_array($i->status, ['pending', 'needs_input'], true)) {
                return '확인 대기';
            }

            return '참고';
        };

        $rows = $office->map(fn (OpsIntakeItem $i): array => [
            'category' => $i->category,
            'label' => $i->categoryLabel(),
            'summary' => (string) $i->summary,
            'target' => $i->target_name ?: $i->target_code,
            'state' => $state($i),
            'dept' => $byBatch[$i->ops_intake_batch_id]['trade'] ?? null,
            'reportedBy' => $byBatch[$i->ops_intake_batch_id]['by'] ?? null,
        ])->all();

        return [
            'total' => count($rows),
            'applied' => count(array_filter($rows, fn (array $r): bool => $r['state'] === '반영')),
            'held' => count(array_filter($rows, fn (array $r): bool => $r['state'] === '확인 대기')),
            'byCategory' => $office->groupBy('category')->map->count()->all(),
            'items' => $rows,
        ];
    }

    /**
     * 공종별 일일보고를 마감으로 끌어온다.
     *
     * 반장이 낸 보고는 하루 종일 상황실로 들어오지만, 그것이 "누가 낸 무엇" 인지는
     * 공종별 보고(daily_trade_reports)에만 있다. 마감이 그걸 안 읽으면 보고서에는
     * 숫자만 남고 출처가 사라진다 — 원청이 "이 60% 는 누가 본 겁니까" 라고 물으면
     * 답할 사람이 없다.
     *
     * 함께 돌려주는 byBatch 는 판독 항목 → 공종·보고자 되짚기용 색인이다. 항목마다
     * 관계를 타고 올라가면 쿼리가 항목 수만큼 늘어난다.
     *
     * @param  Collection<int, OpsIntakeBatch>  $batches
     * @param  Collection<int, OpsIntakeItem>  $items
     * @return array{board: array<string, mixed>, byBatch: array<int, array{trade: string, by: ?string}>}
     */
    private function tradeReportSummary(?int $siteId, string $date, $batches, $items): array
    {
        $board = $this->tradeBoard($siteId, $date);

        if ($board['rows'] === [] && $board['total'] === 0) {
            return ['board' => $board, 'byBatch' => []];
        }

        // 배치 → 공종·보고자. 그날 그 현장의 보고만 대상이라 색인이 작다.
        $reports = DailyTradeReport::query()
            ->where('site_id', $siteId)
            ->where('work_date', $date)
            ->with('submittedBy.employee:id,name')
            ->get()
            ->keyBy('id');

        $byBatch = [];
        foreach ($batches as $batch) {
            $report = $reports->get($batch->daily_trade_report_id);
            if (! $report) {
                continue;
            }
            $byBatch[$batch->id] = [
                'trade' => (string) $report->trade,
                'by' => $report->submittedBy?->employee?->name ?: $report->submittedBy?->name,
            ];
        }

        return ['board' => $board, 'byBatch' => $byBatch];
    }

    /**
     * 그날 그 현장의 공종별 보고 현황 — 마감이 싣는 모양으로.
     *
     * @return array<string, mixed>
     */
    private function tradeBoard(?int $siteId, string $date): array
    {
        $empty = [
            'total' => 0, 'submitted' => 0, 'missing' => 0,
            'missingTrades' => [], 'applied' => 0, 'held' => 0, 'rows' => [],
        ];

        // 현장을 고르지 않은 마감(전 현장 합산)에는 공종별 보고가 성립하지 않는다 —
        // 공종은 현장 안에서만 뜻이 있다.
        if (! $siteId) {
            return $empty;
        }

        try {
            $board = app(TradeReportService::class)->board($siteId, $date);
        } catch (\Throwable $e) {
            report($e); // 공종 블록을 못 만들어도 마감 자체는 나가야 한다.

            return $empty;
        }

        if ($board['noSite'] ?? false) {
            return $empty;
        }

        return [
            'total' => (int) $board['total'],
            'submitted' => (int) $board['submitted'],
            'missing' => (int) $board['missing'],
            'missingTrades' => $board['missingTrades'] ?? [],
            'applied' => (int) ($board['applied'] ?? 0),
            'held' => (int) ($board['held'] ?? 0),
            'rows' => array_map(fn (array $r): array => [
                'trade' => $r['trade'],
                'kind' => $r['kind'] ?? 'trade',
                'submitted' => $r['submitted'],
                'submittedBy' => $r['submittedBy'],
                'submittedAt' => $r['submittedAt'],
                'headcount' => $r['headcount'],
                'entries' => $r['entries'],
                'photos' => $r['photos'],
                'applied' => $r['applied'],
                'held' => $r['held'],
                // 반영 결과 한 줄. 여기서 빠뜨리면 「사진 판독 중」 같은 유일한
                // 경고가 마감에도 AI 프롬프트에도 도달하지 않는다 — 제출은 됐는데
                // 내용이 빈 공종이 아무 설명 없이 원청 보고서에 실린다.
                'note' => $r['note'] ?? null,
                'highlights' => $r['highlights'],
            ], $board['rows']),
        ];
    }

    /**
     * 그 현장의 하루가 시작하고 끝나는 순간 — 앱 시간대 기준으로.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function localDayWindow(?Site $site, string $date): array
    {
        $siteTz = $site?->timezone ?: config('app.timezone');
        $appTz = config('app.timezone');

        $from = Carbon::parse($date, $siteTz)->startOfDay();

        return [
            $from->copy()->setTimezone($appTz),
            $from->copy()->addDay()->setTimezone($appTz),
        ];
    }

    /**
     * 공정표에서 계산한 현장 공정률.
     *
     * 산식은 하나뿐이다 — WbsService::weightedProgress(공수 → 공기 → 균등). 마감이
     * 자기 식으로 다시 계산하면 같은 현장에 진척률이 두 개 생기고, 두 개가 되는 순간
     * 둘 다 못 믿는다.
     *
     * @return array<string, mixed>
     */
    private function scheduleProgress(?int $siteId): array
    {
        if (! $siteId) {
            return ['rate' => null, 'tasks' => 0, 'done' => 0];
        }

        try {
            $subtasks = WbsItem::query()
                // 안전 작업카드의 실측 물량이 진척률의 일부다. 미리 읽지 않으면
                // WbsItem::effectiveProgress 가 <b>지연 로딩이 아니라 빈 컬렉션</b>으로
                // 폴백해 현장 실측이 통째로 빠진다 — 정본 경로(WbsService::itemsFor)와
                // 다른 숫자가 나오고, 그 차이를 원청 보고서가 «확인 필요» 로 적는다.
                ->with('safetyWorkItems.signatures')
                // 현장 스코프도 정본과 같아야 한다. 임포트에서 현장이 안 잡힌 행은
                // site_id 가 null 로 들어오는데, 정본은 그것을 일부러 포함한다.
                ->where(fn ($q) => $q->whereNull('site_id')->orWhere('site_id', $siteId))
                ->where('level', WbsItem::LEVEL_SUBTASK)
                ->get();

            if ($subtasks->isEmpty()) {
                return ['rate' => null, 'tasks' => 0, 'done' => 0];
            }

            return [
                'rate' => app(WbsService::class)->weightedProgress($subtasks),
                'tasks' => $subtasks->count(),
                'done' => $subtasks->where('status', WbsItem::STATUS_DONE)->count(),
                // 어디서 온 숫자인지 밝힌다 — 출처가 없는 숫자는 나중에 설명하지 못한다.
                'source' => '공정표(가중 진척률)',
            ];
        } catch (\Throwable $e) {
            report($e);

            return ['rate' => null, 'tasks' => 0, 'done' => 0];
        }
    }

    /**
     * 그날 가동한 장비 — <b>'사용중' 인 것만</b> 표로 낸다.
     *
     * 장비에는 날짜별 가동 기록이 없다(대장에 현장 배치와 상태만 있다). 그래서
     * 처음에는 현장에 있는 장비를 전부 실었는데, 703K 처럼 143대가 있는 현장에서는
     * 일보에 40줄이 붙어 나갔다. 원청이 묻는 것은 "오늘 무엇이 돌았나" 이지
     * "창고에 무엇이 있나" 가 아니다 — 대기 중인 장비까지 «가동 장비» 로 적어
     * 보내는 것은 사실과 다르다.
     *
     * 그래서 표에는 사용중인 것만 넣고, 현장 보유 대수는 숫자로만 함께 낸다.
     *
     * @return array<string, mixed>
     */
    private function equipmentSummary(?int $siteId): array
    {
        if (! $siteId) {
            return ['count' => 0, 'onSite' => 0, 'rows' => []];
        }

        $all = Equipment::query()
            ->where('site_id', $siteId)
            ->orderBy('equipment_type')
            ->get(['equipment_code', 'equipment_type', 'model', 'status']);

        $inUse = $all->where('status', '사용중');

        return [
            'count' => $inUse->count(),
            'onSite' => $all->where('status', '<>', '정비중')->count(),
            'maintenance' => $all->where('status', '정비중')->count(),
            'rows' => $inUse->take(30)->map(fn (Equipment $e): array => [
                'name' => trim((string) $e->equipment_type.' '.(string) $e->model),
                'code' => (string) $e->equipment_code,
                'status' => (string) $e->status,
            ])->values()->all(),
        ];
    }

    /**
     * 그날의 안전 집계 — TBM 이 몇 건 중 몇 건 끝났는지, 허가서와 지적사항은 몇 건인지.
     *
     * 현장이 체크한 `safety_checks` 원문만으로는 원청이 못 믿는다. "오늘 작업카드
     * 7건 중 7건 TBM 완료" 같은 수치가 있어야 안전 보고가 성립한다.
     *
     * @return array<string, mixed>
     */
    private function safetySummary(?int $siteId, string $date): array
    {
        $cards = SafetyWorkItem::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->whereDate('work_date', $date)
            ->get(['id', 'tbm_status']);

        $permits = SafetyPermit::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->whereDate('valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $date))
            ->whereNotIn('status', ['취소', '만료'])
            ->count();

        $issues = $cards->isEmpty() ? 0 : SafetyWorkIssue::query()
            ->whereIn('safety_work_item_id', $cards->pluck('id'))
            ->where('status', '<>', '완료')
            ->count();

        return [
            'cards' => $cards->count(),
            'tbmDone' => $cards->where('tbm_status', '완료')->count(),
            'permits' => $permits,
            'issues' => $issues,
        ];
    }

    /**
     * 그날 올라온 작업 사진 — 보고서에 첨부할 원본이 몇 장 있는지.
     *
     * 상황실 사진은 판독 후 지워지므로 여기서 세지 않는다. 남는 것은 공정별로
     * 쌓이는 `wbs_photos` 뿐이고, 원청에 보낼 사진도 그것이다.
     *
     * @return array<string, mixed>
     */
    private function photoSummary(?int $siteId, string $date): array
    {
        if (! $siteId) {
            return ['count' => 0, 'captions' => []];
        }

        $rows = WbsPhoto::query()
            ->where('site_id', $siteId)
            ->whereDate('photo_date', $date)
            ->orderBy('id')
            ->limit(30)
            ->get(['caption', 'wbs_code']);

        return [
            'count' => $rows->count(),
            'captions' => $rows->map(fn (WbsPhoto $p): string => (string) ($p->caption ?: $p->wbs_code))
                ->filter()->unique()->take(8)->values()->all(),
        ];
    }

    /**
     * 팀별 모바일 마감을 현장 마감으로 끌어온다.
     *
     * 마감이 두 군데였다. 모바일 출퇴근앱은 팀 단위로 daily_crew_reports 에,
     * 상황실은 현장 단위로 daily_closing_reports 에 남기면서 서로를 몰랐다.
     * 그래서 그날 최종 인원이 두 벌 남고 어느 쪽이 정본인지 알 수 없었다.
     *
     * 이제 현장 마감이 팀 마감을 읽어 정본을 만든다. 팀 마감은 "입력",
     * 현장 마감은 "확정" 이다. QR 에 안 잡히는 외부 인원과 수기 보정은
     * 현장에서만 알 수 있으니 팀 마감이 계속 필요하고, 다만 결론은 한 곳에 모인다.
     *
     * @return array{teams: array<int, array<string, mixed>>, external: int, adjustment: int, scanned: int, closedTeams: int}
     */
    private function crewSummary(?int $siteId, string $date): array
    {
        $rows = DailyCrewReport::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->whereDate('work_date', $date)
            ->with('team:id,name')
            ->orderByDesc('final_headcount')
            ->get();

        return [
            'teams' => $rows->map(fn (DailyCrewReport $r): array => [
                'team' => $r->team?->name ?: '팀 미지정',
                'scanned' => (int) $r->scanned_headcount,
                'external' => (int) $r->external_headcount,
                'adjustment' => (int) $r->manual_adjustment,
                'final' => (int) $r->final_headcount,
                // 보정에는 사유가 붙어야 한다. 숫자만 바뀌고 이유가 없으면 나중에 아무도 설명 못 한다.
                'adjustmentReason' => $r->adjustment_reason,
                'workDescription' => $r->work_description,
                'closedAt' => $r->closed_at?->toIso8601String(),
            ])->values()->all(),
            'scanned' => (int) $rows->sum('scanned_headcount'),
            'external' => (int) $rows->sum('external_headcount'),
            'adjustment' => (int) $rows->sum('manual_adjustment'),
            'closedTeams' => $rows->where('status', 'closed')->count(),
        ];
    }

    /**
     * 액션 아이템 요약 — 오늘 처리한 것, 내일 할 것, 늦은 것, 막힌 것.
     *
     * @return array<string, mixed>
     */
    private function actionSummary(?int $siteId, string $date): array
    {
        $board = $this->actions->board($siteId, $date);

        $strip = fn (array $rows): array => array_map(fn (array $r): array => [
            'title' => $r['title'],
            'kind' => $r['kindLabel'],
            'requester' => $r['requester'],
            'assignee' => $r['assignee'],
            'dueOn' => $r['dueOn'],
            'isBlocker' => $r['isBlocker'],
        ], $rows);

        return [
            'doneToday' => $strip($board['doneToday']),
            'tomorrow' => $strip($board['tomorrow']),
            'overdue' => $strip($board['overdue']),
            'blockers' => $strip($board['blockers']),
            'undated' => $strip($board['undated']),
            'openTotal' => $board['openTotal'],
        ];
    }

    /**
     * AI 서술 — 위 집계를 근거로 총평·이슈·내일 계획을 쓴다.
     *
     * @param  array<string, mixed>  $metrics
     * @return array<string, mixed>
     */
    private function narrate(DailyClosingReport $report, array $metrics): array
    {
        $json = json_encode($metrics, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        $prompt = <<<PROMPT
당신은 미국 내 한국 대기업 플랜트/공장 설치현장의 공사부장입니다.
아래는 오늘 하루 현장에서 집계된 **확정 수치**입니다. 이 숫자를 근거로 원청에 제출할
**일일 마감 보고서의 서술 부분**을 작성하세요. JSON 만 반환합니다.

[오늘 집계]
{$json}

## 반드시 지킬 것
1. **숫자를 새로 만들지 마세요.** 위 집계에 있는 숫자만 인용하세요. 없는 값은 언급하지 마세요.
2. 인원의 `reported`(현장 보고)와 `actualQr`(게이트 QR 실적)의 차이(gap)가 0이 아니면
   **반드시 짚으세요.** 이건 출역 확인이 필요한 관리 사항입니다.
   - gap > 0 : 보고보다 QR 기록이 적음 → 미등록 인원이거나 QR 미스캔
   - gap < 0 : QR 기록이 보고보다 많음 → 보고 누락
3. 오늘 올라온 내용이 거의 없으면(batches 0~1) 억지로 길게 쓰지 말고 그렇다고 쓰세요.
3-0. `field` 는 **현장소장이 오늘 현장앱에서 직접 쓴 보고**입니다(있을 때만 들어옵니다).
   사람이 본 것이므로 이 보고서에서 가장 1차 사실에 가깝습니다.
   - `field.workToday` 가 있으면 그 내용이 **오늘 한 일의 정본**입니다. 바꿔 쓰지 말고
     done 배열 **맨 앞**에 그대로 살리고, 집계에서 추가로 드러난 것만 뒤에 덧붙이세요.
   - `field.workTomorrow` 가 있으면 tomorrow 의 맨 앞에 그대로 살리세요.
   - `field.progressRate` 는 현장이 보고한 진도율입니다. progressNote 에 반드시 쓰세요.
   - `field.tbmCompleted` 가 false 이거나 `field.safetyChecks` 에 false 가 있으면
     attention 에 넣으세요 — 안전점검 미완은 그날 안에 확인해야 합니다.
   - `field` 가 null 이면 현장 보고가 아직 없다는 뜻입니다. 그 사실을 attention 에 쓰세요.
3-2. `tradeReports` 는 **공종별 반장이 오늘 직접 낸 보고**입니다. 이 보고서의 뼈대입니다.
   - `tradeReports.rows[].highlights` 가 그 공종이 오늘 보고한 내용입니다. done(오늘 한 일)에
     **공종 이름을 붙여** 반영하세요(예: "배관 — 3층 천장 배관 12/20 완료").
   - `tradeReports.missingTrades` 가 비어 있지 않으면 attention 에 **반드시** 쓰세요.
     그 공종은 사람이 나와서 일했는데 보고가 없습니다. 이 보고서에는 그 공종의 실적이
     빠져 있다는 사실을 명시하세요 — 없는 것을 있는 것처럼 쓰면 안 됩니다.
   - `tradeReports.held` 가 0 이 아니면 attention 에 쓰세요(사람 확인을 기다리는 항목).
   - 어떤 행의 `note` 에 「사진 판독 중」이 들어 있으면 그 공종은 <b>제출은 했지만 내용이
     아직 안 읽힌</b> 상태입니다. attention 에 그 사실을 쓰세요 — 그 공종의 highlights 가
     비어 있는 것은 일을 안 해서가 아닙니다. 「판독 실패」가 들어 있으면 사진을 다시
     올려야 한다고 쓰세요.
3-3. `schedule.rate` 는 **공정표에서 계산된** 현장 공정률이고, `field.progressRate` 는
   현장이 손으로 적은 진도율입니다. 둘 다 있으면 progressNote 에 **둘 다** 쓰고,
   차이가 크면(10%p 이상) 그 사실을 짚으세요. 둘을 평균 내거나 하나만 고르지 마세요.
3-4. `office` 는 **사무·관리자(사무·안전·현장관리·공무)가 오늘 올린 보고**입니다 — 제출물·
   청구·인허가·인사·행정. 현장의 «몇 % 했다» 와 같은 무게로 다루세요.
   - `office.items[]` 를 officeNote 에 한 문단으로 정리하세요(무엇을 냈고, 무엇이 회신을
     기다리고, 무엇이 승인됐는가). 비어 있으면 "사무 보고 없음".
   - `state` 가 «확인 대기» 인 항목(승인·반려 회신, 청구 금액)은 attention 에 쓰세요 —
     사람이 문서를 보고 눌러야 ERP 에 들어갑니다.
   - **현장과 사무를 한데 놓고 보세요.** 제출물이 안 나갔거나 반려됐으면 그것이 어느
     공정을 막는지(`progress`·`actions.blockers` 와 대조) summary 와 issues 에 쓰세요.
     예: "후드 샵드로잉 미제출 — K050 착수 위험". 이 연결이 이 보고서의 핵심 가치입니다.
   - `office.total` 이 0 이면 그날 사무 보고가 없다는 뜻입니다. 억지로 만들지 마세요.
3-1. `actions` 는 공정·자재·인원 어디에도 안 들어가는 실무 항목입니다(원청 지시, 승인,
   의사결정, 준비물). **여기 있는 내용을 반드시 보고서에 반영하세요.**
   - `actions.doneToday`  → done 배열(오늘 한 일)에 넣으세요
   - `actions.tomorrow` + `actions.undated` → tomorrow(내일 할 일)에 넣으세요
   - `actions.blockers` 와 `actions.overdue` → attention(오늘 안에 확인) **최상단**에 넣으세요.
     막힘 항목은 이게 안 되면 다른 작업이 멈추므로 가장 먼저 써야 합니다.
3-5. `materials` 는 **구매요청·발주·입고·자재수불 정식 원장**입니다.
   - 자재 입고(`receipts`)는 반입 사실일 뿐 **시공 완료가 아닙니다**. 입고만으로 설치 완료라고 쓰지 마세요.
   - `status` 가 `draft`(확인 대기) 인 입고는 확정 전임을 명시하고 attention 에 넣으세요.
3-6. `ledgers` 는 **제출물(Submittal)·기성 제출(Claim)·업무 후속추적(WorkFollowup) 정식 원장**입니다.
   - `overdueGateSubmittals > 0` 이거나 `followups` 중 `overdue=true` / `status='attention'` 항목은
     attention 에 반드시 포함하세요.
4. 톤: 사실 위주, 담백하게. 과장·미사여구 금지. 각 항목은 한국어로.

## 반환 항목
- headline    : 오늘 하루를 한 문장으로(예: "협력사 3개사 14명 출역, 3층 트레이 포설 60% 도달")
- done        : 문자열 배열. **오늘 한 일** — 진도·자재·승인·처리한 지시를 항목별로. 없으면 빈 배열
- summary     : 3~5문장 총평. 인원·진도·자재를 아우를 것
- laborNote   : 인원에 대한 한 문단. gap 이 있으면 반드시 언급
- progressNote: 공정 진행에 대한 한 문단. 없으면 "보고된 진도 없음"
- officeNote  : 사무 업무(제출물·청구·인허가·인사·행정)에 대한 한 문단. 없으면 "사무 보고 없음"
- issues      : 문자열 배열. 오늘의 이슈·위험·지연 요인. 없으면 빈 배열
- tomorrow    : 문자열 배열. 내일 확인·조치가 필요한 일. 없으면 빈 배열
- attention   : 문자열 배열. 관리자가 **오늘 안에** 확인해야 할 것(미퇴근, 미확인 인원, 대기 중인 반영 등)
PROMPT;

        $schema = [
            'type' => 'object',
            'properties' => [
                'headline' => ['type' => 'string'],
                'done' => ['type' => 'array', 'items' => ['type' => 'string']],
                'summary' => ['type' => 'string'],
                'laborNote' => ['type' => 'string'],
                'progressNote' => ['type' => 'string'],
                'officeNote' => ['type' => 'string'],
                'issues' => ['type' => 'array', 'items' => ['type' => 'string']],
                'tomorrow' => ['type' => 'array', 'items' => ['type' => 'string']],
                'attention' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
            'required' => ['headline', 'summary', 'laborNote', 'progressNote'],
        ];

        try {
            // 사진 없이 텍스트만 — OcrEngine 은 이미지가 없어도 프롬프트만으로 동작한다.
            $result = $this->engine->analyze([], $prompt, $schema);

            return is_array($result['data'] ?? null) ? $result['data'] : [];
        } catch (\Throwable $e) {
            Log::warning('일일 마감 보고서 서술 생성 실패, 집계만 저장: '.$e->getMessage());

            // AI 가 실패해도 보고서는 남아야 한다 — 숫자만으로도 마감은 성립한다.
            return [
                'headline' => '자동 요약을 생성하지 못했습니다(집계는 정상).',
                'done' => [],
                'summary' => '',
                'laborNote' => '',
                'progressNote' => '',
                'officeNote' => '',
                'issues' => [],
                'tomorrow' => [],
                'attention' => [],
                'aiFailed' => true,
            ];
        }
    }

    /**
     * 저장된 보고서 조회(폴링·열람 겸용).
     *
     * @return array<string, mixed>
     */
    public function show(int $reportId): array
    {
        $report = DailyClosingReport::with('closedBy')->find($reportId);
        if (! $report) {
            return ['success' => false, 'error' => '보고서를 찾을 수 없습니다.'];
        }

        $archive = IntegratedDocument::query()
            ->where('folder_code', IntegratedDocument::FOLDER_DAILY_REPORT)
            ->where('site_id', $report->site_id)
            ->whereDate('issued_on', $report->report_date)
            ->where('document_number', 'like', 'DCR-%')->first();

        return [
            'success' => true,
            'id' => $report->id,
            'archiveUrl' => $archive && $report->status === 'done' ? route('docs.show', $archive) : null,
            'status' => $report->status,
            'error' => $report->error,
            'date' => $report->report_date->toDateString(),
            'closedBy' => $report->closedBy?->name,
            'closedAt' => $report->closed_at?->format('Y-m-d H:i'),
            'closedAtIso' => $report->closed_at?->toIso8601String(),
            'updatedAtIso' => $report->updated_at?->toIso8601String(),
            'metrics' => $this->withLiveTradeReports($report),
            'narrative' => $report->narrative ?: [],
            'field' => $report->hasFieldReport() ? $report->fieldReport() : null,
        ];
    }

    /**
     * 저장된 집계에 <b>공종별 보고만</b> 지금 값으로 갈아 끼운다.
     *
     * 마감 집계는 소장이 버튼을 누른 순간에 얼어붙는다. 그런데 공종별 보고는
     * 그 뒤에도 들어온다 — 마감 시각이 17시인데 마감을 16시 20분에 눌렀다면,
     * 16시 50분에 낸 덕트 반장의 보고는 얼어붙은 사진에 없다. 18시 30분에
     * 원청으로 나가는 메일에는 그 공종이 「미제출」로 찍히고, 「해당 공종의
     * 금일 실적은 이 보고서에 포함되지 않았습니다」까지 붙는다. 실적은 ERP 에
     * 들어 있고 반장은 제출했는데도.
     *
     * 미제출을 드러내려던 장치가 정반대로, 없는 미제출을 만들어 내는 셈이라
     * 이 블록만은 얼리지 않는다(board() 한 번이라 비용도 거의 없다).
     *
     * @return array<string, mixed>
     */
    public function withLiveTradeReports(DailyClosingReport $report): array
    {
        $metrics = $report->metrics ?: [];

        // 옛 보고서에는 이 블록 자체가 없다. 그때는 건드리지 않는다 — 지난 보고서에
        // 오늘 계산한 값을 끼워 넣으면 그건 기록이 아니라 재구성이다.
        if (! array_key_exists('tradeReports', $metrics)) {
            return $metrics;
        }

        try {
            $metrics['tradeReports'] = $this->tradeBoard(
                $report->site_id,
                $report->report_date->toDateString(),
            );
        } catch (\Throwable $e) {
            report($e); // 갈아 끼우기에 실패해도 저장된 집계로 보고서는 나가야 한다.
        }

        return $metrics;
    }

    /**
     * 최근 마감 보고서 목록.
     *
     * @return array<string, mixed>
     */
    public function recent(?int $siteId, int $limit = 30): array
    {
        $rows = DailyClosingReport::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->orderByDesc('report_date')->limit($limit)->with('closedBy')->get();

        return [
            'success' => true,
            'reports' => $rows->map(fn (DailyClosingReport $r): array => [
                'id' => $r->id,
                'date' => $r->report_date->toDateString(),
                'status' => $r->status,
                'headline' => (string) (($r->narrative['headline'] ?? '')),
                'reported' => (int) (($r->metrics['labor']['reported'] ?? 0)),
                'actualQr' => (int) (($r->metrics['labor']['actualQr'] ?? 0)),
                // 그날 최종 인원. 이 값이 없던 예전 보고서는 QR 실적을 그대로 쓴다 —
                // 팀 마감이 없었다면 최종 인원이 곧 QR 실적이라 값이 같다.
                'final' => (int) (($r->metrics['labor']['final'] ?? $r->metrics['labor']['actualQr'] ?? 0)),
                'closedBy' => $r->closedBy?->name,
                // 현장은 썼는데 마감을 안 누른 날. 목록에서 이게 안 보이면 빠진 날을
                // 아무도 모른다 — 예전에는 그 기록이 다른 표에 있어서 여기 안 나왔다.
                'fieldStatus' => $r->field_status,
                'hasField' => $r->hasFieldReport(),
            ])->all(),
        ];
    }
}
