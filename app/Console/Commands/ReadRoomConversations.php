<?php

namespace App\Console\Commands;

use App\Services\Ops\RoomConversationReader;
use Illuminate\Console\Command;

/** 회사 대화방 전체를 묶어 읽고 업무 모듈로 보낸다(RoomConversationReader). */
class ReadRoomConversations extends Command
{
    protected $signature = 'ops:read-rooms';

    protected $description = '모든 대화방의 새 대화를 판독해 공정·조달·인력·재무 등으로 보냅니다';

    public function handle(RoomConversationReader $reader): int
    {
        if (! config('ops.read_rooms.enabled', true)) {
            $this->line('대화방 판독이 꺼져 있습니다(OPS_READ_ROOMS=false).');

            return self::SUCCESS;
        }

        config(['services.gemini.timeout' => max(120, (int) config('services.gemini.timeout'))]);
        $r = $reader->run();
        $this->line(json_encode($r, JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
