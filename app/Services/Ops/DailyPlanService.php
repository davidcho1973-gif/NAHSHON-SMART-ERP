<?php

namespace App\Services\Ops;

use App\Models\DailyClosingReport;
use App\Models\Equipment;
use App\Models\OpsIntakeItem;
use App\Models\OpsLaborReport;
use App\Models\SafetyPermit;
use App\Models\SafetyWorkItem;
use App\Models\Site;
use Illuminate\Support\Carbon;

/**
 * 아침 작업계획서 — TBM 직후 원청에 내는 "오늘 이렇게 일합니다".
 *
 * 지금까지 이 문서는 사람 머릿속과 카톡에만 있었다. ERP 안에는 재료가 다 있었는데
 * (전날 마감의 "내일 할 일", 안전 작업카드, 작업허가서, 장비 대장, 어제 출역 인원)
 * 그것들을 한 장으로 모으는 자리가 없었을 뿐이다.
 *
 * 그래서 이 서비스가 하는 일은 <b>글쓰기가 아니라 모으기</b>다. 화면을 열면 이미
 * 절반 이상이 채워져 있고, 현장소장은 작업 내용·위험요인·특이사항만 손보면 된다.
 * 빈 종이를 주면 아무도 안 쓴다 — 이게 이 기능의 유일한 설계 원칙이다.
 */
class DailyPlanService
{
    public function __construct(
        private readonly OpsActionService $actions,
    ) {}

    /**
     * 그날의 계획서 — 저장된 것이 있으면 그것을, 없으면 자동으로 모은 초안을.
     *
     * @return array<string, mixed>
     */
    public function get(?int $siteId, ?string $date = null): array
    {
        $date = $this->resolveDate($siteId, $date);

        $report = DailyClosingReport::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId), fn ($q) => $q->whereNull('site_id'))
            ->whereDate('report_date', $date)
            ->first();

        $suggested = $this->suggest($siteId, $date);
        $saved = $report?->plan ?: [];
        $effective = $saved !== [] ? $saved : $suggested;

        return [
            'success' => true,
            'date' => $date,
            'site' => $this->siteInfo($siteId),
            'reportId' => $report?->id,
            'status' => $report?->plan_status ?: DailyClosingReport::PLAN_DRAFT,
            'submittedAt' => $report?->plan_submitted_at?->format('Y-m-d H:i'),
            'submittedBy' => $report?->planBy?->name,
            // 사람이 손댄 것이 있으면 그것이 우선이고, 자동 수집분은 참고로 함께 내려간다.
            // 화면에서 "ERP 가 채운 칸" 을 표시해 주려면 둘이 따로 있어야 한다.
            'plan' => $effective,
            'suggested' => $suggested,
            'isNew' => $saved === [],
            'missing' => $this->missingFields($effective),
            'fillableFromSuggested' => $this->fillableFromSuggested($saved, $suggested),
        ];
    }

    /**
     * ERP 가 아는 것으로 계획서 초안을 만든다.
     *
     * @return array<string, mixed>
     */
    public function suggest(?int $siteId, string $date): array
    {
        $yesterday = Carbon::parse($date)->subDay()->toDateString();

        // ── 오늘 작업: 안전 작업카드가 가장 정확하다. 이미 공정(WBS)에 매달려 있고
        //    작업 위치·인원·물량까지 들어 있어 계획서가 요구하는 것과 모양이 같다.
        //    대화방 «내일 할 일» 로 AI 가 만든 안전 초안 카드(NextDayPlanner)는 빼고 본다 — 그 출처는
        //    대화 계획 자체이고, 그 카드만 보면 위험 작업이 아닌 팀의 인원이 계획서에서 사라진다.
        $cards = SafetyWorkItem::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->whereDate('work_date', $date)
            ->where('work_code', 'not like', NextDayPlanner::CARD_PREFIX.'%')
            ->with('company:id,name')
            ->orderBy('id')
            ->get();

        $crews = $cards->map(fn (SafetyWorkItem $c): array => [
            'company' => $c->company?->name ?: '',
            'trade' => (string) ($c->wbs_code ?: ''),
            'headcount' => (int) $c->crew,
            'location' => (string) $c->location,
            'work' => (string) $c->title,
            'source' => '안전 작업카드',
        ])->values()->all();

        // 작업카드가 없으면 <b>오늘 대화방에서 보고된 출역</b>을 쓴다(상황실·공정운영방 등 모든 방 →
        // OpsModuleRouter 가 OpsLaborReport 로 기록). 원인(2026-12-06 시연): AI 가 "배관 5명, 전기 3명"
        // 을 이미 읽어 기록했는데, 계획서는 어제 출역만 봐서 칸이 비어 있었다.
        if ($crews === []) {
            $crews = OpsLaborReport::query()
                ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
                ->whereDate('work_date', $date)
                ->with('company')
                ->orderBy('id')
                ->get()
                ->map(fn (OpsLaborReport $r): array => [
                    'company' => $r->company?->name ?: (str_ends_with((string) $r->company_label, '(업체 미상)') ? '' : $r->label()),
                    'trade' => (string) $r->trade,
                    'headcount' => (int) $r->headcount,
                    'location' => '',
                    'work' => (string) ($r->note ?? ''),
                    'source' => '대화방 보고',
                ])->values()->all();
        }

        $datedPlanItems = OpsIntakeItem::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->where('category', 'plan')
            ->whereDate('occurred_on', $date)
            ->where('status', '!=', 'dismissed')
            ->orderBy('id')
            ->get();

        // 아직 오늘 출역 보고가 없으면 <b>어제 저녁 «내일 할 일»</b> 의 계획 인원(crew_size)을 쓴다.
        if ($crews === []) {
            $crews = $datedPlanItems
                ->filter(fn (OpsIntakeItem $i): bool => (int) (($i->proposed ?? [])['crew_size'] ?? 0) > 0)
                ->map(fn (OpsIntakeItem $i): array => [
                    'company' => (string) (($i->proposed ?? [])['company'] ?? ''),
                    'trade' => (string) (($i->proposed ?? [])['trade'] ?? ''),
                    'headcount' => (int) $i->proposed['crew_size'],
                    'location' => (string) (($i->proposed ?? [])['location'] ?? ''),
                    'work' => (string) $i->summary,
                    'source' => '«내일 할 일» 계획',
                ])->values()->all();
        }

        // 그것도 없는 이른 아침(특히 일요일 다음 월요일)이면 어제, 어제 출역이 없으면 최근 3일 이내
        // 마지막 작업일의 출역 인원을 제안한다.
        if ($crews === []) {
            $recentLaborDate = OpsLaborReport::query()
                ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
                ->whereDate('work_date', '<', $date)
                ->whereDate('work_date', '>=', Carbon::parse($date)->subDays(3)->toDateString())
                ->max('work_date');

            if ($recentLaborDate) {
                $recentDateStr = Carbon::parse((string) $recentLaborDate)->toDateString();
                $sourceLabel = $recentDateStr === $yesterday
                    ? '어제 출역(확인 필요)'
                    : '최근 출역('.Carbon::parse($recentDateStr)->format('m/d').' · 확인 필요)';

                $crews = OpsLaborReport::query()
                    ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
                    ->whereDate('work_date', $recentDateStr)
                    ->with('company')
                    ->orderBy('id')
                    ->get()
                    ->map(fn (OpsLaborReport $r): array => [
                        'company' => $r->label(),
                        'trade' => (string) $r->trade,
                        'headcount' => (int) $r->headcount,
                        'location' => '',
                        'work' => '',
                        'source' => $sourceLabel,
                    ])->values()->all();
            }
        }

        // 최근 출역도 없지만 오늘자 계획(plan) 항목에 공종·작업 내용이 있다면 인원 0(확인 필요) 행으로라도
        // 표를 채워 두고, 누락된 인원수는 추후 물어보거나 화면에서 확정하게 한다.
        if ($crews === [] && $datedPlanItems->isNotEmpty()) {
            $crews = $datedPlanItems
                ->map(fn (OpsIntakeItem $i): array => [
                    'company' => (string) (($i->proposed ?? [])['company'] ?? ''),
                    'trade' => (string) (($i->proposed ?? [])['trade'] ?? $this->guessTrade((string) $i->summary)),
                    'headcount' => 0,
                    'location' => (string) (($i->proposed ?? [])['location'] ?? ''),
                    'work' => (string) $i->summary,
                    'source' => '계획(인원 확인 필요)',
                ])->values()->all();
        }

        // ── 오늘 유효한 작업허가서(PTW)
        $permits = SafetyPermit::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->whereDate('valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $date))
            ->whereNotIn('status', ['취소', '만료'])
            ->orderBy('id')
            ->get(['permit_no', 'type', 'title', 'status'])
            ->map(fn (SafetyPermit $p): array => [
                'no' => (string) $p->permit_no,
                'type' => (string) $p->type,
                'title' => (string) $p->title,
                'status' => (string) $p->status,
            ])->values()->all();

        // ── 오늘 쓸 장비: <b>지금 '사용중' 으로 표시된 것만</b> 제안한다.
        //
        //    처음에는 현장에 있는 장비를 채웠는데, 703K 에서 계획서가 «2조 싱크»,
        //    «3조 싱크» 로 뒤덮였다. 이 현장의 장비 대장에는 건설 장비가 아니라
        //    <b>설치할 주방기구 143대</b>가 들어 있기 때문이다. 대장이 무엇을 담고
        //    있는지는 현장마다 다르므로, 기계가 넘겨짚지 않고 «오늘 돌고 있다» 고
        //    표시된 것만 올린다. 없으면 빈 표를 주고 사람이 적는다 — 엉뚱한 것이
        //    적힌 계획서보다 빈 칸이 낫다.
        $equipment = Equipment::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->where('status', '사용중')
            ->orderBy('equipment_type')
            ->limit(20)
            ->get(['equipment_code', 'equipment_type', 'model', 'status'])
            ->map(fn (Equipment $e): array => [
                'name' => trim((string) $e->equipment_type.' '.(string) $e->model),
                'code' => (string) $e->equipment_code,
                'use' => '',
                'status' => (string) $e->status,
            ])->values()->all();

        // ── 어제 마감이 남긴 "내일 할 일" — 오늘 계획의 출발점이다.
        $prev = DailyClosingReport::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId), fn ($q) => $q->whereNull('site_id'))
            ->whereDate('report_date', $yesterday)
            ->first();

        $carryOver = [];
        if ($prev) {
            if (filled($prev->work_tomorrow)) {
                $carryOver[] = (string) $prev->work_tomorrow;
            }
            foreach (($prev->narrative['tomorrow'] ?? []) as $line) {
                if (is_string($line) && trim($line) !== '') {
                    $carryOver[] = $line;
                }
            }
        }

        // 대화방에서 나온 «오늘 할 일» — 어제 저녁 "내일은 3층 슬리브" 나 오늘 아침 계획 글.
        // 판독기가 날짜를 실제 날짜로 바꿔 두므로(occurred_on) 그 날짜가 오늘인 계획만 가져온다.
        OpsIntakeItem::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->where('category', 'plan')
            ->whereDate('occurred_on', $date)
            ->where('status', '!=', 'dismissed')
            ->orderBy('id')
            ->pluck('summary')
            ->each(function ($line) use (&$carryOver): void {
                if (is_string($line) && trim($line) !== '') {
                    $carryOver[] = trim($line);
                }
            });

        // 액션 아이템에서 "오늘 마감" 인 것들 — 원청 지시·승인·준비물.
        foreach ($this->actions->board($siteId, $date)['today'] ?? [] as $row) {
            $carryOver[] = (string) ($row['title'] ?? '');
        }

        $carryOver = array_values(array_filter(array_unique($carryOver)));

        // ── 대화방에서 나온 장비·허가·위험요인·특이사항 (오너 지시 2026-12-06 21:27: «다 자동으로»)
        $planItems = OpsIntakeItem::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->where('category', 'plan')->whereDate('occurred_on', $date)
            ->where('status', '!=', 'dismissed')->orderBy('id')->get();

        //    장비: «내일 크레인으로 RTU 양중» 처럼 계획에 나온 장비. 대장의 '사용중' 장비와 겹치면 하나로.
        foreach ($planItems as $i) {
            $name = trim((string) (($i->proposed ?? [])['equipment'] ?? ''));
            if ($name !== '' && ! collect($equipment)->contains(fn ($e) => mb_stripos($e['name'], $name) !== false)) {
                $equipment[] = ['name' => $name, 'code' => '', 'use' => (string) $i->summary, 'status' => '계획(대화방)'];
            }
        }

        //    위험요인·대책: 그날 작업 전체 AI 분석(NextDayPlanner::assessDay) + 위험 작업 카드의 AI 안전계획.
        //    예전엔 일부러 비워 뒀다(기계가 채운 위험요인은 아무도 안 읽는다). 오너가 자동 작성을 지시했고,
        //    그 대신 어디서 왔는지(출처)를 줄마다 달아 사람이 고르고 고치게 한다 — 저장 전까지 제안일 뿐이다.
        $hazards = [];
        $needPermits = [];
        $plans = [];
        if ($siteId && ($site = Site::find($siteId))) {
            $day = app(NextDayPlanner::class)->assessDay($site, $date, false);
            if (is_array($day)) {
                $plans[] = ['label' => '금일 작업', 'plan' => $day];
            }
        }
        SafetyWorkItem::query()->when($siteId, fn ($q) => $q->where('site_id', $siteId))->whereDate('work_date', $date)
            ->orderBy('id')->get()
            ->each(function (SafetyWorkItem $c) use (&$plans): void {
                $plan = ($c->plan_payload ?? [])['plan'] ?? null;
                if (is_array($plan)) {
                    $plans[] = ['label' => (string) $c->title, 'plan' => $plan];
                }
            });
        foreach ($plans as $p) {
            foreach ((array) ($p['plan']['hazards'] ?? []) as $h) {
                $hazard = trim((string) ($h['hazard'] ?? ''));
                if ($hazard === '' || collect($hazards)->contains(fn ($x) => $x['hazard'] === $hazard)) {
                    continue;
                }
                $hazards[] = ['hazard' => $hazard, 'control' => trim((string) ($h['control'] ?? '')),
                    'risk' => (string) ($h['risk_level'] ?? ''), 'source' => 'AI · '.$p['label']];
            }
            foreach ((array) ($p['plan']['permits'] ?? []) as $name) {
                $needPermits[] = trim((string) $name);
            }
        }
        $hazards = array_slice($hazards, 0, 15);

        //    작업허가서: 유효한 허가서는 위에서 채웠다. AI 가 «필요» 하다고 본 허가 중 아직 없는 것은 «미발행» 으로.
        foreach (array_unique(array_filter($needPermits)) as $name) {
            $have = collect($permits)->contains(fn ($p) => mb_stripos($p['type'].' '.$p['title'], $name) !== false
                || mb_stripos($name, (string) $p['type']) !== false && $p['type'] !== '');
            if (! $have) {
                $permits[] = ['no' => '', 'type' => $name, 'title' => '필요 — 아직 발행되지 않음(AI 판단)', 'status' => '미발행'];
            }
        }

        //    특이사항: 오늘 대화방에서 나온 원청 요청·지시, 이슈, 검사, 승인·결정, 준비물.
        $noteLabels = ['request' => '요청·지시', 'issue' => '이슈', 'inspection' => '검사', 'approval' => '승인',
            'decision' => '결정', 'todo' => '준비'];
        $notes = OpsIntakeItem::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->whereIn('category', array_keys($noteLabels))
            ->where('status', '!=', 'dismissed')
            ->where(fn ($q) => $q->whereDate('occurred_on', $date)
                ->orWhere(fn ($w) => $w->whereNull('occurred_on')->whereDate('created_at', $date)))
            ->orderBy('id')->limit(12)->get()
            ->map(fn (OpsIntakeItem $i): string => '· ['.$noteLabels[$i->category].'] '.trim((string) $i->summary))
            ->unique()->implode("\n");

        // 날씨·기온: 현장 위치(위도·경도)의 그날 예보. 위치가 없거나 예보를 못 받으면 비워 둔다.
        $forecast = $siteId ? app(SiteWeather::class)->forecast(Site::find($siteId), $date) : null;

        return [
            'weather' => $forecast['weather'] ?? '',
            'temperature' => $forecast['temperature'] ?? '',
            'tbmTime' => '07:00',
            'tbmLeader' => '',
            'tbmHeadcount' => array_sum(array_column($crews, 'headcount')),
            'workScope' => implode("\n", array_map(fn (string $l): string => '· '.$l, $carryOver)),
            'crews' => $crews,
            'equipment' => $equipment,
            'permits' => $permits,
            // 위험요인: AI 제안(출처 표시). 그날 그 작업을 보고 사람이 고르고 고친 뒤 저장한다.
            'hazards' => $hazards,
            'notes' => $notes,
        ];
    }

    /**
     * 계획서 저장(초안). 마감 보고서와 같은 줄에 들어간다.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function save(?int $siteId, ?string $date, array $payload, ?int $userId = null, bool $submit = false): array
    {
        $date = $this->resolveDate($siteId, $date);

        $plan = $this->clean($payload);

        $report = DailyClosingReport::firstOrNew(
            ['site_id' => $siteId, 'report_date' => $date],
        );

        // 처음 만들어지는 줄이면 마감 상태는 아직 'open' 이다 — 아침에 계획서를 썼다고
        // 그날이 마감된 것은 아니다. 두 상태를 섞으면 저녁에 마감이 안 눌린 날을 놓친다.
        $report->status ??= DailyClosingReport::OPEN;
        $report->plan = $plan;
        $report->plan_by_id = $userId ?: $report->plan_by_id;

        if ($submit) {
            $report->plan_status = DailyClosingReport::PLAN_SUBMITTED;
            $report->plan_submitted_at = now();
        } elseif (! $report->plan_status) {
            $report->plan_status = DailyClosingReport::PLAN_DRAFT;
        }

        $report->save();

        return [
            'success' => true,
            'reportId' => $report->id,
            'date' => $date,
            'status' => $report->plan_status,
            'message' => $submit ? '오늘 작업 계획을 확정했습니다.' : '오늘 작업 계획을 임시저장했습니다.',
        ];
    }

    /**
     * 화면에서 올라온 것을 저장 가능한 모양으로 다듬는다.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function clean(array $in): array
    {
        $rows = function (string $key, array $fields) use ($in): array {
            $out = [];
            foreach ((array) ($in[$key] ?? []) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $clean = [];
                foreach ($fields as $f) {
                    $clean[$f] = is_scalar($row[$f] ?? null) ? trim((string) $row[$f]) : '';
                }
                // 전부 빈 줄은 버린다 — 화면에서 추가만 하고 안 쓴 행이 그대로 보고서에 나가면 안 된다.
                if (implode('', $clean) !== '') {
                    $out[] = $clean;
                }
            }

            return $out;
        };

        $crews = $rows('crews', ['company', 'trade', 'headcount', 'location', 'work']);
        foreach ($crews as &$c) {
            $c['headcount'] = (int) $c['headcount'];
        }
        unset($c);

        return [
            'weather' => trim((string) ($in['weather'] ?? '')),
            'temperature' => trim((string) ($in['temperature'] ?? '')),
            'tbmTime' => trim((string) ($in['tbmTime'] ?? '')),
            'tbmLeader' => trim((string) ($in['tbmLeader'] ?? '')),
            'tbmHeadcount' => (int) ($in['tbmHeadcount'] ?? 0),
            'workScope' => trim((string) ($in['workScope'] ?? '')),
            'crews' => $crews,
            'equipment' => $rows('equipment', ['name', 'code', 'use']),
            'permits' => $rows('permits', ['no', 'type', 'title']),
            'hazards' => $rows('hazards', ['hazard', 'control']),
            'notes' => trim((string) ($in['notes'] ?? '')),
        ];
    }

    private function resolveDate(?int $siteId, ?string $date): string
    {
        if ($date) {
            return $date;
        }
        $tz = ($siteId ? Site::find($siteId)?->timezone : null) ?: config('app.timezone');

        return Carbon::now($tz)->toDateString();
    }

    /** @return array{id: int|null, name: string|null, code: string|null} */
    private function siteInfo(?int $siteId): array
    {
        $site = $siteId ? Site::find($siteId) : null;

        return ['id' => $siteId, 'name' => $site?->name, 'code' => $site?->code];
    }

    /**
     * 현재 계획서에서 아직 채워지지 않았거나 확인이 필요한 항목을 추려 반환한다.
     *
     * @param  array<string, mixed>  $plan
     * @return list<array{key: string, label: string, question: string}>
     */
    private function missingFields(array $plan): array
    {
        $missing = [];
        $crews = (array) ($plan['crews'] ?? []);
        $hazards = (array) ($plan['hazards'] ?? []);
        $permits = (array) ($plan['permits'] ?? []);

        if ($crews === []) {
            $missing[] = [
                'key' => 'crews',
                'label' => '공종별 투입 인원',
                'question' => '오늘 투입되는 공종별 인원(업체·공종·인원수)을 입력해 주세요.',
            ];
        } else {
            $needsConfirm = collect($crews)->contains(fn ($c): bool => (int) ($c['headcount'] ?? 0) <= 0
                || str_contains((string) ($c['source'] ?? ''), '확인 필요'));
            if ($needsConfirm) {
                $missing[] = [
                    'key' => 'crews_confirm',
                    'label' => '투입 인원 확인',
                    'question' => '자동 제안된 공종별 투입 인원수가 오늘 실제 인원과 맞는지 확인해 주세요.',
                ];
            }
        }

        if (filled($plan['workScope'] ?? null) && $hazards === []) {
            $missing[] = [
                'key' => 'hazards',
                'label' => '위험요인 및 대책',
                'question' => '금일 작업의 주요 위험요인과 안전 대책을 확인·입력해 주세요.',
            ];
        }

        $unissued = collect($permits)
            ->filter(fn ($p): bool => ($p['status'] ?? '') === '미발행' || trim((string) ($p['no'] ?? '')) === '')
            ->pluck('type')
            ->filter()
            ->unique()
            ->values()
            ->all();
        if ($unissued !== []) {
            $missing[] = [
                'key' => 'permits',
                'label' => '작업허가서(PTW) 발행',
                'question' => '필요 작업허가서('.implode(', ', $unissued).')의 발행 번호를 확인·입력해 주세요.',
            ];
        }

        if (! filled($plan['tbmLeader'] ?? null)) {
            $missing[] = [
                'key' => 'tbmLeader',
                'label' => 'TBM 진행자',
                'question' => '오늘 TBM 진행자 이름을 입력해 주세요.',
            ];
        }

        return $missing;
    }

    /**
     * 이미 임시저장된 계획서에서 비어 있지만, 이후 ERP/AI 가 새로 채울 수 있게 된 구역 목록.
     *
     * @param  array<string, mixed>  $saved
     * @param  array<string, mixed>  $suggested
     * @return list<string>
     */
    private function fillableFromSuggested(array $saved, array $suggested): array
    {
        if ($saved === []) {
            return [];
        }

        $fillable = [];
        foreach (['workScope', 'weather', 'temperature', 'notes'] as $textKey) {
            if (! filled($saved[$textKey] ?? null) && filled($suggested[$textKey] ?? null)) {
                $fillable[] = $textKey;
            }
        }
        foreach (['crews', 'hazards', 'permits', 'equipment'] as $listKey) {
            if (empty($saved[$listKey]) && ! empty($suggested[$listKey])) {
                $fillable[] = $listKey;
            }
        }

        return $fillable;
    }

    private function guessTrade(string $text): string
    {
        $map = [
            '배관' => '/배관|슬리브|용접|수압|piping|pipe|plumb|weld/iu',
            '전기' => '/전기|배선|결선|트레이|분전반|케이블|전선|electrical|wiring|tray|cable|panel/iu',
            '덕트' => '/덕트|공조|후드|환기|duct|hvac|rtu|ahu/iu',
            '소방' => '/소방|스프링클러|화재|fire|sprinkler/iu',
            '보온' => '/보온|단열|insulat/iu',
            '제어' => '/제어|자동제어|계장|bms|control/iu',
        ];
        foreach ($map as $trade => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return $trade;
            }
        }

        return '';
    }
}
