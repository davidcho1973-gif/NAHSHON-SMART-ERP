<?php

namespace App\Observers;

use App\Jobs\PublishUnifiedAlertToSlackJob;
use App\Models\UnifiedAlert;
use App\Services\Slack\SlackClient;

/**
 * Every alert source already funnels through unified_alerts, so Slack hooks in here once
 * instead of in each module. Re-detection (refreshKnownModules touches last_detected_at on
 * every view) is not news and must not re-publish; only a new alert or a visible change is.
 */
class UnifiedAlertSlackObserver
{
    private const VISIBLE = ['status', 'severity', 'title', 'content', 'site_id', 'metadata'];

    public function saved(UnifiedAlert $alert): void
    {
        if (! SlackClient::enabled()) {
            return;
        }
        if ($alert->wasRecentlyCreated || $alert->wasChanged(self::VISIBLE)) {
            PublishUnifiedAlertToSlackJob::dispatch($alert->id)->afterCommit();
        }
    }
}
