<?php

namespace Tests\Feature;

use App\Models\CommunicationMessage;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\DailyClosingReport;
use App\Models\OpsIntakeBatch;
use App\Models\OpsIntakeItem;
use App\Models\OpsLaborReport;
use App\Models\SafetyWorkItem;
use App\Models\Site;
use App\Services\Ops\DailyPlanService;
use App\Services\Ops\NextDayPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 다음 날 준비 — 대화방 «내일 할 일» → 위험 작업 AI 안전계획 초안 · 계획서 · 확인 메시지.
 *
 * 오너 지시(2026-12-06): 전날 저녁 «내일 할 일» 에 크레인·전선 배선 같은 작업이 있으면 AI 가
 * 안전 계획서를 써 두고, 계획서 날씨·기온·작업 개요·인원을 채우고, 계획이 없으면 묻는다.
 *
 * 지키는 것:
 *  1. 위험 작업 계획만 안전 작업카드 + AI 안전계획 초안(«검토중», 근거 낱말 기록)이 된다. 두 번 만들지 않고, 치운 항목은 쓰지 않는다.
 *  2. AI 가 실패해도 카드는 남고 이유가 적힌다(승인 상태로 넘어가지 않는다).
 *  3. 저녁 6시 이후 오늘 일한 현장에 내일 계획이 없으면 현장 방에 한 번 묻는다. 휴무일·계획 있음·같은 날 두 번째는 묻지 않는다.
 *  4. 아침 7시 30분 이후 오늘 보고가 없으면 묻는다.
 *  5. 계획서: 오늘 출역 보고가 없으면 «내일 할 일» 계획 인원으로 공종별 인원을 채우고, AI 초안 카드 때문에 다른 팀 인원이 사라지지 않는다.
 *  6. 계획서 날씨·기온은 현장 위치의 예보로 채운다(미국 현장 °F).
 *  7. (21:27 지시) 위험요인·대책은 그날 작업 전체 AI 분석 + 위험 작업 카드 계획에서 출처와 함께 채운다.
 *     AI 가 필요하다고 본 허가는 없으면 «미발행» 으로, 계획에 나온 장비는 장비 칸에, 원청 요청·이슈는 특이사항에.
 *     그날 작업 분석은 내용이 바뀔 때만 다시 묻고, 화면을 열 때는 AI 를 부르지 않는다.
 */
class NextDayPlannerTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-07 18:05', 'America/New_York'));
        $company = Company::create(['code' => 'DH', 'name' => '대한설비', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $company->id, 'code' => 'S1', 'name' => '현장1', 'status' => 'active',
            'timezone' => 'America/New_York', 'latitude' => 32.08, 'longitude' => -81.09]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function planItem(string $summary, string $on, array $proposed = [], string $status = 'pending'): OpsIntakeItem
    {
        $batch = OpsIntakeBatch::create(['site_id' => $this->site->id, 'source' => 'room', 'raw_text' => $summary, 'status' => 'done']);

        return OpsIntakeItem::create(['site_id' => $this->site->id, 'ops_intake_batch_id' => $batch->id, 'category' => 'plan',
            'summary' => $summary, 'raw_text' => $summary, 'confidence' => 90, 'occurred_on' => $on,
            'proposed' => $proposed ?: null, 'status' => $status]);
    }

    private function fakeSafetyAi(): void
    {
        config(['services.gemini.api_key' => 'test-key', 'services.gemini.model' => 'gemini-3.5-flash']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([
            'summary' => 'RTU 크레인 양중', 'hazards' => [['hazard' => '인양물 낙하', 'risk_level' => '상', 'control' => '신호수 배치·하부 통제']],
            'ptp_steps' => ['리깅 점검'], 'required_ppe' => ['안전모'], 'tbm_topics' => ['양중 신호'], 'permits' => ['양중 작업 계획서'],
            'key_risk' => '인양물 낙하',
        ])]]]]]])]);
    }

    private function room(): CommunicationRoom
    {
        return CommunicationRoom::create(['company_id' => $this->site->company_id, 'site_id' => $this->site->id,
            'type' => CommunicationRoom::TYPE_SITE_CHAT, 'name' => '현장1 현장방', 'status' => 'active']);
    }

    private function bots(CommunicationRoom $room): int
    {
        return CommunicationMessage::query()->where('communication_room_id', $room->id)
            ->where('payload->bot', NextDayPlanner::BOT_MARKER)->count();
    }

    public function test_hazard_words_are_recognised(): void
    {
        $this->assertSame(['크레인·양중'], NextDayPlanner::hazardsIn('내일 크레인으로 RTU 양중'));
        $this->assertSame(['전기작업'], NextDayPlanner::hazardsIn('내일 2층 전선 배선 4명'));
        $this->assertSame(['고소작업', '화기작업'], NextDayPlanner::hazardsIn('scaffold 위에서 배관 welding'));
        $this->assertSame([], NextDayPlanner::hazardsIn('자재 정리 및 청소'));
    }

    public function test_hazardous_next_day_work_gets_one_ai_safety_plan_draft(): void
    {
        $this->fakeSafetyAi();
        $crane = $this->planItem('12월 8일 크레인으로 RTU 양중 4명', '2026-12-08', ['crew_size' => 4, 'location' => '지붕']);
        $this->planItem('12월 8일 자재 정리', '2026-12-08');
        $this->planItem('12월 8일 전선 배선(치움)', '2026-12-08', [], 'dismissed');

        $made = app(NextDayPlanner::class)->draftSafetyPlans($this->site, ['2026-12-07', '2026-12-08']);
        $again = app(NextDayPlanner::class)->draftSafetyPlans($this->site, ['2026-12-07', '2026-12-08']);

        $this->assertSame(1, $made);
        $this->assertSame(0, $again, '같은 계획 항목으로 카드를 두 번 만들지 않습니다.');
        $card = SafetyWorkItem::query()->sole();
        $this->assertSame(NextDayPlanner::CARD_PREFIX.$crane->id, $card->work_code);
        $this->assertSame('2026-12-08', $card->work_date->toDateString());
        $this->assertSame(4, (int) $card->crew);
        $this->assertSame('검토중', $card->plan_status, 'AI 초안은 승인 전 «검토중» 입니다.');
        $this->assertSame(['크레인·양중'], $card->plan_payload['hazards']);
        $this->assertSame('인양물 낙하', $card->plan_payload['plan']['key_risk']);
    }

    public function test_card_stays_when_the_ai_fails(): void
    {
        config(['services.gemini.api_key' => '']);
        $this->planItem('내일 크레인 양중', '2026-12-08');

        app(NextDayPlanner::class)->draftSafetyPlans($this->site, ['2026-12-08']);

        $card = SafetyWorkItem::query()->sole();
        $this->assertSame('미생성', $card->plan_status);
        $this->assertNotEmpty($card->plan_payload['plan_error']);
    }

    public function test_evening_reminder_when_a_working_site_has_no_plan_for_tomorrow(): void
    {
        $room = $this->room();
        OpsLaborReport::create(['site_id' => $this->site->id, 'work_date' => '2026-12-07', 'company_label' => '배관 (업체 미상)', 'trade' => '배관', 'headcount' => 5]);

        $first = app(NextDayPlanner::class)->run();
        $second = app(NextDayPlanner::class)->run();

        $this->assertSame(1, $first['reminded']);
        $this->assertSame(0, $second['reminded'], '같은 날 두 번 묻지 않습니다.');
        $this->assertSame(1, $this->bots($room));
        $msg = CommunicationMessage::query()->where('payload->bot', NextDayPlanner::BOT_MARKER)->sole();
        $this->assertStringContainsString('내일 작업 계획', $msg->title);
        $this->assertSame(CommunicationMessage::KIND_SYSTEM, $msg->kind, 'AI 메시지는 대화방 판독기가 다시 읽지 않는 시스템 글입니다.');
    }

    public function test_no_evening_reminder_when_tomorrow_is_planned_or_nobody_worked(): void
    {
        $room = $this->room();
        app(NextDayPlanner::class)->run();
        $this->assertSame(0, $this->bots($room), '오늘 일이 없었던 현장(휴무)에는 묻지 않습니다.');

        OpsLaborReport::create(['site_id' => $this->site->id, 'work_date' => '2026-12-07', 'company_label' => '배관 (업체 미상)', 'trade' => '배관', 'headcount' => 5]);
        $this->planItem('12월 8일 3층 슬리브', '2026-12-08');
        app(NextDayPlanner::class)->run();
        $this->assertSame(0, $this->bots($room), '내일 계획이 이미 있으면 묻지 않습니다.');
    }

    public function test_morning_reminder_when_no_report_for_today(): void
    {
        $room = $this->room();
        Carbon::setTestNow(Carbon::parse('2026-12-08 06:30', 'America/New_York'));
        app(NextDayPlanner::class)->run();
        $this->assertSame(0, $this->bots($room), '7시 30분 전에는 묻지 않습니다.');

        Carbon::setTestNow(Carbon::parse('2026-12-08 07:40', 'America/New_York'));
        app(NextDayPlanner::class)->run();
        $msg = CommunicationMessage::query()->where('payload->bot', NextDayPlanner::BOT_MARKER)->sole();
        $this->assertStringContainsString('오늘 작업 보고', $msg->title);
    }

    public function test_plan_draft_uses_planned_crews_and_ignores_ai_cards_for_crews(): void
    {
        $this->planItem('3층 슬리브 6명', '2026-12-08', ['crew_size' => 6, 'trade' => '배관', 'location' => '3층']);
        SafetyWorkItem::create(['work_code' => NextDayPlanner::CARD_PREFIX.'999', 'site_id' => $this->site->id,
            'work_date' => '2026-12-08', 'title' => '크레인 양중', 'crew' => 4, 'plan_status' => '검토중']);

        $plan = app(DailyPlanService::class)->suggest($this->site->id, '2026-12-08');

        $this->assertSame([['company' => '', 'trade' => '배관', 'headcount' => 6, 'location' => '3층',
            'work' => '3층 슬리브 6명', 'source' => '«내일 할 일» 계획']], $plan['crews']);
        $this->assertSame('· 3층 슬리브 6명', $plan['workScope']);
    }

    public function test_day_assessment_fills_hazards_permits_equipment_and_notes(): void
    {
        $this->fakeSafetyAi();
        $this->planItem('크레인으로 RTU 양중 4명', '2026-12-08', ['crew_size' => 4, 'equipment' => '크레인']);
        $this->planItem('3층 슬리브 배관 6명', '2026-12-08', ['crew_size' => 6, 'trade' => '배관']);
        $batch = OpsIntakeBatch::create(['site_id' => $this->site->id, 'source' => 'room', 'raw_text' => 'x', 'status' => 'done']);
        OpsIntakeItem::create(['site_id' => $this->site->id, 'ops_intake_batch_id' => $batch->id, 'category' => 'request',
            'summary' => '원청: 내일 오전 9시 슬리브 위치 입회 요청', 'raw_text' => 'x', 'confidence' => 90, 'occurred_on' => '2026-12-08', 'status' => 'pending']);
        OpsIntakeItem::create(['site_id' => $this->site->id, 'ops_intake_batch_id' => $batch->id, 'category' => 'issue',
            'summary' => '치운 이슈', 'raw_text' => 'x', 'confidence' => 90, 'occurred_on' => '2026-12-08', 'status' => 'dismissed']);

        app(NextDayPlanner::class)->run();
        $calls = count(Http::recorded());
        app(NextDayPlanner::class)->run();
        $this->assertSame($calls, count(Http::recorded()), '작업 내용이 그대로면 AI 를 다시 부르지 않습니다.');

        $plan = app(DailyPlanService::class)->suggest($this->site->id, '2026-12-08');

        $this->assertSame('인양물 낙하', $plan['hazards'][0]['hazard']);
        $this->assertSame('신호수 배치·하부 통제', $plan['hazards'][0]['control']);
        $this->assertStringStartsWith('AI · ', $plan['hazards'][0]['source'], '위험요인은 어디서 왔는지 보여야 합니다.');
        $this->assertCount(1, $plan['hazards'], '같은 위험은 한 번만.');
        $this->assertSame([['no' => '', 'type' => '양중 작업 계획서', 'title' => '필요 — 아직 발행되지 않음(AI 판단)', 'status' => '미발행']], $plan['permits']);
        $this->assertSame('크레인', $plan['equipment'][0]['name']);
        $this->assertSame('· [요청·지시] 원청: 내일 오전 9시 슬리브 위치 입회 요청', $plan['notes']);
        $this->assertSame([4, 6], array_column($plan['crews'], 'headcount'));
    }

    public function test_opening_the_plan_never_calls_the_ai(): void
    {
        $this->fakeSafetyAi();
        $this->planItem('3층 슬리브 배관 6명', '2026-12-08', ['crew_size' => 6]);

        app(DailyPlanService::class)->suggest($this->site->id, '2026-12-08');

        Http::assertNothingSent();
    }

    public function test_plan_draft_fills_weather_from_the_site_forecast(): void
    {
        config(['ops.weather.enabled' => true]);
        Http::fake(['api.open-meteo.com/*' => Http::response(['daily' => [
            'weather_code' => [61], 'temperature_2m_min' => [41.2], 'temperature_2m_max' => [57.6], 'precipitation_probability_max' => [70],
        ]])]);

        $plan = app(DailyPlanService::class)->suggest($this->site->id, '2026-12-08');

        $this->assertSame('비 (강수 70%)', $plan['weather']);
        $this->assertSame('41~58°F', $plan['temperature']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'temperature_unit=fahrenheit') && str_contains($r->url(), 'start_date=2026-12-08'));
    }

    public function test_weather_stays_blank_without_a_site_location(): void
    {
        config(['ops.weather.enabled' => true]);
        $this->site->update(['latitude' => null, 'longitude' => null, 'address' => null]);
        Http::fake();

        $plan = app(DailyPlanService::class)->suggest($this->site->id, '2026-12-08');

        $this->assertSame('', $plan['weather']);
        Http::assertNothingSent();
    }

    public function test_site_address_is_geocoded_without_touching_the_geofence_columns(): void
    {
        config(['ops.weather.enabled' => true]);
        $this->site->update(['latitude' => null, 'longitude' => null, 'address' => '10484 Highway 280 East, Ellabell, GA 31308']);
        Http::fake([
            'geocoding.geo.census.gov/*' => Http::response(['result' => ['addressMatches' => [['coordinates' => ['x' => -81.39, 'y' => 32.13]]]]]),
            'api.open-meteo.com/*' => Http::response(['daily' => [
                'weather_code' => [0], 'temperature_2m_min' => [40], 'temperature_2m_max' => [62], 'precipitation_probability_max' => [0],
            ]]),
        ]);

        $plan = app(DailyPlanService::class)->suggest($this->site->id, '2026-12-08');
        app(DailyPlanService::class)->suggest($this->site->id, '2026-12-09');

        $this->assertSame('맑음', $plan['weather']);
        $this->assertSame('40~62°F', $plan['temperature']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.open-meteo.com') && str_contains($r->url(), 'latitude=32.13'));
        $this->assertCount(1, collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'census.gov')), '주소 검색은 한 번만 합니다.');
        $this->assertNull($this->site->fresh()->latitude, '출퇴근 지오펜스 칸은 건드리지 않습니다.');
    }

    public function test_assess_day_persists_in_database_cache_even_when_default_cache_is_file(): void
    {
        config(['cache.default' => 'file']);
        $this->fakeSafetyAi();
        $this->planItem('3층 주배관 입상 및 보온', '2026-12-08', ['crew_size' => 5, 'trade' => '배관']);

        app(NextDayPlanner::class)->run();

        // 스케줄러 컨테이너와 웹 컨테이너의 로컬 파일 캐시가 분리된 운영 환경을 재현한다.
        Cache::store('file')->flush();

        $plan = app(DailyPlanService::class)->suggest($this->site->id, '2026-12-08');
        $this->assertNotEmpty($plan['hazards'], 'CACHE_STORE=file 이어도 DB 캐시(cache 표)에서 위험요인을 읽어야 합니다.');
        $this->assertSame('인양물 낙하', $plan['hazards'][0]['hazard']);
        $this->assertSame('양중 작업 계획서', $plan['permits'][0]['type']);
    }

    public function test_previous_closing_report_tomorrow_work_generates_hazards_permits_and_weekend_crew_fallback(): void
    {
        $this->fakeSafetyAi();
        // 금요일(12/05) 출역은 있으나 일요일(12/07) 출역은 없는 주말 시나리오.
        OpsLaborReport::create([
            'site_id' => $this->site->id,
            'work_date' => '2026-12-05',
            'company_label' => '대한설비',
            'trade' => '배관',
            'headcount' => 6,
        ]);
        // 일요일(12/07) 일일공정보고서에 월요일(12/08) 작업만 기재된 경우(대화방 plan 항목 없음).
        DailyClosingReport::create([
            'site_id' => $this->site->id,
            'report_date' => '2026-12-07',
            'status' => DailyClosingReport::DONE,
            'work_tomorrow' => '3층 주배관 용접 및 크레인 RTU 양중 작업',
        ]);

        app(NextDayPlanner::class)->run();

        $res = app(DailyPlanService::class)->get($this->site->id, '2026-12-08');
        $plan = $res['plan'];

        $this->assertStringContainsString('3층 주배관 용접', $plan['workScope']);
        $this->assertCount(1, $plan['crews']);
        $this->assertSame(6, $plan['crews'][0]['headcount']);
        $this->assertStringContainsString('12/05', $plan['crews'][0]['source']);
        $this->assertNotEmpty($plan['hazards']);
        $this->assertNotEmpty($plan['permits']);
        $this->assertSame('미발행', $plan['permits'][0]['status']);

        $missingKeys = array_column($res['missing'], 'key');
        $this->assertContains('crews_confirm', $missingKeys);
        $this->assertContains('permits', $missingKeys);
        $this->assertContains('tbmLeader', $missingKeys);
    }

    public function test_unquantified_plan_populates_zero_headcount_crews_and_morning_reminder_asks_for_missing_details(): void
    {
        $this->fakeSafetyAi();
        $room = $this->room();
        $this->planItem('3층 주배관 용접 작업', '2026-12-08', ['location' => '3층']);

        Carbon::setTestNow(Carbon::parse('2026-12-08 07:45', 'America/New_York'));
        $first = app(NextDayPlanner::class)->run();
        $second = app(NextDayPlanner::class)->run();

        $this->assertSame(1, $first['reminded']);
        $this->assertSame(0, $second['reminded'], '같은 날 두 번 묻지 않습니다.');

        $msg = CommunicationMessage::query()->where('payload->bot', NextDayPlanner::BOT_MARKER)->sole();
        $this->assertSame('today_missing', $msg->payload['kind']);
        $this->assertStringContainsString('공종별 투입 인원', $msg->body);
        $this->assertStringContainsString('작업허가서(PTW)', $msg->body);

        $plan = app(DailyPlanService::class)->suggest($this->site->id, '2026-12-08');
        $this->assertCount(1, $plan['crews']);
        $this->assertSame('배관', $plan['crews'][0]['trade']);
        $this->assertSame(0, $plan['crews'][0]['headcount']);
        $this->assertSame('계획(인원 확인 필요)', $plan['crews'][0]['source']);
    }

    public function test_saved_draft_reports_fillable_sections_without_overwriting_saved_fields(): void
    {
        $this->fakeSafetyAi();
        $this->planItem('크레인 RTU 양중 4명', '2026-12-08', ['crew_size' => 4, 'trade' => '장비']);
        app(NextDayPlanner::class)->run();

        DailyClosingReport::create([
            'site_id' => $this->site->id,
            'report_date' => '2026-12-08',
            'status' => DailyClosingReport::OPEN,
            'plan_status' => DailyClosingReport::PLAN_DRAFT,
            'plan' => [
                'workScope' => '소장이 직접 입력한 작업 개요',
                'crews' => [],
                'hazards' => [],
                'permits' => [],
                'equipment' => [],
            ],
        ]);

        $res = app(DailyPlanService::class)->get($this->site->id, '2026-12-08');
        $this->assertSame('소장이 직접 입력한 작업 개요', $res['plan']['workScope']);
        $this->assertContains('crews', $res['fillableFromSuggested']);
        $this->assertContains('hazards', $res['fillableFromSuggested']);
        $this->assertContains('permits', $res['fillableFromSuggested']);
    }
}
