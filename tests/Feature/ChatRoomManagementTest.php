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
            ->delete(route('communication.room.destroy', ['room' => $room]), ['confirmation_name' => $room->name])
            ->assertRedirect(route('communication.index'));

        $this->assertSame('archived', $room->fresh()->status);
    }

    public function test_archiving_requires_the_exact_room_name_and_records_the_actor(): void
    {
        $manager = $this->user('site_manager');
        $room = CommunicationRoom::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'type' => CommunicationRoom::TYPE_GROUP, 'name' => '구매 기록', 'status' => 'active']);
        app(CommunicationService::class)->addMember($room, $manager, 'owner');
        $this->actingAsPersonalAppUser($manager)->deleteJson(route('communication.room.destroy', $room))->assertUnprocessable();
        $this->deleteJson(route('communication.room.destroy', $room), ['confirmation_name' => '다른 방'])->assertUnprocessable();
        $this->assertSame('active', $room->fresh()->status);
        $this->delete(route('communication.room.destroy', $room), ['confirmation_name' => $room->name])->assertRedirect();
        $this->assertSame($manager->id, $room->fresh()->payload['archived_by_user_id']);
        $this->assertNotEmpty($room->fresh()->payload['archived_at']);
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
            ->delete(route('communication.room.destroy', ['room' => $room]), ['confirmation_name' => $room->name])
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
            ->delete(route('communication.room.destroy', ['room' => $room]), ['confirmation_name' => $room->name])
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
        $this->actingAsPersonalAppUser($worker)
            ->deleteJson(route('communication.room.hide', ['room' => $room]))
            ->assertForbidden()->assertJsonPath('code', 'personal_app_role_required');

        $this->assertDatabaseMissing('communication_rooms', ['name' => '허용되지 않은 방']);
        $this->assertSame('active', $room->fresh()->status);
    }

    public function test_personal_removal_is_on_the_list_and_global_deletion_stays_manager_only(): void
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
            ->assertSee('data-room-hide="'.$mine->id.'"', false)
            ->assertSee('data-room-hide="'.$theirs->id.'"', false)
            ->assertDontSee('data-room-delete=', false)->getContent();
        $dom = new \DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        $form = $xpath->query('//form[@data-room-hide="'.$mine->id.'"]')->item(0);
        $this->assertNotNull($form);
        $this->assertSame(0, $xpath->query('ancestor::a | ancestor::form', $form)->length, 'Deletion must not be nested inside a navigation link or another form.');
        $this->assertStringContainsString($mine->name, $form->getAttribute('data-confirm'));
        $this->assertStringContainsString(__('대화와 파일은 보존됩니다. 새 메시지가 오거나 직접 다시 열면 목록에 나타납니다.'), $form->getAttribute('data-confirm'));
        $this->assertSame('return confirm(this.dataset.confirm)', $form->getAttribute('onsubmit'));

        $show = $this->get(route('communication.show', $mine))->assertOk()->getContent();
        $dom->loadHTML('<?xml encoding="UTF-8">'.$show, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//header//form[@data-room-delete="'.$mine->id.'"]')->length);
        $this->get(route('communication.show', $theirs))->assertOk()
            ->assertDontSee('data-room-delete="'.$theirs->id.'"', false);
        $this->delete(route('communication.room.destroy', $theirs))->assertForbidden();
        $this->delete(route('communication.room.destroy', $mine), ['confirmation_name' => $mine->name])->assertRedirect(route('communication.index'));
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
            $index = $this->get(route('communication.index'))->assertOk()
                ->assertDontSee('data-room-delete="'.$protected->id.'"', false);
            if ($protected->type === CommunicationRoom::TYPE_ASSISTANT) {
                $index->assertDontSee('data-room-hide="'.$protected->id.'"', false);
                $this->get(route('communication.show', $protected))->assertRedirect();
            } else {
                $index->assertSee('data-room-hide="'.$protected->id.'"', false);
                $this->get(route('communication.show', $protected))->assertOk()
                    ->assertDontSee('data-room-delete="'.$protected->id.'"', false);
            }
            $this->delete(route('communication.room.destroy', $protected))->assertForbidden();
            $this->assertSame('active', $protected->fresh()->status);
        }
    }

    public function test_removing_rooms_only_hides_my_list_and_preserves_membership_history_and_files(): void
    {
        Storage::fake('local');
        $me = $this->user('site_manager');
        $other = $this->user('foreman');
        $service = app(CommunicationService::class);
        $direct = $service->directRoomFor($me->employee, $other->employee);
        $personal = CommunicationRoom::create([
            'company_id' => $this->company->id, 'type' => CommunicationRoom::TYPE_ASSISTANT,
            'name' => 'Personal AI', 'created_by_id' => $me->id, 'status' => 'active',
        ]);
        $service->addMember($personal, $me, 'owner');
        $topic = CommunicationRoom::create([
            'company_id' => $this->company->id, 'type' => CommunicationRoom::TYPE_TOPIC,
            'name' => 'Topic', 'status' => 'active',
        ]);
        $service->addMember($topic, $me, 'owner');
        $service->addMember($topic, $other);
        $service->roomsForUser($me);
        $system = CommunicationRoom::where('site_id', $this->site->id)->where('type', CommunicationRoom::TYPE_SITE_CHAT)->firstOrFail();

        foreach ([$direct, $personal, $topic, $system] as $room) {
            $message = $room->messages()->create(['body' => 'Keep this history', 'status' => 'active', 'sent_at' => now()]);
            Storage::disk('local')->put('keep-'.$room->id.'.txt', 'Keep this attachment');
            $file = CommunicationMessageFile::create([
                'communication_message_id' => $message->id, 'disk' => 'local', 'path' => 'keep-'.$room->id.'.txt',
                'original_name' => 'keep.txt', 'mime_type' => 'text/plain', 'extension' => 'txt', 'file_size' => 20, 'kind' => 'document',
            ]);
            $service->setNotifyLevel($me, $room, CommunicationRoom::NOTIFY_MENTIONS);
            $this->actingAsPersonalAppUser($me)->delete(route('communication.room.hide', $room))
                ->assertRedirect(route('communication.index'));
            // Repeated removals and ordinary membership synchronization must not resurrect the row.
            $this->delete(route('communication.room.hide', $room))->assertRedirect();
            $this->get(route('communication.index'))->assertOk()->assertDontSee('data-room-hide="'.$room->id.'"', false);
            $this->assertFalse($service->roomsForUser($me)->contains('id', $room->id));
            $this->assertArrayNotHasKey($room->id, $service->unreadCountsForUser($me));
            $this->assertTrue($service->canAccessRoom($me, $room));
            $this->assertSame('active', $room->fresh()->status);
            $this->assertSame(CommunicationRoom::NOTIFY_MENTIONS, $service->notifyLevelFor($me, $room));
            $this->assertDatabaseHas('communication_messages', ['id' => $message->id, 'status' => 'active']);
            $this->assertDatabaseHas('communication_message_files', ['id' => $file->id]);
            Storage::disk('local')->assertExists($file->path);
            if ($room->type !== CommunicationRoom::TYPE_ASSISTANT) {
                $this->assertTrue($service->roomsForUser($other)->contains('id', $room->id));
            }
            // Search/direct/AI entry can explicitly reopen the same history, without making a new room.
            if ($room->type === CommunicationRoom::TYPE_ASSISTANT) {
                $this->get(route('communication.show', $room))->assertRedirect(route('communication.assistant', ['focus' => 0]));
                $this->assertFalse($service->roomsForUser($me)->contains('id', $room->id));
            } else {
                $this->get(route('communication.show', $room))->assertOk();
                $this->assertTrue($service->roomsForUser($me)->contains('id', $room->id));
            }
        }
    }

    public function test_new_active_messages_resurface_hidden_rooms_but_removed_messages_and_refresh_do_not(): void
    {
        $me = $this->user('site_manager');
        $other = $this->user('foreman');
        $service = app(CommunicationService::class);
        $room = $service->directRoomFor($me->employee, $other->employee);
        $this->actingAsPersonalAppUser($me)->delete(route('communication.room.hide', $room))->assertRedirect();
        $this->assertFalse($service->roomsForUser($me)->contains('id', $room->id));
        $room->messages()->create(['body' => 'Removed', 'status' => 'removed', 'sent_at' => now()]);
        $this->assertFalse($service->roomsForUser($me)->contains('id', $room->id));
        // Same timestamp still counts: visibility uses message IDs, not rounded wall-clock time.
        $room->messages()->create(['body' => 'New incoming message', 'status' => 'active', 'sent_at' => now()]);
        $this->assertTrue($service->roomsForUser($me)->contains('id', $room->id));
        $this->assertArrayHasKey($room->id, $service->unreadCountsForUser($me));
    }

    public function test_personal_removal_cannot_touch_private_outsider_rooms_or_other_accounts(): void
    {
        $me = $this->user('site_manager');
        $other = $this->user('foreman');
        $service = app(CommunicationService::class);
        foreach ([CommunicationRoom::TYPE_GROUP, CommunicationRoom::TYPE_DIRECT, CommunicationRoom::TYPE_ASSISTANT] as $type) {
            $room = CommunicationRoom::create([
                'company_id' => $this->company->id, 'type' => $type, 'name' => 'Private',
                'created_by_id' => $other->id, 'status' => 'active',
            ]);
            $service->addMember($room, $other, 'owner');
            $this->actingAsPersonalAppUser($me)->delete(route('communication.room.hide', $room), ['user_id' => $other->id])->assertForbidden();
            $this->assertSame(0, $room->listPreferences()->count());
        }
        $room = $service->directRoomFor($me->employee, $other->employee);
        $this->delete(route('communication.room.hide', $room), ['user_id' => $other->id])->assertRedirect();
        $this->assertTrue($service->roomsForUser($other)->contains('id', $room->id));
    }

    public function test_hiding_a_scope_visible_room_does_not_create_membership_or_persist_access_after_scope_changes(): void
    {
        $manager = User::factory()->create([
            'employee_id' => null, 'access_role' => 'site_manager', 'access_scope' => 'site',
            'allowed_site_id' => $this->site->id, 'account_status' => 'active',
        ]);
        $room = CommunicationRoom::create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'type' => CommunicationRoom::TYPE_SITE_CHAT, 'name' => 'Scope visible room', 'status' => 'active',
        ]);
        $service = app(CommunicationService::class);
        $this->assertTrue($service->roomsForUser($manager)->contains('id', $room->id));
        $this->actingAsPersonalAppUser($manager)->delete(route('communication.room.hide', $room))->assertRedirect();
        $this->assertFalse($service->roomsForUser($manager)->contains('id', $room->id));
        $this->assertSame(0, $room->members()->count(), 'List preference must never create a participant or notification recipient.');
        $manager->update(['access_scope' => 'self', 'allowed_site_id' => null]);
        $this->assertFalse($service->canAccessRoom($manager, $room));
        $this->get(route('communication.show', $room))->assertForbidden();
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
        $this->delete(route('communication.room.hide', $room))->assertForbidden();
        $this->assertSame('active', $room->fresh()->status);
    }
}
