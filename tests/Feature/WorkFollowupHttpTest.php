<?php

namespace Tests\Feature;

use App\Jobs\RunWorkFollowupDemo;
use App\Models\AiJob;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\PurchaseRequest;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tests\TestCase;

class WorkFollowupHttpTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $company = Company::create(['code' => 'WFHTTP', 'name' => 'HTTP test', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $company->id, 'code' => 'WFHTTP', 'name' => 'HTTP site', 'status' => 'active']);
        $this->actor = User::factory()->create(['access_role' => 'site_manager', 'account_status' => 'active', 'access_scope' => 'site', 'allowed_site_id' => $this->site->id]);
    }

    public function test_verified_login_and_site_scope_are_required(): void
    {
        $this->actingAs($this->actor)->getJson('/work-followups?site_id='.$this->site->id)->assertForbidden();
        $this->actingAsPersonalAppUser($this->actor);
        $this->getJson('/work-followups?site_id='.$this->site->id)->assertOk()->assertJsonPath('site_id', $this->site->id);
        $other = Site::create(['code' => 'WFHTTP2', 'name' => 'Other', 'status' => 'active']);
        $this->getJson('/work-followups?site_id='.$other->id)->assertForbidden();
        $this->postJson('/work-followups/demo', ['site_id' => $other->id])->assertForbidden();
        $this->assertDatabaseCount('ai_task_jobs', 0);
    }

    public function test_manual_requests_get_distinct_uuid_sources_and_confirmation_requires_evidence(): void
    {
        $this->actingAsPersonalAppUser($this->actor);
        $payload = ['site_id' => $this->site->id, 'source_type' => 'manual', 'title' => '회수 업체 확인'];
        $first = $this->postJson('/work-followups', $payload)->assertCreated()->json('row');
        $second = $this->postJson('/work-followups', $payload)->assertCreated()->json('row');
        $this->assertTrue(Str::isUuid($first['source_id']));
        $this->assertNotSame($first['source_id'], $second['source_id']);
        $url = '/work-followups/'.$first['id'].'/observations';
        $this->postJson($url, ['key' => (string) Str::uuid(), 'kind' => 'completion_claim', 'text' => '완료했습니다'])->assertOk()->assertJsonPath('row.status', 'verification');
        $this->postJson($url, ['key' => (string) Str::uuid(), 'kind' => 'confirm_completion', 'text' => '확인했습니다'])->assertUnprocessable();
        $this->postJson($url, ['key' => (string) Str::uuid(), 'kind' => 'confirm_completion', 'text' => '업체 확인 기록을 대조했습니다', 'evidence_ref' => 'human-confirmation:회수 확인서 TEST-123'])->assertOk()->assertJsonPath('row.status', 'completed');
        $this->assertDatabaseCount('purchase_request_orders', 0);
    }

    public function test_numeric_purchase_source_is_preserved_without_creating_an_order(): void
    {
        $this->actor->forceFill(['purchase_request_enabled' => true])->save();
        $this->actingAsPersonalAppUser($this->actor);
        $purchase = PurchaseRequest::create(['company_id' => $this->site->company_id, 'site_id' => $this->site->id, 'requested_by_id' => $this->actor->id, 'request_key' => 'wf-http-purchase', 'request_fingerprint' => str_repeat('b', 64), 'status' => 'submitted']);
        $this->postJson('/work-followups', ['site_id' => $this->site->id, 'source_type' => 'purchase_request', 'source_id' => $purchase->id, 'title' => '구매 진행 확인'])->assertCreated()->assertJsonPath('row.source_id', (string) $purchase->id);
        $this->assertSame('submitted', $purchase->fresh()->status);
        $this->assertDatabaseCount('purchase_request_orders', 0);
    }

    public function test_demo_is_durable_reused_and_private(): void
    {
        $this->actingAsPersonalAppUser($this->actor);
        $id = $this->postJson('/work-followups/demo', ['site_id' => $this->site->id])->assertStatus(202)->json('job_id');
        $this->postJson('/work-followups/demo', ['site_id' => $this->site->id])->assertStatus(202)->assertJsonPath('job_id', $id);
        Bus::assertDispatched(RunWorkFollowupDemo::class, 1);
        $this->getJson('/work-followups/demo/'.$id)->assertOk()->assertJsonPath('status', 'queued')->assertJsonMissingPath('params');
        $this->assertDatabaseCount('work_followups', 0);
        $this->actingAsPersonalAppUser(User::factory()->create(['access_role' => 'super_admin', 'account_status' => 'active']));
        $this->getJson('/work-followups/demo/'.$id)->assertNotFound();
        $this->assertSame($this->actor->id, AiJob::findOrFail($id)->user_id);
    }

    public function test_room_activation_requires_manager_and_preserves_start_boundary(): void
    {
        $room = CommunicationRoom::create(['company_id' => $this->site->company_id, 'site_id' => $this->site->id, 'type' => CommunicationRoom::TYPE_SITE_CHAT, 'name' => 'HTTP room', 'created_by_id' => $this->actor->id]);
        $this->actingAsPersonalAppUser($this->actor);
        $url = '/work-followups/rooms/'.$room->id;
        $this->postJson($url, ['enabled' => true])->assertOk();
        $started = $room->fresh()->payload['work_followup_started_at'];
        $this->travel(1)->hours();
        $this->postJson($url, ['enabled' => true])->assertOk();
        $this->assertSame($started, $room->fresh()->payload['work_followup_started_at']);
        $peer = User::factory()->create(['access_role' => 'site_manager', 'account_status' => 'active', 'access_scope' => 'site', 'allowed_site_id' => $this->site->id]);
        $this->actingAsPersonalAppUser($peer);
        $this->postJson($url, ['enabled' => false])->assertForbidden();
        $this->assertTrue($room->fresh()->payload['work_followup_enabled']);
    }
}
