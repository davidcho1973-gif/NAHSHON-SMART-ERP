<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Slack\SlackOriginalClient;
use Illuminate\Console\Command;
use Throwable;

/** Metadata-only prerequisite for bounded intake; never saves originals or advances a cursor. */
class InspectSlackWindow extends Command
{
    protected $signature = 'slack:inspect-window {oldest : Inclusive Slack timestamp, seconds.microseconds}
        {latest : Inclusive upper timestamp, at most seven days after oldest}';

    protected $description = 'Read one bounded window of the configured private Slack DM without archiving or AI';

    public function handle(SlackOriginalClient $slack): int
    {
        if (! $slack->configured() || ! User::query()->whereKey((int) config('slack-intake.owner_user_id'))
            ->where('account_status', 'active')->exists()) {
            $this->error('활성 소유자와 지정 Slack 읽기 연결이 필요합니다.');

            return self::FAILURE;
        }

        try {
            $window = $slack->historyWindow((string) config('slack-intake.channel_id'),
                (string) $this->argument('oldest'), (string) $this->argument('latest'));
            $this->line(json_encode([
                'oldest' => $window['oldest'], 'latest' => $window['latest'],
                'complete' => $window['complete'], 'message_count' => $window['message_count'],
                'anchors' => $window['anchors'], 'originals_saved' => false, 'cursor_advanced' => false,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable) {
            // Provider bodies and private messages must never reach command logs.
            $this->error('지정 Slack 구간을 완전히 확인하지 못했습니다. 연결·기간·조회 한도를 확인해 주세요. 원본 보관과 진행 위치 변경은 실행하지 않았습니다.');

            return self::FAILURE;
        }
    }
}
