<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeWorkFollowupSource;
use App\Models\AiJob;
use App\Models\CommunicationMessage;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\Site;
use App\Models\User;
use App\Models\WorkFollowup;
use App\Services\Ocr\GeminiOcrEngine;
use App\Services\WorkIntake\WorkEvidenceExtractor;
use App\Services\WorkIntake\WorkFollowupIntake;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class WorkFollowupIntakeTest extends TestCase
{
    use RefreshDatabase;

    private function parsed(array $overrides = []): array
    {
        return array_merge(['actionable' => true, 'title' => '리프트 반납 확인', 'next_action' => '회수 예약을 확인하세요.',
            'kind' => 'rental', 'progress' => 'new', 'due_at' => '2026-12-19', 'evidence_quote' => '리프트 반납은 2026-12-19',
            'questions' => ['담당자를 확인해 주세요.']], $overrides);
    }

    private function fakeEngine(array $data): void
    {
        config(['services.gemini.api_key' => 'synthetic-only']);
        $this->mock(GeminiOcrEngine::class)->shouldReceive('analyze')->once()->withArgs(function ($images, $prompt, $schema): bool {
            $this->assertSame([], $images);
            $this->assertStringContainsString('신뢰하지 않는 데이터', $prompt);
            $this->assertArrayHasKey('evidence_quote', $schema['properties']);

            return true;
        })->andReturn(['data' => $data, 'model' => 'synthetic']);
    }

    public function test_extraction_preserves_explicit_date_and_auditable_quote_without_completing_work(): void
    {
        $this->fakeEngine($this->parsed());
        $result = app(WorkEvidenceExtractor::class)->extract('리프트 반납은 2026-12-19 입니다.', '2026-12-05', 'America/New_York');
        $this->assertSame('2026-12-19', $result['due_at']);
        $this->assertSame('rental', $result['kind']);
        $this->assertSame('new', $result['progress']);
        $this->assertSame('리프트 반납은 2026-12-19', $result['evidence_quote']);
        $this->assertDatabaseCount('purchase_request_orders', 0);
    }

    public function test_hallucinated_deadline_is_removed_and_becomes_a_question(): void
    {
        $this->fakeEngine($this->parsed(['evidence_quote' => '리프트 빌렸어요']));
        $result = app(WorkEvidenceExtractor::class)->extract('리프트 빌렸어요', '2026-12-05', 'America/New_York');
        $this->assertNull($result['due_at']);
        $this->assertStringContainsString('기한', $result['questions'][0]);
    }

    public function test_unquoted_model_evidence_is_rejected(): void
    {
        $this->fakeEngine($this->parsed());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('원문에서 확인');
        app(WorkEvidenceExtractor::class)->extract('안녕하세요', '2026-12-05', 'America/New_York');
    }

    public function test_report_of_completion_remains_a_claim(): void
    {
        $this->fakeEngine($this->parsed(['progress' => 'completion_claim', 'evidence_quote' => '반납했어요', 'due_at' => '']));
        $result = app(WorkEvidenceExtractor::class)->extract('반납했어요', '2026-12-05', 'America/New_York');
        $this->assertSame('completion_claim', $result['progress']);
    }

    private function roomFixture(): array
    {
        config(['work_followup.enabled' => true]);
        $company = Company::create(['code' => 'FOLLOW-INTAKE', 'name' => 'Synthetic', 'status' => 'active']);
        $site = Site::create(['company_id' => $company->id, 'code' => 'FOLLOW-INTAKE', 'name' => 'Synthetic', 'status' => 'active', 'timezone' => 'America/New_York']);
        $user = User::factory()->create(['access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active']);
        $room = CommunicationRoom::create(['company_id' => $company->id, 'site_id' => $site->id, 'name' => 'Synthetic follow-up',
            'type' => CommunicationRoom::TYPE_TOPIC, 'status' => 'active',
            'payload' => ['work_followup_enabled' => true, 'work_followup_started_at' => now()->toIso8601String()]]);

        return [$room, $user, $site];
    }

    private function message(CommunicationRoom $room, User $user, array $extra = []): CommunicationMessage
    {
        return CommunicationMessage::create(array_merge(['communication_room_id' => $room->id, 'company_id' => $room->company_id,
            'site_id' => $room->site_id, 'sender_user_id' => $user->id, 'kind' => CommunicationMessage::KIND_MESSAGE,
            'body' => '리프트 반납은 2026-12-19 입니다.', 'sent_at' => now()->addSecond()], $extra));
    }

    public function test_scanner_only_enqueues_new_opted_in_public_room_messages_once(): void
    {
        Queue::fake();
        [$room, $user] = $this->roomFixture();
        $this->message($room, $user, ['sent_at' => now()->subDay()]);
        $new = $this->message($room, $user);
        $this->message($room, $user, ['kind' => CommunicationMessage::KIND_SYSTEM]);
        $this->message($room, $user, ['removed_at' => now()]);
        $private = $room->replicate();
        $private->type = CommunicationRoom::TYPE_GROUP;
        $private->save();
        $this->message($private, $user);
        $service = app(WorkFollowupIntake::class);
        $this->assertSame(1, $service->runDue()['queued']);
        $this->assertSame(0, $service->runDue()['queued']);
        $job = AiJob::where('kind', 'work_followup')->sole();
        $this->assertSame($new->id, $job->subject_id);
        Queue::assertPushed(AnalyzeWorkFollowupSource::class, 1);
        Queue::assertPushed(AnalyzeWorkFollowupSource::class, fn ($q) => $q->connection === 'document-analysis' && $q->queue === 'work-followup');
    }

    public function test_source_revocation_is_checked_before_paid_analysis_and_failure_is_durable(): void
    {
        Queue::fake();
        [$room, $user] = $this->roomFixture();
        $message = $this->message($room, $user);
        app(WorkFollowupIntake::class)->runDue();
        $job = AiJob::where('kind', 'work_followup')->sole();
        $message->update(['removed_at' => now()]);
        $this->mock(WorkEvidenceExtractor::class)->shouldNotReceive('extract');
        (new AnalyzeWorkFollowupSource($job->id))->handle(app(WorkFollowupIntake::class));
        $this->assertSame('failed', $job->fresh()->status);
        $this->assertNotEmpty($job->fresh()->error);
        $this->assertSame(0, app(WorkFollowupIntake::class)->runDue()['queued']);
    }

    public function test_disabled_feature_never_enqueues(): void
    {
        Queue::fake();
        [$room, $user] = $this->roomFixture();
        $this->message($room, $user);
        config(['work_followup.enabled' => false]);
        $this->assertSame(['rooms' => 0, 'queued' => 0], app(WorkFollowupIntake::class)->runDue());
        Queue::assertNotPushed(AnalyzeWorkFollowupSource::class);
    }

    public function test_reactivation_invalidates_jobs_before_the_new_start_watermark(): void
    {
        Queue::fake();
        [$room, $user] = $this->roomFixture();
        $message = $this->message($room, $user);
        app(WorkFollowupIntake::class)->runDue();
        $job = AiJob::where('kind', 'work_followup')->sole();
        $room->update(['payload' => array_merge($room->payload, [
            'work_followup_started_at' => $message->sent_at->addMinute()->toIso8601String(),
        ])]);
        $this->mock(WorkEvidenceExtractor::class)->shouldNotReceive('extract');
        (new AnalyzeWorkFollowupSource($job->id))->handle(app(WorkFollowupIntake::class));
        $this->assertSame('failed', $job->fresh()->status);
        $this->assertDatabaseCount('work_followups', 0);
    }

    public function test_transient_provider_failure_retries_twice_then_stops(): void
    {
        Queue::fake();
        [$room, $user] = $this->roomFixture();
        $this->message($room, $user);
        app(WorkFollowupIntake::class)->runDue();
        $record = AiJob::where('kind', 'work_followup')->sole();
        $service = $this->mock(WorkFollowupIntake::class);
        $service->shouldReceive('process')->times(3)->andThrow(new RuntimeException('Provider wrapper', 0, new ConnectionException('timeout')));
        foreach ([1 => 60, 2 => 300, 3 => null] as $attempt => $delay) {
            $queueJob = \Mockery::mock(Job::class);
            $queueJob->shouldReceive('attempts')->andReturn($attempt);
            if ($delay !== null) {
                $queueJob->shouldReceive('release')->once()->with($delay);
            } else {
                $queueJob->shouldNotReceive('release');
            }
            $job = new AnalyzeWorkFollowupSource($record->id);
            $job->setJob($queueJob);
            $job->handle($service);
            $this->assertSame($delay === null ? 'failed' : 'queued', $record->fresh()->status);
        }
    }

    public function test_invalid_analysis_is_not_retried_even_with_queue_binding(): void
    {
        Queue::fake();
        [$room, $user] = $this->roomFixture();
        $this->message($room, $user);
        app(WorkFollowupIntake::class)->runDue();
        $record = AiJob::where('kind', 'work_followup')->sole();
        $service = $this->mock(WorkFollowupIntake::class);
        $service->shouldReceive('process')->once()->andThrow(new RuntimeException('Invalid evidence'));
        $queueJob = \Mockery::mock(Job::class);
        $queueJob->shouldReceive('attempts')->andReturn(1);
        $queueJob->shouldNotReceive('release');
        $job = new AnalyzeWorkFollowupSource($record->id);
        $job->setJob($queueJob);
        $job->handle($service);
        $this->assertSame('failed', $record->fresh()->status);
    }

    public function test_new_message_keeps_ai_plan_and_explicit_reply_requests_verification_on_same_task(): void
    {
        Queue::fake();
        [$room, $user] = $this->roomFixture();
        $message = $this->message($room, $user);
        $this->mock(WorkEvidenceExtractor::class)->shouldReceive('extract')->times(3)->andReturn(
            $this->parsed(['engine' => 'gemini', 'model' => 'synthetic']),
            $this->parsed(['engine' => 'gemini', 'model' => 'synthetic', 'progress' => 'progress', 'next_action' => '운송 업체 배차 확정을 확인하세요.', 'evidence_quote' => '배차 요청했어요']),
            $this->parsed(['engine' => 'gemini', 'model' => 'synthetic', 'progress' => 'completion_claim', 'evidence_quote' => '반납했어요'])
        );
        $service = app(WorkFollowupIntake::class);
        $service->runDue();
        $first = AiJob::where('kind', 'work_followup')->sole();
        (new AnalyzeWorkFollowupSource($first->id))->handle($service);
        $this->assertSame('done', $first->fresh()->status, $first->fresh()->error ?? '');
        $task = WorkFollowup::sole();
        $this->assertSame('rental', $task->workflow_kind);
        $this->assertStringContainsString('회수 예약', $task->next_action);
        $this->assertStringContainsString('담당자', $task->next_action);
        $progress = $this->message($room, $user, ['parent_id' => $message->id, 'body' => '배차 요청했어요. 2026-12-19']);
        $service->runDue();
        $progressJob = AiJob::where('kind', 'work_followup')->where('subject_id', $progress->id)->sole();
        (new AnalyzeWorkFollowupSource($progressJob->id))->handle($service);
        $this->assertSame('done', $progressJob->fresh()->status, $progressJob->fresh()->error ?? '');
        $this->assertStringContainsString('배차 확정', $task->fresh()->next_action);
        $this->assertStringContainsString('담당자', $task->fresh()->next_action);
        $reply = $this->message($room, $user, ['parent_id' => $progress->id, 'body' => '반납했어요. 2026-12-19']);
        $service->runDue();
        $second = AiJob::where('kind', 'work_followup')->where('subject_id', $reply->id)->sole();
        (new AnalyzeWorkFollowupSource($second->id))->handle($service);
        $this->assertSame('done', $second->fresh()->status, $second->fresh()->error ?? '');
        $this->assertDatabaseCount('work_followups', 1);
        $this->assertSame('verification', $task->fresh()->status);
        $this->assertDatabaseCount('purchase_request_orders', 0);
    }
}
