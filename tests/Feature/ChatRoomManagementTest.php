<?php

namespace Tests\Feature;

use App\Models\CommunicationMessageFile;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Site;
use App\Models\User;
use App\Services\Communication\CommunicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 방 만들기·정리를 채팅 화면에서 한다.
 *
 * 방을 만들려면 ERP 관리 화면까지 들어가야 했다. 현장 사람은 폰만 보는데 거기서 못
 * 만들면 없는 기능이나 마찬가지다.
 *
 * 삭제는 모든 참여자의 목록에서 방을 내리되 빈 방을 포함해 기록과 파일을 보존한다.
 */
class ChatRoomManagementTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['code' => 'RM-CO', 'name' => 'Room Co', 'status' => 'active']);
        $this->site = Site::create([
            'company_id' => $this->company->id, 'code' => 'RM-SITE', 'name' => '현장', 'status' => 'active',
        ]);
    }

    private function user(string $role): User
    {
        $employee = Employee::create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'first_name' => $role, 'last_name' => 'Kim',
            'email' => $role.'@example.com', 'employment_status' => 'active',
        ]);

        return User::factory()->create([
            'employee_id' => $employee->id, 'email' => $role.'@example.com',
            'access_role' => $role, 'access_scope' => 'self', 'account_status' => 'active',
        ]);
    }

    public function test_a_site_manager_can_create_a_room_from_the_phone(): void
    {
        $manager = $this->user('site_manager');

        $this->actingAsPersonalAppUser($manager)->post(route('communication.room.store'), [
            'name' => '3층 배관팀',
            'type' => CommunicationRoom::TYPE_GROUP,
            'site_id' => $this->site->id,
        ])->assertRedirect();

        $room = CommunicationRoom::query()->where('name', '3층 배관팀')->first();
        $this->assertNotNull($room, '채팅 화면에서 만든 방이 생기지 않았습니다.');

        // 만든 사람이 그 방에 없으면 앞뒤가 안 맞는다.
        $this->assertTrue($room->activeMembers()->where('employee_id', $manager->employee_id)->exists());
    }

    public function test_a_foreman_cannot_create_rooms(): void
    {
        // 아무나 방을 만들면 난립한다 — 목록이 쓰레기가 되면 아무도 안 본다.
        $this->actingAsPersonalAppUser($this->user('foreman'))->post(route('communication.room.store'), [
            'name' => '내 마음대로 방', 'type' => CommunicationRoom::TYPE_TEAM,
        ])->assertForbidden();

        $this->assertNull(CommunicationRoom::query()->where('name', '내 마음대로 방')->first());
    }

    public function test_an_empty_room_is_archived_and_preserves_its_identity(): void
    {
        $manager = $this->user('site_manager');
        $room = CommunicationRoom::query()->create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'type' => CommunicationRoom::TYPE_TEAM, 'name' => '빈 방', 'status' => 'active',
        ]);
        app(CommunicationService::class)->addMember($room, $manager, 'owner');

        $this->actingAsPersonalAppUser($manager)
            ->delete(route('communication.room.destroy', ['room' => $room]))
            ->assertRedirect(route('communication.index'));

        $this->assertSame('archived', $room->fresh()->status);
    }

    public function test_a_room_with_history_is_archived_not_erased(): void
    {
        $manager = $this->user('site_manager');
        $room = CommunicationRoom::query()->create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'type' => CommunicationRoom::TYPE_SITE_CHAT, 'name' => '대화가 오간 방', 'status' => 'active',
        ]);
        app(CommunicationService::class)->ensureRoomMember($room, $manager->employee);
        $message = app(CommunicationService::class)->postMessage($manager, $room, '원청 지시: 내일 07시 안전교육');
        Storage::fake('local');
        Storage::disk('local')->put('chat/retained.txt', 'Original attachment');
        $file = CommunicationMessageFile::create([
            'communication_message_id' => $message->id, 'disk' => 'local', 'path' => 'chat/retained.txt',
            'original_name' => 'retained.txt', 'mime_type' => 'text/plain', 'extension' => 'txt',
            'file_size' => 19, 'kind' => 'document',
        ]);

        $this->actingAsPersonalAppUser($manager)
            ->delete(route('communication.room.destroy', ['room' => $room]))
            ->assertRedirect(route('communication.index'));

        $room->refresh();
        $this->assertSame('archived', $room->status, '대화가 오간 방이 목록에서 안 내려갔습니다.');
        $this->assertDatabaseHas('communication_messages', ['communication_room_id' => $room->id]);
        $this->assertDatabaseHas('communication_message_files', ['id' => $file->id, 'path' => $file->path]);
        $this->assertSame('Original attachment', Storage::disk('local')->get($file->path));
        $this->get(route('communication.show', $room))->assertForbidden();
        $this->get(route('communication.file', [$room, $file]))->assertForbidden();
        $this->get(route('communication.index'))->assertOk()
            ->assertDontSee('data-room-delete="'.$room->id.'"', false);
        // Opening the list synchronizes system rooms; it must not resurrect this one.
        $this->assertSame('archived', $room->fresh()->status);
        $this->assertSame(1, CommunicationRoom::query()->where('site_id', $this->site->id)
            ->where('type', CommunicationRoom::TYPE_SITE_CHAT)->count());
    }

    public function test_a_foreman_cannot_take_a_room_down(): void
    {
        $room = CommunicationRoom::query()->create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'type' => CommunicationRoom::TYPE_TEAM, 'name' => '남의 방', 'status' => 'active',
        ]);

        $this->actingAsPersonalAppUser($this->user('foreman'))
            ->delete(route('communication.room.destroy', ['room' => $room]))
            ->assertForbidden();

        $this->assertNotNull(CommunicationRoom::query()->find($room->id));
        $this->assertSame('active', $room->fresh()->status);
    }

    public function test_the_button_only_shows_for_those_who_may_use_it(): void
    {
        // 눌러도 막히는 버튼은 만들지 않는다.
        $managerHtml = $this->actingAsPersonalAppUser($this->user('site_manager'))
            ->get(route('communication.index'))->assertOk()->getContent();
        $this->assertStringContainsString('id="btn-new-room"', $managerHtml);

        $foremanHtml = $this->actingAsPersonalAppUser($this->user('foreman'))
            ->get(route('communication.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="btn-new-room"', $foremanHtml);
    }

    public function test_a_worker_cannot_open_chat_or_mutate_rooms_even_with_a_verified_login(): void
    {
        $worker = $this->user('worker');
        $room = CommunicationRoom::query()->create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'type' => CommunicationRoom::TYPE_TEAM, 'name' => '기존 방', 'status' => 'active',
        ]);
        app(CommunicationService::class)->ensureRoomMember($room, $worker->employee);

        $this->actingAsPersonalAppUser($worker)
            ->get(route('communication.index'))->assertRedirect('/app');
        $this->actingAsPersonalAppUser($worker)
            ->postJson(route('communication.room.store'), [
                'name' => '허용되지 않은 방', 'type' => CommunicationRoom::TYPE_TEAM,
            ])->assertForbidden()->assertJsonPath('code', 'personal_app_role_required');
        $this->actingAsPersonalAppUser($worker)
            ->deleteJson(route('communication.room.destroy', ['room' => $room]))
            ->assertForbidden()->assertJsonPath('code', 'personal_app_role_required');

        $this->assertDatabaseMissing('communication_rooms', ['name' => '허용되지 않은 방']);
        $this->assertSame('active', $room->fresh()->status);
    }

    public function test_delete_is_visible_on_the_list_and_header_only_for_a_room_manager(): void
    {
        $owner = $this->user('foreman');
        $other = $this->user('site_manager');
        $service = app(CommunicationService::class);
        $mine = CommunicationRoom::create([
            'company_id' => $this->company->id, 'type' => CommunicationRoom::TYPE_GROUP,
            'name' => 'Owner room "A" <B>', 'status' => 'active',
        ]);
        $theirs = CommunicationRoom::create([
            'company_id' => $this->company->id, 'type' => CommunicationRoom::TYPE_GROUP,
            'name' => 'Another owner room', 'status' => 'active',
        ]);
        $service->addMember($mine, $owner, 'owner');
        $service->addMember($theirs, $other, 'owner');
        $service->addMember($theirs, $owner);

        $html = $this->actingAsPersonalAppUser($owner)->get(route('communication.index'))->assertOk()
            ->assertSee('data-room-delete="'.$mine->id.'"', false)
            ->assertDontSee('data-room-delete="'.$theirs->id.'"', false)->getContent();
        $dom = new \DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        $form = $xpath->query('//form[@data-room-delete="'.$mine->id.'"]')->item(0);
        $this->assertNotNull($form);
        $this->assertSame(0, $xpath->query('ancestor::a | ancestor::form', $form)->length, 'Deletion must not be nested inside a navigation link or another form.');
        $this->assertStringContainsString($mine->name, $form->getAttribute('data-confirm'));
        $this->assertStringContainsString(__('모든 참여자의 대화방 목록에서 제거됩니다. 기존 대화와 파일은 보존됩니다.'), $form->getAttribute('data-confirm'));
        $this->assertSame('return confirm(this.dataset.confirm)', $form->getAttribute('onsubmit'));

        $show = $this->get(route('communication.show', $mine))->assertOk()->getContent();
        $dom->loadHTML('<?xml encoding="UTF-8">'.$show, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//header//form[@data-room-delete="'.$mine->id.'"]')->length);
        $this->get(route('communication.show', $theirs))->assertOk()
            ->assertDontSee('data-room-delete="'.$theirs->id.'"', false);
        $this->delete(route('communication.room.destroy', $theirs))->assertForbidden();
        $this->delete(route('communication.room.destroy', $mine))->assertRedirect(route('communication.index'));
        $this->assertSame('active', $theirs->fresh()->status);
        $this->assertSame('archived', $mine->fresh()->status);
    }

    public function test_direct_and_personal_ai_rooms_cannot_be_deleted_even_by_the_owner(): void
    {
        $manager = $this->user('site_manager');
        $other = $this->user('foreman');
        $service = app(CommunicationService::class);
        $direct = $service->directRoomFor($manager->employee, $other->employee);
        $personal = CommunicationRoom::create([
            'company_id' => $this->company->id, 'type' => CommunicationRoom::TYPE_ASSISTANT,
            'name' => 'My AI', 'created_by_id' => $manager->id, 'status' => 'active',
        ]);
        $service->addMember($personal, $manager, 'owner');
        $this->actingAsPersonalAppUser($manager);
        foreach ([$direct, $personal] as $protected) {
            $this->get(route('communication.index'))->assertOk()
                ->assertDontSee('data-room-delete="'.$protected->id.'"', false);
            $this->get(route('communication.show', $protected))->assertOk()
                ->assertDontSee('data-room-delete="'.$protected->id.'"', false);
            $this->delete(route('communication.room.destroy', $protected))->assertForbidden();
            $this->assertSame('active', $protected->fresh()->status);
        }
    }

    public function test_a_manager_cannot_delete_another_companys_private_room(): void
    {
        $manager = $this->user('site_manager');
        $manager->update(['access_scope' => 'company', 'allowed_company_id' => $this->company->id]);
        $company = Company::create(['code' => 'OTHER-CO', 'name' => 'Other company', 'status' => 'active']);
        $room = CommunicationRoom::create([
            'company_id' => $company->id, 'type' => CommunicationRoom::TYPE_GROUP,
            'name' => 'Other company private room', 'status' => 'active',
        ]);
        $this->actingAsPersonalAppUser($manager)->get(route('communication.index'))->assertOk()
            ->assertDontSee('data-room-delete="'.$room->id.'"', false);
        $this->delete(route('communication.room.destroy', $room))->assertForbidden();
        $this->assertSame('active', $room->fresh()->status);
    }
}
