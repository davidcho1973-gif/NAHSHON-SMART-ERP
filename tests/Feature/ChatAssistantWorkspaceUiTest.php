<?php

namespace Tests\Feature;

use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Site;
use App\Models\User;
use App\Services\Auth\EmailPasswordAuthService;
use App\Services\Communication\CommunicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ChatAssistantWorkspaceUiTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $company = Company::create(['code' => 'WORKSPACE-UI', 'name' => 'Workspace fixture', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $company->id, 'code' => 'WORKSPACE-UI', 'name' => 'Selected site', 'status' => 'active']);
        $employee = Employee::create(['company_id' => $company->id, 'site_id' => $this->site->id,
            'name' => 'Synthetic manager', 'employment_status' => 'active']);
        $this->owner = User::factory()->create(['employee_id' => $employee->id, 'access_role' => 'site_manager',
            'access_scope' => 'site', 'account_status' => 'active', 'allowed_company_id' => $company->id, 'allowed_site_id' => $this->site->id]);
        $this->owner->companies()->attach($company);
    }

    public function test_personal_chat_contains_the_existing_reviewed_workspace_in_the_selected_scope(): void
    {
        $other = Company::create(['code' => 'WORKSPACE-OTHER', 'name' => 'Unrelated company', 'status' => 'active']);
        Site::create(['company_id' => $other->id, 'code' => 'WORKSPACE-OTHER', 'name' => 'Hidden site', 'status' => 'active']);
        $response = $this->actingAsPersonalAppUser($this->owner)->get(route('communication.assistant.site', $this->site));
        $response->assertOk()->assertSee('id="assistant-workspace-open"', false)
            ->assertSee('id="assistant-workspace-dialog"', false)->assertSee('id="assistant-workspace"', false)
            ->assertSee('id="assistant-approve"', false)->assertSee('data-action="suggest"', false)
            ->assertSee(route('attendance-app.docs'), false)
            ->assertViewHas('workspaceReady', true);
        $workspace = $response->viewData('workspace');
        $this->assertSame($this->owner->id, $workspace['actor_id']);
        $this->assertSame($this->site->id, $workspace['default_site_id']);
        $this->assertSame($this->site->company_id, $workspace['default_company_id']);
        $this->assertSame([$this->site->id], array_column($workspace['sites'], 'id'));
        $this->assertSame([$this->site->company_id], array_column($workspace['companies'], 'id'));
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        // Unified AI deliberately hides all .chat-room-header-actions. The entry
        // must be in the visible navigation, never within that hidden ancestor.
        $this->assertSame(1, $xpath->query('//nav[contains(concat(" ", normalize-space(@class), " "), " chat-work-bar ")]//button[@id="assistant-workspace-open"]')->length);
        $this->assertSame(0, $xpath->query('//button[@id="assistant-workspace-open"]/ancestor::*[contains(concat(" ", normalize-space(@class), " "), " chat-room-header-actions ")]')->length);
        $this->assertDatabaseCount('assistant_proposals', 0);
        Http::assertNothingSent();
    }

    public function test_shared_rooms_never_load_private_report_or_draft_controls(): void
    {
        $room = CommunicationRoom::create(['company_id' => $this->site->company_id,
            'type' => CommunicationRoom::TYPE_GROUP, 'name' => 'Shared fixture', 'status' => 'active']);
        app(CommunicationService::class)->addMember($room, $this->owner, 'owner');
        $this->actingAsPersonalAppUser($this->owner)->get(route('communication.show', $room))->assertOk()
            ->assertDontSee('id="assistant-workspace-open"', false)->assertDontSee('id="assistant-workspace-dialog"', false)
            ->assertViewHas('workspaceReady', false)->assertViewHas('workspace', []);
        Http::assertNothingSent();
    }

    public function test_workspace_api_still_requires_current_strong_login_and_respects_disabled_writes(): void
    {
        config(['ai_assistant.mutations_enabled' => false]);
        $this->actingAsPersonalAppUser($this->owner)->getJson('/ask-api/workspace/status')->assertOk()
            ->assertJsonPath('mutations_enabled', false)->assertJsonPath('suggestions_enabled', false);
        $this->postJson('/ask-api/workspace/proposals', ['operation' => 'ops.todo.create',
            'site_id' => $this->site->id, 'payload' => ['title' => 'Unapproved draft']])->assertForbidden();
        $this->withSession([EmailPasswordAuthService::STRONG_AUTH_SESSION => null])->getJson('/ask-api/workspace/status')->assertForbidden();
        $this->assertDatabaseCount('assistant_proposals', 0);
        Http::assertNothingSent();
    }

    public function test_another_account_cannot_open_the_owners_workspace_or_reuse_its_room(): void
    {
        $this->actingAsPersonalAppUser($this->owner)->get(route('communication.assistant'))->assertOk();
        $room = CommunicationRoom::where('type', CommunicationRoom::TYPE_ASSISTANT)->where('created_by_id', $this->owner->id)->firstOrFail();
        $other = User::factory()->create(['employee_id' => $this->owner->employee_id, 'access_role' => 'admin',
            'account_status' => 'active', 'access_scope' => 'site', 'allowed_company_id' => $this->site->company_id, 'allowed_site_id' => $this->site->id]);
        $this->actingAsPersonalAppUser($other)->get(route('communication.show', $room))->assertForbidden();
        Http::assertNothingSent();
    }
}
