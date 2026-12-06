<?php

namespace App\Jobs;

use App\Models\AiJob;
use App\Models\Site;
use App\Models\User;
use App\Services\WorkFollowup\WorkFollowupService;
use App\Services\WorkIntake\WorkEvidenceExtractor;
use App\Support\AiInformationAccess;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RunWorkFollowupDemo implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $jobId)
    {
        $this->onConnection('document-analysis')->onQueue('work-followup');
    }

    public function handle(WorkFollowupService $service, WorkEvidenceExtractor $extractor): void
    {
        $job = AiJob::where('kind', 'work_followup_demo')->find($this->jobId);
        if (! $job || ! AiJob::whereKey($job->id)->where('status', 'queued')->update(['status' => 'running', 'started_at' => now()])) {
            return;
        }
        try {
            $actor = User::findOrFail($job->user_id);
            $site = Site::findOrFail($job->params['site_id']);
            abort_unless(AiInformationAccess::canUseSite($actor, $site) && (int) $job->company_id === (int) $site->company_id
                && $job->subject_type === 'site' && (int) $job->subject_id === (int) $site->id, 403);
            $base = CarbonImmutable::now($site->timezone ?: 'America/New_York');
            $due = $base->addDays(2)->format('Y-m-d');
            $texts = [
                'purchase' => "[격리 샘플] 인서트 리듀서 2개를 {$due}까지 구매 요청합니다. 아직 담당자의 답변이 없습니다. 접수와 납품 일정을 확인해야 합니다.",
                'rental' => "[격리 샘플] 임대 리프트가 현장에 도착했습니다. 반납 기한은 {$due}입니다. 회수 예약과 임대 종료 확인이 필요합니다.",
            ];
            $steps = [];
            $analyses = [];
            foreach ($texts as $kind => $text) {
                $ai = $extractor->extract($text, $base->format('Y-m-d'), $site->timezone ?: 'America/New_York');
                $actor->refresh();
                $site->refresh();
                abort_unless(AiInformationAccess::canUseSite($actor, $site), 403);
                if (! $ai['actionable'] || $ai['kind'] !== $kind || $ai['due_at'] !== $due) {
                    throw new \RuntimeException('샘플의 업무 종류 또는 명시된 기한 분석을 확인하지 못했습니다.');
                }
                $analyses[] = ['scenario' => $kind, 'source_text' => $text] + $ai;
                $row = $service->track($actor, ['site_id' => $site->id, 'source_type' => 'manual',
                    'source_id' => 'demo:'.$job->id.':'.$kind, 'is_sample' => true, 'workflow_kind' => $kind,
                    'title' => '[샘플] '.$ai['title'], 'next_action' => $ai['next_action'], 'due_at' => $due]);
                $capture = function (string $label) use (&$steps, &$row, $service, $kind): void {
                    $steps[] = ['scenario' => $kind, 'label' => $label] + $service->present($row->fresh());
                };
                $capture('실제 Gemini 분석으로 추적 시작');
                $row = $service->tick($row, $base->addHours(5), false);
                $capture('5시간 무응답: 재확인');
                $row = $service->tick($row, $base->addDays(4), false);
                $capture('4일 경과: 기한 초과·책임자 확인');
                if ($row->escalation_level < 1 || ! $row->next_check_at) {
                    throw new \RuntimeException('지연 업무의 재확인 계획이 생성되지 않았습니다.');
                }
                $row = $service->observe($actor, $row->id, ['key' => 'demo:progress', 'kind' => 'progress', 'text' => '샘플 담당자 응답: 처리 중이며 완료 증거를 준비합니다.']);
                $capture('담당자 응답: 다음 확인 재계획');
                $row = $service->observe($actor, $row->id, ['key' => 'demo:claim', 'kind' => 'completion_claim', 'text' => '샘플 완료 보고: 완료했습니다.']);
                $capture('완료라는 말만 있을 때: 증거 확인 대기');
                if ($row->status !== 'verification') {
                    throw new \RuntimeException('완료 보고가 증거 확인을 건너뛰었습니다.');
                }
                $row = $service->observe($actor, $row->id, ['key' => 'demo:confirmed', 'kind' => 'confirm_completion',
                    'text' => '격리 샘플의 담당자 확인 단계를 모의 실행했습니다. 실제 구매·장비 원장은 변경하지 않았습니다.',
                    'evidence_ref' => 'human-confirmation:sample-'.$job->id.'-'.$kind]);
                $capture('샘플 담당자 증거 확인: 종료');
                if ($row->status !== 'completed' || $row->next_check_at !== null) {
                    throw new \RuntimeException('확인된 샘플 업무가 정상 종료되지 않았습니다.');
                }
            }
            $job->update(['status' => 'done', 'finished_at' => now(), 'error' => null, 'result' => [
                'summary' => '실제 Gemini 분석과 운영용 추적 엔진으로 검증했습니다. 시간 경과와 담당자 확인은 격리 샘플에서 모의 실행했으며 실제 발주·결제·외부 발송은 없습니다.',
                'ai_results' => $analyses, 'steps' => $steps,
            ]]);
        } catch (Throwable $e) {
            report($e);
            $this->failed($e);
        }
    }

    public function failed(?Throwable $e): void
    {
        AiJob::whereKey($this->jobId)->whereIn('status', ['queued', 'running'])->update(['status' => 'failed', 'finished_at' => now(),
            'error' => '샘플 실행이 완료되지 않았습니다. Gemini 연결·분석 결과·추적 기록을 확인하세요. 성공으로 처리하지 않았습니다.']);
    }
}
