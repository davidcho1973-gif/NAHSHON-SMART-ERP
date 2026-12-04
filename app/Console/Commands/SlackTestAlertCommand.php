<?php

namespace App\Console\Commands;

use App\Services\Alerts\UnifiedAlertService;
use App\Services\Slack\SlackAlertPublisher;
use App\Services\Slack\SlackClient;
use Illuminate\Console\Command;

/**
 * End-to-end check: raises a real (clearly labelled) unified alert and posts it to one channel.
 * Pressing its buttons in Slack goes through the same signature, user and permission path as any alert.
 */
class SlackTestAlertCommand extends Command
{
    protected $signature = 'slack:test-alert {channel : Slack 채널 ID}';

    protected $description = 'Slack 연동 확인용 테스트 알림을 한 채널에 올립니다';

    public function handle(UnifiedAlertService $alerts, SlackAlertPublisher $publisher): int
    {
        if (! SlackClient::enabled()) {
            $this->error('SLACK_BOT_USER_OAUTH_TOKEN 과 SLACK_SIGNING_SECRET 이 설정되지 않았습니다.');

            return self::FAILURE;
        }

        $alert = $alerts->emit('slack-test:'.now()->format('YmdHis'), [
            'source_module' => 'SYS',
            'event_type' => 'slack_test',
            'severity' => 'warning',
            'title' => '[테스트] Slack 연동 확인 알림',
            'content' => '버튼을 눌러 보세요. [완료]를 누르면 ERP 알림센터의 이 알림이 완료로 바뀌고, 누가 눌렀는지 기록됩니다.',
            'action_url' => '/smart-company#alerts',
        ]);
        $publisher->publishTo($alert, (string) $this->argument('channel'));
        $this->info("알림 {$alert->alert_code} 를 올렸습니다.");

        return self::SUCCESS;
    }
}
