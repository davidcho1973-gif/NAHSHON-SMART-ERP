<?php

namespace App\Jobs;

use App\Models\AiJob;
use App\Services\WorkIntake\WorkFollowupIntake;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Throwable;

class AnalyzeWorkFollowupSource implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 600;

    public function __construct(public int $jobId)
    {
        $this->onConnection('document-analysis')->onQueue('work-followup');
    }

    public function handle(WorkFollowupIntake $intake): void
    {
        $job = AiJob::whereKey($this->jobId)->where('kind', 'work_followup')->first();
        if (! $job || ! AiJob::whereKey($job->id)->where('status', 'queued')->update(['status' => 'running', 'started_at' => now()])) {
            return;
        }
        $job->refresh();
        try {
            $result = $intake->process($job->fresh());
            $job->update(['status' => 'done', 'result' => $result, 'finished_at' => now(), 'error' => null]);
        } catch (Throwable $e) {
            report($e);
            if ($this->job && $this->attempts() < $this->tries && $this->transientProviderFailure($e)) {
                $job->update(['status' => 'queued', 'started_at' => null, 'finished_at' => null,
                    'error' => 'AI 연결이 일시적으로 지연되어 자동으로 다시 확인합니다.']);
                $this->release($this->attempts() === 1 ? 60 : 300);

                return;
            }
            $this->failed($e);
        }
    }

    private function transientProviderFailure(Throwable $e): bool
    {
        do {
            if ($e instanceof ConnectionException || ($e instanceof RequestException && ($e->response->status() === 429 || $e->response->serverError()))) {
                return true;
            }
        } while ($e = $e->getPrevious());

        return false;
    }

    public function failed(?Throwable $e): void
    {
        AiJob::whereKey($this->jobId)->whereIn('status', ['queued', 'running'])->update(['status' => 'failed',
            'finished_at' => now(), 'error' => '업무 분석이 완료되지 않았습니다. 연결·원문·권한을 확인하세요. 원본은 보존되어 있습니다.']);
    }
}
