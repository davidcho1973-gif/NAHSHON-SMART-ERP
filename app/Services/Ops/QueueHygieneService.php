<?php

namespace App\Services\Ops;

use App\Jobs\AnalyzeIntelligentDocumentJob;
use App\Jobs\SyncMailboxJob;
use App\Models\IntelligentDocument;
use App\Models\MailboxConnection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 큐 적체·실패 이력 위생 관리의 단일 기준점.
 *
 * ── 왜 필요한가 ────────────────────────────────────────────────────────
 * 2026-12 나손 운영에서 documents 큐에 151건(최장 7558분), failed_jobs에 221건이
 * 계속 경고를 띄웠다. 실측 분류 결과:
 *   1) 옛 큐(documents)에 갇힌 SyncMailboxJob 148건 — 현행은 mail-intake 전용이며
 *      mailboxes:sync 에 중복 방지가 없어 5분마다 누적된 고아 작업.
 *   2) 이미 ready/review_required 로 끝난 문서의 무의미한 AnalyzeIntelligentDocumentJob 2건.
 *   3) 현행 mail-intake 가 처리해야 할 이메일 첨부 문서 1건이 옛 documents 큐에 잔류.
 *   4) 자동 정리가 없어 한 달 전(11/12~13) 복구 완료된 SyncMailboxJob 실패 등 213건+ 누적.
 *
 * ── 안전 원칙 ───────────────────────────────────────────────────────────
 * - 예약·실행 중(reserved_at IS NOT NULL) 작업은 절대 건드리지 않는다.
 * - 정본 큐가 documents 인 일반 문서 대기 작업(의도적 중지 보존)과 알 수 없는 작업은
 *   절대 삭제·이동하지 않는다.
 * - payload 를 PostgreSQL jsonb 로 캐스팅하지 않는다(PHP 직렬화 비공개 속성의
 *   \u0000 널바이트로 쿼리 전체가 실패하는 사고 방지).
 * - 삭제·이동 직전 트랜잭션 안에서 lockForUpdate() 로 조건을 재확인한다.
 */
class QueueHygieneService
{
    private const CONNECTION = 'document-analysis';

    /** @var list<string> */
    private const INSPECTED_QUEUES = ['documents', 'default', 'mail-intake', 'chat-analysis'];

    /** @var list<string> */
    private const ACTIVE_DOCUMENT_QUEUES = ['mail-intake', 'chat-analysis'];

    /**
     * 같은 메일박스 연결에 대한 대기 SyncMailboxJob 이 이미 줄에 서 있는지 확인한다.
     * mailboxes:sync 가 5분마다 동일 연결 작업을 수백 건씩 중복 투입하는 사고를 막는다.
     */
    public function hasPendingMailboxSync(int $connectionId, string $queue = 'mail-intake'): bool
    {
        [$db, $table] = $this->queueStore();
        if (! $db || ! $db->getSchemaBuilder()->hasTable($table)) {
            return false;
        }

        $rows = $db->table($table)
            ->where('queue', $queue)
            ->whereNull('reserved_at')
            ->get(['id', 'payload']);

        foreach ($rows as $row) {
            if ($this->displayName((string) $row->payload) !== SyncMailboxJob::class) {
                continue;
            }
            if ($this->intProperty((string) $row->payload, 'connectionId') === $connectionId) {
                return true;
            }
        }

        return false;
    }

    /**
     * 증명된 고아·중복·잘못 배정된 큐 작업과 오래되거나 이미 해소된 실패 이력을 정리한다.
     *
     * @return array{
     *   applied: bool,
     *   orphaned_sync_jobs: int,
     *   duplicate_sync_jobs: int,
     *   noop_document_jobs: int,
     *   duplicate_document_jobs: int,
     *   rerouted_document_jobs: int,
     *   preserved_jobs: int,
     *   failed_aged_out: int,
     *   failed_resolved_sync: int,
     *   failed_resolved_document: int,
     *   failed_kept: int,
     * }
     */
    public function clean(bool $apply = false, int $failedRetentionHours = 168): array
    {
        $summary = [
            'applied' => $apply,
            'orphaned_sync_jobs' => 0,
            'duplicate_sync_jobs' => 0,
            'noop_document_jobs' => 0,
            'duplicate_document_jobs' => 0,
            'rerouted_document_jobs' => 0,
            'preserved_jobs' => 0,
            'failed_aged_out' => 0,
            'failed_resolved_sync' => 0,
            'failed_resolved_document' => 0,
            'failed_kept' => 0,
        ];

        $this->cleanPendingJobs($summary, $apply);
        $this->cleanFailedJobs($summary, $apply, max(24, $failedRetentionHours));

        return $summary;
    }

    /**
     * @param  array<string, int|bool>  $summary
     */
    private function cleanPendingJobs(array &$summary, bool $apply): void
    {
        [$db, $table] = $this->queueStore();
        if (! $db || ! $db->getSchemaBuilder()->hasTable($table)) {
            return;
        }

        $rows = $db->table($table)
            ->whereIn('queue', self::INSPECTED_QUEUES)
            ->whereNull('reserved_at')
            ->orderBy('id')
            ->get(['id', 'queue', 'payload', 'attempts', 'reserved_at']);

        if ($rows->isEmpty()) {
            return;
        }

        // 1차로 현재 활성 큐에 이미 대기 중인 문서 ID를 수집해 재배치 시 중복 생성을 막는다.
        $existingDocByQueue = [];
        foreach ($rows as $row) {
            if ($this->displayName((string) $row->payload) !== AnalyzeIntelligentDocumentJob::class) {
                continue;
            }
            $docId = $this->intProperty((string) $row->payload, 'documentId');
            if ($docId !== null) {
                $existingDocByQueue[(string) $row->queue][$docId][] = (int) $row->id;
            }
        }

        $seenMailSync = [];
        $seenDocOnQueue = [];

        foreach ($rows as $row) {
            $id = (int) $row->id;
            $queue = (string) $row->queue;
            $payload = (string) $row->payload;
            $displayName = $this->displayName($payload);

            // ── A. SyncMailboxJob: 현행은 mail-intake 전용이다.
            if ($displayName === SyncMailboxJob::class) {
                if (in_array($queue, ['documents', 'default'], true)) {
                    $summary['orphaned_sync_jobs']++;
                    if ($apply) {
                        $this->deleteUnreservedJob($db, $table, $id, $queue, SyncMailboxJob::class);
                    }
                    continue;
                }

                if ($queue === 'mail-intake') {
                    $connId = $this->intProperty($payload, 'connectionId');
                    if ($connId !== null && isset($seenMailSync[$connId])) {
                        $summary['duplicate_sync_jobs']++;
                        if ($apply) {
                            $this->deleteUnreservedJob($db, $table, $id, $queue, SyncMailboxJob::class);
                        }
                        continue;
                    }
                    if ($connId !== null) {
                        $seenMailSync[$connId] = $id;
                    }
                }

                $summary['preserved_jobs']++;
                continue;
            }

            // ── B. AnalyzeIntelligentDocumentJob: 문서 상태 및 정본 큐 대조.
            if ($displayName === AnalyzeIntelligentDocumentJob::class) {
                $docId = $this->intProperty($payload, 'documentId');
                if ($docId === null) {
                    $summary['preserved_jobs']++;
                    continue;
                }

                $doc = IntelligentDocument::query()->withoutGlobalScopes()->find($docId);

                // 문서가 삭제되었거나 이미 queued가 아니면 실행해도 즉시 return 되는 죽은 작업이다.
                if (! $doc || $doc->ai_status !== 'queued') {
                    $summary['noop_document_jobs']++;
                    if ($apply) {
                        $this->deleteNoopDocumentJob($db, $table, $id, $docId);
                    }
                    continue;
                }

                $canonicalQueue = AnalyzeIntelligentDocumentJob::queueFor($doc);

                // 이메일·채팅 문서가 옛 코드 시절 documents/default 큐에 남았다면 정본 활성 큐로 옮긴다.
                // 단, 시도 이력이 없는(attempts=0) 미예약 작업만 옮기며, 정본이 documents 인 일반 문서는 보존한다.
                if ($queue !== $canonicalQueue
                    && in_array($canonicalQueue, self::ACTIVE_DOCUMENT_QUEUES, true)
                    && (int) $row->attempts === 0) {
                    $alreadyQueuedOnTarget = isset($existingDocByQueue[$canonicalQueue][$docId])
                        || isset($seenDocOnQueue[$canonicalQueue][$docId]);

                    if ($alreadyQueuedOnTarget) {
                        $summary['duplicate_document_jobs']++;
                        if ($apply) {
                            $this->deleteUnreservedJob($db, $table, $id, $queue, AnalyzeIntelligentDocumentJob::class);
                        }
                    } else {
                        $summary['rerouted_document_jobs']++;
                        $seenDocOnQueue[$canonicalQueue][$docId] = $id;
                        if ($apply) {
                            $this->rerouteDocumentJob($db, $table, $id, $queue, $canonicalQueue, $docId);
                        }
                    }
                    continue;
                }

                // 같은 큐에 동일 문서 분석 작업이 여러 개 겹쳤다면 가장 오래된 1건만 남긴다.
                if (isset($seenDocOnQueue[$queue][$docId])) {
                    $summary['duplicate_document_jobs']++;
                    if ($apply) {
                        $this->deleteUnreservedJob($db, $table, $id, $queue, AnalyzeIntelligentDocumentJob::class);
                    }
                    continue;
                }

                $seenDocOnQueue[$queue][$docId] = $id;
                $summary['preserved_jobs']++;
                continue;
            }

            // 그 외 모든 작업(예: 일반 documents 보류 작업, 커스텀 작업)은 절대 건드리지 않는다.
            $summary['preserved_jobs']++;
        }
    }

    /**
     * @param  array<string, int|bool>  $summary
     */
    private function cleanFailedJobs(array &$summary, bool $apply, int $failedRetentionHours): void
    {
        $db = DB::connection(config('queue.failed.database'));
        $table = (string) config('queue.failed.table', 'failed_jobs');
        if (! $db->getSchemaBuilder()->hasTable($table)) {
            return;
        }

        $cutoff = now()->subHours($failedRetentionHours);
        $rows = $db->table($table)->orderBy('id')->get(['id', 'payload', 'failed_at']);

        foreach ($rows as $row) {
            $id = (int) $row->id;
            $payload = (string) $row->payload;
            $failedAt = $row->failed_at ? Carbon::parse((string) $row->failed_at) : null;

            // 1) 보관 기간(기본 7일) 경과 실패 이력 정리.
            if ($failedAt !== null && $failedAt->lt($cutoff)) {
                $summary['failed_aged_out']++;
                if ($apply) {
                    $db->table($table)->where('id', $id)->delete();
                }
                continue;
            }

            $displayName = $this->displayName($payload);

            // 2) 메일 동기화 실패 중 이미 연결이 정상 복구(failed_at 이후 동기화 성공)되었거나 삭제/해제된 경우.
            if ($displayName === SyncMailboxJob::class) {
                $connId = $this->intProperty($payload, 'connectionId');
                if ($connId !== null) {
                    $conn = MailboxConnection::query()->find($connId);
                    $resolved = ! $conn
                        || $conn->status === 'disconnected'
                        || ($conn->status === 'active'
                            && $conn->last_synced_at !== null
                            && ($failedAt === null || $conn->last_synced_at->gt($failedAt)));

                    if ($resolved) {
                        $summary['failed_resolved_sync']++;
                        if ($apply) {
                            $db->table($table)->where('id', $id)->delete();
                        }
                        continue;
                    }
                }
            }

            // 3) 문서 분석 실패 중 문서가 이미 분석 성공(ready/review_required)했거나 삭제된 경우.
            if ($displayName === AnalyzeIntelligentDocumentJob::class) {
                $docId = $this->intProperty($payload, 'documentId');
                if ($docId !== null) {
                    $doc = IntelligentDocument::query()->withoutGlobalScopes()->find($docId);
                    $resolved = ! $doc
                        || in_array($doc->ai_status, ['ready', 'review_required'], true)
                        || ($doc->analyzed_at !== null && $failedAt !== null && $doc->analyzed_at->gt($failedAt));

                    if ($resolved) {
                        $summary['failed_resolved_document']++;
                        if ($apply) {
                            $db->table($table)->where('id', $id)->delete();
                        }
                        continue;
                    }
                }
            }

            // 최근 7일 이내의 미해소 실패는 디버깅을 위해 반드시 보존한다.
            $summary['failed_kept']++;
        }
    }

    private function deleteUnreservedJob(
        ConnectionInterface $db,
        string $table,
        int $id,
        string $expectedQueue,
        string $expectedClass,
    ): void {
        $db->transaction(function () use ($db, $table, $id, $expectedQueue, $expectedClass): void {
            $row = $db->table($table)->where('id', $id)->lockForUpdate()->first();
            if (! $row || $row->reserved_at !== null || (string) $row->queue !== $expectedQueue) {
                return;
            }
            if ($this->displayName((string) $row->payload) !== $expectedClass) {
                return;
            }
            $db->table($table)->where('id', $id)->delete();
        });
    }

    private function deleteNoopDocumentJob(ConnectionInterface $db, string $table, int $id, int $docId): void
    {
        $db->transaction(function () use ($db, $table, $id, $docId): void {
            $row = $db->table($table)->where('id', $id)->lockForUpdate()->first();
            if (! $row || $row->reserved_at !== null) {
                return;
            }
            if ($this->displayName((string) $row->payload) !== AnalyzeIntelligentDocumentJob::class) {
                return;
            }
            if ($this->intProperty((string) $row->payload, 'documentId') !== $docId) {
                return;
            }
            $doc = IntelligentDocument::query()->withoutGlobalScopes()->find($docId);
            if ($doc && $doc->ai_status === 'queued') {
                return;
            }
            $db->table($table)->where('id', $id)->delete();
        });
    }

    private function rerouteDocumentJob(
        ConnectionInterface $db,
        string $table,
        int $id,
        string $fromQueue,
        string $toQueue,
        int $docId,
    ): void {
        $db->transaction(function () use ($db, $table, $id, $fromQueue, $toQueue, $docId): void {
            $row = $db->table($table)->where('id', $id)->lockForUpdate()->first();
            if (! $row || $row->reserved_at !== null || (int) $row->attempts !== 0 || (string) $row->queue !== $fromQueue) {
                return;
            }
            if ($this->displayName((string) $row->payload) !== AnalyzeIntelligentDocumentJob::class) {
                return;
            }
            if ($this->intProperty((string) $row->payload, 'documentId') !== $docId) {
                return;
            }
            $doc = IntelligentDocument::query()->withoutGlobalScopes()->find($docId);
            if (! $doc || $doc->ai_status !== 'queued' || AnalyzeIntelligentDocumentJob::queueFor($doc) !== $toQueue) {
                return;
            }
            $db->table($table)->where('id', $id)->update(['queue' => $toQueue]);
        });
    }

    /**
     * @return array{0: ConnectionInterface|null, 1: string}
     */
    private function queueStore(): array
    {
        $config = config('queue.connections.'.self::CONNECTION);
        if (! is_array($config) || ($config['driver'] ?? null) !== 'database') {
            return [null, 'jobs'];
        }

        return [
            DB::connection($config['connection'] ?? null),
            (string) ($config['table'] ?? 'jobs'),
        ];
    }

    public function displayName(string $payload): ?string
    {
        if (preg_match('/"displayName":"([^"]*)"/', $payload, $m) !== 1) {
            return null;
        }

        return str_replace('\\\\', '\\', $m[1]);
    }

    public function intProperty(string $payload, string $property): ?int
    {
        $escaped = preg_quote($property, '/');
        if (preg_match('/'.$escaped.'\\\\?";i:(\d+);/', $payload, $m) !== 1) {
            return null;
        }

        return (int) $m[1];
    }
}
