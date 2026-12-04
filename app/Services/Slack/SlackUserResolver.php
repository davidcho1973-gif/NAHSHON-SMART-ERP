<?php

namespace App\Services\Slack;

use App\Models\User;
use Throwable;

/**
 * A Slack person is an ERP user only through users.slack_user_id. The first time an unknown
 * Slack ID acts, we ask Slack for the account e-mail and link it if exactly that ERP login exists.
 * When the two e-mails differ (e.g. Slack kim@company-chat.example, ERP kim@company.example) an
 * admin links them once with `php artisan slack:link-user`.
 */
class SlackUserResolver
{
    public function __construct(private readonly SlackClient $slack) {}

    public function resolve(string $slackUserId): ?User
    {
        $user = User::query()->where('slack_user_id', $slackUserId)->first();
        if ($user) {
            return $user;
        }

        try {
            $email = $this->slack->userEmail($slackUserId);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        if ($email === null) {
            return null;
        }

        $user = User::query()->whereRaw('lower(email) = ?', [$email])->whereNull('slack_user_id')->first();
        $user?->forceFill(['slack_user_id' => $slackUserId])->save();

        return $user;
    }
}
