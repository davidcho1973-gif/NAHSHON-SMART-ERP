<?php

namespace App\Jobs;

use App\Models\ChatDriveDestination;
use App\Models\Site;
use App\Services\Communication\ChatDriveArchive;
use App\Services\Communication\CommunicationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Site creation, not the first employee visit, owns workspace provisioning. */
class ProvisionSiteChatWorkspaceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 120;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(public int $siteId)
    {
        $this->onConnection('document-analysis')->onQueue('chat-files')->afterCommit();
    }

    public function handle(CommunicationService $communication, ChatDriveArchive $archive): void
    {
        $site = Site::find($this->siteId);
        if (! $site || $site->status !== 'active') {
            return;
        }

        $communication->ensureSiteRooms($site);
        $destination = ChatDriveDestination::where('company_id', $site->company_id)
            ->where('enabled', true)->latest('id')->first();
        if ($destination) {
            $archive->initializeSite($destination, $site);
        }
    }
}
