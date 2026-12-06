<?php

namespace Tests\Feature;

use App\Jobs\RunWorkFollowupDemo;
use App\Models\AiJob;
use App\Models\Company;
use App\Models\Site;
use App\Models\User;
use App\Models\WorkFollowup;
use App\Services\WorkFollowup\WorkFollowupService;
use App\Services\WorkIntake\WorkEvidenceExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class WorkFollowupDemoTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $company = Company::create(['code' => 'DEMO', 'name' => 'Synthetic', 'status' => 'active']);
        $site = Site::create(['company_id' => $company->id, 'code' => 'DEMO', 'name' => 'Synthetic', 'status' => 'active', 'timezone' => 'America/New_York']);
        $actor = User::factory()->create(['access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active']);
        $job = AiJob::create(['user_id' => $actor->id, 'company_id' => $company->id, 'kind' => 'work_followup_demo',
            'subject_type' => 'site', 'subject_id' => $site->id, 'status' => 'queued', 'params' => ['site_id' => $site->id]]);

        return [$actor, $site, $job];
    }

    private function mockSuccess(): void
    {
        $this->mock(WorkEvidenceExtractor::class)->shouldReceive('extract')->twice()->andReturnUsing(function ($text, $date, $timezone): array {
            preg_match('/\d{4}-\d{2}-\d{2}/', $text, $match);
            $this->assertSame('America/New_York', $timezone);

            return ['actionable' => true, 'kind' => str_contains($text, '리프트') ? 'rental' : 'purchase',
                'due_at' => $match[0], 'title' => '샘플 업무', 'next_action' => '담당자와 증거 확인',
                'evidence_quote' => $text, 'progress' => 'new', 'questions' => [], 'engine' => 'gemini', 'model' => 'synthetic'];
        });
    }

    private function runJob(AiJob $job): void
    {
        (new RunWorkFollowupDemo($job->id))->handle(app(WorkFollowupService::class), app(WorkEvidenceExtractor::class));
    }

    public function test_demo_records_twelve_steps_with_real_core_and_does_not_write_orders(): void
    {
        [, , $job] = $this->fixture();
        $this->mockSuccess();
        $this->runJob($job);
        $job->refresh();
        $this->assertSame('done', $job->status, $job->error ?? '');
        $this->assertCount(12, $job->result['steps']);
        $this->assertCount(2, $job->result['ai_results']);
        foreach ($job->result['ai_results'] as $analysis) {
            $this->assertArrayHasKey('source_text', $analysis);
            $this->assertSame('gemini', $analysis['engine']);
        }
        $this->assertSame('verification', $job->result['steps'][4]['status']);
        $this->assertSame('completed', $job->result['steps'][5]['status']);
        $this->assertSame('verification', $job->result['steps'][10]['status']);
        $this->assertSame('completed', $job->result['steps'][11]['status']);
        $this->assertSame(2, WorkFollowup::where('is_sample', true)->count());
        $this->assertDatabaseCount('purchase_request_orders', 0);
        $this->assertDatabaseCount('communication_notifications', 0);
        $this->runJob($job);
        $this->assertDatabaseCount('work_followups', 2);
    }

    public function test_provider_failure_is_not_reported_as_success(): void
    {
        [, , $job] = $this->fixture();
        $this->mock(WorkEvidenceExtractor::class)->shouldReceive('extract')->once()->andThrow(new RuntimeException('synthetic failure'));
        $this->runJob($job);
        $this->assertSame('failed', $job->fresh()->status);
        $this->assertEmpty($job->fresh()->result);
        $this->assertDatabaseCount('work_followups', 0);
    }

    public function test_revoked_actor_and_mismatched_scope_are_rejected_before_provider(): void
    {
        [$actor, , $job] = $this->fixture();
        $actor->update(['account_status' => 'inactive']);
        $this->mock(WorkEvidenceExtractor::class)->shouldNotReceive('extract');
        $this->runJob($job);
        $this->assertSame('failed', $job->fresh()->status);
        $actor->update(['account_status' => 'active']);
        $job->update(['status' => 'queued', 'subject_id' => $job->subject_id + 999]);
        $this->runJob($job);
        $this->assertSame('failed', $job->fresh()->status);
        $this->assertDatabaseCount('work_followups', 0);
    }

    public function test_real_scheduler_excludes_due_samples(): void
    {
        [$actor, $site] = $this->fixture();
        $service = app(WorkFollowupService::class);
        $row = $service->track($actor, ['site_id' => $site->id, 'source_type' => 'manual', 'source_id' => 'synthetic', 'title' => 'Sample', 'is_sample' => true]);
        $row->update(['next_check_at' => now()->subDay()]);
        $this->assertSame(['checked' => 0, 'failed' => 0], $service->runDue());
        $this->assertNull($row->fresh()->last_checked_at);
        $this->assertDatabaseCount('communication_notifications', 0);
    }
}
