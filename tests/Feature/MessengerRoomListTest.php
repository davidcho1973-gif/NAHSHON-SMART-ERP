<?php

namespace Tests\Feature;

use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Site;
use App\Models\User;
use App\Services\Communication\CommunicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 방 하나 들어갔다 나와도 내 대화방 목록은 그대로다.
 *
 * 겪은 일 (2026-12-07): 처음 들어오면 방이 다 보이는데, 현장 방 하나에 들어갔다 나오면
 * 회사 공통방·다른 현장 방이 목록에서 사라졌다. 원인은 방 화면이 "그 방의 현장" 을
 * 옆 목록·뒤로 버튼·레일 링크에 몰래 실어 시작 화면을 그 현장으로 걸렀기 때문이다.
 * 거르기는 사람이 고른 경우에만, 그리고 화면에 보이게 한다.
 */
class MessengerRoomListTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(): array
    {
        $company = Company::create(['code' => 'LIST-CO', 'name' => 'List Co', 'status' => 'active']);
        $site = Site::create(['company_id' => $company->id, 'code' => 'LIST-A', 'name' => '에이현장', 'status' => 'active']);
        $employee = Employee::create([
            'company_id' => $company->id, 'site_id' => $site->id,
            'first_name' => 'D', 'last_name' => 'Cho', 'email' => 'list@example.com',
            'employment_status' => 'active',
        ]);
        $admin = User::factory()->create([
            'employee_id' => $employee->id, 'email' => 'list@example.com',
            'access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active',
        ]);

        $service = app(CommunicationService::class);
        $siteRoom = CommunicationRoom::create(['company_id' => $company->id, 'site_id' => $site->id,
            'type' => CommunicationRoom::TYPE_GROUP, 'name' => '현장방-공정운영', 'status' => 'active']);
        $commonRoom = CommunicationRoom::create(['company_id' => $company->id, 'site_id' => null,
            'type' => CommunicationRoom::TYPE_GROUP, 'name' => '공통방-자재구매', 'status' => 'active']);
        $service->addMember($siteRoom, $admin, 'owner');
        $service->addMember($commonRoom, $admin, 'owner');

        return [$admin, $site, $siteRoom];
    }

    public function test_entering_a_site_room_keeps_every_room_in_the_side_list(): void
    {
        [$admin, , $siteRoom] = $this->scenario();

        $html = $this->actingAsPersonalAppUser($admin)->get(route('communication.show', $siteRoom))->assertOk()->getContent();

        $this->assertStringContainsString('공통방-자재구매', $html,
            '현장 방에 들어가면 회사 공통방이 옆 목록에서 사라집니다.');
    }

    public function test_leaving_a_room_returns_to_the_full_list(): void
    {
        [$admin, $site, $siteRoom] = $this->scenario();

        $html = $this->actingAsPersonalAppUser($admin)->get(route('communication.show', $siteRoom))->assertOk()->getContent();

        $this->assertStringNotContainsString('messages?site_id='.$site->id, $html,
            '방에서 나가는 링크가 그 방의 현장으로 목록을 몰래 거릅니다.');
    }

    public function test_a_chosen_site_filter_is_visible_and_can_be_cleared(): void
    {
        [$admin, $site] = $this->scenario();

        $html = $this->actingAsPersonalAppUser($admin)->get(route('communication.index', ['site_id' => $site->id]))->assertOk()->getContent();

        $this->assertStringContainsString('site-filter-chip', $html, '현장으로 걸러 보는 중인데 화면에 표시가 없습니다.');
        $this->assertStringContainsString('전체 보기', $html);
        $this->assertStringNotContainsString('공통방-자재구매', $html);
    }

    public function test_the_room_list_keeps_hide_behind_a_menu(): void
    {
        [$admin] = $this->scenario();

        $html = $this->actingAsPersonalAppUser($admin)->get(route('communication.index'))->assertOk()->getContent();

        $this->assertStringContainsString('class="room-menu"', $html,
            '줄마다 빨간 삭제 버튼이 다시 나와 목록이 어수선해졌습니다.');
        $this->assertStringContainsString('내 목록에서 삭제', $html, '목록에서 내리는 길은 남아 있어야 합니다.');
    }
}
