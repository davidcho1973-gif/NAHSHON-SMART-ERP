<?php

namespace App\Services\Ops;

use App\Models\CommunicationMessage;
use App\Models\CommunicationRoom;
use App\Models\DailyClosingReport;
use App\Models\DailyTradeReport;
use App\Models\OpsIntakeBatch;
use App\Models\OpsIntakeItem;
use App\Models\OpsLaborReport;
use App\Models\SafetyWorkItem;
use App\Models\Site;
use App\Services\Push\ChatPushNotifier;
use App\Services\Safety\SafetyWorkService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * 다음 날 준비 — 전날 저녁 «내일 할 일» 보고로 안전 AI 계획서 초안을 만들고, 보고가 없으면 묻는다.
 *
 * 오너 지시(2026-12-06): 팀별로 대화방에 «오늘 한 일 / 내일 할 일» 을 올리면, 내일 크레인·전기
 * 배선 같은 작업이 있을 때 AI 가 안전 계획서를 알아서 써 두고, 계획서 칸도 채워 둔다. 내일 할
 * 일이 안 올라오면 확인 메시지를 보내 쓰게 한다.
 *
 * 이미 있는 것을 잇는다:
 *  · 대화 → 판독(RoomConversationReader·상황실) → «계획(plan)» 항목, 날짜는 실제 날짜(occurred_on)
 *  · 안전 작업카드 + AI 안전계획(SafetyWorkService::generatePlan) — 지금까지는 사람이 눌러야 만들어졌다
 *  · 방 AI 답글 + 앱 알림(ChatPushNotifier)
 *
 * 지키는 것:
 *  · 위험 작업만 초안을 만든다. 무엇 때문에 위험으로 봤는지(근거 낱말)를 카드에 남긴다.
 *  · 초안은 «검토중» 이다. 안전관리자가 승인해야 효력이 있다 — 자동으로 승인하지 않는다.
 *  · 같은 계획 항목으로 카드를 두 번 만들지 않는다. 치운(dismissed) 항목은 쓰지 않는다.
 *  · 확인 메시지는 현장·날짜·종류마다 한 번. 그날 일이 없었던 현장(휴무)에는 묻지 않는다.
 */
class NextDayPlanner
{
    public const CARD_PREFIX = 'AI-PLAN-';

    public const BOT_MARKER = 'next_day_planner';

    /** 위험 작업 판정 — 낱말이 보이면 그 이름으로 근거를 남긴다. 순서 = 보여 주는 순서. */
    private const HAZARDS = [
        '크레인·양중' => '/크레인|양중|인양|리깅|줄걸이|호이스트|\bcrane\b|rigging|\bhoist|\blifting\b|\bpick\b/iu',
        '고소작업' => '/고소|비계|사다리|리프트|붐리프트|시저|고공|지붕|개구부|scaffold|ladder|\blift\b|boom ?lift|scissor|\broof|fall protection/iu',
        '전기작업' => '/전기|배선|결선|활선|분전반|판넬|패널|케이블|전선|electrical|wiring|\bpanel|energi[sz]ed|lockout|loto|\bcable/iu',
        '화기작업' => '/용접|화기|절단|그라인더|토치|브레이징|hot ?work|weld|cutting|grind|torch|braz/iu',
        '굴착' => '/굴착|터파기|트렌치|되메우기|excavat|trench|digging/iu',
        '밀폐공간' => '/밀폐|맨홀|탱크 내부|confined|manhole/iu',
        '중장비·지게차' => '/지게차|포크리프트|굴삭기|백호|스키드|forklift|excavator|backhoe|skid ?steer|telehandler/iu',
    ];

    private const MAX_DRAFTS_PER_RUN = 10;

    public function __construct(private readonly SafetyWorkService $safety) {}

    /** @return array{drafted: int, reminded: int} */
    public function run(?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $drafted = 0;
        $reminded = 0;
        foreach (Site::query()->where('status', 'active')->get() as $site) {
            $local = $now->copy()->timezone($site->timezone ?: config('app.timezone'));
            $dates = [$local->toDateString(), $local->copy()->addDay()->toDateString()];
            $drafted += $this->draftSafetyPlans($site, $dates, self::MAX_DRAFTS_PER_RUN - $drafted);
            foreach ($dates as $date) {
                $this->assessDay($site, $date);
            }
            $reminded += $this->remind($site, $local) ? 1 : 0;
        }

        return ['drafted' => $drafted, 'reminded' => $reminded];
    }

    /** @return list<string> 이 글에서 찾은 위험 작업 종류 */
    public static function hazardsIn(string $text): array
    {
        $found = [];
        foreach (self::HAZARDS as $label => $pattern) {
            if (preg_match($pattern, $text)) {
                $found[] = $label;
            }
        }

        return $found;
    }

    /**
     * 그 날짜의 계획 항목 중 위험 작업마다 안전 작업카드를 만들고 AI 안전계획 초안을 붙인다.
     *
     * @param  list<string>  $dates
     */
    public function draftSafetyPlans(Site $site, array $dates, int $budget = self::MAX_DRAFTS_PER_RUN): int
    {
        if ($budget <= 0) {
            return 0;
        }
        $made = 0;
        $items = OpsIntakeItem::query()
            ->where('site_id', $site->id)
            ->where('category', 'plan')
            ->whereIn('occurred_on', $dates)
            ->where('status', '!=', 'dismissed')
            ->orderBy('id')
            ->get();

        foreach ($items as $item) {
            if ($made >= $budget) {
                break;
            }
            $hazards = self::hazardsIn($item->summary.' '.$item->raw_text);
            $code = self::CARD_PREFIX.$item->id;
            if ($hazards === [] || SafetyWorkItem::query()->where('work_code', $code)->exists()) {
                continue;
            }
            $proposed = is_array($item->proposed) ? $item->proposed : [];
            $card = SafetyWorkItem::create([
                'work_code' => $code,
                'company_id' => $site->company_id,
                'site_id' => $site->id,
                'work_date' => $item->occurred_on,
                'title' => Str::limit(trim((string) $item->summary), 120, ''),
                'work_text' => trim((string) $item->raw_text),
                'location' => (string) ($proposed['location'] ?? ''),
                'crew' => (int) ($proposed['crew_size'] ?? $proposed['headcount'] ?? 0),
                'plan_status' => '미생성',
                'plan_payload' => [
                    'source' => 'chat_plan',
                    'ops_intake_item_id' => $item->id,
                    'hazards' => $hazards,
                    'ehs' => 'high',
                    'trade' => (string) ($proposed['trade'] ?? ''),
                    'auto_note' => '대화방 «내일 할 일» 에서 위험 작업('.implode(', ', $hazards).')을 보고 AI 가 만든 초안입니다. 안전관리자 확인·승인 전에는 효력이 없습니다.',
                ],
            ]);
            $made++;

            try {
                $this->safety->generatePlan($card->toClientArray(), (string) $site->code, null);
            } catch (Throwable $e) {
                // AI 가 실패해도 카드는 남긴다 — 화면에서 [AI 계획 생성] 을 다시 누르면 된다.
                report($e);
                $payload = (array) $card->fresh()->plan_payload;
                $payload['plan_error'] = 'AI 안전계획 초안을 만들지 못했습니다. 화면에서 다시 생성해 주세요.';
                $card->forceFill(['plan_payload' => $payload])->save();
            }
        }

        return $made;
    }

    /**
     * 그날 작업 전체의 위험요인·대책·필요 허가 — 계획서 «위험요인 및 대책» 칸의 초안.
     *
     * 오너 지시(2026-12-06 21:27): 위험요인과 대책도 작업 내용을 보고 자동으로 작성한다. 위험 작업
     * 카드가 없는 일반 작업(슬리브·배관 등)에도 위험은 있다. 그날의 계획·출역 내용을 한 번에 AI
     * 안전 분석에 넘기고, 내용이 바뀌었을 때만 다시 묻는다(화면을 열 때 AI 를 부르지 않는다).
     * 결과는 계획서의 «제안» 으로만 쓰인다 — 저장된 계획서는 덮어쓰지 않는다.
     *
     * @return array<string, mixed>|null
     */
    public function assessDay(Site $site, string $date, bool $refresh = true): ?array
    {
        $key = self::dayKey($site->id, $date);
        $cached = Cache::get($key);
        $text = $this->dayWorkText($site, $date);
        if ($text === '') {
            return null;
        }
        $hash = md5($text);
        if (is_array($cached) && ($cached['hash'] ?? null) === $hash) {
            return $cached['plan'];
        }
        if (! $refresh) {
            return is_array($cached) ? $cached['plan'] : null;
        }
        try {
            $plan = app(\App\Services\Safety\GeminiSafetyAnalyzer::class)->generatePlan([
                'title' => $date.' 금일 작업 전체',
                'workText' => $text,
                'project' => (string) $site->name,
                'location' => '',
                'crew' => 0, 'qty' => 0, 'unit' => '',
                'trade' => '', 'ehs' => '', 'crew_text' => '', 'equipment' => '',
            ]);
        } catch (Throwable $e) {
            report($e);

            return is_array($cached) ? $cached['plan'] : null;
        }
        Cache::put($key, ['hash' => $hash, 'plan' => $plan, 'at' => now()->toIso8601String()], now()->addDays(3));

        return $plan;
    }

    public static function dayKey(int $siteId, string $date): string
    {
        return "next-day-planner:jha:{$siteId}:{$date}";
    }

    /** 그날 작업 내용 — 대화방 계획 항목, 그날 출역 보고의 작업 메모. */
    private function dayWorkText(Site $site, string $date): string
    {
        $lines = OpsIntakeItem::query()->where('site_id', $site->id)->where('category', 'plan')
            ->whereDate('occurred_on', $date)->where('status', '!=', 'dismissed')->orderBy('id')->pluck('summary')
            ->merge(OpsLaborReport::query()->where('site_id', $site->id)->whereDate('work_date', $date)->pluck('note'))
            ->map(fn ($l) => trim((string) $l))->filter()->unique()->values();

        return $lines->map(fn ($l) => '- '.$l)->implode("\n");
    }

    /**
     * 저녁 6시: 오늘 일했는데 «내일 할 일» 이 없다. 아침 7시 30분: 오늘 작업 보고가 없다.
     * 현장 작업방에 한 번 묻고(방 사람들 폰이 울린다), 같은 날 같은 종류는 다시 묻지 않는다.
     */
    public function remind(Site $site, Carbon $local): bool
    {
        $today = $local->toDateString();
        $minutes = $local->hour * 60 + $local->minute;

        if ($minutes >= 18 * 60 && $minutes < 22 * 60) {
            $kind = 'tomorrow';
            $missing = $this->workedOn($site, $today) && ! $this->hasPlanFor($site, $local->copy()->addDay()->toDateString(), $today);
            $title = '🗓 내일 작업 계획이 아직 없습니다';
            $body = "{$site->code} · 팀별로 «내일 할 일» 을 올려 주세요 — 작업 내용·위치·인원·장비(크레인·리프트 등).\n"
                .'올려 주시면 AI 가 내일 계획서와 위험 작업 안전계획 초안을 미리 만들어 둡니다.';
        } elseif ($minutes >= 7 * 60 + 30 && $minutes < 10 * 60) {
            $kind = 'today';
            $missing = ! $this->hasPlanFor($site, $today, null) && ! $this->reportedOn($site, $today);
            $title = '🦺 오늘 작업 보고(TBM·출역)가 아직 없습니다';
            $body = "{$site->code} · 팀별로 오늘 작업·인원·TBM 결과를 올려 주세요. TBM 보고 마감은 8시입니다.";
        } else {
            return false;
        }

        if (! $missing) {
            return false;
        }
        $room = $this->workRoom($site);
        if (! $room || ! Cache::add("next-day-planner:{$kind}:{$site->id}:{$today}", true, now()->addDay())) {
            return false;
        }

        $message = CommunicationMessage::query()->create([
            'communication_room_id' => $room->id,
            'company_id' => $room->company_id,
            'site_id' => $site->id,
            'sender_user_id' => null,
            'sender_employee_id' => null,
            'kind' => CommunicationMessage::KIND_SYSTEM,
            'title' => $title,
            'body' => $body,
            'status' => 'active',
            'priority' => 'normal',
            'payload' => ['bot' => self::BOT_MARKER, 'kind' => $kind, 'date' => $today],
        ]);
        try {
            app(ChatPushNotifier::class)->notify($message);
        } catch (Throwable $e) {
            report($e);
        }

        return true;
    }

    /** 그날 이 현장에 일이 있었나 — 대화 보고·출역·공종 보고·작업카드 중 하나라도. 휴무일엔 묻지 않는다. */
    private function workedOn(Site $site, string $date): bool
    {
        return $this->reportedOn($site, $date)
            || SafetyWorkItem::query()->where('site_id', $site->id)->whereDate('work_date', $date)
                ->where('work_code', 'not like', self::CARD_PREFIX.'%')->exists();
    }

    private function reportedOn(Site $site, string $date): bool
    {
        return OpsIntakeBatch::query()->where('site_id', $site->id)->whereDate('created_at', $date)->exists()
            || OpsLaborReport::query()->where('site_id', $site->id)->whereDate('work_date', $date)->exists()
            || DailyTradeReport::query()->where('site_id', $site->id)->whereDate('work_date', $date)->exists();
    }

    /** 그 날짜의 계획이 이미 있나 — 대화방 계획 항목, 마감 보고의 «내일 할 일», 그날 작업카드. */
    private function hasPlanFor(Site $site, string $date, ?string $closingDate): bool
    {
        if (OpsIntakeItem::query()->where('site_id', $site->id)->where('category', 'plan')
            ->whereDate('occurred_on', $date)->where('status', '!=', 'dismissed')->exists()) {
            return true;
        }
        if ($closingDate !== null && DailyClosingReport::query()->where('site_id', $site->id)
            ->whereDate('report_date', $closingDate)->whereNotNull('work_tomorrow')->where('work_tomorrow', '!=', '')->exists()) {
            return true;
        }

        return SafetyWorkItem::query()->where('site_id', $site->id)->whereDate('work_date', $date)->exists();
    }

    /** 확인 메시지를 올릴 방 — 현장 상황실, 현장방, 그 현장에 연결된 «공정·작업보고» 방 순. */
    private function workRoom(Site $site): ?CommunicationRoom
    {
        /** @var Collection<int, CommunicationRoom> $rooms */
        $rooms = CommunicationRoom::query()->active()->where('site_id', $site->id)
            ->whereNotIn('type', [CommunicationRoom::TYPE_DIRECT, CommunicationRoom::TYPE_ASSISTANT])
            ->orderBy('id')->get();

        return $rooms->firstWhere('type', CommunicationRoom::TYPE_SITE_OPS)
            ?? $rooms->firstWhere('type', CommunicationRoom::TYPE_SITE_CHAT)
            ?? $rooms->first(fn (CommunicationRoom $r) => $r->workPurpose() === 'operations');
    }
}
