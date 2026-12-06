<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Models\User;
use App\Models\WorkFollowupEvent;
use App\Services\WorkFollowup\WorkFollowupService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Also reruns the core regressions under the production CI UTC database session. */
class WorkFollowupTimezoneTest extends WorkFollowupCoreTest
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'America/Phoenix']);
        date_default_timezone_set('America/Phoenix');
        DB::statement("SET TIME ZONE 'UTC'");
    }

    public function test_offsets_survive_both_database_sessions_and_cron_selects_only_due_rows(): void
    {
        $site = Site::firstOrFail();
        $actor = User::firstOrFail();
        $service = app(WorkFollowupService::class);
        foreach (['UTC', 'America/New_York'] as $index => $timezone) {
            DB::statement("SET TIME ZONE '".$timezone."'");
            $at = CarbonImmutable::parse('2026-12-07T12:00:00Z')->addDays($index * 10);
            $this->travelTo($at);
            $dated = $service->track($actor, ['site_id' => $site->id, 'source_type' => 'manual', 'source_id' => 'date-'.$index,
                'title' => 'Site date boundary', 'due_at' => '2026-12-10', 'is_sample' => true]);
            $this->assertSame('2026-12-11T04:59:59+00:00', $dated->fresh()->due_at->utc()->format('Y-m-d\TH:i:sP'));
            $row = $service->track($actor, ['site_id' => $site->id, 'source_type' => 'manual', 'source_id' => 'hour-'.$index,
                'title' => 'One hour deadline', 'due_at' => $at->addHour()->toIso8601String()]);
            $this->assertTrue($row->fresh()->next_check_at->equalTo($at->addHour()));
            $this->assertTrue($row->fresh()->last_progress_at->equalTo($at));
            $event = WorkFollowupEvent::create(['work_followup_id' => $row->id, 'event_key' => 'timezone-'.$index,
                'kind' => 'progress', 'message' => 'Synthetic instant', 'created_at' => $at->setTimezone('America/Phoenix')]);
            $this->assertTrue($event->fresh()->created_at->equalTo($at));
            $this->assertSame(0, $service->runDue()['checked']);
            $this->travelTo($at->addHour());
            $this->assertSame(1, $service->runDue()['checked']);
            $this->assertTrue($row->fresh()->last_checked_at->equalTo($at->addHour()));
            $row->update(['status' => 'completed', 'next_check_at' => null]);
        }
    }
}
