<?php

namespace Tests\Feature;

use App\Models\CloseoutItem;
use App\Models\CloseoutPlan;
use App\Models\CloseoutProgressLog;
use App\Models\CloseoutTrade;
use App\Models\Company;
use App\Models\Site;
use App\Models\User;
use App\Services\Closeout\CloseoutService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 마감 공정 보드 — 공종 책임자가 항목 진척을 적고, 보드가 공종 진척·속도·미보고를 계산하는가.
 */
class CloseoutBoardTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Site $site;

    private Site $otherSite;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['code' => 'NMEP', 'name' => '나손', 'status' => 'active']);
        $this->site = Site::create(['code' => 'GA-01', 'name' => '조지아 1현장', 'status' => 'active', 'company_id' => $this->company->id]);
        $this->otherSite = Site::create(['code' => 'AZ-01', 'name' => '애리조나 1현장', 'status' => 'active', 'company_id' => $this->company->id]);
    }

    private function admin(): User
    {
        return User::factory()->create(['access_role' => 'admin', 'account_status' => 'active']);
    }

    private function foreman(Site $site): User
    {
        return User::factory()->create([
            'access_role' => 'foreman', 'access_scope' => 'site', 'account_status' => 'active',
            'allowed_site_id' => $site->id, 'allowed_company_id' => $this->company->id,
        ]);
    }

    private function api(User $user, string $method, array $args, string $siteId = 'ALL'): TestResponse
    {
        return $this->actingAs($user)->postJson('/smart-company-api/'.$method, ['args' => $args, 'siteId' => $siteId]);
    }

    private function makePlan(User $admin): CloseoutPlan
    {
        $this->api($admin, 'api_saveCloseoutPlan', [['site' => 'GA-01', 'title' => '11/25 마감', 'deadline' => '2026-11-25']])
            ->assertOk()->assertJson(['success' => true]);

        return CloseoutPlan::firstOrFail();
    }

    public function test_계획을_만들면_다섯_공종이_함께_생긴다(): void
    {
        $plan = $this->makePlan($this->admin());

        $this->assertSame(
            ['architecture', 'civil', 'electrical', 'plumbing', 'duct'],
            $plan->trades()->pluck('trade')->all()
        );
        $this->assertSame('건축', $plan->trades()->first()->label());
    }

    public function test_책임자만_자기_공종을_보고하고_공종_진척은_비중으로_계산된다(): void
    {
        $admin = $this->admin();
        $plan = $this->makePlan($admin);
        $elec = $plan->trades()->where('trade', 'electrical')->firstOrFail();
        $owner = $this->foreman($this->site);
        $stranger = $this->foreman($this->site);

        $this->api($admin, 'api_saveCloseoutTrade', [$elec->id, ['owner_user_id' => $owner->id]])->assertJson(['success' => true]);
        $this->api($admin, 'api_addCloseoutItems', [$elec->id, "분전반 결선 | 1F | 3\n조명 기구 설치\t2F\t1\n\n"])
            ->assertJson(['success' => true, 'added' => 2]);

        [$big, $small] = CloseoutItem::orderBy('id')->get()->all();
        $this->assertSame('1F', $big->location);
        $this->assertSame(3.0, (float) $big->weight);
        $this->assertSame('2F', $small->location);

        // 같은 현장 사람이어도 책임자가 아니면 못 적는다.
        $this->api($stranger, 'api_reportCloseoutProgress', [$big->id, ['progress' => 50]])
            ->assertJson(['success' => false]);

        $this->api($owner, 'api_reportCloseoutProgress', [$big->id, ['progress' => 50, 'blocker' => '차단기 미입고']])
            ->assertJson(['success' => true, 'progress' => 50]);
        $this->api($owner, 'api_reportCloseoutProgress', [$small->id, ['progress' => 100, 'blocker' => '남은 메모']])
            ->assertJson(['success' => true]);

        $this->assertNull($small->fresh()->blocker, '끝난 일은 막혀 있을 수 없다');

        $board = $this->api($owner, 'api_getCloseoutBoard', [], 'GA-01')->assertJson(['success' => true])->json('plan');
        $trade = collect($board['trades'])->firstWhere('key', 'electrical');

        // (3×50 + 1×100) / 4 = 62.5
        $this->assertEquals(62.5, $trade['progress']);
        $this->assertTrue($trade['mine']);
        $this->assertTrue($trade['canReport']);
        $this->assertTrue($trade['reportedToday']);
        $this->assertSame([['item' => '분전반 결선', 'reason' => '차단기 미입고']], $trade['blockers']);
        // 항목 없는 공종은 전체 평균에 끼지 않는다.
        $this->assertEquals(62.5, $board['overall']);
    }

    public function test_진척이_내려가면_이유가_있어야_한다(): void
    {
        $admin = $this->admin();
        $plan = $this->makePlan($admin);
        $trade = $plan->trades()->firstOrFail();
        $this->api($admin, 'api_addCloseoutItems', [$trade->id, '외벽 마감'])->assertJson(['success' => true]);
        $item = CloseoutItem::firstOrFail();

        $this->api($admin, 'api_reportCloseoutProgress', [$item->id, ['progress' => 60]])->assertJson(['success' => true]);
        $this->api($admin, 'api_reportCloseoutProgress', [$item->id, ['progress' => 40]])->assertJson(['success' => false]);
        $this->api($admin, 'api_reportCloseoutProgress', [$item->id, ['progress' => 40, 'note' => '방수 불량 재시공']])->assertJson(['success' => true]);
        $this->api($admin, 'api_reportCloseoutProgress', [$item->id, ['progress' => 140]])->assertJson(['success' => false]);

        // 변동 없는 보고도 이력으로 남는다 — 그래야 «미보고» 가 정확하다.
        $this->api($admin, 'api_reportCloseoutProgress', [$item->id, ['progress' => 40]])->assertJson(['success' => true]);

        $logs = $this->api($admin, 'api_getCloseoutHistory', [$item->id])->json('logs');
        $this->assertCount(3, $logs);
        $this->assertSame('방수 불량 재시공', $logs[1]['note']);
    }

    public function test_최근_속도로_마감을_못_맞추면_지연_예상이고_보고가_없으면_미보고다(): void
    {
        $admin = $this->admin();
        $plan = $this->makePlan($admin);
        $today = CarbonImmutable::parse('2026-11-09');

        $civil = $plan->trades()->where('trade', 'civil')->firstOrFail();
        $duct = $plan->trades()->where('trade', 'duct')->firstOrFail();
        $slow = $civil->items()->create(['site_id' => $this->site->id, 'name' => '포장', 'progress' => 10]);
        $fast = $duct->items()->create(['site_id' => $this->site->id, 'name' => '덕트 행거', 'progress' => 60, 'progress_updated_at' => '2026-11-09 08:00:00']);

        // 토목: 최근 7일 동안 1%p, 덕트: 40%p 올랐다.
        CloseoutProgressLog::create(['closeout_item_id' => $slow->id, 'site_id' => $this->site->id, 'from_progress' => 9, 'to_progress' => 10, 'created_at' => '2026-11-06 10:00:00']);
        CloseoutProgressLog::create(['closeout_item_id' => $fast->id, 'site_id' => $this->site->id, 'from_progress' => 20, 'to_progress' => 60, 'created_at' => '2026-11-07 10:00:00']);
        // 창 밖(8일 전) 기록은 속도에 들어가지 않는다.
        CloseoutProgressLog::create(['closeout_item_id' => $slow->id, 'site_id' => $this->site->id, 'from_progress' => 0, 'to_progress' => 9, 'created_at' => '2026-11-01 10:00:00']);

        $this->actingAs($admin);
        $view = app(CloseoutService::class)->planView($plan->fresh(), $admin, $today);
        $trades = collect($view['trades'])->keyBy('key');

        $this->assertSame('behind', $trades['civil']['status']);
        $this->assertSame('on_track', $trades['duct']['status']);
        $this->assertSame('empty', $trades['electrical']['status']);
        $this->assertGreaterThan(0, $view['workdaysLeft']);
        $this->assertEqualsWithDelta(90 / $view['workdaysLeft'], $trades['civil']['requiredPerDay'], 0.01);
        $this->assertSame('2026-11-25', $view['deadline']);
        $this->assertSame(16, $view['calendarDaysLeft']);

        // 토목은 오늘 보고가 없고, 덕트는 있다.
        $this->assertSame(['토목'], $view['notReportedToday']);
    }

    public function test_다른_현장_사람은_계획을_보지도_적지도_못한다(): void
    {
        $admin = $this->admin();
        $plan = $this->makePlan($admin);
        $trade = $plan->trades()->firstOrFail();
        $this->api($admin, 'api_addCloseoutItems', [$trade->id, '내부 도장'])->assertJson(['success' => true]);
        $item = CloseoutItem::firstOrFail();

        $outsider = $this->foreman($this->otherSite);

        $this->assertNull($this->api($outsider, 'api_getCloseoutBoard', [])->assertJson(['success' => true])->json('plan'));
        $this->api($outsider, 'api_reportCloseoutProgress', [$item->id, ['progress' => 30]])->assertJson(['success' => false]);

        // 다른 현장 사람을 책임자로 지정할 수도 없다.
        $this->api($admin, 'api_saveCloseoutTrade', [$trade->id, ['owner_user_id' => $outsider->id]])->assertJson(['success' => false]);
        $this->assertNull($trade->fresh()->owner_user_id);
    }

    public function test_현장_관리자가_아니면_계획과_항목을_만들_수_없다(): void
    {
        $plan = $this->makePlan($this->admin());
        $trade = $plan->trades()->firstOrFail();
        $foreman = $this->foreman($this->site);

        $this->api($foreman, 'api_saveCloseoutPlan', [['site' => 'GA-01', 'title' => 'x', 'deadline' => '2026-11-30']])->assertJson(['success' => false]);
        $this->api($foreman, 'api_addCloseoutItems', [$trade->id, '무단 항목'])->assertJson(['success' => false]);
        $this->assertSame(1, CloseoutPlan::count());
        $this->assertSame(0, CloseoutItem::count());
        $this->assertSame(5, CloseoutTrade::count());
    }
}
