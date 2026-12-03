<?php

namespace Tests\Feature;

use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Push\WebPushSender;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Minishlink\WebPush\VAPID;
use Tests\TestCase;

class WebPushDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_push_encrypts_for_provider_and_only_updates_successful_or_expired_devices(): void
    {
        $keys = VAPID::createVapidKeys();
        config([
            'services.webpush.public_key' => $keys['publicKey'],
            'services.webpush.private_key' => $keys['privateKey'],
            'services.webpush.subject' => 'mailto:test@example.com',
        ]);
        $user = User::factory()->create();
        $subscriptions = collect();
        foreach (['delivered', 'expired', 'temporarily-unavailable'] as $name) {
            $deviceKeys = VAPID::createVapidKeys();
            $endpoint = 'https://fcm.googleapis.com/fcm/send/'.$name;
            $subscriptions->push(PushSubscription::create([
                'user_id' => $user->id,
                'endpoint' => $endpoint,
                'endpoint_hash' => hash('sha256', $endpoint),
                'public_key' => $deviceKeys['publicKey'],
                'auth_token' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
                'content_encoding' => 'aes128gcm',
            ]));
        }
        $unsafe = PushSubscription::create([
            'user_id' => $user->id,
            'endpoint' => 'https://127.0.0.1/internal',
            'endpoint_hash' => hash('sha256', 'https://127.0.0.1/internal'),
            'public_key' => 'legacy-invalid-key', 'auth_token' => 'legacy-invalid-auth',
        ]);
        $subscriptions->push($unsafe);
        $responses = new MockHandler([new Response(201), new Response(410), new Response(503)]);
        $history = [];
        $handler = HandlerStack::create($responses);
        $handler->push(Middleware::history($history));
        $sender = new WebPushSender(new Client(['handler' => $handler]));

        $sent = $sender->send($subscriptions, ['title' => '새 메시지', 'body' => '암호화된 업무 알림', 'url' => '/attendance-app/messages/1']);

        $this->assertSame(1, $sent);
        $this->assertNotNull($subscriptions[0]->fresh()->last_used_at);
        $this->assertNull($subscriptions[1]->fresh());
        $this->assertNotNull($subscriptions[2]->fresh());
        $this->assertNull($subscriptions[2]->fresh()->last_used_at);
        $this->assertSame(0, $responses->count());
        $this->assertCount(3, $history);
        foreach ($history as $transaction) {
            $this->assertSame('fcm.googleapis.com', $transaction['request']->getUri()->getHost());
        }
        $this->assertNull($unsafe->fresh()->last_used_at);
    }

    public function test_unsafe_legacy_subscriptions_never_make_network_requests(): void
    {
        config(['services.webpush.public_key' => 'unused', 'services.webpush.private_key' => 'unused']);
        $subscriptions = collect([
            'https://127.0.0.1/internal',
            'https://169.254.169.254/latest/meta-data',
            'https://fcm.googleapis.com.evil.test/device',
            'https://fcm.googleapis.com:8080/device',
        ])->map(fn (string $endpoint): PushSubscription => new PushSubscription(['endpoint' => $endpoint]));
        $responses = new MockHandler([]);
        $history = [];
        $handler = HandlerStack::create($responses);
        $handler->push(Middleware::history($history));
        $sender = new WebPushSender(new Client(['handler' => $handler]));

        $this->assertSame(0, $sender->send($subscriptions, ['title' => 'Private message']));
        $this->assertSame([], $history);
    }
}
