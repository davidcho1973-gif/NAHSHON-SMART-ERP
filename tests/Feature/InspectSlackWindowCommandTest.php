<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Slack\SlackOriginalClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class InspectSlackWindowCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Http::preventStrayRequests();
        Storage::fake('local');
    }

    public function test_command_returns_only_window_metadata_and_never_archives_or_queues_work(): void
    {
        $owner = User::factory()->create(['account_status' => 'active']);
        config(['slack-intake.owner_user_id' => $owner->id, 'slack-intake.channel_id' => 'DTEST123']);
        $client = Mockery::mock(SlackOriginalClient::class);
        $client->shouldReceive('configured')->once()->andReturnTrue();
        $client->shouldReceive('historyWindow')->once()->with('DTEST123', '1796397408.000000', '1796397409.000000')
            ->andReturn(['oldest' => '1796397408.000000', 'latest' => '1796397409.000000',
                'complete' => true, 'message_count' => 1, 'anchors' => ['1796397408.507699'],
                'unexpected_body' => 'PRIVATE_SOURCE']);
        $this->app->instance(SlackOriginalClient::class, $client);

        $this->assertSame(0, Artisan::call('slack:inspect-window', ['oldest' => '1796397408.000000', 'latest' => '1796397409.000000']));
        $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($result['complete']);
        $this->assertSame(['1796397408.507699'], $result['anchors']);
        $this->assertFalse($result['originals_saved']);
        $this->assertFalse($result['cursor_advanced']);
        $this->assertArrayNotHasKey('unexpected_body', $result);
        $this->assertDatabaseCount('slack_original_archives', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        Bus::assertNothingDispatched();
        Http::assertNothingSent();
    }

    public function test_suspended_owner_cannot_query_the_provider(): void
    {
        $owner = User::factory()->create(['account_status' => 'suspended']);
        config(['slack-intake.owner_user_id' => $owner->id]);
        $client = Mockery::mock(SlackOriginalClient::class);
        $client->shouldReceive('configured')->once()->andReturnTrue();
        $client->shouldNotReceive('historyWindow');
        $this->app->instance(SlackOriginalClient::class, $client);

        $this->artisan('slack:inspect-window 1796397408.000000 1796397409.000000')->assertFailed();
        Http::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public function test_provider_failure_never_logs_source_or_credentials_and_returns_failure(): void
    {
        $owner = User::factory()->create(['account_status' => 'active']);
        config(['slack-intake.owner_user_id' => $owner->id]);
        $client = Mockery::mock(SlackOriginalClient::class);
        $client->shouldReceive('configured')->once()->andReturnTrue();
        $client->shouldReceive('historyWindow')->once()->andThrow(new \RuntimeException('PRIVATE_SOURCE_TOKEN'));
        $this->app->instance(SlackOriginalClient::class, $client);

        $this->assertSame(1, Artisan::call('slack:inspect-window', ['oldest' => '1796397408.000000', 'latest' => '1796397409.000000']));
        $this->assertStringNotContainsString('PRIVATE_SOURCE_TOKEN', Artisan::output());
        $this->assertDatabaseCount('slack_original_archives', 0);
        Bus::assertNothingDispatched();
    }
}
