<?php

namespace App\Console\Commands;

use App\Jobs\ProcessReceiptInboxItemJob;
use App\Jobs\ScanReceiptInboxJob;
use App\Models\ReceiptInbox;
use App\Models\ReceiptInboxItem;
use Illuminate\Console\Command;

class ScanReceiptInboxes extends Command
{
    protected $signature = 'receipts:scan-inboxes';

    protected $description = 'Scan explicitly enabled company OneDrive receipt inboxes on the dedicated queue';

    public function handle(): int
    {
        ReceiptInbox::where('enabled', true)->where('status', 'active')->orderBy('id')->chunkById(100, function ($rows) {
            foreach ($rows as $inbox) {
                ScanReceiptInboxJob::dispatch($inbox->id);
            }
        });
        // Recover killed item workers with a finite budget, without waking unrelated document jobs.
        ReceiptInboxItem::whereIn('status', ['queued', 'stored', 'analyzing'])->where('attempts', '<', 3)
            ->whereHas('inbox', fn ($q) => $q->where('enabled', true))->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<', now()->toIso8601String()))
            ->where('updated_at', '<', now()->subMinutes(15)->toIso8601String())->orderBy('id')->limit(100)->get()
            ->each(fn ($item) => ProcessReceiptInboxItemJob::dispatch($item->id));

        return self::SUCCESS;
    }
}
