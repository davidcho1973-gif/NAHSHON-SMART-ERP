<?php

namespace Tests\Feature;

use App\Models\MicrosoftFileConnection;
use App\Models\SlackIntakeFeed;
use App\Models\User;
use App\Services\Slack\SlackIncrementalIntake;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class SlackOriginalSyncCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_status_is_read_only_and_disable_is_explicit(): void
    {
        $service = Mockery::mock(SlackIncrementalIntake::class);
        $service->shouldReceive('status')->twice()->andReturn(['enabled' => false]);
        $service->shouldReceive('disable')->once()->andReturnNull();
        $this->app->instance(SlackIncrementalIntake::class, $service);
        $this->artisan('slack:configure-original-sync')->expectsOutput('{"enabled":false}')->assertSuccessful();
        $this->artisan('slack:configure-original-sync disable')->assertSuccessful();
    }

    public function test_enable_requires_exact_owner_connection_and_explicit_start(): void
    {
        $owner = User::factory()->create(['account_status' => 'active']);
        $other = User::factory()->create();
        config(['slack-intake.owner_user_id' => $owner->id]);
        $connection = MicrosoftFileConnection::create(['user_id' => $owner->id, 'provider_user_id' => 'owner',
            'drive_id' => 'drive', 'client_id' => 'client', 'status' => 'active']);
        $foreign = MicrosoftFileConnection::create(['user_id' => $other->id, 'provider_user_id' => 'other',
            'drive_id' => 'other-drive', 'client_id' => 'client', 'status' => 'active']);
        $service = Mockery::mock(SlackIncrementalIntake::class);
        $service->shouldReceive('enable')->once()->withArgs(fn ($c, $u, $from) => $c->id === $connection->id
            && $u->id === $owner->id && $from === '1796397408.000000')->andReturn(new SlackIntakeFeed);
        $service->shouldReceive('status')->once()->andReturn(['enabled' => true]);
        $this->app->instance(SlackIncrementalIntake::class, $service);
        $this->artisan('slack:configure-original-sync', ['action' => 'enable', '--connection' => $foreign->id, '--from' => '1796397408.000000'])->assertFailed();
        $this->artisan('slack:configure-original-sync', ['action' => 'enable', '--connection' => $connection->id])->assertFailed();
        $this->artisan('slack:configure-original-sync', ['action' => 'status', '--from' => '1796397408.000000'])->assertFailed();
        $this->artisan('slack:configure-original-sync', ['action' => 'enable', '--connection' => $connection->id, '--from' => '1796397408.000000'])->assertSuccessful();
    }

    public function test_poll_failure_never_discloses_provider_error(): void
    {
        $service = Mockery::mock(SlackIncrementalIntake::class);
        $service->shouldReceive('poll')->once()->andThrow(new \RuntimeException('provider-secret-and-private-body'));
        $this->app->instance(SlackIncrementalIntake::class, $service);
        $this->artisan('slack:sync-originals')->doesntExpectOutputToContain('provider-secret')
            ->expectsOutputToContain('Slack 자동 원본 보관을 진행하지 못했습니다.')->assertFailed();
    }

    public function test_scheduler_registers_only_configured_poll_without_querying_database(): void
    {
        foreach ([false, true] as $enabled) {
            config(['slack-intake.enabled' => $enabled]);
            $schedule = new Schedule;
            $this->app->instance(Schedule::class, $schedule);
            \Illuminate\Support\Facades\Schedule::swap($schedule);
            DB::flushQueryLog();
            DB::enableQueryLog();
            require base_path('routes/console.php');
            $this->assertSame([], DB::getQueryLog());
            DB::disableQueryLog();
            $events = collect($schedule->events())->filter(fn ($event) => str_contains($event->command ?? '', 'slack:sync-originals'));
            $this->assertCount($enabled ? 1 : 0, $events);
            if ($enabled) {
                $this->assertSame('*/10 * * * *', $events->first()->expression);
                $this->assertTrue($events->first()->withoutOverlapping);
                $this->assertTrue($events->first()->runInBackground);
            }
        }
    }

    public function test_owner_page_reports_automatic_state_without_provider_calls_and_hides_it_from_other_users(): void
    {
        Http::preventStrayRequests();
        $owner = User::factory()->create(['account_status' => 'active', 'access_role' => 'super_admin']);
        $other = User::factory()->create(['account_status' => 'active', 'access_role' => 'super_admin']);
        config(['slack-intake.owner_user_id' => $owner->id]);
        $service = Mockery::mock(SlackIncrementalIntake::class);
        $service->shouldReceive('status')->once()->andReturn(['exists' => true, 'enabled' => true,
            'configured' => true, 'connection_active' => true, 'folder_name' => 'owner-only-folder',
            'last_error' => null, 'counts' => ['queued' => 1, 'processing' => 1, 'failed' => 0]]);
        $this->app->instance(SlackIncrementalIntake::class, $service);
        $this->actingAs($owner)->get('/personal-drive')->assertOk()->assertSee('자동 보관이 켜져 있습니다')
            ->assertSee('대기·처리 중 2건')->assertSee('owner-only-folder');
        $this->actingAs($other)->get('/personal-drive')->assertOk()->assertDontSee('owner-only-folder')
            ->assertDontSee('자동 보관이 켜져 있습니다');
        Http::assertNothingSent();
    }
}
