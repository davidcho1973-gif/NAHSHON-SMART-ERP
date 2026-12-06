<?php

namespace App\Jobs;

use App\Models\ReceiptInboxItem;
use App\Services\ReceiptInbox\ReceiptInboxProcessor;
use App\Services\ReceiptInbox\ReceiptInboxService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ProcessReceiptInboxItemJob implements ShouldQueue
{
    use Dispatchable,InteractsWithQueue,Queueable;

    public int $timeout = 720;

    public int $tries = 3;

    public bool $failOnTimeout = true;

    public array $backoff = [60, 300];

    public function __construct(public int $itemId)
    {
        $this->onConnection('document-analysis')->onQueue('receipt-inbox');
    }

    public function handle(ReceiptInboxProcessor $processor): void
    {
        $processor->process($this->itemId);
    }

    public function failed(\Throwable $e): void
    {
        ReceiptInboxItem::whereKey($this->itemId)->whereIn('status', ['queued', 'stored', 'analyzing', 'failed'])
            ->update(['status' => 'failed', 'lease_until' => null, 'error' => app(ReceiptInboxService::class)->safeError($e)]);
    }
}
