<?php

namespace App\Observers;

use App\Jobs\ProvisionSiteChatWorkspaceJob;
use App\Models\ChatDriveDestination;
use App\Models\Site;

class SiteChatWorkspaceObserver
{
    public function saved(Site|ChatDriveDestination $model): void
    {
        if ($model instanceof Site) {
            if (($model->status ?? 'active') === 'active' && ($model->wasRecentlyCreated || $model->wasChanged('status'))) {
                ProvisionSiteChatWorkspaceJob::dispatch($model->id);
            }

            return;
        }

        // Connecting storage after registering sites must work too. Never refile old attachments.
        if ($model->enabled && ($model->wasRecentlyCreated || $model->wasChanged('enabled'))) {
            Site::where('company_id', $model->company_id)->where('status', 'active')
                ->eachById(fn (Site $site) => ProvisionSiteChatWorkspaceJob::dispatch($site->id));
        }
    }
}
