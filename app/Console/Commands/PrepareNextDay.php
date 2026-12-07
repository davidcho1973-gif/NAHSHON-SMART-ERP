<?php

namespace App\Console\Commands;

use App\Services\Ops\NextDayPlanner;
use Illuminate\Console\Command;

/** 다음 날 준비: «내일 할 일» 위험 작업 안전계획 초안, 계획·보고가 없으면 확인 메시지(NextDayPlanner). */
class PrepareNextDay extends Command
{
    protected $signature = 'ops:prepare-next-day';

    protected $description = '내일 위험 작업의 AI 안전계획 초안을 만들고, 내일 계획·오늘 보고가 없으면 현장 방에 확인 메시지를 보냅니다';

    public function handle(NextDayPlanner $planner): int
    {
        if (! config('ops.next_day.enabled', true)) {
            $this->line('다음 날 준비가 꺼져 있습니다(OPS_NEXT_DAY=false).');

            return self::SUCCESS;
        }
        $this->line(json_encode($planner->run(), JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
