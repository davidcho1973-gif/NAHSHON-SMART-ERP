<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeIntelligentDocumentJob;
use App\Jobs\SyncMailboxJob;
use App\Models\IntelligentDocument;
use App\Models\MailboxConnection;
use App\Models\User;
use App\Services\Ops\QueueHygieneService;
use App\Support\QueueHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 큐 적체(옛 documents 큐의 고아 SyncMailboxJob · 완료 문서 무의미 작업 · 오배정 이메일 첨부)와
 * 오래되거나 이미 해소된 failed_jobs 이력 정리 + mailboxes:sync 중복 투입 방지를 잠근다.
 */
class QueueHygieneTest extends TestCase
{
    use RefreshDatabase;

    public function test_hygiene_reproduces_and_resolves_nahshon_backlog_while_preserving_paused_documents_and_active_failures(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $activeConn = MailboxConnection::query()->create([
            'user_id' => $userA->id,
            'provider' => 'microsoft',
            'provider_user_id' => 'ms-active-1',
            'email' => 'ops@nahshon.test',
            'access_token' => 'tok',
            'status' => 'active',
            'last_synced_at' => now()->subMinutes(5),
        ]);

        $errorConn = MailboxConnection::query()->create([
            'user_id' => $userB->id,
            'provider' => 'microsoft',
            'provider_user_id' => 'ms-err-2',
            'email' => 'broken@nahshon.test',
            'access_token' => 'tok',
            'status' => 'error',
            'last_synced_at' => now()->subDays(3),
        ]);

        $readyEmailDoc = $this->makeDocument('email_attachment', 'ready');
        $reviewEmailDoc = $this->makeDocument('email_attachment', 'review_required');
        $queuedEmailDoc = $this->makeDocument('email_attachment', 'queued');
        $pausedUploadDoc = $this->makeDocument('dropzone', 'queued');
        $stillFailedDoc = $this->makeDocument('email_attachment', 'failed');

        // 1) 옛 documents/default 큐에 갇힌 고아 SyncMailboxJob (나손 148건 재현)
        $orphan1 = $this->insertJob('documents', new SyncMailboxJob($activeConn->id), minutesAgo: 7558);
        $orphan2 = $this->insertJob('documents', new SyncMailboxJob($activeConn->id), minutesAgo: 7500);
        $orphanDefault = $this->insertJob('default', new SyncMailboxJob($activeConn->id), minutesAgo: 7400);

        // 2) 이미 완료된 이메일 첨부 문서의 무의미한 AnalyzeIntelligentDocumentJob 2건
        $noop1 = $this->insertJob('documents', new AnalyzeIntelligentDocumentJob($readyEmailDoc->id), minutesAgo: 7550);
        $noop2 = $this->insertJob('documents', new AnalyzeIntelligentDocumentJob($reviewEmailDoc->id), minutesAgo: 7540);

        // 3) 옛 documents 큐에 갇혀 있는 실제 대기 email_attachment 1건 -> mail-intake 로 재배치 대상
        $misroutedId = $this->insertJob('documents', new AnalyzeIntelligentDocumentJob($queuedEmailDoc->id), minutesAgo: 7530);

        // 4) 정본이 documents 인 일반 업로드 보류 작업 1건 -> 반드시 보존!
        $pausedUploadJobId = $this->insertJob('documents', new AnalyzeIntelligentDocumentJob($pausedUploadDoc->id), minutesAgo: 30);

        // 5) \u0000 널바이트(비공개 속성)를 포함한 미지의 작업 -> PostgreSQL 안전성 + 반드시 보존!
        $unknownJobId = DB::table('jobs')->insertGetId([
            'queue' => 'documents',
            'payload' => json_encode([
                'displayName' => 'App\\Jobs\\CustomPrivatePropJob',
                'data' => ['command' => "O:26:\"App\\Jobs\\CustomPrivatePropJob\":1:{s:33:\"\0App\\Jobs\\CustomPrivatePropJob\0x\";i:1;}"],
            ]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time(),
            'created_at' => time() - 600,
        ]);

        // 6) failed_jobs: 25일 전 이력 2건, 복구된 Sync 1건, 완료된 문서 1건, 미해소 최근 실패 2건
        $agedFail1 = $this->insertFailedJob('documents', new SyncMailboxJob($activeConn->id), now()->subDays(25));
        $agedFail2 = $this->insertFailedJob('documents', new SyncMailboxJob($errorConn->id), now()->subDays(24));
        $resolvedSyncFail = $this->insertFailedJob('mail-intake', new SyncMailboxJob($activeConn->id), now()->subDays(2));
        $resolvedDocFail = $this->insertFailedJob('mail-intake', new AnalyzeIntelligentDocumentJob($readyEmailDoc->id), now()->subDays(2));
        $activeDocFail = $this->insertFailedJob('mail-intake', new AnalyzeIntelligentDocumentJob($stillFailedDoc->id), now()->subDay());
        $activeSyncFail = $this->insertFailedJob('mail-intake', new SyncMailboxJob($errorConn->id), now()->subDay());

        // Dry-run: 아무것도 변경하지 않고 정확한 분류만 반환해야 한다.
        $preview = app(QueueHygieneService::class)->clean(apply: false);
        $this->assertFalse($preview['applied']);
        $this->assertSame(3, $preview['orphaned_sync_jobs']);
        $this->assertSame(2, $preview['noop_document_jobs']);
        $this->assertSame(1, $preview['rerouted_document_jobs']);
        $this->assertSame(2, $preview['preserved_jobs']);
        $this->assertSame(2, $preview['failed_aged_out']);
        $this->assertSame(1, $preview['failed_resolved_sync']);
        $this->assertSame(1, $preview['failed_resolved_document']);
        $this->assertSame(2, $preview['failed_kept']);
        $this->assertDatabaseCount('jobs', 8);
        $this->assertDatabaseCount('failed_jobs', 6);

        // Apply via Artisan command.
        $this->artisan('ops:hygiene-queues', ['--apply' => true])->assertSuccessful();

        // 삭제된 고아·무의미 작업 검증
        foreach ([$orphan1, $orphan2, $orphanDefault, $noop1, $noop2] as $deletedId) {
            $this->assertDatabaseMissing('jobs', ['id' => $deletedId]);
        }

        // 오배정 email_attachment 작업은 mail-intake 로 재배치
        $this->assertDatabaseHas('jobs', ['id' => $misroutedId, 'queue' => 'mail-intake']);

        // 일반 documents 보류 작업과 알 수 없는 작업은 그대로 보존
        $this->assertDatabaseHas('jobs', ['id' => $pausedUploadJobId, 'queue' => 'documents']);
        $this->assertDatabaseHas('jobs', ['id' => $unknownJobId, 'queue' => 'documents']);

        // 오래되거나 해소된 failed_jobs 는 정리, 최근 미해소 실패 2건은 보존
        foreach ([$agedFail1, $agedFail2, $resolvedSyncFail, $resolvedDocFail] as $prunedId) {
            $this->assertDatabaseMissing('failed_jobs', ['id' => $prunedId]);
        }
        $this->assertDatabaseHas('failed_jobs', ['id' => $activeDocFail]);
        $this->assertDatabaseHas('failed_jobs', ['id' => $activeSyncFail]);

        // 2회차 실행은 완전 멱등(변경 0건)이어야 한다.
        $second = app(QueueHygieneService::class)->clean(apply: true);
        $this->assertSame(0, $second['orphaned_sync_jobs']);
        $this->assertSame(0, $second['noop_document_jobs']);
        $this->assertSame(0, $second['rerouted_document_jobs']);
        $this->assertSame(0, $second['failed_aged_out']);
        $this->assertSame(0, $second['failed_resolved_sync']);
        $this->assertSame(0, $second['failed_resolved_document']);
        $this->assertSame(2, $second['failed_kept']);
    }

    public function test_queue_health_recovers_from_stale_documents_backlog_after_hygiene_clears_legacy_rows(): void
    {
        $user = User::factory()->create();
        $conn = MailboxConnection::query()->create([
            'user_id' => $user->id,
            'provider' => 'microsoft',
            'provider_user_id' => 'ms-health-1',
            'email' => 'health@nahshon.test',
            'access_token' => 'tok',
            'status' => 'active',
            'last_synced_at' => now()->subMinutes(2),
        ]);
        $doneDoc = $this->makeDocument('email_attachment', 'ready');

        $this->insertJob('documents', new SyncMailboxJob($conn->id), minutesAgo: 7558);
        $this->insertJob('documents', new AnalyzeIntelligentDocumentJob($doneDoc->id), minutesAgo: 7550);

        $before = QueueHealth::snapshot();
        $this->assertFalse($before['working']);
        $this->assertSame(2, $before['served']['pending']);
        $this->assertSame(['documents'], $before['served']['queues']);

        $this->artisan('ops:hygiene-queues', ['--apply' => true])->assertSuccessful();

        $after = QueueHealth::snapshot();
        $this->assertTrue($after['working']);
        $this->assertSame(0, $after['pending']);
        $this->assertSame(0, $after['served']['pending']);
    }

    public function test_sync_mailboxes_deduplicates_when_connection_already_queued_in_mail_intake(): void
    {
        $user = User::factory()->create();
        $conn = MailboxConnection::query()->create([
            'user_id' => $user->id,
            'provider' => 'microsoft',
            'provider_user_id' => 'ms-dedup-1',
            'email' => 'dedup@nahshon.test',
            'access_token' => 'tok',
            'status' => 'active',
        ]);

        // 두 번 연속 실행해도 mail-intake 에 동일 connectionId 작업은 1건만 들어가야 한다.
        $this->artisan('mailboxes:sync')->assertSuccessful();
        $this->artisan('mailboxes:sync')->assertSuccessful();

        $this->assertSame(1, DB::table('jobs')->where('queue', 'mail-intake')->count());

        // 수동으로 중복이 들어간 경우에도 QueueHygieneService 가 가장 오래된 1건만 남긴다.
        $extraId = $this->insertJob('mail-intake', new SyncMailboxJob($conn->id), minutesAgo: 0);
        $this->assertSame(2, DB::table('jobs')->where('queue', 'mail-intake')->count());

        $res = app(QueueHygieneService::class)->clean(apply: true);
        $this->assertSame(1, $res['duplicate_sync_jobs']);
        $this->assertDatabaseMissing('jobs', ['id' => $extraId]);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'mail-intake')->count());
    }

    public function test_reserved_in_flight_jobs_are_never_deleted_or_rerouted(): void
    {
        $user = User::factory()->create();
        $conn = MailboxConnection::query()->create([
            'user_id' => $user->id,
            'provider' => 'microsoft',
            'provider_user_id' => 'ms-reserved-1',
            'email' => 'reserved@nahshon.test',
            'access_token' => 'tok',
            'status' => 'active',
        ]);
        $queuedEmailDoc = $this->makeDocument('email_attachment', 'queued');

        $reservedSync = $this->insertJob('documents', new SyncMailboxJob($conn->id), minutesAgo: 60, reserved: true);
        $reservedDoc = $this->insertJob('documents', new AnalyzeIntelligentDocumentJob($queuedEmailDoc->id), minutesAgo: 60, reserved: true);

        $res = app(QueueHygieneService::class)->clean(apply: true);
        $this->assertSame(0, $res['orphaned_sync_jobs']);
        $this->assertSame(0, $res['rerouted_document_jobs']);
        $this->assertDatabaseHas('jobs', ['id' => $reservedSync, 'queue' => 'documents']);
        $this->assertDatabaseHas('jobs', ['id' => $reservedDoc, 'queue' => 'documents']);
    }

    private function makeDocument(string $source, string $status): IntelligentDocument
    {
        return IntelligentDocument::query()->create([
            'uuid' => (string) Str::uuid(),
            'source' => $source,
            'disk' => 'local',
            'file_path' => 'document-intelligence/inbox/test/doc.pdf',
            'original_file_name' => 'doc.pdf',
            'stored_file_name' => 'doc.pdf',
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'file_size' => 100,
            'sha256' => hash('sha256', (string) Str::uuid()),
            'title' => 'Test doc',
            'received_at' => now(),
            'ai_status' => $status,
        ]);
    }

    private function insertJob(string $queue, object $job, int $minutesAgo, bool $reserved = false): int
    {
        $ts = time() - ($minutesAgo * 60);

        return (int) DB::table('jobs')->insertGetId([
            'queue' => $queue,
            'payload' => json_encode([
                'uuid' => (string) Str::uuid(),
                'displayName' => $job::class,
                'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
                'data' => [
                    'commandName' => $job::class,
                    'command' => serialize($job),
                ],
            ]),
            'attempts' => $reserved ? 1 : 0,
            'reserved_at' => $reserved ? time() : null,
            'available_at' => $ts,
            'created_at' => $ts,
        ]);
    }

    private function insertFailedJob(string $queue, object $job, \Illuminate\Support\Carbon $failedAt): int
    {
        return (int) DB::table('failed_jobs')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'connection' => 'document-analysis',
            'queue' => $queue,
            'payload' => json_encode([
                'uuid' => (string) Str::uuid(),
                'displayName' => $job::class,
                'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
                'data' => [
                    'commandName' => $job::class,
                    'command' => serialize($job),
                ],
            ]),
            'exception' => 'RuntimeException: test failure',
            'failed_at' => $failedAt->format('Y-m-d H:i:s'),
        ]);
    }
}
