<?php

namespace Tests\Feature;

use App\Models\CommunicationMessage;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\DailyClosingReport;
use App\Models\OpsIntakeBatch;
use App\Models\OpsIntakeItem;
use App\Models\OpsLaborReport;
use App\Models\Site;
use App\Models\User;
use App\Services\Ops\DailyPlanService;
use App\Services\Ops\RoomConversationReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 대화방 → 일일보고 STEP 1 아침 계획서.
 *
 * 2026-12-06 시연: AI 가 "배관 5명, 전기 3명", "내일 3층 슬리브 6명" 을 정확히 읽었지만
 * 계획서는 안전 작업카드·어제 출역만 봐서 칸이 전부 비어 있었다.
 *
 * 지키는 것:
 *  1. 공정운영방(주제방) 대화 → 판독 → 오늘 계획서 «공종별 투입 인원» 이 채워진다(종단간).
 *  2. 어제 저녁 "내일은 ~" 계획이 오늘 계획서 «금일 작업 개요» 의 시작점이 된다.
 *  3. 치운(dismissed) 계획은 들어오지 않는다. 다른 현장의 대화는 섞이지 않는다.
 *  4. 사람이 저장한 계획서는 덮어쓰지 않는다(대화 값은 suggested 에만).
 */
class DailyPlanFromChatTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private Site $other;

    protected function setUp(): void
    {
        parent::setUp();
        $company = Company::create(['code' => 'NM', 'name' => 'NAHSHON', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $company->id, 'code' => 'CHI', 'name' => 'Chicago', 'status' => 'active']);
        $this->other = Site::create(['company_id' => $company->id, 'code' => 'IND', 'name' => 'Indiana', 'status' => 'active']);
    }

    private function plan(): array
    {
        return app(DailyPlanService::class)->get($this->site->id, today()->toDateString());
    }

    private function planItem(Site $site, string $summary, string $on, string $status = 'pending'): void
    {
        $batch = OpsIntakeBatch::create(['site_id' => $site->id, 'source' => 'room', 'raw_text' => $summary, 'status' => 'done']);
        OpsIntakeItem::create(['site_id' => $site->id, 'ops_intake_batch_id' => $batch->id, 'category' => 'plan',
            'summary' => $summary, 'raw_text' => $summary, 'confidence' => 90, 'occurred_on' => $on, 'status' => $status]);
    }

    public function test_crews_reported_in_a_topic_room_fill_todays_plan(): void
    {
        $user = User::factory()->create(['name' => '김반장', 'access_role' => 'site_manager', 'account_status' => 'active']);
        $room = CommunicationRoom::create(['company_id' => $this->site->company_id, 'site_id' => $this->site->id,
            'type' => CommunicationRoom::TYPE_TOPIC, 'name' => '공정운영방', 'status' => 'active']);
        app(RoomConversationReader::class)->readRoom($room);
        $m = CommunicationMessage::create(['communication_room_id' => $room->id, 'site_id' => $this->site->id,
            'sender_user_id' => $user->id, 'kind' => 'message', 'body' => '오늘 배관 5명 2층 슬리브, 전기 3명 1층 트레이']);
        $m->forceFill(['created_at' => now()->subMinutes(5)])->saveQuietly();

        config(['services.gemini.api_key' => 'test-key', 'services.gemini.model' => 'gemini-3.5-flash']);
        $labor = fn (string $trade, int $n, string $where) => ['raw_text' => "{$trade} {$n}명", 'speaker' => '김반장',
            'category' => 'labor', 'confidence' => 90, 'summary' => "{$trade} {$n}명 출역 ({$where})", 'target_type' => '',
            'target_code' => '', 'target_name' => '', 'occurred_on' => today()->toDateString(),
            'proposed' => ['headcount' => $n, 'trade' => $trade], 'question' => ''];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [[
            'text' => json_encode(['items' => [$labor('배관', 5, '2층 슬리브'), $labor('전기', 3, '1층 트레이')]]),
        ]]]]]])]);

        app(RoomConversationReader::class)->readRoom($room->refresh());
        $plan = $this->plan();

        $crews = collect($plan['plan']['crews']);
        $this->assertSame(['배관' => 5, '전기' => 3], $crews->pluck('headcount', 'trade')->all());
        $this->assertSame(['대화방 보고'], $crews->pluck('source')->unique()->values()->all());
        $this->assertSame('', $crews->first()['company'], '업체를 모르면 지어내지 않고 비워 둡니다.');
        $this->assertSame(8, $plan['plan']['tbmHeadcount']);
    }

    public function test_last_nights_plan_for_today_starts_the_work_scope(): void
    {
        $this->planItem($this->site, '3층 슬리브 작업 6명 투입', today()->toDateString());
        $this->planItem($this->site, '치운 계획', today()->toDateString(), 'dismissed');
        $this->planItem($this->site, '모레 계획', today()->addDay()->toDateString());
        $this->planItem($this->other, '다른 현장 계획', today()->toDateString());

        $scope = $this->plan()['plan']['workScope'];

        $this->assertSame('· 3층 슬리브 작업 6명 투입', $scope);
    }

    public function test_a_saved_plan_is_not_overwritten_by_chat(): void
    {
        DailyClosingReport::create(['site_id' => $this->site->id, 'report_date' => today()->toDateString(),
            'status' => 'open', 'plan' => ['workScope' => '소장이 쓴 계획'], 'plan_status' => DailyClosingReport::PLAN_DRAFT]);
        OpsLaborReport::create(['site_id' => $this->site->id, 'work_date' => today()->toDateString(),
            'company_label' => '배관 (업체 미상)', 'trade' => '배관', 'headcount' => 5]);

        $plan = $this->plan();

        $this->assertSame('소장이 쓴 계획', $plan['plan']['workScope']);
        $this->assertSame(5, $plan['suggested']['crews'][0]['headcount'], '대화 값은 참고(suggested)로만 내려갑니다.');
    }
}
