<?php

namespace Tests\Feature;

use App\Models\AiJob;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\PurchaseRequest;
use App\Models\Site;
use App\Models\User;
use App\Models\WorkFollowup;
use App\Services\WorkFollowup\WorkFollowupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WorkFollowupCommandTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['work_followup.enabled' => true]);
        $company = Company::create(['code' => 'WFCMD', 'name' => 'Command test', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $company->id, 'code' => 'WFCMD', 'name' => 'Command site', 'status' => 'active']);
        $this->actor = User::factory()->create(['access_role' => 'super_admin', 'account_status' => 'active', 'access_scope' => 'all_sites']);
        Queue::fake();
    }

    private function room(bool $enabled, string $type = CommunicationRoom::TYPE_SITE_CHAT): CommunicationRoom
    {
        return CommunicationRoom::create(['company_id' => $this->site->company_id, 'site_id' => $this->site->id, 'name' => 'Command room', 'type' => $type, 'status' => 'active', 'created_by_id' => $this->actor->id,
            'payload' => ['work_followup_enabled' => $enabled, 'work_followup_enabled_by' => $this->actor->id, 'work_followup_started_at' => now()->toIso8601String()]]);
    }

    private function purchase(CommunicationRoom $room): PurchaseRequest
    {
        return PurchaseRequest::create(['company_id' => $this->site->company_id, 'site_id' => $this->site->id, 'communication_room_id' => $room->id, 'requested_by_id' => $this->actor->id,
            'request_key' => 'wf-cmd-'.$room->id, 'request_fingerprint' => hash('sha256', 'wf-cmd-'.$room->id), 'status' => 'submitted']);
    }

    public function test_existing_purchases_are_discovered_only_in_opted_in_public_rooms_idempotently(): void
    {
        $included = $this->purchase($this->room(true));
        $disabled = $this->purchase($this->room(false));
        $private = $this->purchase($this->room(true, CommunicationRoom::TYPE_GROUP));
        $this->artisan('work:follow-up')->assertSuccessful();
        $this->artisan('work:follow-up')->assertSuccessful();
        $this->assertDatabaseCount('work_followups', 1);
        $this->assertDatabaseHas('work_followups', ['source_type' => 'purchase_request', 'source_id' => (string) $included->id]);
        foreach ([$disabled, $private] as $request) {
            $this->assertDatabaseMissing('work_followups', ['source_type' => 'purchase_request', 'source_id' => (string) $request->id]);
        }
        $this->assertSame('submitted', $included->fresh()->status);
        $this->assertDatabaseCount('purchase_request_orders', 0);
        Queue::assertNothingPushed();
    }

    public function test_synthetic_overdue_work_is_never_ticked_by_command(): void
    {
        $sample = app(WorkFollowupService::class)->track($this->actor, ['site_id' => $this->site->id, 'source_type' => 'manual', 'source_id' => 'command-sample', 'title' => 'Synthetic only', 'is_sample' => true]);
        $sample->update(['next_check_at' => now()->subDays(3)]);
        $events = $sample->events()->count();
        $this->artisan('work:follow-up')->assertSuccessful();
        $this->assertSame(0, $sample->fresh()->reminder_count);
        $this->assertSame($events, $sample->events()->count());
        $this->assertDatabaseCount('communication_notifications', 0);
        $this->assertDatabaseCount('purchase_request_orders', 0);
        Queue::assertNothingPushed();
    }

    public function test_only_stalled_feature_jobs_are_failed_and_no_unrelated_queue_is_resumed(): void
    {
        $jobs = [];
        foreach ([['work_followup', 'queued'], ['work_followup_demo', 'running'], ['document_analysis', 'queued'], ['document_analysis', 'running'], ['work_followup', 'queued']] as $index => [$kind, $status]) {
            $jobs[] = AiJob::create(['user_id' => $this->actor->id, 'company_id' => $this->site->company_id, 'kind' => $kind, 'status' => $status, 'subject_type' => 'site', 'subject_id' => $this->site->id, 'label' => 'Synthetic command job', 'params' => ['site_id' => $this->site->id],
                'started_at' => $status === 'running' ? now()->subHour() : null]);
            $jobs[$index]->forceFill(['created_at' => $index === 4 ? now() : now()->subHours(2)])->save();
        }
        $this->artisan('work:follow-up')->assertSuccessful();
        $this->assertSame('failed', $jobs[0]->fresh()->status);
        $this->assertSame('failed', $jobs[1]->fresh()->status);
        $this->assertNotNull($jobs[0]->fresh()->finished_at);
        $this->assertSame('queued', $jobs[2]->fresh()->status);
        $this->assertSame('running', $jobs[3]->fresh()->status);
        $this->assertNull($jobs[2]->fresh()->finished_at);
        $this->assertSame('queued', $jobs[4]->fresh()->status);
        $this->assertSame(0, WorkFollowup::count());
        $this->assertDatabaseCount('purchase_request_orders', 0);
        Queue::assertNothingPushed();
    }
}
