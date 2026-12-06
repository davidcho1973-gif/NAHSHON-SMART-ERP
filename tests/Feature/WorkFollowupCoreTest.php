<?php

namespace Tests\Feature;

use App\Models\CommunicationMessage;
use App\Models\CommunicationNotification;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\Equipment;
use App\Models\EquipmentRental;
use App\Models\PurchaseRequest;
use App\Models\Site;
use App\Models\User;
use App\Models\WorkFollowup;
use App\Services\WorkFollowup\WorkFollowupService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class WorkFollowupCoreTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Site $site;

    private WorkFollowupService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $company = Company::create(['code' => 'WF', 'name' => 'Work test', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $company->id, 'code' => 'WF', 'name' => 'Work test', 'status' => 'active', 'timezone' => 'America/New_York']);
        $this->actor = User::factory()->create(['access_role' => 'super_admin', 'account_status' => 'active', 'access_scope' => 'all_sites']);
        $this->service = app(WorkFollowupService::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-07T09:00:00-05:00'));
    }

    private function sample(array $extra = []): WorkFollowup
    {
        return $this->service->track($this->actor, $extra + ['site_id' => $this->site->id, 'source_type' => 'manual', 'source_id' => 'sample-1', 'title' => 'Synthetic follow-up', 'is_sample' => true]);
    }

    public function test_no_response_escalates_then_claim_requires_evidence_and_terminal_stops(): void
    {
        $row = $this->sample();
        $this->assertSame($row->id, $this->sample()->id);
        $this->assertDatabaseCount('work_followups', 1);
        $at = CarbonImmutable::now()->addHours(4);
        $row = $this->service->tick($row, $at);
        $this->assertSame(1, $row->reminder_count);
        $this->assertSame(1, $this->service->tick($row, $at)->reminder_count);
        $row = $this->service->tick($row, $at->addDay());
        $this->assertSame('attention', $row->status);
        $this->assertSame(1, $row->escalation_level);
        $row = $this->service->observe($this->actor, $row->id, ['key' => 'claim', 'kind' => 'completion_claim', 'text' => '샀습니다']);
        $this->assertSame('verification', $row->status);
        $this->assertNull($row->completed_at);
        $row = $this->service->observe($this->actor, $row->id, ['key' => 'due', 'kind' => 'due_changed', 'text' => '기한 정정', 'due_at' => '2026-12-10']);
        $this->assertSame('verification', $row->status);
        $this->assertSame('2026-12-11T04:59:59+00:00', $row->due_at->utc()->format('Y-m-d\TH:i:sP'));
        $row = $this->service->observe($this->actor, $row->id, ['key' => 'confirm', 'kind' => 'confirm_completion', 'text' => '수량과 규격을 대조함', 'evidence_ref' => 'human-confirmation:입고 수량과 규격 확인']);
        $this->assertSame('completed', $row->status);
        $this->assertNull($row->next_check_at);
        $events = $row->events()->count();
        $this->service->tick($row, $at->addDays(8));
        $this->assertSame($events, $row->events()->count());
        $this->assertDatabaseCount('communication_notifications', 0);
        $this->assertDatabaseCount('purchase_request_orders', 0);
    }

    public function test_samples_are_never_processed_by_real_scheduler(): void
    {
        $row = $this->sample();
        $row->update(['next_check_at' => now()->subDay()]);
        $this->assertSame(['checked' => 0, 'failed' => 0], $this->service->runDue());
        $this->assertSame(0, $row->fresh()->reminder_count);
    }

    public function test_rental_deadline_triggers_preparation_and_overdue_escalation(): void
    {
        $row = $this->sample(['workflow_kind' => 'rental', 'due_at' => '2026-12-09']);
        $row = $this->service->tick($row, CarbonImmutable::now()->addHours(4));
        $this->assertSame('return_preparation', $row->stage);
        $row = $this->service->tick($row, CarbonImmutable::now()->addDays(3));
        $this->assertSame('return_overdue', $row->stage);
        $this->assertSame('attention', $row->status);
    }

    public function test_purchase_adapter_keeps_ledger_authoritative_and_notifies_eligible_buyers_once(): void
    {
        $purchase = PurchaseRequest::create(['company_id' => $this->site->company_id, 'site_id' => $this->site->id, 'requested_by_id' => $this->actor->id, 'request_key' => 'wf-purchase', 'request_fingerprint' => str_repeat('a', 64), 'status' => 'submitted', 'need_by' => '2026-12-09']);
        $buyer = User::factory()->create(['access_role' => 'admin', 'account_status' => 'active', 'access_scope' => 'site', 'allowed_company_id' => $this->site->company_id, 'allowed_site_id' => $this->site->id, 'purchase_buy_enabled' => true]);
        $row = $this->service->track($this->actor, ['site_id' => $this->site->id, 'source_type' => 'purchase_request', 'source_id' => (string) $purchase->id, 'title' => 'Purchase']);
        $this->assertSame('awaiting_response', $row->stage);
        $at = CarbonImmutable::now()->addHours(4);
        $this->service->tick($row, $at);
        $this->assertDatabaseHas('communication_notifications', ['user_id' => $buyer->id, 'type' => 'work_followup']);
        $count = CommunicationNotification::count();
        $this->service->tick($row, $at);
        $this->assertSame($count, CommunicationNotification::count());
        $this->service->observe($this->actor, $row->id, ['key' => 'purchase-claim', 'kind' => 'completion_claim', 'text' => '구매했어요']);
        $this->assertSame('submitted', $purchase->fresh()->status);
        $this->assertDatabaseCount('purchase_request_orders', 0);
        $purchase->update(['status' => 'cancelled']);
        $row = $this->service->syncSource($row);
        $this->assertSame('cancelled', $row->status);
        $this->assertNull($row->next_check_at);
    }

    public function test_assignment_return_does_not_imply_vendor_rental_finished(): void
    {
        $equipment = Equipment::create(['equipment_code' => 'WF-EQ', 'equipment_type' => 'Lift', 'model' => 'Synthetic lift', 'company_id' => $this->site->company_id, 'site_id' => $this->site->id, 'status' => '사용중', 'rent_end' => '2026-12-09']);
        $rental = EquipmentRental::create(['equipment_id' => $equipment->id, 'company_id' => $this->site->company_id, 'site_id' => $this->site->id, 'rented_at' => now(), 'status' => 'active']);
        $row = $this->service->track($this->actor, ['site_id' => $this->site->id, 'source_type' => 'equipment_rental', 'source_id' => (string) $rental->id, 'title' => 'Lift return']);
        $rental->update(['status' => 'returned', 'returned_at' => now()]);
        $row = $this->service->syncSource($row);
        $this->assertSame('verification', $row->status);
        $this->assertSame('rental_return_verification', $row->stage);
        $this->assertNull($row->completed_at);
        $row = $this->service->observe($this->actor, $row->id, ['key' => 'off-rent', 'kind' => 'confirm_completion', 'text' => '업체 회수와 임대 종료 확인', 'evidence_ref' => 'human-confirmation:회수 확인서 확인']);
        $this->assertSame('completed', $row->status);
    }

    public function test_revoked_access_stops_notifications_and_cross_site_reads_are_denied(): void
    {
        $actor = User::factory()->create(['access_role' => 'site_manager', 'account_status' => 'active', 'access_scope' => 'site', 'allowed_company_id' => $this->site->company_id, 'allowed_site_id' => $this->site->id]);
        $row = $this->service->track($actor, ['site_id' => $this->site->id, 'source_type' => 'manual', 'source_id' => 'private', 'title' => 'private']);
        $actor->update(['account_status' => 'suspended']);
        $row = $this->service->tick($row, CarbonImmutable::now()->addDay());
        $this->assertSame('blocked', $row->status);
        $this->assertDatabaseCount('communication_notifications', 0);
        $this->expectException(HttpException::class);
        $this->service->visible($actor->fresh(), $row->id);
    }

    public function test_completion_without_evidence_is_rejected(): void
    {
        $row = $this->sample();
        $this->expectException(HttpException::class);
        $this->service->observe($this->actor, $row->id, ['key' => 'bad-complete', 'kind' => 'confirm_completion', 'text' => '완료']);
    }

    public function test_near_and_overdue_deadlines_do_not_wait_four_hours(): void
    {
        $at = CarbonImmutable::now();
        $row = $this->service->track($this->actor, ['site_id' => $this->site->id, 'source_type' => 'manual', 'source_id' => 'soon', 'title' => 'Soon', 'is_sample' => true, 'due_at' => $at->addHour()->toIso8601String()]);
        $this->assertTrue($row->next_check_at->equalTo($at->addHour()));
        $row = $this->service->observe($this->actor, $row->id, ['key' => str_repeat('x', 150), 'kind' => 'due_changed', 'text' => '기한 변경', 'due_at' => $at->subHour()->toIso8601String()]);
        $this->assertTrue($row->next_check_at->equalTo($at));
        $count = $row->events()->count();
        $this->service->observe($this->actor, $row->id, ['key' => str_repeat('x', 150), 'kind' => 'progress', 'text' => 'Duplicate']);
        $this->assertSame($count, $row->events()->count());
        $row = $this->service->tick($row, $at, false);
        $this->assertTrue($row->next_check_at->equalTo($at->addDay()));
    }

    public function test_cross_room_private_evidence_cannot_be_copied_to_shared_task(): void
    {
        $rooms = [];
        foreach ([CommunicationRoom::TYPE_TOPIC, CommunicationRoom::TYPE_GROUP] as $type) {
            $room = CommunicationRoom::create(['company_id' => $this->site->company_id, 'site_id' => $this->site->id, 'name' => $type, 'type' => $type, 'status' => 'active']);
            $room->members()->create(['user_id' => $this->actor->id, 'role' => 'member', 'status' => 'active', 'joined_at' => now()]);
            $rooms[] = CommunicationMessage::create(['communication_room_id' => $room->id, 'company_id' => $this->site->company_id, 'site_id' => $this->site->id, 'sender_user_id' => $this->actor->id, 'kind' => 'message', 'body' => 'Source', 'sent_at' => now()]);
        }
        $row = $this->service->track($this->actor, ['site_id' => $this->site->id, 'source_type' => 'chat', 'source_id' => (string) $rooms[0]->id, 'title' => 'Shared work']);
        try {
            $this->service->observe($this->actor, $row->id, ['key' => 'private-proof', 'kind' => 'evidence', 'text' => 'Private content', 'evidence_ref' => 'chat-message:'.$rooms[1]->id]);
            $this->fail('Cross-room evidence must be rejected.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
        $this->assertSame(1, $row->events()->count());
        $this->service->observe($this->actor, $row->id, ['key' => 'same-room', 'kind' => 'evidence', 'text' => 'Shared content', 'evidence_ref' => 'chat-message:'.$rooms[0]->id]);
        $this->assertSame(2, $row->events()->count());
    }

    public function test_clearing_canonical_rental_deadline_clears_followup_deadline(): void
    {
        $equipment = Equipment::create(['equipment_code' => 'WF-CLEAR', 'equipment_type' => 'Lift', 'model' => 'Synthetic lift', 'company_id' => $this->site->company_id, 'site_id' => $this->site->id, 'status' => '사용중', 'rent_end' => '2026-12-09']);
        $rental = EquipmentRental::create(['equipment_id' => $equipment->id, 'company_id' => $this->site->company_id, 'site_id' => $this->site->id, 'rented_at' => now(), 'status' => 'active']);
        $row = $this->service->track($this->actor, ['site_id' => $this->site->id, 'source_type' => 'equipment_rental', 'source_id' => (string) $rental->id, 'title' => 'Lift return']);
        $this->assertNotNull($row->due_at);
        $equipment->update(['rent_end' => null]);
        $this->assertNull($this->service->syncSource($row)->due_at);
    }

    public function test_internal_progress_plan_is_visible_but_cannot_override_completion_verification(): void
    {
        $row = $this->sample();
        $action = '업체에 배송 예정일을 확인하고 현장 반입 담당자를 지정하세요.';
        $row = $this->service->observe($this->actor, $row->id, ['key' => 'plan', 'kind' => 'progress', 'text' => '업체 연락 필요', 'recommended_action' => $action]);
        $this->assertSame($action, $row->next_action);
        $row = $this->service->observe($this->actor, $row->id, ['key' => 'claim-plan', 'kind' => 'completion_claim', 'text' => '완료 주장', 'recommended_action' => '종료하세요']);
        $this->assertSame('verification', $row->status);
        $this->assertNotSame('종료하세요', $row->next_action);
        $row = $this->service->observe($this->actor, $row->id, ['key' => 'late-plan', 'kind' => 'progress', 'text' => '추가 진행 보고', 'recommended_action' => '종료하세요']);
        $this->assertSame('verification', $row->status);
        $this->assertNotSame('종료하세요', $row->next_action);
    }
}
