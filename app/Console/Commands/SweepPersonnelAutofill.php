<?php

namespace App\Console\Commands;

use App\Services\Hr\PersonnelAutofill;
use Illuminate\Console\Command;

/**
 * 인사 빈칸 점검 — 한 번 보고 끝내지 않는다(오너 지시 2026-12-06).
 *
 * 문서가 분석될 때 바로 직원 정보로 흐르지만, 그때 아직 직원이 없었거나, 이 기능 전에
 * 분석된 서류이거나, 거두다 실패한 경우가 남는다. 매시간 그 셋을 다시 훑고, 그래도
 * 비어 있는 사람은 회사마다 알림 하나로 알린다. 멱등이라 몇 번 돌려도 안전하다.
 */
class SweepPersonnelAutofill extends Command
{
    protected $signature = 'hr:autofill-sweep
        {--reanalyze=10 : 이 기능 전에 분석된 여권·비자·항공권 문서를 회당 몇 개까지 다시 읽힐지 (0 이면 안 함)}';

    protected $description = '여권·비자·I-94·항공권에서 읽은 값으로 직원 정보 빈칸을 다시 채우고, 남은 빈칸을 알린다';

    public function handle(PersonnelAutofill $autofill): int
    {
        $stats = $autofill->sweep(max(0, (int) $this->option('reanalyze')));
        $this->line(json_encode($stats, JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
