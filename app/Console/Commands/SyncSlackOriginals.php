<?php

namespace App\Console\Commands;

use App\Services\Slack\SlackIncrementalIntake;
use Illuminate\Console\Command;
use Throwable;

class SyncSlackOriginals extends Command
{
    protected $signature = 'slack:sync-originals';

    protected $description = 'Discover one bounded window of the configured Slack DM and queue original-only archives';

    public function handle(SlackIncrementalIntake $intake): int
    {
        try {
            $this->line(json_encode($intake->poll(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Slack 자동 원본 보관을 진행하지 못했습니다. 연결·고정 보관 위치·워커 설정을 확인해 주세요.');

            return self::FAILURE;
        }
    }
}
