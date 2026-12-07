<?php

namespace App\Console\Commands;

use App\Services\Ops\QueueHygieneService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * 증명된 고아·중복·잘못 배정된 큐 작업과 오래되거나 이미 해소된 실패 이력을 정리한다.
 * 기본 실행은 미리보기이며, --apply 를 주어야 실제 반영된다.
 */
class HygieneQueuesCommand extends Command
{
    protected $signature = 'ops:hygiene-queues
        {--apply : 실제로 정리/재배치한다 (없으면 미리보기만 출력)}
        {--failed-hours=168 : 일반 실패 이력 보관 시간(기본 168시간 = 7일)}';

    protected $description = '고아·중복·오배정 큐 작업과 오래되거나 해소된 failed_jobs 이력을 안전하게 정리한다';

    public function handle(QueueHygieneService $hygiene): int
    {
        $apply = (bool) $this->option('apply');
        $hours = max(24, (int) $this->option('failed-hours'));

        $r = $hygiene->clean(apply: $apply, failedRetentionHours: $hours);

        $this->table(
            ['항목', '건수', '처리'],
            [
                ['옛 큐(documents/default) 고아 SyncMailboxJob', $r['orphaned_sync_jobs'], $apply ? '삭제' : '삭제 예정'],
                ['mail-intake 중복 SyncMailboxJob', $r['duplicate_sync_jobs'], $apply ? '삭제' : '삭제 예정'],
                ['이미 완료/삭제된 문서의 죽은 AnalyzeIntelligentDocumentJob', $r['noop_document_jobs'], $apply ? '삭제' : '삭제 예정'],
                ['중복 AnalyzeIntelligentDocumentJob', $r['duplicate_document_jobs'], $apply ? '삭제' : '삭제 예정'],
                ['정본 활성 큐(mail-intake/chat-analysis)로 재배치된 문서 작업', $r['rerouted_document_jobs'], $apply ? '재배치' : '재배치 예정'],
                ['보존된 대기 작업(일반 documents 보류·기타 작업)', $r['preserved_jobs'], '보존'],
                ["failed_jobs 보관기간({$hours}h) 경과 이력", $r['failed_aged_out'], $apply ? '삭제' : '삭제 예정'],
                ['failed_jobs 복구 완료된 SyncMailboxJob 이력', $r['failed_resolved_sync'], $apply ? '삭제' : '삭제 예정'],
                ['failed_jobs 이미 완료/삭제된 문서 분석 실패 이력', $r['failed_resolved_document'], $apply ? '삭제' : '삭제 예정'],
                ['failed_jobs 최근 미해소 실패 이력', $r['failed_kept'], '보존'],
            ],
        );

        $changed = $r['orphaned_sync_jobs']
            + $r['duplicate_sync_jobs']
            + $r['noop_document_jobs']
            + $r['duplicate_document_jobs']
            + $r['rerouted_document_jobs']
            + $r['failed_aged_out']
            + $r['failed_resolved_sync']
            + $r['failed_resolved_document'];

        if ($apply && $changed > 0) {
            Log::info('ops:hygiene-queues cleaned queue backlog and resolved failed_jobs', $r);
        } elseif (! $apply) {
            $this->warn('미리보기만 실행했습니다. 실제로 적용하려면 --apply 옵션을 붙여 실행하세요.');
        }

        return self::SUCCESS;
    }
}
