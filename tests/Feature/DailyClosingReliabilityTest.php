<?php

namespace Tests\Feature;

use App\Jobs\WriteDailyClosingReportJob;
use App\Models\DailyClosingReport;
use App\Models\IntegratedDocument;
use App\Models\Site;
use App\Services\Documents\StuckAnalysisReaper;
use App\Services\Ocr\OcrEngine;
use App\Services\Ops\DailyClosingService;
use App\Support\QueueHealth;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 일일 마감 보고서가 "작성 중(writing)" 에 영구 고착되지 않음을 잠근다.
 *
 * 원인: WriteDailyClosingReportJob 이 웹 요청 종료 후(->afterResponse())에 최대 300초
 * AI 호출을 실행해 PHP-FPM 시간 제한·재시작 시 failed() 없이 writing 으로 고착되었고,
 * 멈춘 writing 을 정리하는 안전망도 없었다.
 */
class DailyClosingReliabilityTest extends TestCase
{
    use DatabaseMigrations;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['document-intelligence.disk' => 'local', 'filesystems.documents_disk' => 'local']);
        IntegratedDocument::forgetFolderMap();

        $this->site = Site::create([
            'code' => 'DC-01',
            'name' => 'Closing Reliability Site',
            'timezone' => 'America/New_York',
            'status' => 'active',
        ]);
    }

    public function test_start_enqueues_a_durable_job_and_job_execution_completes_report(): void
    {
        $this->mock(OcrEngine::class)
            ->shouldReceive('analyze')
            ->once()
            ->andReturn(['data' => [
                'headline' => '배관 5명 출역, 정상 마감',
                'summary' => '금일 작업 정상 완료.',
                'laborNote' => '출역 이상 없음.',
                'progressNote' => '정상 진행.',
            ]]);

        $service = app(DailyClosingService::class);
        $started = $service->start($this->site->id, '2026-12-06', null);

        $this->assertSame('writing', $started['status']);
        $this->assertNotEmpty($started['closedAtIso']);

        // 실제 DB jobs 테이블의 daily-closing 큐에 적재되어야 한다.
        $queued = DB::table('jobs')->where('queue', WriteDailyClosingReportJob::QUEUE)->first();
        $this->assertNotNull($queued);

        $report = DailyClosingReport::findOrFail($started['reportId']);
        $job = new WriteDailyClosingReportJob($report->id, $report->closed_at?->timestamp);
        $job->handle($service);

        $shown = $service->show($report->id);
        $this->assertSame('done', $shown['status']);
        $this->assertSame('배관 5명 출역, 정상 마감', $shown['narrative']['headline']);
        $this->assertNotNull($shown['closedAtIso']);
        $this->assertNotNull($shown['updatedAtIso']);
        $this->assertNotNull($shown['archiveUrl']);
    }

    public function test_stale_queued_job_or_stale_failure_does_not_overwrite_newer_closing(): void
    {
        $this->travelTo(Carbon::parse('2026-12-06 18:00:00'));
        $service = app(DailyClosingService::class);

        $first = $service->start($this->site->id, '2026-12-06', null);
        $firstClosedAt = DailyClosingReport::findOrFail($first['reportId'])->closed_at->timestamp;

        $this->travel(10)->seconds();
        $second = $service->start($this->site->id, '2026-12-06', null);
        $secondClosedAt = DailyClosingReport::findOrFail($second['reportId'])->closed_at->timestamp;
        $this->assertNotSame($firstClosedAt, $secondClosedAt);

        // 낡은 첫 번째 잡이 실패해도 두 번째 진행 중인 마감을 failed 로 덮어쓰면 안 된다.
        $staleJob = new WriteDailyClosingReportJob($first['reportId'], $firstClosedAt);
        $staleJob->failed(new \RuntimeException('stale failure'));
        $this->assertSame('writing', DailyClosingReport::findOrFail($first['reportId'])->status);

        // 낡은 첫 번째 잡이 뒤늦게 실행돼도 아무 것도 건드리지 않고 종료해야 한다.
        $staleJob->handle($service);
        $this->assertSame('writing', DailyClosingReport::findOrFail($first['reportId'])->status);
    }

    public function test_reaper_recovers_orphaned_writing_reports_without_killing_active_queued_ones(): void
    {
        $this->travelTo(Carbon::parse('2026-12-06 18:30:00'));
        $service = app(DailyClosingService::class);

        // 1) 배포 전 afterResponse 중단처럼 큐에 잡이 없는 고아 writing(6분 경과) → 실패로 복구
        $orphan = DailyClosingReport::create([
            'site_id' => $this->site->id,
            'report_date' => '2026-12-05',
            'status' => DailyClosingReport::WRITING,
            'closed_at' => now()->subMinutes(6),
        ]);
        DB::table('daily_closing_reports')->where('id', $orphan->id)->update(['updated_at' => now()->subMinutes(6)]);

        // 2) 큐에 잡이 정상 대기 중인 writing(6분 경과) → 아직 15분 미만이라 건드리지 않음
        $activeStart = $service->start($this->site->id, '2026-12-06', null);
        $active = DailyClosingReport::findOrFail($activeStart['reportId']);
        DB::table('daily_closing_reports')->where('id', $active->id)->update(['updated_at' => now()->subMinutes(6)]);

        // 3) 큐에 잡이 남아 있더라도 20분 넘게 못 끝난 writing → 실패로 복구
        $overdueStart = $service->start($this->site->id, '2026-12-04', null);
        $overdue = DailyClosingReport::findOrFail($overdueStart['reportId']);
        DB::table('daily_closing_reports')->where('id', $overdue->id)->update(['updated_at' => now()->subMinutes(20)]);

        // StuckAnalysisReaper(docs:reap-stuck) 를 통해 자동 실행되고 기존 반환 형식은 그대로 유지된다.
        $result = app(StuckAnalysisReaper::class)->reap(15);
        $this->assertSame(['total' => 0, 'requeued' => 0, 'failed' => 0], $result);

        $this->assertSame(DailyClosingReport::FAILED, $orphan->fresh()->status);
        $this->assertStringContainsString('다시 마감', (string) $orphan->fresh()->error);

        $this->assertSame(DailyClosingReport::WRITING, $active->fresh()->status);

        $this->assertSame(DailyClosingReport::FAILED, $overdue->fresh()->status);
        $this->assertStringContainsString('15분', (string) $overdue->fresh()->error);
    }

    public function test_daily_closing_queue_is_monitored_as_a_served_queue(): void
    {
        $this->assertContains(WriteDailyClosingReportJob::QUEUE, QueueHealth::SERVED_QUEUES);

        DB::table('jobs')->insert([
            'queue' => WriteDailyClosingReportJob::QUEUE,
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->subMinutes(20)->timestamp,
            'created_at' => now()->subMinutes(20)->timestamp,
        ]);

        $snapshot = QueueHealth::snapshot();
        $this->assertFalse($snapshot['working']);
        $this->assertContains(WriteDailyClosingReportJob::QUEUE, $snapshot['served']['queues']);
        $this->assertNotContains(WriteDailyClosingReportJob::QUEUE, $snapshot['unserved']['queues']);
    }
}
