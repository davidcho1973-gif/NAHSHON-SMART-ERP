<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Models\SlackAlertMessage;
use App\Models\SlackChannelRoute;
use App\Models\UnifiedAlert;
use App\Models\User;
use App\Services\Alerts\UnifiedAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Slack 은 통합 알림(unified_alerts)의 전달 통로다. 지키는 것:
 * - 설정이 없으면 Slack 을 전혀 부르지 않는다(배포만으로 켜지지 않는다).
 * - 새 알림만 올리고, 다시 감지된 같은 알림은 다시 올리지 않는다.
 * - 버튼 요청은 Slack 서명이 맞아야만 받고, 누른 사람의 ERP 권한으로 다시 판단한다.
 * - 누가 어디서(Slack) 바꿨는지가 알림 한 곳에 남는다.
 */
class SlackAlertDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test_signing_secret';

    private const CHANNEL = 'C0KITCHEN';

    private Site $site;

    private Site $otherSite;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.slack.notifications.bot_user_oauth_token' => 'xoxb-test',
            'services.slack.signing_secret' => self::SECRET,
            'queue.connections.document-analysis' => ['driver' => 'sync'],
            'app.url' => 'https://erp.example.test',
        ]);
        $this->site = Site::create(['code' => 'GA-703K', 'name' => 'HL-GA 703K', 'timezone' => 'America/New_York', 'status' => 'active']);
        $this->otherSite = Site::create(['code' => 'AZ-W202', 'name' => 'W202', 'timezone' => 'America/Phoenix', 'status' => 'active']);
        Http::fake(function (HttpRequest $r) {
            if (str_ends_with($r->url(), '/api/users.info')) {
                return Http::response(['ok' => true, 'user' => ['profile' => ['email' => array_shift($this->slackEmails)]]]);
            }

            return Http::response(['ok' => true, 'ts' => '1796418188.000100']);
        });
    }

    /** @var array<int, string> e-mails Slack reports for users.info, in call order */
    private array $slackEmails = [];

    private function procurementAlert(string $fingerprint = 'procurement-late:1:2026-12-05'): UnifiedAlert
    {
        return app(UnifiedAlertService::class)->emit($fingerprint, [
            'site_id' => $this->site->id,
            'source_module' => 'PROC',
            'event_type' => 'procurement_late',
            'severity' => 'warning',
            'title' => '자재 입고 지연: PO 703K-0412',
            'content' => 'ETA(2026-12-05)가 2일 지났는데 아직 shipped 입니다.',
            'action_url' => '/smart-company#wbs',
        ]);
    }

    private function routeProcurement(): void
    {
        SlackChannelRoute::create(['site_id' => $this->site->id, 'source_module' => 'PROC', 'min_severity' => 'warning', 'slack_channel_id' => self::CHANNEL]);
    }

    private function sent(string $method): int
    {
        return Http::recorded(fn (HttpRequest $r): bool => str_ends_with($r->url(), '/api/'.$method))->count();
    }

    private function press(string $slackUserId, UnifiedAlert $alert, string $status, ?string $secret = null, ?int $timestamp = null): TestResponse
    {
        $body = http_build_query(['payload' => json_encode([
            'type' => 'block_actions',
            'user' => ['id' => $slackUserId],
            'channel' => ['id' => self::CHANNEL],
            'actions' => [['action_id' => 'alert_status_'.$status, 'value' => $alert->id.':'.$status]],
        ])]);
        $ts = (string) ($timestamp ?? time());
        $sig = 'v0='.hash_hmac('sha256', "v0:{$ts}:{$body}", $secret ?? self::SECRET);

        return $this->call('POST', '/api/slack/interactions', [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_X_SLACK_REQUEST_TIMESTAMP' => $ts,
            'HTTP_X_SLACK_SIGNATURE' => $sig,
        ], $body);
    }

    private function manager(array $attributes = []): User
    {
        return User::factory()->create([
            'access_role' => 'site_manager', 'access_scope' => 'site', 'allowed_site_id' => $this->site->id,
            'account_status' => 'active', ...$attributes,
        ]);
    }

    public function test_설정이_없으면_슬랙을_전혀_부르지_않는다(): void
    {
        config(['services.slack.notifications.bot_user_oauth_token' => null]);
        $this->routeProcurement();

        $this->procurementAlert();

        Http::assertNothingSent();
        $this->assertSame(0, SlackAlertMessage::count());
    }

    public function test_경로에_맞는_새_알림은_한_번만_올라가고_재감지는_다시_올리지_않는다(): void
    {
        $this->routeProcurement();

        $this->procurementAlert();
        $this->procurementAlert(); // 알림센터를 열 때마다 같은 알림이 다시 감지된다
        app(UnifiedAlertService::class)->emit('document-action:9', [
            'site_id' => $this->site->id, 'source_module' => 'DOC', 'event_type' => 'document_action', 'severity' => 'critical', 'title' => '문서 조치',
        ]);

        $this->assertSame(1, $this->sent('chat.postMessage'));
        Http::assertSent(fn (HttpRequest $r): bool => str_ends_with($r->url(), 'chat.postMessage')
            && $r['channel'] === self::CHANNEL && str_contains(json_encode($r['blocks'], JSON_UNESCAPED_UNICODE), '완료'));
    }

    public function test_서명이_틀리거나_오래된_요청은_거부하고_아무것도_바꾸지_않는다(): void
    {
        $this->routeProcurement();
        $alert = $this->procurementAlert();
        $this->manager(['slack_user_id' => 'U0MANAGER']);

        $this->press('U0MANAGER', $alert, 'completed', secret: 'guessed')->assertStatus(401);
        $this->press('U0MANAGER', $alert, 'completed', timestamp: time() - 600)->assertStatus(401);

        $this->assertSame('unresolved', $alert->fresh()->status);
    }

    public function test_권한_있는_사람이_완료를_누르면_erp_알림이_완료되고_누가_눌렀는지_남는다(): void
    {
        $this->routeProcurement();
        $alert = $this->procurementAlert();
        $manager = $this->manager(['name' => '김현장', 'slack_user_id' => 'U0KIMLINKED']);

        $this->press('U0KIMLINKED', $alert, 'completed')->assertOk();

        $alert->refresh();
        $this->assertSame('completed', $alert->status);
        $this->assertNotNull($alert->resolved_at);
        $this->assertSame(['status' => 'completed', 'user_id' => $manager->id, 'user_name' => '김현장', 'via' => 'slack'],
            array_intersect_key($alert->metadata['last_status_change'], array_flip(['status', 'user_id', 'user_name', 'via'])));
        // 원래 메시지를 고친다 — 새로 올리지 않고, 버튼은 사라진다.
        $this->assertSame(1, $this->sent('chat.postMessage'));
        Http::assertSent(function (HttpRequest $r): bool {
            if (! str_ends_with($r->url(), 'chat.update')) {
                return false;
            }
            $blocks = json_encode($r['blocks'], JSON_UNESCAPED_UNICODE);

            return $r['ts'] === '1796418188.000100' && str_contains($blocks, '김현장') && ! str_contains($blocks, 'alert_status_');
        });
    }

    public function test_다른_현장_담당자는_누를_수_없고_본인에게만_안내된다(): void
    {
        $this->routeProcurement();
        $alert = $this->procurementAlert();
        $this->manager(['slack_user_id' => 'U0OTHER', 'allowed_site_id' => $this->otherSite->id]);

        $this->press('U0OTHER', $alert, 'completed')->assertOk();

        $this->assertSame('unresolved', $alert->fresh()->status);
        Http::assertSent(fn (HttpRequest $r): bool => str_ends_with($r->url(), 'chat.postEphemeral') && $r['user'] === 'U0OTHER');
    }

    public function test_처음_보는_slack_계정은_erp_이메일과_같을_때만_자동_연결된다(): void
    {
        $this->routeProcurement();
        $alert = $this->procurementAlert();
        $same = $this->manager(['email' => 'pm@company.example']);
        $this->manager(['email' => 'kim@company.example']);
        $this->slackEmails = ['kim@company-chat.example', 'PM@company.example'];

        // 이메일이 다르면 연결하지 않는다 — 비슷해 보인다고 남의 계정에 붙이지 않는다.
        $this->press('U0KIMCHAT', $alert, 'in_progress')->assertOk();
        $this->assertSame('unresolved', $alert->fresh()->status);
        $this->assertNull(User::query()->where('slack_user_id', 'U0KIMCHAT')->first());

        $this->press('U0PM', $alert, 'in_progress')->assertOk();
        $this->assertSame('in_progress', $alert->fresh()->status);
        $this->assertSame('U0PM', $same->fresh()->slack_user_id);
    }

    public function test_수동_연결_명령으로_이메일이_다른_계정을_잇는다(): void
    {
        $user = $this->manager(['email' => 'kim@company.example']);

        $this->artisan('slack:link-user', ['email' => 'Kim@Company.example', 'slack_user_id' => 'U0KIMLINKED'])->assertSuccessful();

        $this->assertSame('U0KIMLINKED', $user->fresh()->slack_user_id);
    }

    public function test_이미_닫힌_알림은_새로_올리지_않는다(): void
    {
        $this->routeProcurement();

        app(UnifiedAlertService::class)->emit('procurement-late:2:2026-12-01', [
            'site_id' => $this->site->id, 'source_module' => 'PROC', 'event_type' => 'procurement_late', 'severity' => 'critical', 'title' => '이미 처리됨', 'status' => 'completed',
        ]);

        $this->assertSame(0, $this->sent('chat.postMessage'));
    }
}
