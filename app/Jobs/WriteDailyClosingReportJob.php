<?php

namespace App\Jobs;

use App\Models\DailyClosingReport;
use App\Services\Ops\DailyClosingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * 일일 마감 보고서 작성을 전용 DB 큐(daily-closing)에서 처리한다.
 *
 * 예전에는 ->afterResponse() 로 웹 요청 프로세스 안에서 돌렸는데, PHP-FPM 실행 시간
 * 제한이나 컨테이너 재시작에 걸리면 failed() 조차 실행되지 못한 채 status='writing' 으로
 * 영구 고착되었다. 전용 큐 워커에서 실행하고 closedAt 토큰으로 낡은 재실행을 걸러낸다.
 */
class WriteDailyClosingReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const CONNECTION = 'document-analysis';

    public const QUEUE = 'daily-closing';

    /** document-analysis retry_after(900s) 보다 짧게 두어 정상 실행 중 중복 수령을 막는다. */
    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(
        public int $reportId,
        public ?int $closedAt = null,
    ) {
        $this->onConnection(self::CONNECTION)->onQueue(self::QUEUE);
    }

    public function handle(DailyClosingService $service): void
    {
        $service->write($this->reportId, $this->closedAt);
    }

    public function failed(\Throwable $e): void
    {
        $report = DailyClosingReport::find($this->reportId);
        if (! $report || $report->status !== DailyClosingReport::WRITING) {
            return;
        }

        if ($this->closedAt !== null && $report->closed_at?->timestamp !== $this->closedAt) {
            return;
        }

        $report->update([
            'status' => DailyClosingReport::FAILED,
            'error' => mb_substr($e->getMessage() ?: '일일 마감 보고서 작성에 실패했습니다.', 0, 500),
        ]);
    }
}
