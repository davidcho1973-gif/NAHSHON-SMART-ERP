<?php

namespace Tests\Feature;

use App\Models\CommunicationMessage;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationRoom;
use App\Models\CommunicationRoomMember;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Site;
use App\Models\User;
use App\Services\Admin\CommunicationAdminService;
use App\Services\Communication\CommunicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ChatPersonalAssistantTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Site $site;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->company = Company::create(['code' => 'PERSONAL-AI', 'name' => 'Personal AI fixture', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $this->company->id, 'code' => 'PERSONAL-AI', 'name' => 'Fixture site', 'status' => 'active']);
        $this->owner = $this->person();
    }

    private function person(string $role = 'foreman'): User
    {
        $employee = Employee::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'name' => 'Synthetic staff', 'employment_status' => 'active']);

        return User::factory()->create(['employee_id' => $employee->id, 'access_role' => $role,
            'account_status' => 'active', 'access_scope' => 'site', 'allowed_company_id' => $this->company->id,
            'allowed_site_id' => $this->site->id]);
    }

    private function open(User $user): CommunicationRoom
    {
        $response = $this->actingAsPersonalAppUser($user)->get(route('communication.assistant'));
        $room = CommunicationRoom::query()->where('type', CommunicationRoom::TYPE_ASSISTANT)->where('created_by_id', $user->id)
            ->where('company_id', $user->allowed_company_id)->firstOrFail();
        $response->assertRedirect(route('communication.show', $room));

        return $room;
    }

    public function test_entry_reuses_one_owner_room_and_ignores_client_supplied_scope(): void
    {
        $room = $this->open($this->owner);
        $this->get('/attendance-app/ai?company_id=999&created_by_id=999&site_id=999')
            ->assertRedirect(route('communication.show', $room));
        $this->assertSame(1, CommunicationRoom::query()->where('type', CommunicationRoom::TYPE_ASSISTANT)->count());
        $this->assertSame(1, $room->members()->count());
        $this->assertSame('assistant:'.$this->company->id.':'.$this->owner->id, $room->dm_key);
        $this->assertSame('personal', $room->scope);
        $this->assertNull($room->site_id);
        $this->assertNull($room->team_id);
        $this->assertDatabaseHas('communication_room_members', ['communication_room_id' => $room->id,
            'user_id' => $this->owner->id, 'role' => 'owner', 'status' => 'active']);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
    }

    public function test_other_users_and_even_superadmins_cannot_read_or_list_the_personal_room(): void
    {
        $room = $this->open($this->owner);
        $message = CommunicationMessage::withoutEvents(fn () => CommunicationMessage::create([
            'communication_room_id' => $room->id, 'sender_user_id' => $this->owner->id,
            'kind' => CommunicationMessage::KIND_MESSAGE, 'body' => 'PRIVATE-AI-HISTORY', 'status' => 'active',
        ]));
        $file = CommunicationMessageFile::create(['communication_message_id' => $message->id,
            'disk' => 'local', 'path' => 'private-ai/fixture.pdf', 'original_name' => 'private.pdf',
            'mime_type' => 'application/pdf', 'extension' => 'pdf', 'file_size' => 10, 'kind' => 'document']);
        foreach ([$this->person(), $this->person('super_admin')] as $outsider) {
            // Even an erroneous membership row cannot grant a private account's history.
            CommunicationRoomMember::create(['communication_room_id' => $room->id, 'user_id' => $outsider->id,
                'employee_id' => $outsider->employee_id, 'role' => 'owner', 'status' => 'active']);
            $this->actingAsPersonalAppUser($outsider);
            $this->assertFalse(app(CommunicationService::class)->canAccessRoom($outsider, $room));
            $this->assertFalse(app(CommunicationService::class)->roomQueryForUser($outsider)->whereKey($room->id)->exists());
            $this->get(route('communication.show', $room))->assertForbidden();
            $this->getJson(route('communication.stream', $room))->assertForbidden();
            $this->get(route('communication.file', [$room, $file]))->assertForbidden();
        }
    }

    public function test_personal_room_cannot_be_shared_invited_synchronized_or_managed_as_a_group(): void
    {
        $room = $this->open($this->owner);
        $other = $this->person();
        $service = app(CommunicationService::class);
        $this->assertFalse($service->canManageRoom($this->owner, $room));
        $this->assertFalse($service->canInvite($this->owner, $room));
        $this->assertFalse($service->invite($this->owner, $room, $other->employee));
        $this->assertTrue($service->inviteCandidates($this->owner, $room)->isEmpty());
        $this->assertFalse($service->joinRoom($other, $room));
        $this->assertFalse($service->leaveRoom($this->owner, $room));
        foreach ([fn () => $service->addMember($room, $other), fn () => $service->ensureRoomMember($room, $other->employee)] as $add) {
            try {
                $add();
                $this->fail('A different account must never be added to a personal assistant.');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
            }
        }
        $service->syncSiteRoomMembers($this->site, collect([$room]));
        $this->assertSame(1, $room->activeMembers()->count());
        $this->getJson(route('communication.invitees', $room))->assertForbidden();
        $this->postJson(route('communication.invite', $room), ['employee_id' => $other->employee_id])->assertForbidden();
        $this->delete(route('communication.room.destroy', $room))->assertForbidden();
        $this->assertSame('active', $room->fresh()->status);
    }

    public function test_assistant_type_is_not_available_in_any_general_room_creation_form(): void
    {
        $admin = $this->person('admin');
        $this->actingAsPersonalAppUser($admin);
        $this->assertArrayNotHasKey(CommunicationRoom::TYPE_ASSISTANT, CommunicationRoom::TYPE_OPTIONS);
        $this->assertNotContains(CommunicationRoom::TYPE_ASSISTANT, CommunicationRoom::SELF_SERVE);
        $this->postJson(route('communication.room.store'), ['type' => 'assistant', 'name' => 'Forged AI'])->assertUnprocessable();
        $result = app(CommunicationAdminService::class)->saveRoom(['type' => 'assistant', 'name' => 'Forged AI']);
        $this->assertFalse($result['success']);
        $this->assertDatabaseMissing('communication_rooms', ['type' => 'assistant']);
        $this->get(route('communication.index'))->assertOk()->assertSee('id="link-assistant"', false)
            ->assertSee(route('communication.assistant'), false)->assertDontSee('<option value="assistant">', false);
    }

    public function test_archived_personal_room_is_not_restored_or_duplicated_on_entry(): void
    {
        $room = $this->open($this->owner);
        $room->update(['status' => 'archived']);
        $this->get(route('communication.assistant'))->assertForbidden();
        $this->assertSame('archived', $room->fresh()->status);
        $this->assertSame(1, CommunicationRoom::query()->where('type', CommunicationRoom::TYPE_ASSISTANT)->count());
    }

    public function test_a_conflicting_key_never_repurposes_another_room_or_adds_a_member(): void
    {
        $other = $this->person();
        $room = CommunicationRoom::create(['dm_key' => 'assistant:'.$this->company->id.':'.$this->owner->id,
            'type' => CommunicationRoom::TYPE_GROUP, 'company_id' => $this->company->id,
            'created_by_id' => $other->id, 'name' => 'Existing private room', 'status' => 'active']);
        $this->actingAsPersonalAppUser($this->owner)->get(route('communication.assistant'))->assertForbidden();
        $this->assertSame(CommunicationRoom::TYPE_GROUP, $room->fresh()->type);
        $this->assertSame($other->id, $room->fresh()->created_by_id);
        $this->assertSame(0, $room->members()->count());
        $this->assertDatabaseMissing('communication_rooms', ['type' => CommunicationRoom::TYPE_ASSISTANT]);
    }

    public function test_company_reassignment_opens_a_separate_room_without_reusing_old_company_history(): void
    {
        $old = $this->open($this->owner);
        $second = Company::create(['code' => 'PERSONAL-AI-B', 'name' => 'Second company', 'status' => 'active']);
        $this->owner->employee->update(['company_id' => $second->id, 'site_id' => null]);
        $this->owner->update(['allowed_company_id' => $second->id, 'allowed_site_id' => null, 'access_scope' => 'company']);
        $this->owner = $this->owner->fresh('employee');
        $new = $this->open($this->owner);
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame($second->id, $new->company_id);
        $this->get(route('communication.show', $old))->assertForbidden();
        $ids = app(CommunicationService::class)->roomQueryForUser($this->owner)->where('type', 'assistant')->pluck('id')->all();
        $this->assertSame([$new->id], $ids);
    }

    public function test_worker_and_ambiguous_company_cannot_create_personal_ai_rooms(): void
    {
        $worker = $this->person('worker');
        $this->actingAsPersonalAppUser($worker)->getJson(route('communication.assistant'))->assertForbidden();
        Company::create(['code' => 'AMBIGUOUS', 'name' => 'Other company', 'status' => 'active']);
        $admin = User::factory()->create(['access_role' => 'super_admin', 'account_status' => 'active',
            'employee_id' => null, 'allowed_company_id' => null, 'access_scope' => 'all']);
        $this->actingAsPersonalAppUser($admin)->get(route('communication.assistant'))->assertForbidden();
        $this->assertDatabaseMissing('communication_rooms', ['type' => CommunicationRoom::TYPE_ASSISTANT]);
    }

    public function test_job_scoped_manager_and_account_only_admin_keep_their_existing_access_limits(): void
    {
        $this->owner->update(['access_role' => 'site_manager', 'job_role' => 'office', 'job_permissions' => []]);
        $permissions = $this->owner->fresh()->job_permissions;
        $room = $this->open($this->owner->fresh());
        $this->assertSame($this->owner->id, $room->created_by_id);
        $this->assertSame($permissions, $this->owner->fresh()->job_permissions);
        $admin = User::factory()->create(['access_role' => 'admin', 'account_status' => 'active',
            'employee_id' => null, 'allowed_company_id' => $this->company->id, 'access_scope' => 'company']);
        $room = $this->open($admin);
        $this->assertDatabaseHas('communication_room_members', ['communication_room_id' => $room->id,
            'user_id' => $admin->id, 'employee_id' => null, 'role' => 'owner']);
    }
}
