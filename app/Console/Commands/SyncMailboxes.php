<?php

namespace App\Console\Commands;

use App\Jobs\SyncMailboxJob;
use App\Models\MailboxConnection;
use App\Services\Ops\QueueHygieneService;
use Illuminate\Console\Command;

class SyncMailboxes extends Command
{
    protected $signature = 'mailboxes:sync';

    protected $description = 'Queue incremental synchronization for connected business mailboxes';

    public function handle(QueueHygieneService $hygiene): int
    {
        MailboxConnection::query()->whereIn('status', ['active', 'error'])->pluck('id')
            ->each(function (int $id) use ($hygiene): void {
                // Skip if an unreserved SyncMailboxJob for this connection is already waiting in mail-intake.
                if ($hygiene->hasPendingMailboxSync($id)) {
                    return;
                }
                SyncMailboxJob::dispatch($id);
            });

        return self::SUCCESS;
    }
}
