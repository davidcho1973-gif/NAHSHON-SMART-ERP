<?php

namespace App\Services\Closeout;

use App\Models\CloseoutItem;
use App\Models\CloseoutPlan;
use App\Models\CloseoutProgressLog;
use App\Models\CloseoutTrade;
use App\Models\Site;
use App\Models\User;
use App\Support\AccessPolicy;
use App\Support\AiInformationAccess;
use App\Support\OperationalAccess;
use App\Support\SmartCompanyData;
use App\Support\WorkCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 마감 공정 보드 — "11/25 까지 건축·토목·전기·배관·덕트를 끝낸다" 를 매일 확인하는 화면.
 *
 * 이 화면이 답해야 하는 것은 셋이다.
 *   ① 공종마다 지금 몇 % 인가
 *   ② 이 속도로 마감일에 끝나는가 — 남은 근무일로 나눈 «하루에 필요한 %» 와
 *      최근 7일 동안 실제로 오른 «하루 평균 %» 를 나란히 놓는다
 *   ③ 오늘 보고를 안 한 공종, 막혀 있는 일은 무엇인가
 *
 * 공종 진척률은 저장하지 않고 항목(closeout_items)에서 매번 계산한다. 담당자가 공종
 * 전체를 «80%» 라고 적게 하면 근거 없는 숫자가 되고, 마감 직전에 90% 에서 멈춘다.
 * 남은 일을 항목으로 쪼개 두고 그 항목의 진척을 적게 해야 숫자에 근거가 생긴다.
 *
 * 근무일은 공정 엔진과 같은 WorkCalendar 를 쓴다 — 추수감사절(11/26 전후)을
 * 근무일로 세면 «하루에 필요한 %» 가 실제보다 낮게 나온다.
 */
class CloseoutService
{
    /** «최근 속도» 를 재는 기간(달력일). */
    private const PACE_WINDOW_DAYS = 7;

    /* ═══════════════════════ 권한 ═══════════════════════ */

    /** 계획을 만들고, 항목을 넣고, 책임자를 정하는 사람 — 현장을 책임지는 역할. */
    public function canManage(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user !== null && AccessPolicy::canManageSite($user);
    }

    public function canSeeSite(?User $user, int $siteId): bool
    {
        if ($user === null) {
            return false;
        }
        if (AccessPolicy::canManageSystem($user)) {
            return true;
        }
        $site = Site::find($siteId);

        return $site !== null && AiInformationAccess::canUseSite($user, $site);
    }

    /** 진척을 적을 수 있는 사람 — 그 공종의 책임자, 또는 현장 관리자. */
    public function canReport(?User $user, CloseoutTrade $trade): bool
    {
        if ($user === null || ! $this->canSeeSite($user, (int) $trade->site_id)) {
            return false;
        }

        return $this->canManage($user) || (int) $trade->owner_user_id === (int) $user->id;
    }

    /* ═══════════════════════ 보드 ═══════════════════════ */

    /**
     * @return array<string, mixed>
     */
    public function board(string $siteId = 'ALL', mixed $planId = null, ?CarbonImmutable $today = null): array
    {
        $user = auth()->user();
        if ($user === null) {
            return ['success' => false, 'error' => '로그인이 필요합니다.'];
        }

        $siteRowId = SmartCompanyData::resolveSiteId($siteId);
        $plans = OperationalAccess::scope(CloseoutPlan::query(), $user)
            ->with('site:id,code,name')
            ->when($siteRowId, fn ($q) => $q->where('site_id', $siteRowId))
            ->orderByDesc('deadline')->orderByDesc('id')
            ->get()
            ->filter(fn (CloseoutPlan $p) => $this->canSeeSite($user, (int) $p->site_id))
            ->values();

        $plan = $plans->firstWhere('id', (int) $planId) ?? $plans->first();
        $canManage = $this->canManage($user);

        $base = [
            'success' => true,
            'canManage' => $canManage,
            'me' => ['id' => $user->id, 'name' => $user->name],
            'trades' => collect(CloseoutTrade::TRADES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all(),
            'plans' => $plans->map(fn (CloseoutPlan $p): array => [
                'id' => $p->id,
                'title' => $p->title,
                'deadline' => $p->deadline->toDateString(),
                'site' => $p->site?->name,
            ])->all(),
            'sites' => $canManage ? $this->sitesFor($user) : [],
        ];

        if ($plan === null) {
            return $base + ['plan' => null];
        }

        return $base + [
            'plan' => $this->planView($plan, $user, $today ?? CarbonImmutable::today()),
            'owners' => $canManage ? $this->ownerOptions($plan->site) : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function planView(CloseoutPlan $plan, ?User $user, CarbonImmutable $today): array
    {
        $calendar = WorkCalendar::forSite((int) $plan->site_id);
        $deadline = CarbonImmutable::parse($plan->deadline->toDateString());
        $since = $today->subDays(self::PACE_WINDOW_DAYS - 1)->startOfDay();

        $plan->load([
            'site:id,code,name',
            'trades.owner:id,name',
            'trades.items.updatedBy:id,name',
            'trades.items.logs' => fn ($q) => $q->where('created_at', '>=', $since),
        ]);

        $workdaysLeft = $this->countWorkdays($calendar, $today, $deadline);
        $windowWorkdays = max(1, $this->countWorkdays($calendar, $since, $today));

        $trades = $plan->trades->map(fn (CloseoutTrade $t): array => $this->tradeView(
            $t, $user, $calendar, $today, $deadline, $workdaysLeft, $windowWorkdays
        ))->values();

        $counted = $trades->where('itemCount', '>', 0);
        $overall = $counted->isEmpty() ? 0.0 : round($counted->avg('progress'), 1);

        return [
            'id' => $plan->id,
            'title' => $plan->title,
            'site' => ['id' => $plan->site_id, 'code' => $plan->site?->code, 'name' => $plan->site?->name],
            'deadline' => $deadline->toDateString(),
            'today' => $today->toDateString(),
            'calendarDaysLeft' => (int) $today->diffInDays($deadline, false),
            'workdaysLeft' => $workdaysLeft,
            'paceWindowDays' => self::PACE_WINDOW_DAYS,
            // 공종마다 같은 무게로 평균한다 — 항목 수가 많은 공종이 전체를 끌고 가지 않게.
            'overall' => $overall,
            'requiredPerDay' => $this->required(100 - $overall, $workdaysLeft),
            'notReportedToday' => $trades->where('itemCount', '>', 0)->where('status', '!=', 'done')->where('reportedToday', false)->pluck('label')->values()->all(),
            'trades' => $trades->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function tradeView(
        CloseoutTrade $trade,
        ?User $user,
        WorkCalendar $calendar,
        CarbonImmutable $today,
        CarbonImmutable $deadline,
        int $workdaysLeft,
        int $windowWorkdays,
    ): array {
        $items = $trade->items;
        $weightOf = $this->weigher($items);
        $totalWeight = $items->sum($weightOf);

        $progress = $totalWeight > 0
            ? round($items->sum(fn (CloseoutItem $i) => $weightOf($i) * $i->progress) / $totalWeight, 1)
            : 0.0;

        // 최근 7일 동안 오른 % — 항목별 변화량을 같은 비중으로 합친다. (내려간 정정도 그대로 반영)
        $gained = $totalWeight > 0
            ? $items->sum(fn (CloseoutItem $i) => $weightOf($i) * $i->logs->sum(fn (CloseoutProgressLog $l) => $l->to_progress - $l->from_progress)) / $totalWeight
            : 0.0;
        $pace = round($gained / $windowWorkdays, 2);

        $remaining = max(0.0, 100 - $progress);
        $projected = null;
        if ($remaining > 0 && $pace > 0) {
            $projected = $calendar->addWorkdays($today, max(0, (int) ceil($remaining / $pace) - 1));
        }

        $status = match (true) {
            $items->isEmpty() => 'empty',
            $remaining <= 0 => 'done',
            $workdaysLeft <= 0 => 'late',
            $pace <= 0 => 'stalled',
            $projected !== null && $projected->greaterThan($deadline) => 'behind',
            default => 'on_track',
        };

        $lastReport = $items->max('progress_updated_at');

        return [
            'id' => $trade->id,
            'key' => $trade->trade,
            'label' => $trade->label(),
            'owner' => $trade->owner ? ['id' => $trade->owner->id, 'name' => $trade->owner->name] : null,
            'ownerName' => $trade->owner?->name ?? $trade->owner_name,
            'canReport' => $this->canReport($user, $trade),
            'mine' => $user !== null && (int) $trade->owner_user_id === (int) $user->id,
            'itemCount' => $items->count(),
            'doneCount' => $items->where('progress', '>=', 100)->count(),
            'progress' => $progress,
            'requiredPerDay' => $this->required($remaining, $workdaysLeft),
            'pacePerDay' => $pace,
            'projectedFinish' => $projected?->toDateString(),
            'status' => $status,
            'lastReportAt' => $lastReport?->toDateTimeString(),
            'reportedToday' => $lastReport !== null && $lastReport->toDateString() === $today->toDateString(),
            'blockers' => $items->filter(fn (CloseoutItem $i) => filled($i->blocker) && $i->progress < 100)
                ->map(fn (CloseoutItem $i) => ['item' => $i->name, 'reason' => $i->blocker])->values()->all(),
            'items' => $items->map(fn (CloseoutItem $i): array => [
                'id' => $i->id,
                'name' => $i->name,
                'location' => $i->location,
                'weight' => (float) $i->weight,
                'progress' => $i->progress,
                'blocker' => $i->blocker,
                'updatedAt' => $i->progress_updated_at?->toDateTimeString(),
                'updatedBy' => $i->updatedBy?->name,
                'reportedToday' => $i->progress_updated_at?->toDateString() === $today->toDateString(),
            ])->values()->all(),
        ];
    }

    /**
     * 비중 함수. 비중을 하나도 안 적었으면(전부 0) 항목을 똑같이 센다.
     *
     * @param  Collection<int, CloseoutItem>  $items
     */
    private function weigher(Collection $items): \Closure
    {
        $any = $items->contains(fn (CloseoutItem $i) => (float) $i->weight > 0);

        return fn (CloseoutItem $i): float => $any ? max(0.0, (float) $i->weight) : 1.0;
    }

    /** 남은 % 를 남은 근무일로 나눈 값. 근무일이 없으면 null(이미 늦음). */
    private function required(float $remaining, int $workdaysLeft): ?float
    {
        if ($remaining <= 0) {
            return 0.0;
        }

        return $workdaysLeft > 0 ? round($remaining / $workdaysLeft, 2) : null;
    }

    /** [from, to] 양끝 포함 근무일 수. */
    private function countWorkdays(WorkCalendar $calendar, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $n = 0;
        for ($d = $from->startOfDay(), $guard = 0; $d->lessThanOrEqualTo($to) && $guard < 800; $d = $d->addDay(), $guard++) {
            if ($calendar->isWorkday($d)) {
                $n++;
            }
        }

        return $n;
    }

    /* ═══════════════════════ 계획 · 공종 · 항목 (관리자) ═══════════════════════ */

    /**
     * 마감 계획 만들기/고치기. 새로 만들면 다섯 공종이 함께 생긴다.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function savePlan(array $data): array
    {
        $user = auth()->user();
        if (! $this->canManage($user)) {
            return ['success' => false, 'error' => '마감 계획은 현장 관리자만 만들 수 있습니다.'];
        }

        $title = trim((string) ($data['title'] ?? ''));
        $deadline = $this->date($data['deadline'] ?? null);
        $errors = [];
        if ($title === '') {
            $errors['title'] = '계획 이름을 적어 주세요.';
        }
        if ($deadline === null) {
            $errors['deadline'] = '마감일을 골라 주세요.';
        }

        if (! empty($data['id'])) {
            $plan = CloseoutPlan::find((int) $data['id']);
            if (! $plan || ! $this->canSeeSite($user, (int) $plan->site_id)) {
                return ['success' => false, 'error' => '계획을 찾을 수 없습니다.'];
            }
            if ($errors) {
                return ['success' => false, 'errors' => $errors, 'error' => reset($errors)];
            }
            $plan->update(['title' => $title, 'deadline' => $deadline]);

            return ['success' => true, 'id' => $plan->id];
        }

        $siteRowId = SmartCompanyData::resolveSiteId((string) ($data['site'] ?? ''));
        $site = $siteRowId ? Site::find($siteRowId) : null;
        if ($site === null) {
            $errors['site'] = '현장을 골라 주세요.';
        } elseif (! $this->canSeeSite($user, $site->id)) {
            return ['success' => false, 'error' => '이 현장에 접근할 권한이 없습니다.'];
        }
        if ($errors) {
            return ['success' => false, 'errors' => $errors, 'error' => reset($errors)];
        }

        $plan = DB::transaction(function () use ($site, $title, $deadline, $user): CloseoutPlan {
            $plan = CloseoutPlan::create([
                'company_id' => $site->company_id,
                'site_id' => $site->id,
                'title' => $title,
                'deadline' => $deadline,
                'created_by' => $user->id,
            ]);
            $order = 0;
            foreach (array_keys(CloseoutTrade::TRADES) as $key) {
                $plan->trades()->create(['site_id' => $site->id, 'trade' => $key, 'sort_order' => ++$order]);
            }

            return $plan;
        });

        return ['success' => true, 'id' => $plan->id];
    }

    /**
     * 공종 책임자 지정. 계정이 있는 사람이어야 진척을 직접 적을 수 있다.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function saveTrade(mixed $tradeId, array $data): array
    {
        $user = auth()->user();
        $trade = CloseoutTrade::find((int) $tradeId);
        if (! $trade || ! $this->canSeeSite($user, (int) $trade->site_id)) {
            return ['success' => false, 'error' => '공종을 찾을 수 없습니다.'];
        }
        if (! $this->canManage($user)) {
            return ['success' => false, 'error' => '책임자는 현장 관리자만 정할 수 있습니다.'];
        }

        $ownerId = (int) ($data['owner_user_id'] ?? 0) ?: null;
        if ($ownerId !== null) {
            $owner = User::find($ownerId);
            if (! $owner || ! $this->canSeeSite($owner, (int) $trade->site_id)) {
                return ['success' => false, 'error' => '그 사람은 이 현장 계정이 아닙니다. 먼저 현장 권한을 주세요.'];
            }
        }

        $trade->update([
            'owner_user_id' => $ownerId,
            'owner_name' => trim((string) ($data['owner_name'] ?? '')) ?: null,
        ]);

        return ['success' => true];
    }

    /**
     * 항목 여러 개를 한 번에 넣는다 — 한 줄에 하나. 엑셀에서 붙여 넣을 수 있게
     * «이름 | 위치 | 비중» 또는 탭으로 나눈 칸을 읽는다.
     *
     * @return array<string, mixed>
     */
    public function addItems(mixed $tradeId, string $text): array
    {
        $user = auth()->user();
        $trade = CloseoutTrade::find((int) $tradeId);
        if (! $trade || ! $this->canSeeSite($user, (int) $trade->site_id)) {
            return ['success' => false, 'error' => '공종을 찾을 수 없습니다.'];
        }
        if (! $this->canManage($user)) {
            return ['success' => false, 'error' => '항목은 현장 관리자만 넣을 수 있습니다.'];
        }

        $rows = collect(preg_split('/\R/u', $text) ?: [])
            ->map(fn ($line) => array_map('trim', preg_split('/\t|\|/u', (string) $line) ?: []))
            ->filter(fn (array $cells) => ($cells[0] ?? '') !== '')
            ->values();
        if ($rows->isEmpty()) {
            return ['success' => false, 'error' => '항목 이름을 한 줄에 하나씩 적어 주세요.'];
        }
        if ($rows->count() > 300) {
            return ['success' => false, 'error' => '한 번에 300개까지 넣을 수 있습니다.'];
        }

        $order = (int) $trade->items()->max('sort_order');
        DB::transaction(function () use ($rows, $trade, &$order): void {
            foreach ($rows as $cells) {
                $weight = isset($cells[2]) && is_numeric($cells[2]) ? max(0, min(9999, (float) $cells[2])) : 1;
                $trade->items()->create([
                    'site_id' => $trade->site_id,
                    'name' => mb_substr($cells[0], 0, 255),
                    'location' => ($cells[1] ?? '') !== '' ? mb_substr($cells[1], 0, 255) : null,
                    'weight' => $weight,
                    'sort_order' => ++$order,
                ]);
            }
        });

        return ['success' => true, 'added' => $rows->count()];
    }

    /**
     * 항목 이름·위치·비중 고치기.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function saveItem(array $data): array
    {
        $user = auth()->user();
        $item = CloseoutItem::find((int) ($data['id'] ?? 0));
        if (! $item || ! $this->canSeeSite($user, (int) $item->site_id)) {
            return ['success' => false, 'error' => '항목을 찾을 수 없습니다.'];
        }
        if (! $this->canManage($user)) {
            return ['success' => false, 'error' => '항목은 현장 관리자만 고칠 수 있습니다.'];
        }

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            return ['success' => false, 'errors' => ['name' => '이름을 적어 주세요.'], 'error' => '이름을 적어 주세요.'];
        }
        $weight = $data['weight'] ?? 1;
        if (! is_numeric($weight) || (float) $weight < 0) {
            return ['success' => false, 'errors' => ['weight' => '비중은 0 이상의 숫자입니다.'], 'error' => '비중은 0 이상의 숫자입니다.'];
        }

        $item->update([
            'name' => mb_substr($name, 0, 255),
            'location' => trim((string) ($data['location'] ?? '')) ?: null,
            'weight' => min(9999, (float) $weight),
        ]);

        return ['success' => true];
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteItem(mixed $itemId): array
    {
        $user = auth()->user();
        $item = CloseoutItem::find((int) $itemId);
        if (! $item || ! $this->canSeeSite($user, (int) $item->site_id)) {
            return ['success' => false, 'error' => '항목을 찾을 수 없습니다.'];
        }
        if (! $this->canManage($user)) {
            return ['success' => false, 'error' => '항목은 현장 관리자만 지울 수 있습니다.'];
        }
        $item->delete();

        return ['success' => true];
    }

    /* ═══════════════════════ 진척 보고 (담당자) ═══════════════════════ */

    /**
     * 진척 보고. 숫자가 그대로여도 보고는 남는다 — «오늘 확인했는데 변동 없음» 도
     * 보고이고, 그래야 «오늘 보고 안 한 공종» 이 실제로 안 한 공종만 가리킨다.
     *
     * @param  array<string, mixed>  $data  progress(0~100), blocker, note
     * @return array<string, mixed>
     */
    public function report(mixed $itemId, array $data): array
    {
        $user = auth()->user();
        $item = CloseoutItem::with('trade')->find((int) $itemId);
        if (! $item || ! $this->canSeeSite($user, (int) $item->site_id)) {
            return ['success' => false, 'error' => '항목을 찾을 수 없습니다.'];
        }
        if (! $this->canReport($user, $item->trade)) {
            return ['success' => false, 'error' => $item->trade->label().' 공종 책임자만 진척을 적을 수 있습니다.'];
        }

        $raw = $data['progress'] ?? null;
        if (! is_numeric($raw) || (float) $raw < 0 || (float) $raw > 100) {
            return ['success' => false, 'error' => '진척률은 0 에서 100 사이 숫자입니다.'];
        }
        $to = (int) round((float) $raw);
        $from = (int) $item->progress;
        $note = trim((string) ($data['note'] ?? '')) ?: null;

        // 내려가는 보고는 대개 오타이거나 재시공이다. 어느 쪽이든 이유가 남아야 한다.
        if ($to < $from && $note === null) {
            return ['success' => false, 'error' => "진척률이 {$from}% → {$to}% 로 내려갑니다. 이유(재시공·정정 등)를 메모에 적어 주세요."];
        }

        $blocker = array_key_exists('blocker', $data)
            ? (trim((string) $data['blocker']) ?: null)
            : $item->blocker;
        if ($to >= 100) {
            $blocker = null; // 끝난 일은 막혀 있을 수 없다.
        }

        DB::transaction(function () use ($item, $user, $from, $to, $note, $blocker): void {
            $item->update([
                'progress' => $to,
                'blocker' => $blocker !== null ? mb_substr($blocker, 0, 500) : null,
                'updated_by' => $user->id,
                'progress_updated_at' => now(),
            ]);
            CloseoutProgressLog::create([
                'closeout_item_id' => $item->id,
                'site_id' => $item->site_id,
                'from_progress' => $from,
                'to_progress' => $to,
                'note' => $note !== null ? mb_substr($note, 0, 1000) : null,
                'user_id' => $user->id,
                'created_at' => now(),
            ]);
        });

        return ['success' => true, 'progress' => $to];
    }

    /**
     * 항목 보고 이력.
     *
     * @return array<string, mixed>
     */
    public function history(mixed $itemId): array
    {
        $user = auth()->user();
        $item = CloseoutItem::find((int) $itemId);
        if (! $item || ! $this->canSeeSite($user, (int) $item->site_id)) {
            return ['success' => false, 'error' => '항목을 찾을 수 없습니다.'];
        }

        return [
            'success' => true,
            'item' => $item->name,
            'logs' => $item->logs()->with('user:id,name')->limit(100)->get()->map(fn (CloseoutProgressLog $l): array => [
                'at' => $l->created_at?->toDateTimeString(),
                'from' => $l->from_progress,
                'to' => $l->to_progress,
                'note' => $l->note,
                'by' => $l->user?->name,
            ])->values()->all(),
        ];
    }

    /* ═══════════════════════ 보조 ═══════════════════════ */

    /** @return array<int, array{id: int, code: string, name: string}> */
    private function sitesFor(User $user): array
    {
        return Site::query()->orderBy('name')->get()
            ->filter(fn (Site $s) => $this->canSeeSite($user, $s->id))
            ->map(fn (Site $s) => ['id' => $s->id, 'code' => (string) $s->code, 'name' => (string) $s->name])
            ->values()->all();
    }

    /** 책임자로 고를 수 있는 사람 — 그 현장을 볼 수 있는 활성 계정. */
    private function ownerOptions(?Site $site): array
    {
        if ($site === null) {
            return [];
        }

        return User::query()->where('account_status', 'active')->orderBy('name')->limit(1000)->get()
            ->filter(fn (User $u) => AccessPolicy::canManageSystem($u) || AiInformationAccess::canUseSite($u, $site))
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->access_role])
            ->values()->all();
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
