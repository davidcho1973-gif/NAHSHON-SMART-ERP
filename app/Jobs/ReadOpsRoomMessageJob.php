<?php

namespace App\Jobs;

use App\Models\CommunicationMessage;
use App\Services\Ops\OpsRoomAutoReader;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * 현장 상황실 메시지 자동 판독 — 전용 DB 큐(ops-intake)에서 처리한다.
 *
 * 예전에는 ->afterResponse() 로 웹 요청 프로세스 안에서 돌렸는데, PHP-FPM 실행 시간
 * 제한이나 컨테이너 재시작에 걸리면 판독이 조용히 유실되었고, 같은 트랜잭션의
 * 첨부파일 커밋 시점과도 엇갈릴 수 있었다.
 */
class ReadOpsRoomMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const CONNECTION = 'document-analysis';

    public const QUEUE = 'ops-intake';

    public int $timeout = 300;

    public int $tries = 1;

    public function __construct(public int $messageId)
    {
        $this->onConnection(self::CONNECTION)->onQueue(self::QUEUE);
    }

    public function handle(OpsRoomAutoReader $reader): void
    {
        $message = CommunicationMessage::with(['room', 'files'])->find($this->messageId);
        if (! $message) {
            return;
        }

        config(['services.gemini.timeout' => max(120, (int) config('services.gemini.timeout'))]);

        $reader->handle($message);
    }
}
