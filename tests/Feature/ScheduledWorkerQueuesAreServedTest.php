<?php

namespace Tests\Feature;

use App\Support\QueueHealth;
use Tests\TestCase;

/**
 * 일꾼이 듣는 큐 이름이 두 곳에 있다: routes/console.php 의 `queue:work … --queue=` 와
 * QueueHealth::SERVED_QUEUES. 한쪽에만 큐를 더하면(2026-12-04 slack-alerts 를 더하다 발견)
 * 실제로는 처리되는 일이 배포 점검에서 «아무도 안 듣는 일» 로 보고된다.
 * 'documents' 는 Laravel Cloud 의 상시 워커가 들으므로 console.php 에 없을 수 있다 — 그래서 한 방향만 잠근다.
 */
class ScheduledWorkerQueuesAreServedTest extends TestCase
{
    public function test_every_queue_a_scheduled_worker_listens_to_is_counted_as_served(): void
    {
        $console = file_get_contents(base_path('routes/console.php'));
        preg_match_all('/queue:work\s+\S+\s+--queue=([A-Za-z0-9_,-]+)/', $console, $m);
        $scheduled = collect($m[1])->flatMap(fn (string $list): array => explode(',', $list))->unique()->values()->all();

        $this->assertNotEmpty($scheduled);
        $this->assertSame([], array_values(array_diff($scheduled, QueueHealth::SERVED_QUEUES)),
            'routes/console.php 의 워커가 듣는 큐는 QueueHealth::SERVED_QUEUES 에도 있어야 합니다.');
    }
}
