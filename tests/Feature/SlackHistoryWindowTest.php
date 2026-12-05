<?php

namespace Tests\Feature;

use App\Services\Slack\SlackOriginalClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Only synthetic HTTP; no database, queue, original storage, or provider writes. */
class SlackHistoryWindowTest extends TestCase
{
    private const CHANNEL = 'DCHAT01';

    private const OLDEST = '1796490000.000000';

    private const LATEST = '1796490100.000000';

    private const TOKEN = 'xoxp-synthetic-history-token';

    private SlackOriginalClient $client;

    private array $pages = [];

    private array $overrides = [];

    private array $calls = [];

    private int $pageIndex = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::createFromTimestamp(1796500000, 'UTC'));
        config(['slack-intake.enabled' => true, 'slack-intake.owner_user_id' => 17,
            'slack-intake.team_id' => 'TTEAM01', 'slack-intake.user_id' => 'UOWNER01',
            'slack-intake.peer_user_id' => 'UPEER01', 'slack-intake.channel_id' => self::CHANNEL,
            'slack-intake.user_token' => self::TOKEN]);
        Http::preventStrayRequests();
        $this->pages = [$this->page([$this->message(self::LATEST), $this->message(self::OLDEST)])];
        Http::fake(function ($request, array $options) {
            $method = basename((string) parse_url($request->url(), PHP_URL_PATH));
            $this->calls[] = ['method' => $method, 'request' => $request, 'options' => $options];
            if (array_key_exists($method, $this->overrides)) {
                $override = $this->overrides[$method];

                return is_callable($override) ? $override($request) : Http::response($override);
            }

            return match ($method) {
                'auth.test' => Http::response(['ok' => true, 'team_id' => 'TTEAM01', 'user_id' => 'UOWNER01']),
                'conversations.info' => Http::response(['ok' => true, 'channel' => ['id' => self::CHANNEL,
                    'is_im' => true, 'user' => 'UPEER01', 'num_members' => 2]]),
                'conversations.history' => Http::response($this->pages[$this->pageIndex++] ?? ['ok' => false, 'error' => 'unexpected-page']),
                'conversations.replies' => Http::response(['ok' => true, 'messages' => [$this->message(self::OLDEST, ['files' => [['id' => 'FFILE01']]])]]),
                'files.info' => Http::response(['ok' => true, 'file' => ['id' => 'FFILE01', 'mode' => 'hosted', 'size' => 0,
                    'url_private_download' => 'https://files.slack.com/files-pri/TTEAM01-FFILE01/empty.txt']]),
                'empty.txt' => Http::response(''),
                default => Http::response(['ok' => false, 'error' => 'unexpected-method'], 400),
            };
        });
        $this->client = app(SlackOriginalClient::class);
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            // PHPUnit retains test instances for the suite. Release HTTP requests,
            // fake callbacks and their captured fixture graph after assertions finish.
            $this->calls = [];
            $this->pages = [];
            $this->overrides = [];
            unset($this->client);
        }
    }

    public function test_completed_window_does_not_retain_its_client_until_cycle_collection(): void
    {
        $client = new SlackOriginalClient;
        $weak = \WeakReference::create($client);
        $gcWasEnabled = gc_enabled();
        gc_disable();
        try {
            $result = $client->historyWindow(self::CHANNEL, self::OLDEST, self::LATEST);
            $this->assertSame(2, $result['message_count']);
            unset($client);
            $this->assertNull($weak->get(), 'Canonical comparison must not leave self-capturing closures retaining the client.');
        } finally {
            unset($client);
            if ($gcWasEnabled) {
                gc_enable();
            }
            gc_collect_cycles();
        }
    }

    public function test_complete_window_returns_only_sorted_root_ids_and_exact_bounds(): void
    {
        $this->pages = [$this->page([$this->message(self::LATEST, ['user' => 'UOWNER01', 'thread_ts' => self::LATEST]),
            $this->message(self::OLDEST, ['subtype' => 'file_share', 'files' => [['id' => 'FFILE01']]])])];

        $result = $this->runWindow();

        $this->assertSame(['oldest' => self::OLDEST, 'latest' => self::LATEST, 'complete' => true,
            'message_count' => 2, 'anchors' => [self::OLDEST, self::LATEST]], $result);
        $this->assertStringNotContainsString('PRIVATE_SOURCE_BODY', json_encode($result));
        $this->assertCount(3, $this->calls);
        foreach ($this->calls as $call) {
            $request = $call['request'];
            $this->assertSame('slack.com', parse_url($request->url(), PHP_URL_HOST));
            $this->assertSame(['Bearer '.self::TOKEN], $request->header('Authorization'));
            $this->assertFalse($call['options']['allow_redirects']);
            $this->assertSame($call['method'] === 'auth.test' ? 'POST' : 'GET', $request->method());
        }
        $this->assertSame(['channel' => self::CHANNEL, 'oldest' => self::OLDEST, 'latest' => self::LATEST,
            'inclusive' => 'true', 'limit' => 100], $this->calls[2]['request']->data());
    }

    public function test_cursor_is_followed_even_with_false_has_more_and_exact_boundary_is_deduplicated(): void
    {
        $boundary = $this->message('1796490050.000000');
        $reorderedBoundary = array_reverse($boundary, true);
        $this->pages = [$this->page([$this->message(self::LATEST), $boundary], 'opaque+cursor/=A'),
            $this->page([$reorderedBoundary, $this->message(self::OLDEST)])];

        $result = $this->runWindow();

        $this->assertSame([self::OLDEST, '1796490050.000000', self::LATEST], $result['anchors']);
        $this->assertSame(3, $result['message_count']);
        $this->assertSame('opaque+cursor/=A', $this->calls[3]['request']['cursor']);
        $this->assertSame(self::OLDEST, $this->calls[3]['request']['oldest']);
        $this->assertSame(self::LATEST, $this->calls[3]['request']['latest']);
    }

    public function test_empty_complete_window_and_empty_intermediate_pages_are_supported(): void
    {
        $this->pages = [$this->page([], 'empty-next'), $this->page([])];

        $this->assertSame(['oldest' => self::OLDEST, 'latest' => self::LATEST, 'complete' => true,
            'message_count' => 0, 'anchors' => []], $this->runWindow());
        $this->assertSame(2, $this->pageIndex);
    }

    public function test_missing_pagination_fields_are_not_an_explicit_end_of_window(): void
    {
        $this->pages = [['ok' => true, 'messages' => [$this->message(self::OLDEST)]]];

        $this->failure(fn () => $this->runWindow());
    }

    public function test_false_has_more_or_explicit_empty_cursor_alone_can_prove_the_last_page(): void
    {
        $this->pages = [
            ['ok' => true, 'messages' => [], 'has_more' => false],
            ['ok' => true, 'messages' => [], 'response_metadata' => ['next_cursor' => '']],
        ];

        $this->assertTrue($this->runWindow()['complete']);
        $this->assertTrue($this->runWindow()['complete']);
    }

    public static function invalidBounds(): array
    {
        return [
            'foreign channel' => ['DOTHER01', self::OLDEST, self::LATEST],
            'empty lower bound' => [self::CHANNEL, '', self::LATEST],
            'lower microseconds missing' => [self::CHANNEL, '1796490000', self::LATEST],
            'upper precision incorrect' => [self::CHANNEL, self::OLDEST, '1796490100.00000'],
            'timestamp injection' => [self::CHANNEL, self::OLDEST, "1796490100.000000\n"],
            'same bounds' => [self::CHANNEL, self::OLDEST, self::OLDEST],
            'reversed bounds' => [self::CHANNEL, self::LATEST, self::OLDEST],
            'over seven days by one microsecond' => [self::CHANNEL, '1795895199.999999', '1796500000.000000'],
            'future by one microsecond' => [self::CHANNEL, self::OLDEST, '1796500000.000001'],
            'future by 300 seconds and one microsecond' => [self::CHANNEL, self::OLDEST, '1796500300.000001'],
        ];
    }

    #[DataProvider('invalidBounds')]
    public function test_invalid_window_never_makes_a_provider_request(string $channel, string $oldest, string $latest): void
    {
        $this->failure(fn () => $this->client->historyWindow($channel, $oldest, $latest));
        Http::assertNothingSent();
    }

    public function test_exact_seven_days_and_current_time_are_inclusive(): void
    {
        $this->pages = [$this->page([]), $this->page([])];

        $this->assertTrue($this->client->historyWindow(self::CHANNEL, '1795895200.000000', '1796500000.000000')['complete']);
        $this->assertTrue($this->client->historyWindow(self::CHANNEL, self::OLDEST, '1796500000.000000')['complete']);
    }

    public static function invalidIdentity(): array
    {
        return [
            'workspace' => ['auth.test', ['ok' => true, 'team_id' => 'TOTHER01', 'user_id' => 'UOWNER01']],
            'user' => ['auth.test', ['ok' => true, 'team_id' => 'TTEAM01', 'user_id' => 'UOTHER01']],
            'bot token' => ['auth.test', ['ok' => true, 'team_id' => 'TTEAM01', 'user_id' => 'UOWNER01', 'bot_id' => 'BBOT01']],
            'different DM' => ['conversations.info', ['ok' => true, 'channel' => ['id' => 'DOTHER01', 'is_im' => true, 'user' => 'UPEER01']]],
            'not DM' => ['conversations.info', ['ok' => true, 'channel' => ['id' => self::CHANNEL, 'is_im' => false, 'user' => 'UPEER01']]],
            'other peer' => ['conversations.info', ['ok' => true, 'channel' => ['id' => self::CHANNEL, 'is_im' => true, 'user' => 'UOTHER01']]],
            'group DM' => ['conversations.info', ['ok' => true, 'channel' => ['id' => self::CHANNEL, 'is_im' => true, 'is_mpim' => true, 'user' => 'UPEER01']]],
            'extra member' => ['conversations.info', ['ok' => true, 'channel' => ['id' => self::CHANNEL, 'is_im' => true, 'user' => 'UPEER01', 'num_members' => 3]]],
        ];
    }

    #[DataProvider('invalidIdentity')]
    public function test_history_requires_the_same_confirmed_identity_and_human_dm_as_thread(string $method, array $response): void
    {
        $this->overrides[$method] = $response;

        $this->failure(fn () => $this->runWindow());

        $this->assertSame(0, $this->pageIndex);
    }

    public static function invalidMessages(): array
    {
        return [
            'missing user' => [['user' => null]], 'other user' => [['user' => 'UOTHER01']],
            'bot field' => [['bot_id' => 'BBOT01']], 'bot profile' => [['bot_profile' => []]],
            'bot subtype' => [['subtype' => 'bot_message']], 'non-message' => [['type' => 'event']],
            'missing timestamp' => [['ts' => null]], 'numeric timestamp' => [['ts' => 1796490000]],
            'lower than window' => [['ts' => '1796489999.999999']], 'higher than window' => [['ts' => '1796490100.000001']],
            'other channel' => [['channel' => 'DOTHER01']], 'null channel' => [['channel' => null]],
            'reply is not a root' => [['thread_ts' => '1796480000.000000']], 'unknown thread' => [['thread_ts' => null]],
        ];
    }

    #[DataProvider('invalidMessages')]
    public function test_unknown_or_out_of_scope_messages_cannot_produce_complete_results(array $changes): void
    {
        $this->pages = [$this->page([$this->message(self::OLDEST, $changes)])];

        $this->failure(fn () => $this->runWindow());
    }

    public static function invalidPages(): array
    {
        return [
            'missing messages' => [['messages' => null]], 'associative messages' => [['messages' => ['root' => []]]],
            'limited' => [['is_limited' => true]], 'malformed limited' => [['is_limited' => 'false']],
            'null limited' => [['is_limited' => null]], 'malformed more' => [['has_more' => 'false']],
            'null more' => [['has_more' => null]], 'missing next page' => [['has_more' => true]],
            'null metadata' => [['response_metadata' => null]], 'string metadata' => [['response_metadata' => 'provider-secret']],
            'list metadata' => [['response_metadata' => [['next_cursor' => 'next']]]],
            'null cursor' => [['response_metadata' => ['next_cursor' => null]]],
            'array cursor' => [['response_metadata' => ['next_cursor' => []]]],
            'control cursor' => [['response_metadata' => ['next_cursor' => "secret\ncursor"]]],
            'overlong cursor' => [['response_metadata' => ['next_cursor' => str_repeat('A', 2049)]]],
        ];
    }

    #[DataProvider('invalidPages')]
    public function test_malformed_or_incomplete_pages_fail_without_partial_results(array $changes): void
    {
        $this->pages = [array_replace($this->page([$this->message(self::OLDEST)]), $changes)];

        $this->failure(fn () => $this->runWindow());
    }

    public function test_order_conflicts_duplicates_and_repeated_pages_fail_closed(): void
    {
        $old = $this->message(self::OLDEST);
        $new = $this->message(self::LATEST);
        $cases = [
            [$this->page([$old, $new])],
            [$this->page([$old], 'next'), $this->page([$new])],
            [$this->page([$new, $new, $old])],
            [$this->page([$new], 'next'), $this->page([$this->message(self::LATEST, ['text' => 'changed']), $old])],
            [$this->page([$new], 'next'), $this->page([$new], 'different-cursor')],
            [$this->page([$new], 'same'), $this->page([$old], 'same')],
        ];
        foreach ($cases as $pages) {
            $this->pages = $pages;
            $this->pageIndex = 0;
            $this->failure(fn () => $this->runWindow());
        }
    }

    public function test_exactly_one_hundred_unique_roots_are_allowed_but_one_more_is_not(): void
    {
        $messages = [];
        for ($i = 100; $i >= 1; $i--) {
            $messages[] = $this->message(sprintf('1796490000.%06d', $i));
        }
        $this->pages = [$this->page($messages)];
        $this->assertSame(100, $this->runWindow()['message_count']);
        $this->pageIndex = 0;
        $this->pages = [$this->page($messages, 'extra'), $this->page([$this->message(self::OLDEST)])];

        $this->failure(fn () => $this->runWindow());
    }

    public function test_ten_pages_are_allowed_but_an_eleventh_is_never_requested(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->pages[$i] = $this->page([$this->message(sprintf('1796490000.%06d', 10 - $i))], $i < 9 ? 'cursor-'.$i : '');
        }
        $this->assertSame(10, $this->runWindow()['message_count']);
        $this->pageIndex = 0;
        $this->pages[9]['response_metadata'] = ['next_cursor' => 'eleventh'];

        $this->failure(fn () => $this->runWindow());
        $this->assertSame(10, $this->pageIndex);
    }

    public function test_success_and_failed_window_calls_clear_previous_file_access_and_grant_none(): void
    {
        $this->client->thread(self::CHANNEL, self::OLDEST);
        $this->assertSame('', $this->client->file(['id' => 'FFILE01'])['bytes']);
        $this->pages = [$this->page([$this->message(self::OLDEST, ['files' => [['id' => 'FFILE01']]])])];
        $this->runWindow();
        $before = count($this->calls);
        $this->failure(fn () => $this->client->file(['id' => 'FFILE01']));
        $this->assertCount($before, $this->calls);
        $this->client->thread(self::CHANNEL, self::OLDEST);
        $this->failure(fn () => $this->client->historyWindow('DOTHER01', self::OLDEST, self::LATEST));
        $before = count($this->calls);
        $this->failure(fn () => $this->client->file(['id' => 'FFILE01']));
        $this->assertCount($before, $this->calls);
        $this->client->thread(self::CHANNEL, self::OLDEST);
        $this->assertSame('', $this->client->file(['id' => 'FFILE01'])['bytes']);
    }

    public function test_disabled_reader_and_provider_errors_never_leak_tokens_urls_or_response_bodies(): void
    {
        config(['slack-intake.enabled' => false]);
        $this->failure(fn () => $this->runWindow());
        Http::assertNothingSent();
        config(['slack-intake.enabled' => true]);
        foreach ([429, 403, 500, 302] as $status) {
            $this->overrides['conversations.history'] = fn () => Http::response('PRIVATE_SOURCE_BODY '.self::TOKEN, $status,
                ['Location' => 'https://secret.example.test/private?token='.self::TOKEN]);
            $this->failure(fn () => $this->runWindow());
        }
        $this->overrides['conversations.history'] = ['ok' => false, 'error' => 'PRIVATE_SOURCE_BODY '.self::TOKEN];
        $this->failure(fn () => $this->runWindow());
        $this->overrides['conversations.history'] = fn () => Http::response('{invalid PRIVATE_SOURCE_BODY');
        $this->failure(fn () => $this->runWindow());
        foreach ($this->calls as $call) {
            $this->assertSame('slack.com', parse_url($call['request']->url(), PHP_URL_HOST));
        }
    }

    private function runWindow(): array
    {
        return $this->client->historyWindow(self::CHANNEL, self::OLDEST, self::LATEST);
    }

    private function message(string $ts, array $changes = []): array
    {
        return array_replace(['type' => 'message', 'ts' => $ts, 'user' => 'UPEER01', 'text' => 'PRIVATE_SOURCE_BODY'], $changes);
    }

    private function page(array $messages, string $cursor = ''): array
    {
        return ['ok' => true, 'messages' => $messages, 'has_more' => false, 'response_metadata' => ['next_cursor' => $cursor]];
    }

    private function failure(callable $action): void
    {
        try {
            $action();
            $this->fail('An incomplete or out-of-scope window must not return complete.');
        } catch (RuntimeException $error) {
            $this->assertNull($error->getPrevious());
            foreach ([self::TOKEN, 'PRIVATE_SOURCE_BODY', 'secret.example.test', 'provider-secret'] as $secret) {
                $this->assertStringNotContainsString($secret, $error->getMessage());
            }
        }
    }
}
