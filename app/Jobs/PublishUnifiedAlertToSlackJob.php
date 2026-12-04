<?php

namespace App\Jobs;

use App\Models\UnifiedAlert;
use App\Services\Slack\SlackAlertPublisher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Slack being down must never roll back or slow the ERP write that raised the alert. */
class PublishUnifiedAlertToSlackJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public int $alertId)
    {
        $this->onConnection('document-analysis')->onQueue('slack-alerts');
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(SlackAlertPublisher $publisher): void
    {
        $alert = UnifiedAlert::query()->find($this->alertId);
        if ($alert) {
            $publisher->publish($alert);
        }
    }
}
