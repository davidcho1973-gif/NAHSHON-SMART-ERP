<?php

namespace Tests\Feature;

use App\Support\ScheduledQueueWork;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ScheduledQueueWorkTest extends TestCase
{
    use DatabaseMigrations;

    public function test_readiness_matches_real_database_pop_including_due_and_retry_boundaries(): void
    {
        $this->freezeSecond();
        $now = now()->getTimestamp();
        foreach (['document-analysis' => 900, 'meeting-analysis' => 1800] as $connection => $retry) {
            config(['queue.connections.'.$connection.'.retry_after' => $retry]);
            foreach ([[null, 0, true], [null, 1, false], [-$retry + 1, -10, false], [-$retry, 10, true], [-$retry - 1, -10, true]] as [$reserved, $available, $expected]) {
                DB::table('jobs')->delete();
                $id = $this->insert('test-ready', $now + $available, $reserved === null ? null : $now + $reserved);
                $this->assertSame($expected, ScheduledQueueWork::available($connection, 'test-ready'));
                // Checking readiness must not claim work or change its attempts.
                $this->assertDatabaseHas('jobs', ['id' => $id, 'attempts' => 0]);
                $job = Queue::connection($connection)->pop('test-ready');
                $this->assertSame($expected, $job !== null);
            }
        }
    }

    public function test_each_scheduled_worker_skips_empty_queues_and_accepts_only_its_own_ready_work(): void
    {
        config(['receipt-inbox.supervised_workers' => false, 'work_followup.enabled' => true]);
        $schedule = new Schedule;
        \Illuminate\Support\Facades\Schedule::swap($schedule);
        $this->app->instance(Schedule::class, $schedule);
        require base_path('routes/console.php');
        $workers = array_values(array_filter($schedule->events(), fn ($event) => str_contains((string) $event->command, 'queue:work ') && str_contains($event->command, '--stop-when-empty')));
        $this->assertCount(8, $workers);
        $paused = $this->insert('documents', now()->timestamp - 100);
        foreach ($workers as $worker) {
            $this->assertFalse($worker->filtersPass($this->app), $worker->command);
            preg_match('/--queue=([^ ]+)/', $worker->command, $matches);
            foreach (explode(',', $matches[1]) as $queue) {
                $id = $this->insert($queue, now()->timestamp);
                $this->assertTrue($worker->filtersPass($this->app), $queue);
                DB::table('jobs')->where('id', $id)->delete();
            }
        }
        $this->assertDatabaseHas('jobs', ['id' => $paused, 'reserved_at' => null, 'attempts' => 0]);
        $followup = collect($workers)->first(fn ($event) => str_contains($event->command, '--queue=work-followup '));
        $this->insert('work-followup', now()->timestamp);
        config(['work_followup.enabled' => false]);
        $this->assertFalse($followup->filtersPass($this->app));
    }

    public function test_database_table_configuration_and_non_database_fallback_are_preserved(): void
    {
        config(['queue.connections.ready-test' => ['driver' => 'database', 'connection' => config('database.default'), 'table' => 'scheduled_queue_test', 'retry_after' => 25]]);
        $schema = DB::connection()->getSchemaBuilder();
        $schema->create('scheduled_queue_test', function ($table): void {
            $table->string('queue');
            $table->integer('available_at');
            $table->integer('reserved_at')->nullable();
        });
        try {
            $this->insert('target', now()->timestamp);
            $this->assertFalse(ScheduledQueueWork::available('ready-test', 'target'));
            DB::table('scheduled_queue_test')->insert(['queue' => 'target', 'available_at' => now()->timestamp + 60, 'reserved_at' => now()->timestamp - 25]);
            $this->assertTrue(ScheduledQueueWork::available('ready-test', 'target'));
            $this->assertFalse(ScheduledQueueWork::available('ready-test', 'other'));
        } finally {
            $schema->drop('scheduled_queue_test');
        }
        config(['queue.connections.ready-test.driver' => 'redis']);
        $this->assertTrue(ScheduledQueueWork::available('ready-test', 'target'));
    }

    private function insert(string $queue, int $available, ?int $reserved = null): int
    {
        return DB::table('jobs')->insertGetId(['queue' => $queue, 'payload' => '{}', 'attempts' => 0, 'available_at' => $available, 'reserved_at' => $reserved, 'created_at' => now()->timestamp]);
    }
}
