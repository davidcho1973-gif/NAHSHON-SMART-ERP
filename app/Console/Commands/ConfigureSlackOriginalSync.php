<?php

namespace App\Console\Commands;

use App\Models\MicrosoftFileConnection;
use App\Models\User;
use App\Services\Slack\SlackIncrementalIntake;
use Illuminate\Console\Command;
use Throwable;

class ConfigureSlackOriginalSync extends Command
{
    protected $signature = 'slack:configure-original-sync {action=status : status, enable or disable}
        {--connection= : Configured owner personal OneDrive connection ID}
        {--from= : Fixed initial Slack timestamp, at most seven days ago for a new feed}';

    protected $description = 'Inspect or explicitly enable the single configured Slack DM original archive';

    public function handle(SlackIncrementalIntake $intake): int
    {
        try {
            $action = (string) $this->argument('action');
            if (! in_array($action, ['status', 'enable', 'disable'], true)
                || ($action !== 'enable' && ($this->option('connection') !== null || $this->option('from') !== null))) {
                throw new \RuntimeException;
            }
            if ($action === 'enable') {
                $connectionId = (string) $this->option('connection');
                $from = (string) $this->option('from');
                if (! ctype_digit($connectionId) || (int) $connectionId < 1
                    || ! preg_match('/^[0-9]{10}\.[0-9]{6}$/D', $from)) {
                    throw new \RuntimeException;
                }
                $owner = User::find((int) config('slack-intake.owner_user_id'));
                $connection = $owner ? MicrosoftFileConnection::where('user_id', $owner->id)->find((int) $connectionId) : null;
                if (! $owner || ! $connection) {
                    throw new \RuntimeException;
                }
                $intake->enable($connection, $owner, $from);
            } elseif ($action === 'disable') {
                $intake->disable();
            }
            $this->line(json_encode($intake->status(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Slack 자동 보관 설정을 완료하지 못했습니다. action, --connection, --from 및 연결·고정 보관 위치·워커 설정을 확인해 주세요.');

            return self::FAILURE;
        }
    }
}
