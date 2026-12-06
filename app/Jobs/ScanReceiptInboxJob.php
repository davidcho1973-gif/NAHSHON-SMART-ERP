<?php

namespace App\Jobs;

use App\Services\ReceiptInbox\ReceiptInboxService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ScanReceiptInboxJob implements ShouldQueue
{
    use Dispatchable,InteractsWithQueue,Queueable;

    public int $timeout = 240;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(public int $inboxId)
    {
        $this->onConnection('document-analysis')->onQueue('receipt-inbox');
    }

    public function handle(ReceiptInboxService $service): void
    {
        $service->scan($this->inboxId);
    }
}
