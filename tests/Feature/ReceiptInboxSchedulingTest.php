<?php

namespace Tests\Feature;

use App\Jobs\ProcessReceiptInboxItemJob;
use App\Jobs\ScanReceiptInboxJob;
use App\Services\ReceiptInbox\ReceiptInboxService;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class ReceiptInboxSchedulingTest extends TestCase
{
    // Database cache locks must exercise genuine duplicate-key acquisition outside
    // a wrapping test transaction, just as independent scheduler processes do.
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.connections.document-analysis.after_commit' => false]);
    }

    public function test_receipt_dispatch_and_consumers_start_before_foreground_housekeeping(): void
    {
        $events = $this->scheduleFor(false);
        $this->assertStringEndsWith('receipts:scan-inboxes', $events[0]->command);
        $this->assertFalse($events[0]->withoutOverlapping);
        $this->assertSame('* * * * *', $events[0]->expression);

        foreach ([1 => ['receipt-inbox-scan', 240, 5], 2 => ['receipt-inbox', 720, 15]] as $index => [$queue, $timeout, $lockMinutes]) {
            $worker = $events[$index];
            $this->assertStringContainsString('--queue='.$queue.' ', $worker->command);
            $this->assertStringContainsString('--sleep=1 --max-time=55', $worker->command);
            $this->assertStringNotContainsString('--stop-when-empty', $worker->command);
            $this->assertStringNotContainsString('--queue=documents', $worker->command);
            $this->assertTrue($worker->runInBackground);
            $this->assertSame($lockMinutes, $worker->expiresAt);
            // A last-second job may continue beyond max-time. Never expire its
            // scheduler mutex before the worker's maximum allowed lifetime.
            $this->assertGreaterThan($timeout + 55, $worker->expiresAt * 60);
        }
    }

    public function test_supervised_mode_keeps_dispatch_but_removes_only_receipt_scheduler_consumers(): void
    {
        $fallback = $this->scheduleFor(false);
        $supervised = $this->scheduleFor(true);
        $this->assertSame(count($fallback) - 2, count($supervised));
        $this->assertStringEndsWith('receipts:scan-inboxes', $supervised[0]->command);
        $this->assertFalse($supervised[0]->withoutOverlapping);
        $this->assertSame('* * * * *', $supervised[0]->expression);

        $commands = array_map(fn ($event) => $event->command, $supervised);
        $expected = array_map(fn ($event) => $event->command,
            array_values(array_filter($fallback, fn ($event) => ! str_contains((string) $event->command, '--queue=receipt-inbox'))));
        $this->assertSame($expected, $commands);
        foreach ($commands as $command) {
            $this->assertStringNotContainsString('--queue=receipt-inbox', (string) $command);
            $this->assertStringNotContainsString('--queue=documents', (string) $command);
        }
    }

    private function scheduleFor(bool $supervised): array
    {
        config(['receipt-inbox.supervised_workers' => $supervised]);
        $schedule = new Schedule(config('app.timezone'));
        $this->app->instance(Schedule::class, $schedule);
        \Illuminate\Support\Facades\Schedule::swap($schedule);
        require base_path('routes/console.php');

        return $schedule->events();
    }

    public function test_real_shared_cache_coalesces_queued_scans_and_releases_on_processing(): void
    {
        config(['cache.default' => 'array']);
        $this->assertInstanceOf(DatabaseStore::class, (new ScanReceiptInboxJob(41))->uniqueVia()->getStore());

        ScanReceiptInboxJob::dispatch(41);
        // Simulate another web/scheduler cache instance. A local default cache
        // cannot be the mechanism keeping the second request out of the queue.
        Cache::forgetDriver('array');
        ScanReceiptInboxJob::dispatch(41);
        ScanReceiptInboxJob::dispatch(42);
        $this->assertSame(2, DB::table('jobs')->where('queue', 'receipt-inbox-scan')->count());

        $service = Mockery::mock(ReceiptInboxService::class);
        $service->shouldReceive('scan')->once()->with(41)->andReturnUsing(function (): void {
            // Release before work starts, not only on success: after interruption,
            // the next tick can retry this inbox subject to its SQL lease.
            ScanReceiptInboxJob::dispatch(41);
            $this->assertSame(3, DB::table('jobs')->where('queue', 'receipt-inbox-scan')->count());
        });
        $this->app->instance(ReceiptInboxService::class, $service);
        $job = Queue::connection('document-analysis')->pop('receipt-inbox-scan');
        $job->fire();
        $this->assertTrue($job->isDeleted());
        ScanReceiptInboxJob::dispatch(41);
        $this->assertSame(2, DB::table('jobs')->where('queue', 'receipt-inbox-scan')->count());
    }

    public function test_scan_worker_accepts_work_after_empty_poll_without_consuming_ai_or_documents(): void
    {
        ProcessReceiptInboxItemJob::dispatch(9001);
        $pausedId = DB::table('jobs')->insertGetId(['queue' => 'documents', 'payload' => '{}', 'attempts' => 0,
            'reserved_at' => null, 'available_at' => time(), 'created_at' => time()]);
        $service = Mockery::mock(ReceiptInboxService::class);
        $service->shouldReceive('scan')->once()->with(43)->andReturnNull();
        $this->app->instance(ReceiptInboxService::class, $service);
        $loops = 0;
        Event::listen(Looping::class, function () use (&$loops): void {
            if (++$loops === 2) {
                ScanReceiptInboxJob::dispatch(43);
            }
        });

        // A real worker starts with an empty scan queue. The next loop receives
        // a new job; stop-when-empty would have returned before it existed.
        $exit = Artisan::call('queue:work', ['connection' => 'document-analysis', '--queue' => 'receipt-inbox-scan',
            '--sleep' => 0, '--max-time' => 5, '--max-jobs' => 1, '--tries' => 3, '--timeout' => 240,
            '--memory' => 512]); // PHPUnit's full migrated application exceeds a normal worker's 128 MB budget.
        $this->assertSame(0, $exit);
        $this->assertSame(2, $loops);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'receipt-inbox-scan')->count());
        $this->assertSame(1, DB::table('jobs')->where('queue', 'receipt-inbox')->whereNull('reserved_at')->where('attempts', 0)->count());
        $this->assertDatabaseHas('jobs', ['id' => $pausedId, 'queue' => 'documents', 'reserved_at' => null, 'attempts' => 0]);
    }
}
