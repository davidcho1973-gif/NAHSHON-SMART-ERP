<?php

namespace Tests\Feature;

use App\Support\QueueHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 큐와 메일이 배포할 때마다 숫자로 확인되는지 지킨다.
 *
 * 2026-09-06 나손: 문서 AI 분석 작업 85건이 몇 날 며칠 쌓여 있었는데 아무도 몰랐다.
 * 큐 일꾼은 코드가 아니라 배포 환경의 프로세스라, 안 만들면 문서가 「읽는 중」에서
 * 영원히 멈추면서도 화면·스케줄러·저장소는 전부 초록이었다.
 *
 * 메일은 더 고약하다 — 라라벨 기본 메일러가 log 라서, 설정이 틀려도 발송이
 * <b>예외 없이 성공</b>한다. 화면에는 "발송했습니다" 가 뜨고 로그 파일에만 쌓인다.
 * 진단은 이미 /build-version 에 있었는데 배포 로그에 찍히지 않아 아무도 안 봤다.
 */
class QueueAndMailVisibleAtDeployTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_empty_queue_does_not_claim_a_worker_is_running(): void
    {
        // 비어 있을 때는 «일꾼이 있다» 와 «일꾼은 없는데 할 일도 없다» 를 구별할 수 없다.
        // 모르는 것을 안다고 말하면 진단이 거짓말이 된다.
        $snapshot = QueueHealth::snapshot();

        $this->assertTrue($snapshot['known']);
        $this->assertSame(0, $snapshot['pending']);
        $this->assertStringContainsString('알 수 없', $snapshot['message']);
    }

    public function test_work_waiting_past_the_threshold_is_called_out(): void
    {
        $this->queueJob('documents', minutesAgo: QueueHealth::STALE_MINUTES + 5);

        $snapshot = QueueHealth::snapshot();

        $this->assertFalse($snapshot['working'], '오래 기다린 작업은 처리 지연으로 알려야 한다.');
        $this->assertSame(1, $snapshot['pending']);
        $this->assertGreaterThanOrEqual(QueueHealth::STALE_MINUTES, $snapshot['oldest_pending_minutes']);
        $this->assertStringContainsString('queue:work', $snapshot['message']);
    }

    public function test_work_that_just_arrived_is_not_an_alarm(): void
    {
        // 방금 들어온 작업까지 경고하면 매 배포가 빨개지고, 사람은 곧 경고를 무시한다.
        $this->queueJob('documents', minutesAgo: 1);

        $snapshot = QueueHealth::snapshot();

        $this->assertTrue($snapshot['working']);
        $this->assertStringContainsString('처리 중', $snapshot['message']);
    }

    public function test_it_says_which_queue_the_work_is_piling_up_in(): void
    {
        // 「documents 만 쌓였다」와 「전부 쌓였다」는 고칠 자리가 다르다.
        $this->queueJob('documents', minutesAgo: 60);
        $this->queueJob('documents', minutesAgo: 30);
        $this->queueJob('default', minutesAgo: 20);

        $snapshot = QueueHealth::snapshot();

        $this->assertSame(['default' => 1, 'documents' => 2], collect($snapshot['by_queue'])->sortKeys()->all());
    }

    public function test_a_backlog_nobody_listens_to_is_not_a_dead_worker(): void
    {
        // 2026-08-27 에 default 로 들어간 옛 작업 85건. default 는 처리 대상이
        // 아니므로, 이 더미가 아무리 오래돼도
        // «일꾼이 죽었다» 는 뜻이 아니다. 처음엔 줄을 가리지 않고 세어서 일꾼이
        // 정상으로 돌아도 영원히 «일꾼 없음» 이라고 말했다 — 거짓말하는 경고는
        // 곧 통째로 무시당하고, 그때는 진짜 고장도 같이 묻힌다.
        for ($i = 0; $i < 85; $i++) {
            $this->queueJob('default', minutesAgo: 24_198);
        }

        $snapshot = QueueHealth::snapshot();

        $this->assertTrue($snapshot['working'], '아무도 안 듣는 줄이 밀렸다고 일꾼이 죽은 것은 아니다.');
        $this->assertStringNotContainsString('queue:work', $snapshot['message'], '고칠 자리가 아닌 것을 고치라고 말하면 안 된다.');

        // 그렇다고 숨기지도 않는다 — 치워야 할 옛 작업으로 따로 보인다.
        $this->assertSame(85, $snapshot['unserved']['pending']);
        $this->assertSame(['default'], $snapshot['unserved']['queues']);
        $this->assertSame(0, $snapshot['served']['pending']);
        $this->assertStringContainsString('아무도 듣지 않는 줄', $snapshot['message']);
        $this->assertStringContainsString('별개', $snapshot['message']);
    }

    public function test_a_served_queue_delay_is_still_called_out_while_a_legacy_pile_sits_there(): void
    {
        // 두 가지가 동시에 참일 수 있다. 하나가 다른 하나를 가리면 안 된다.
        $this->queueJob(QueueHealth::DOCUMENT_QUEUE, minutesAgo: 90);
        for ($i = 0; $i < 85; $i++) {
            $this->queueJob('default', minutesAgo: 24_198);
        }

        $snapshot = QueueHealth::snapshot();

        $this->assertFalse($snapshot['working']);
        $this->assertStringContainsString('queue:work', $snapshot['message']);
        $this->assertStringContainsString('아무도 듣지 않는 줄', $snapshot['message']);
        $this->assertSame(1, $snapshot['served']['pending']);
        $this->assertSame(85, $snapshot['unserved']['pending']);
        // 합계는 합계대로 남는다 — 배포 로그의 한 줄은 계속 전체를 센다.
        $this->assertSame(86, $snapshot['pending']);
    }

    public function test_the_deploy_check_reads_the_queue_and_mail(): void
    {
        $body = $this->get('/build-version')->assertOk()->json();

        $this->assertArrayHasKey('queue', $body);
        foreach (['known', 'working', 'pending', 'failed', 'oldest_pending_minutes', 'message', 'served', 'unserved', 'served_queues'] as $key) {
            $this->assertArrayHasKey($key, $body['queue']);
        }
        foreach (['queues', 'pending', 'oldest_pending_minutes'] as $key) {
            $this->assertArrayHasKey($key, $body['queue']['served']);
            $this->assertArrayHasKey($key, $body['queue']['unserved']);
        }

        $this->assertArrayHasKey('mail', $body);
        foreach (['ready', 'scheme_ok', 'mailer', 'scheme', 'daily_report_recipients'] as $key) {
            $this->assertArrayHasKey($key, $body['mail']);
        }
    }

    public function test_meeting_backlog_is_monitored_instead_of_mislabeled_as_legacy_work(): void
    {
        $this->queueJob('meetings', minutesAgo: 20);
        $this->queueJob('default', minutesAgo: 100);

        $snapshot = QueueHealth::snapshot();

        $this->assertSame(['meetings'], $snapshot['served']['queues']);
        $this->assertSame(['default'], $snapshot['unserved']['queues']);
        $this->assertFalse($snapshot['working']);
        $this->assertStringContainsString('meetings 큐에 1건', $snapshot['message']);
        $this->assertStringContainsString('장시간 분석', $snapshot['message']);
        $this->assertStringNotContainsString('문서 AI 분석이 전부 멈춥니다', $snapshot['message']);
    }

    public function test_chat_intake_and_analysis_delays_are_monitored_as_active_queues(): void
    {
        $this->queueJob('chat-files', minutesAgo: 20);
        $this->queueJob('chat-analysis', minutesAgo: 25);
        $snapshot = QueueHealth::snapshot();
        $this->assertSame(['chat-analysis', 'chat-files'], $snapshot['served']['queues']);
        $this->assertSame(0, $snapshot['unserved']['pending']);
        $this->assertFalse($snapshot['working']);
        $this->assertStringNotContainsString('아무도 듣지 않는 줄', $snapshot['message']);
    }

    public function test_the_script_reads_them_by_path_not_by_name(): void
    {
        // 이름만으로 찾으면 JSON 앞쪽의 같은 이름을 집는다 — "pending" 은 마이그레이션
        // 블록에도 있어서, 그대로 두면 밀린 작업 85건 대신 마이그레이션 수를 읽는다.
        $script = (string) file_get_contents(base_path('scripts/deploy/check-scheduler.sh'));

        $this->assertStringContainsString('json queue.pending', $script);
        $this->assertStringContainsString('json queue.working', $script);
        $this->assertStringContainsString('json queue.message', $script);
        // 판정에 쓰는 숫자는 «일꾼이 듣는 줄» 것이어야 한다. 세 칸짜리 경로다.
        $this->assertStringContainsString('json queue.served.pending', $script);
        $this->assertStringContainsString('json queue.served.queues', $script);
        $this->assertStringContainsString('json queue.unserved.pending', $script);
        $this->assertStringContainsString('json mail.ready', $script);
        $this->assertStringContainsString('json mail.scheme_ok', $script);

        $this->assertStringNotContainsString('"pending" *: *\\([0-9]*\\)', $script, '이름만 보고 집으면 앞쪽 블록을 읽는다.');
    }

    public function test_mail_intake_backlog_is_reported_as_a_served_queue_delay(): void
    {
        $this->queueJob('mail-intake', minutesAgo: 30);
        $snapshot = QueueHealth::snapshot();
        $this->assertSame(['mail-intake'], $snapshot['served']['queues']);
        $this->assertSame([], $snapshot['unserved']['queues']);
        $this->assertFalse($snapshot['working']);
    }

    public function test_receipt_intake_backlog_is_monitored_without_consuming_paused_documents(): void
    {
        $this->queueJob('receipt-inbox', minutesAgo: 20);
        $this->queueJob('receipt-inbox-scan', minutesAgo: 20);
        $this->queueJob('documents', minutesAgo: 100);
        $snapshot = QueueHealth::snapshot();
        $this->assertSame(['documents', 'receipt-inbox', 'receipt-inbox-scan'], $snapshot['served']['queues']);
        $this->assertSame([], $snapshot['unserved']['queues']);
        $this->assertFalse($snapshot['working']);
        $this->assertSame(3, $snapshot['served']['pending']);
        $this->assertDatabaseCount('jobs', 3);
    }

    public function test_the_deploy_log_line_carries_both(): void
    {
        // 요약은 접혀 있을 수 있다. 한 줄 로그에 남아야 나중에 되짚을 수 있다.
        $script = (string) file_get_contents(base_path('scripts/deploy/check-scheduler.sh'));

        foreach (['queue_working=', 'queue_pending=', 'queue_oldest_min=', 'queue_failed=', 'queue_served_pending=', 'queue_served_oldest_min=', 'queue_served_queues=', 'mail_ready=', 'mail_recipients='] as $field) {
            $this->assertStringContainsString($field, $script);
        }
    }

    public function test_the_script_reports_delay_without_claiming_a_dead_worker(): void
    {
        $script = (string) file_get_contents(base_path('scripts/deploy/check-scheduler.sh'));

        // 대기 시간은 지연 증거이며, 워커 사망이나 특정 인프라 변경의 근거가 아니다.
        $this->assertStringContainsString('title=큐 처리 지연', $script);
        $this->assertStringNotContainsString('큐 일꾼이 멈춤', $script);
        $this->assertStringNotContainsString('Scale to Zero', $script);
        $this->assertStringNotContainsString('문서 AI 분석이 전부 멈춰', $script);
        $this->assertStringContainsString('MAIL_SCHEME', $script);
        // 설정은 맞는데 받는 사람이 0명이면 발송은 «성공» 하고 아무 데도 안 간다.
        $this->assertStringContainsString('받는 사람이 없음', $script);
    }

    public function test_the_two_conditions_get_two_different_warnings(): void
    {
        // «처리 대상 큐가 지연됐다» 와 «처리 대상 밖의 큐에 작업이 남았다» 는 다르다.
        // 한 경고로 뭉쳐 놓으면, 일꾼을 제대로 만들어 놓고도 경고가 안 사라져서
        // 사장님이 «고쳐도 안 되네» 로 읽고 되돌리게 된다.
        $script = (string) file_get_contents(base_path('scripts/deploy/check-scheduler.sh'));

        $this->assertStringContainsString('title=큐 처리 지연', $script);
        $this->assertStringContainsString('title=아무도 듣지 않는 큐', $script);
        $this->assertStringContainsString('일꾼 문제가 아니라', $script);

        // 실패 기록은 모든 큐의 누적 이력이며 현재 미완료 문서 수가 아니다.
        $this->assertStringContainsString('::notice title=실패 기록 누적', $script);
        $this->assertStringNotContainsString('그 문서들은 다시 돌리지 않으면', $script);
        $this->assertStringNotContainsString('queue_documents_pending=', $script);
    }

    public function test_a_failed_read_does_not_turn_the_deploy_red(): void
    {
        // 이 스크립트의 첫 줄에 적힌 약속은 «배포를 실패시키지 않는다» 이다.
        // 그런데 set -e 아래에서 값 읽기가 실패하면 그 약속을 진단 도구가 스스로 깬다 —
        // 경고만 하기로 한 단계가 배포를 빨갛게 만들고, 사람은 곧 그 빨간 X 를 무시한다.
        $script = (string) file_get_contents(base_path('scripts/deploy/check-scheduler.sh'));

        $this->assertStringContainsString('set -euo pipefail', $script);
        $this->assertMatchesRegularExpression(
            '/\}\s*"\$1"\s*2>\/dev\/null\s*\|\|\s*true|2>\/dev\/null \|\| true/',
            $script,
            '값을 못 읽어도 «값 없음» 으로 끝나야 한다.',
        );
    }

    private function queueJob(string $queue, int $minutesAgo): void
    {
        $at = time() - ($minutesAgo * 60);

        DB::table('jobs')->insert([
            'queue' => $queue,
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $at,
            'created_at' => $at,
        ]);
    }
}
