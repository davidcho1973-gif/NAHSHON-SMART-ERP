<?php

namespace Tests\Feature;

use App\Models\CommunicationMessage;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\Employee;
use App\Models\IntelligentDocument;
use App\Models\Site;
use App\Models\User;
use App\Services\Admin\CommunicationAdminService;
use App\Services\Communication\ChatKnowledgeTools;
use App\Services\Communication\CommunicationService;
use App\Services\Communication\MessageSearch;
use App\Services\Documents\DocumentScope;
use App\Support\JobAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class SiteWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function fixtures(): array
    {
        Http::preventStrayRequests();
        $company = Company::create(['code' => 'WS', 'name' => 'Workspace company', 'status' => 'active']);
        $a = Site::create(['company_id' => $company->id, 'code' => 'WS-A', 'name' => 'Alpha site', 'status' => 'active']);
        $b = Site::create(['company_id' => $company->id, 'code' => 'WS-B', 'name' => 'Bravo secret site', 'status' => 'active']);
        $employee = Employee::create(['company_id' => $company->id, 'site_id' => $a->id, 'name' => 'Site manager', 'employment_status' => 'active']);
        $user = User::factory()->create(['employee_id' => $employee->id, 'access_role' => 'site_manager', 'access_scope' => 'site', 'account_status' => 'active', 'allowed_company_id' => $company->id, 'allowed_site_id' => $a->id]);
        $hq = User::factory()->create(['access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active', 'allowed_company_id' => $company->id]);
        $rooms = collect([$a, $b])->map(fn ($s) => CommunicationRoom::create(['type' => 'topic', 'name' => $s->code.' room', 'company_id' => $company->id, 'site_id' => $s->id, 'status' => 'active', 'created_by_id' => $hq->id]));
        foreach ($rooms as $room) {
            app(CommunicationService::class)->addMember($room, $hq, 'owner');
            // Simulate old membership that must not grant a foreign site.
            app(CommunicationService::class)->addMember($room, $user);
            CommunicationMessage::create(['communication_room_id' => $room->id, 'company_id' => $company->id, 'sender_user_id' => $hq->id, 'body' => 'workspace needle '.$room->name, 'kind' => 'message', 'status' => 'active']);
        }

        return [$company, $a, $b, $user, $hq, $rooms[0], $rooms[1]];
    }

    private function document(Site $site, User $owner): IntelligentDocument
    {
        return IntelligentDocument::create(['uuid' => (string) Str::uuid(), 'company_id' => $site->company_id, 'site_id' => $site->id,
            'uploaded_by' => $owner->id, 'owner_user_id' => $owner->id, 'source' => 'dropzone', 'access_level' => 'company',
            'disk' => 'local', 'file_path' => 'fixture.pdf', 'original_file_name' => $site->code.'.pdf', 'stored_file_name' => 'fixture.pdf',
            'mime_type' => 'application/pdf', 'extension' => 'pdf', 'file_size' => 10, 'sha256' => hash('sha256', $site->code),
            'title' => $site->code.' evidence', 'document_type' => 'specification', 'confidentiality' => 'internal', 'status' => 'received', 'ai_status' => 'ready',
            'extracted_text' => $site->code.' evidence source']);
    }

    public function test_old_membership_cannot_expose_other_site_list_search_stream_or_file(): void
    {
        [, $a, $b, $user, , $roomA, $roomB] = $this->fixtures();
        $file = CommunicationMessageFile::create(['communication_message_id' => $roomB->messages()->first()->id, 'disk' => 'local', 'path' => 'secret.pdf', 'original_name' => 'bravo-secret.pdf', 'file_size' => 10, 'kind' => 'document']);
        Storage::fake('local');
        Storage::disk('local')->put('secret.pdf', 'preserved');
        $this->actingAsPersonalAppUser($user);
        $this->get(route('site-workspaces.index'))->assertRedirect(route('communication.index'));
        $this->get(route('site-workspaces.show', $b))->assertNotFound();
        $this->get(route('communication.index'))->assertOk()->assertSee($roomA->name)->assertDontSee($roomB->name);
        $this->get(route('communication.show', $roomB))->assertForbidden();
        $this->getJson(route('communication.stream', $roomB))->assertForbidden();
        $this->get(route('communication.file', ['room' => $roomB, 'file' => $file]))->assertForbidden();
        $results = app(MessageSearch::class)->search($user, 'workspace needle');
        $this->assertSame([$roomA->id], array_column($results, 'roomId'));
        $this->assertDatabaseHas('communication_room_members', ['communication_room_id' => $roomB->id, 'user_id' => $user->id]);
        Storage::disk('local')->assertExists('secret.pdf');
    }

    public function test_selected_site_filters_hq_list_and_search_without_changing_other_tabs(): void
    {
        [, $a, $b, , $hq, $roomA, $roomB] = $this->fixtures();
        $this->actingAsPersonalAppUser($hq);
        $this->get(route('communication.index', ['site_id' => $a->id]))->assertOk()->assertSee($roomA->name)->assertDontSee($roomB->name);
        $this->get(route('document-intelligence.index', ['site_id' => $a->id]))
            ->assertRedirect('/?view=document-hub&site='.$a->code);
        $this->get(route('communication.search', ['site_id' => $a->id, 'q' => 'workspace needle']))->assertOk()->assertSee($roomA->name)->assertDontSee($roomB->name);
        $this->get(route('communication.index', ['site_id' => $b->id]))->assertOk()->assertSee($roomB->name)->assertDontSee($roomA->name);
        $this->get(route('communication.index', ['site_id' => $a->id]))->assertOk()->assertSee($roomA->name)->assertDontSee($roomB->name);
    }

    public function test_site_ai_has_separate_history_and_scoped_documents_and_conversations(): void
    {
        [$company, $a, $b, , $hq, $roomA, $roomB] = $this->fixtures();
        $docA = $this->document($a, $hq);
        $docB = $this->document($b, $hq);
        $this->actingAsPersonalAppUser($hq);
        foreach ([$a, $b] as $site) {
            $this->get(route('communication.assistant.site', $site))->assertOk()->assertSee($site->code);
        }
        $ai = CommunicationRoom::where('type', 'assistant')->where('site_id', $a->id)->firstOrFail();
        $otherAi = CommunicationRoom::where('type', 'assistant')->where('site_id', $b->id)->firstOrFail();
        $this->assertNotSame($ai->id, $otherAi->id);
        $question = CommunicationMessage::create(['communication_room_id' => $ai->id, 'company_id' => $company->id, 'sender_user_id' => $hq->id, 'body' => 'find workspace needle', 'kind' => 'message', 'status' => 'active']);
        $tools = app(ChatKnowledgeTools::class);
        $this->assertTrue($tools->context($ai, $hq, $question)['accessible']);
        $docs = $tools->execute('document_search', ['query' => ''], $ai, $hq);
        $this->assertSame([$docA->id], array_column($docs['items'], 'id'));
        $messages = $tools->execute('conversation_search', ['query' => 'workspace needle'], $ai, $hq);
        $this->assertStringContainsString($roomA->name, json_encode($messages));
        $this->assertStringNotContainsString($roomB->name, json_encode($messages));
        $this->get(route('communication.show', $ai))->assertRedirect(route('communication.assistant.site', ['site' => $a, 'focus' => 0]));
        $this->assertDatabaseHas('intelligent_documents', ['id' => $docB->id, 'site_id' => $b->id]);
    }

    public function test_site_reassignment_revokes_documents_and_existing_personal_ai(): void
    {
        [, $a, $b, $user] = $this->fixtures();
        $doc = $this->document($a, $user);
        $this->actingAsPersonalAppUser($user)->get(route('communication.assistant.site', $a))->assertOk();
        $ai = CommunicationRoom::where('type', 'assistant')->firstOrFail();
        $user->update(['allowed_site_id' => $b->id]);
        $user->employee->update(['site_id' => $b->id]);
        $user->refresh();
        $this->assertFalse(app(CommunicationService::class)->canAccessRoom($user, $ai));
        $this->assertFalse(IntelligentDocument::visibleTo($user)->whereKey($doc->id)->exists());
        $this->actingAsPersonalAppUser($user)->get(route('communication.show', $ai))->assertForbidden();
        $this->assertDatabaseHas('intelligent_documents', ['id' => $doc->id, 'site_id' => $a->id]);
    }

    public function test_existing_room_cannot_be_relabelled_to_another_site(): void
    {
        [, $a, $b, , $hq, $room] = $this->fixtures();
        $this->actingAsPersonalAppUser($hq);
        $result = app(CommunicationAdminService::class)->saveRoom(['id' => $room->id, 'type' => 'topic', 'name' => $room->name, 'site_id' => $b->id]);
        $this->assertFalse($result['success']);
        $this->assertSame($a->id, $room->fresh()->site_id);
        $this->assertSame(1, $room->messages()->count());
    }

    public function test_job_assignment_supports_multiple_sites_without_granting_a_third(): void
    {
        [$company, $a, $b, $user, $hq] = $this->fixtures();
        $c = Site::create(['company_id' => $company->id, 'code' => 'WS-C', 'name' => 'Charlie restricted', 'status' => 'active']);
        $docB = $this->document($b, $hq);
        $docC = $this->document($c, $hq);
        $user->forceFill(JobAccess::grant(['jobRole' => 'engineering', 'companyId' => $company->id, 'scope' => 'site', 'siteIds' => [$a->id, $b->id]]))->save();
        $this->actingAsPersonalAppUser($user);
        $this->get(route('site-workspaces.index'))->assertRedirect(route('communication.index'));
        $this->get(route('site-workspaces.show', $c))->assertNotFound();
        $this->get(route('communication.assistant.site', $b))->assertOk();
        $this->get(route('communication.assistant.site', $c))->assertNotFound();
        $this->assertTrue(IntelligentDocument::visibleTo($user)->whereKey($docB->id)->exists());
        $this->assertFalse(IntelligentDocument::visibleTo($user)->whereKey($docC->id)->exists());
        $scope = app(DocumentScope::class)->normalize(['company_id' => $company->id, 'site_id' => $b->id], $user);
        $this->assertSame($b->id, $scope['site_id']);
    }
}
