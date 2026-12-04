<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/** Link an ERP login to a Slack account when their e-mails differ (automatic linking matches e-mail only). */
class SlackLinkUserCommand extends Command
{
    protected $signature = 'slack:link-user {email : ERP 로그인 이메일} {slack_user_id : Slack 사용자 ID (예: U0C1T16DFGW)}';

    protected $description = 'ERP 사용자와 Slack 계정을 연결합니다';

    public function handle(): int
    {
        $user = User::query()->whereRaw('lower(email) = ?', [strtolower((string) $this->argument('email'))])->first();
        if (! $user) {
            $this->error('그 이메일의 ERP 사용자가 없습니다.');

            return self::FAILURE;
        }

        $slackId = (string) $this->argument('slack_user_id');
        $taken = User::query()->where('slack_user_id', $slackId)->whereKeyNot($user->id)->first();
        if ($taken) {
            $this->error("이 Slack 계정은 이미 {$taken->email} 에 연결돼 있습니다.");

            return self::FAILURE;
        }

        $user->forceFill(['slack_user_id' => $slackId])->save();
        $this->info("{$user->name} ({$user->email}) ↔ Slack {$slackId} 연결 완료");

        return self::SUCCESS;
    }
}
