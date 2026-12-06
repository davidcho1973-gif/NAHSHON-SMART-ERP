<?php

namespace App\Jobs;

use App\Services\ReceiptInbox\ReceiptInboxService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

class ScanReceiptInboxJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable,InteractsWithQueue,Queueable;

    public int $timeout = 240;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public int $uniqueFor = 300;

    public function __construct(public int $inboxId)
    {
        $this->onConnection('document-analysis')->onQueue('receipt-inbox-scan');
    }

    public function uniqueId(): string
    {
        return (string) $this->inboxId;
    }

    public function uniqueVia(): Repository
    {
        // Web and scheduler containers may use local file caches. Coalesce queued
        // scans in shared storage; the SQL inbox lease protects work after dequeue.
        return Cache::store('database');
    }

    public function handle(ReceiptInboxService $service): void
    {
        $service->scan($this->inboxId);
    }
}
