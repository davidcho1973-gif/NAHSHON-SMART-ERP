<?php

namespace Tests\Feature;

use App\Services\Slack\SlackOriginalClient;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Tests\TestCase;

/** Read-only fixtures: no database records, Slack writes or real credentials. */
class SlackOriginalClientTest extends TestCase
{
    private const CHANNEL = 'DCHAT01';

    private const ANCHOR = '1796490000.000001';

    private const FILE = 'FTEST01';

    private const TOKEN = 'xoxp-synthetic-private-token';

    private const MAX_BYTES = 50 * 1024 * 1024;

    private SlackOriginalClient $client;

    private array $calls = [];

    private array $overrides = [];

    private array $pages = [];

    private int $pageIndex = 0;

    private array $fileInfo = [];

    private mixed $downloadBody = "\x00A\xff\r\n";

    private int $downloadStatus = 200;

    private array $downloadHeaders = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['slack-intake.enabled' => true, 'slack-intake.owner_user_id' => 17,
            'slack-intake.team_id' => 'TTEAM01', 'slack-intake.user_id' => 'UOWNER01',
            'slack-intake.peer_user_id' => 'UPEER01', 'slack-intake.channel_id' => self::CHANNEL,
            'slack-intake.user_token' => self::TOKEN,
            'services.slack.notifications.bot_user_oauth_token' => 'xoxb-do-not-use-for-private-intake']);
        Http::preventStrayRequests();
        $this->pages = [['ok' => true, 'messages' => [$this->rootMessage()], 'has_more' => false]];
        $this->fileInfo = ['id' => self::FILE, 'name' => 'fresh-original.bin', 'mimetype' => 'application/octet-stream',
            'mode' => 'hosted', 'is_external' => false, 'size' => strlen($this->downloadBody),
            'url_private_download' => 'https://files.slack.com/files-pri/TTEAM01-FTEST01/download/original.bin'];
        Http::fake(function ($request, array $options) {
            $host = parse_url($request->url(), PHP_URL_HOST);
            $method = basename((string) parse_url($request->url(), PHP_URL_PATH));
            $this->calls[] = ['url' => $request->url(), 'method' => $request->method(),
                'data' => $request->data(), 'authorization' => $request->header('Authorization'), 'options' => $options];
            if (in_array($host, ['files.slack.com', 'files-origin.slack.com'], true)) {
                return Http::response($this->downloadBody, $this->downloadStatus, $this->downloadHeaders);
            }
            if ($host !== 'slack.com' || ! str_starts_with((string) parse_url($request->url(), PHP_URL_PATH), '/api/')) {
                return Http::response(['error' => 'unexpected-test-host'], 500);
            }
            if (array_key_exists($method, $this->overrides)) {
                $override = $this->overrides[$method];

                return is_callable($override) ? $override($request, $options) : Http::response($override);
            }

            return match ($method) {
                'auth.test' => Http::response(['ok' => true, 'team_id' => 'TTEAM01', 'user_id' => 'UOWNER01']),
                'conversations.info' => Http::response(['ok' => true, 'channel' => ['id' => self::CHANNEL,
                    'is_im' => true, 'user' => 'UPEER01', 'num_members' => 2]]),
                'conversations.replies' => Http::response($this->pages[$this->pageIndex++] ?? ['ok' => false, 'error' => 'unexpected-extra-page']),
                'files.info' => Http::response(['ok' => true, 'file' => $this->fileInfo]),
                default => Http::response(['ok' => false, 'error' => 'unexpected-api-method'], 400),
            };
        });
        $this->client = app(SlackOriginalClient::class);
    }

    private function rootMessage(): array
    {
        return ['type' => 'message', 'ts' => self::ANCHOR, 'user' => 'UPEER01', 'text' => 'Synthetic original',
            'files' => [['id' => self::FILE, 'name' => 'stale-reference-name.bin']]];
    }

    private function reply(int $number): array
    {
        return ['type' => 'message', 'ts' => sprintf('1796490001.%06d', $number),
            'thread_ts' => self::ANCHOR, 'user' => 'UOWNER01', 'text' => 'Synthetic reply'];
    }

    private function authorizeFile(): void
    {
        $this->client->thread(self::CHANNEL, self::ANCHOR);
    }

    private function apiCalls(string $method): array
    {
        return array_values(array_filter($this->calls, fn (array $call): bool => parse_url($call['url'], PHP_URL_HOST) === 'slack.com'
            && parse_url($call['url'], PHP_URL_PATH) === '/api/'.$method));
    }

    private function downloadCalls(): array
    {
        return array_values(array_filter($this->calls, fn (array $call): bool => in_array(parse_url($call['url'], PHP_URL_HOST), ['files.slack.com', 'files-origin.slack.com'], true)));
    }

    private function failure(callable $action): RuntimeException
    {
        try {
            $action();
        } catch (RuntimeException $error) {
            $this->assertNull($error->getPrevious(), 'Sanitized failures must not retain provider exceptions containing secrets.');
            $this->assertStringNotContainsString(self::TOKEN, $error->getMessage());
            $this->assertStringNotContainsString('PRIVATE_PROVIDER_DETAIL', $error->getMessage());
            $this->assertStringNotContainsString('private-person@example.test', $error->getMessage());

            return $error;
        }
        $this->fail('The client accepted a request outside the bounded Slack original-read contract.');
    }

    public static function missingSettings(): array
    {
        return [
            'disabled' => ['enabled', false], 'owner' => ['owner_user_id', 0],
            'team' => ['team_id', ''], 'user' => ['user_id', ''], 'peer' => ['peer_user_id', ''],
            'channel' => ['channel_id', ''], 'token' => ['user_token', ''],
        ];
    }

    #[DataProvider('missingSettings')]
    public function test_disabled_or_incomplete_configuration_makes_no_request(string $key, mixed $value): void
    {
        config(['slack-intake.'.$key => $value]);
        $this->assertFalse($this->client->configured());
        $this->failure(fn () => $this->client->thread(self::CHANNEL, self::ANCHOR));
        $this->failure(fn () => $this->client->file(['id' => self::FILE]));
        Http::assertNothingSent();
    }

    public function test_thread_uses_the_configured_user_token_and_only_read_apis(): void
    {
        $this->assertTrue($this->client->configured());
        $messages = $this->client->thread(self::CHANNEL, self::ANCHOR);
        $this->assertSame([$this->rootMessage()], $messages);
        $this->assertCount(1, $this->apiCalls('auth.test'));
        $this->assertCount(1, $this->apiCalls('conversations.info'));
        $replies = $this->apiCalls('conversations.replies');
        $this->assertCount(1, $replies);
        $this->assertSame(self::CHANNEL, $replies[0]['data']['channel']);
        $this->assertSame(self::ANCHOR, $replies[0]['data']['ts']);
        $this->assertSame(100, (int) $replies[0]['data']['limit']);
        foreach ($this->calls as $call) {
            $this->assertSame(str_ends_with($call['url'], '/auth.test') ? 'POST' : 'GET', $call['method']);
            $this->assertSame(['Bearer '.self::TOKEN], $call['authorization']);
            $this->assertStringNotContainsString(self::TOKEN, $call['url']);
            $this->assertArrayNotHasKey('token', $call['data']);
            $this->assertContains(basename(parse_url($call['url'], PHP_URL_PATH)), ['auth.test', 'conversations.info', 'conversations.replies']);
        }
    }

    public function test_foreign_channel_and_invalid_anchor_are_rejected_before_network_access(): void
    {
        $this->failure(fn () => $this->client->thread('DOTHER01', self::ANCHOR));
        foreach (['', 'not-a-timestamp', '1796490000', '1796490000.1', '../1796490000.000001'] as $anchor) {
            $this->failure(fn () => $this->client->thread(self::CHANNEL, $anchor));
        }
        Http::assertNothingSent();
    }

    public static function invalidIdentity(): array
    {
        return [
            'wrong-team' => ['auth.test', ['ok' => true, 'team_id' => 'TOTHER01', 'user_id' => 'UOWNER01']],
            'wrong-user' => ['auth.test', ['ok' => true, 'team_id' => 'TTEAM01', 'user_id' => 'UOTHER01']],
            'bot-token' => ['auth.test', ['ok' => true, 'team_id' => 'TTEAM01', 'user_id' => 'UOWNER01', 'bot_id' => 'BBOT01']],
            'wrong-channel' => ['conversations.info', ['ok' => true, 'channel' => ['id' => 'DOTHER01', 'is_im' => true, 'user' => 'UPEER01']]],
            'not-a-dm' => ['conversations.info', ['ok' => true, 'channel' => ['id' => self::CHANNEL, 'is_im' => false, 'user' => 'UPEER01']]],
            'wrong-peer' => ['conversations.info', ['ok' => true, 'channel' => ['id' => self::CHANNEL, 'is_im' => true, 'user' => 'UOTHER01']]],
            'extra-member' => ['conversations.info', ['ok' => true, 'channel' => ['id' => self::CHANNEL, 'is_im' => true, 'user' => 'UPEER01', 'num_members' => 3]]],
        ];
    }

    #[DataProvider('invalidIdentity')]
    public function test_workspace_user_and_exact_one_to_one_peer_must_match(string $method, array $response): void
    {
        $this->overrides[$method] = $response;
        $this->failure(fn () => $this->client->thread(self::CHANNEL, self::ANCHOR));
        $this->assertSame([], $this->apiCalls('conversations.replies'));
    }

    public function test_opaque_cursor_pagination_preserves_channel_anchor_and_message_order(): void
    {
        $cursor = 'opaque+/cursor=next';
        $root = array_merge($this->rootMessage(), ['reply_count' => 1]);
        $this->pages = [
            ['ok' => true, 'messages' => [$root], 'has_more' => true, 'response_metadata' => ['next_cursor' => $cursor]],
            ['ok' => true, 'messages' => [$this->reply(1)], 'has_more' => false, 'response_metadata' => ['next_cursor' => '']],
        ];
        $this->assertSame([$root, $this->reply(1)], $this->client->thread(self::CHANNEL, self::ANCHOR));
        $calls = $this->apiCalls('conversations.replies');
        $this->assertCount(2, $calls);
        $this->assertSame($cursor, $calls[1]['data']['cursor']);
        foreach ($calls as $call) {
            $this->assertSame(self::CHANNEL, $call['data']['channel']);
            $this->assertSame(self::ANCHOR, $call['data']['ts']);
            $this->assertSame(100, (int) $call['data']['limit']);
        }
    }

    public function test_repeated_cursor_is_rejected_instead_of_looping(): void
    {
        $this->pages = [
            ['ok' => true, 'messages' => [$this->rootMessage()], 'has_more' => true, 'response_metadata' => ['next_cursor' => 'same']],
            ['ok' => true, 'messages' => [$this->reply(1)], 'has_more' => true, 'response_metadata' => ['next_cursor' => 'same']],
        ];
        $this->failure(fn () => $this->client->thread(self::CHANNEL, self::ANCHOR));
        $this->assertLessThanOrEqual(2, count($this->apiCalls('conversations.replies')));
    }

    public function test_pagination_stops_at_ten_pages_and_does_not_return_a_truncated_thread(): void
    {
        $this->pages = [];
        for ($i = 0; $i < 11; $i++) {
            $this->pages[] = ['ok' => true, 'messages' => [$i === 0 ? $this->rootMessage() : $this->reply($i)],
                'has_more' => true, 'response_metadata' => ['next_cursor' => 'page-'.($i + 1)]];
        }
        $this->failure(fn () => $this->client->thread(self::CHANNEL, self::ANCHOR));
        $this->assertLessThanOrEqual(10, count($this->apiCalls('conversations.replies')));
    }

    public function test_one_hundred_messages_is_allowed_but_one_hundred_one_is_not(): void
    {
        $messages = [$this->rootMessage()];
        for ($i = 1; $i <= 99; $i++) {
            $messages[] = $this->reply($i);
        }
        $this->pages = [['ok' => true, 'messages' => $messages, 'has_more' => false]];
        $this->assertCount(100, $this->client->thread(self::CHANNEL, self::ANCHOR));
        $messages[] = $this->reply(100);
        $this->pageIndex = 0;
        $this->pages[0]['messages'] = $messages;
        $this->failure(fn () => $this->client->thread(self::CHANNEL, self::ANCHOR));
    }

    public static function malformedThreads(): array
    {
        return [
            'missing-root' => [[['type' => 'message', 'ts' => '1796490001.000001', 'thread_ts' => self::ANCHOR]]],
            'invalid-ts' => [[['type' => 'message', 'ts' => 'invalid']]],
            'wrong-root-association' => [[['type' => 'message', 'ts' => self::ANCHOR, 'thread_ts' => '1796400000.000001']]],
            'wrong-reply-association' => [[['type' => 'message', 'ts' => self::ANCHOR], ['type' => 'message', 'ts' => '1796490001.000001', 'thread_ts' => '1796400000.000001']]],
            'missing-reply-association' => [[['type' => 'message', 'ts' => self::ANCHOR], ['type' => 'message', 'ts' => '1796490001.000001']]],
            'malformed-message' => [[['type' => 'message', 'ts' => self::ANCHOR], 'not-an-object']],
        ];
    }

    #[DataProvider('malformedThreads')]
    public function test_missing_root_or_malformed_thread_members_are_rejected(array $messages): void
    {
        $this->pages = [['ok' => true, 'messages' => $messages, 'has_more' => false]];
        $this->failure(fn () => $this->client->thread(self::CHANNEL, self::ANCHOR));
    }

    public function test_file_ids_need_a_successful_thread_and_failed_reauthorization_revokes_them(): void
    {
        $this->failure(fn () => $this->client->file(['id' => self::FILE]));
        Http::assertNothingSent();
        $this->authorizeFile();
        $before = count($this->calls);
        $this->failure(fn () => $this->client->file(['id' => 'FOTHER01']));
        $this->assertCount($before, $this->calls);
        $this->failure(fn () => $this->client->thread('DOTHER01', self::ANCHOR));
        $this->failure(fn () => $this->client->file(['id' => self::FILE]));
        $this->assertSame([], $this->apiCalls('files.info'));
        $this->assertSame([], $this->downloadCalls());
    }

    public function test_an_incomplete_thread_does_not_authorize_files_from_its_partial_root(): void
    {
        $this->pages = [['ok' => true, 'messages' => [$this->rootMessage()], 'has_more' => true,
            'response_metadata' => ['next_cursor' => '']]];
        $this->failure(fn () => $this->client->thread(self::CHANNEL, self::ANCHOR));
        $this->failure(fn () => $this->client->file(['id' => self::FILE]));
        $this->assertSame([], $this->apiCalls('files.info'));
    }

    public function test_missing_reported_replies_are_rejected_even_when_has_more_is_false(): void
    {
        $root = array_merge($this->rootMessage(), ['reply_count' => 2]);
        $this->pages = [['ok' => true, 'messages' => [$root], 'has_more' => false]];
        $this->failure(fn () => $this->client->thread(self::CHANNEL, self::ANCHOR));
        $this->failure(fn () => $this->client->file(['id' => self::FILE]));
        $this->assertCount(1, $this->apiCalls('conversations.replies'));
        $this->assertSame([], $this->apiCalls('files.info'));
    }

    public function test_a_limited_slack_page_is_not_treated_as_a_complete_original(): void
    {
        $this->pages = [['ok' => true, 'messages' => [$this->rootMessage()], 'has_more' => false, 'is_limited' => true]];
        $this->failure(fn () => $this->client->thread(self::CHANNEL, self::ANCHOR));
        $this->failure(fn () => $this->client->file(['id' => self::FILE]));
        $this->assertSame([], $this->apiCalls('files.info'));
    }

    public function test_file_uses_fresh_metadata_and_reads_the_exact_binary_bytes_with_the_user_token(): void
    {
        $this->authorizeFile();
        $this->fileInfo['url_private_download'] .= '?download=1&original=keep';
        $stream = new SlackOriginalBoundedReadStream(Utils::streamFor($this->downloadBody));
        $this->downloadBody = $stream;
        $file = $this->client->file(['id' => self::FILE, 'name' => 'untrusted-name', 'url_private_download' => 'https://attacker.example/steal']);
        $this->assertSame(['id' => self::FILE, 'name' => 'fresh-original.bin', 'mime_type' => 'application/octet-stream', 'bytes' => "\x00A\xff\r\n"], $file);
        $this->assertSame(self::FILE, $this->apiCalls('files.info')[0]['data']['file']);
        $downloads = $this->downloadCalls();
        $this->assertCount(1, $downloads);
        $this->assertSame($this->fileInfo['url_private_download'], $downloads[0]['url']);
        $this->assertSame(['Bearer '.self::TOKEN], $downloads[0]['authorization']);
        $this->assertSame('GET', $downloads[0]['method']);
        $this->assertFalse($downloads[0]['options']['allow_redirects']);
        $this->assertTrue($downloads[0]['options']['stream']);
        $this->assertSame(5, $stream->bytesRead);
        foreach ($this->calls as $call) {
            $this->assertStringNotContainsString('attacker.example', $call['url']);
            $this->assertStringNotContainsString(self::TOKEN, $call['url']);
            $this->assertArrayNotHasKey('token', $call['data']);
            if (parse_url($call['url'], PHP_URL_HOST) === 'slack.com') {
                $this->assertContains(basename(parse_url($call['url'], PHP_URL_PATH)), ['auth.test', 'conversations.info', 'conversations.replies', 'files.info']);
            }
        }
    }

    public static function hostedModes(): array
    {
        return ['hosted' => ['hosted'], 'snippet' => ['snippet']];
    }

    #[DataProvider('hostedModes')]
    public function test_zero_byte_hosted_files_and_snippets_are_valid(string $mode): void
    {
        $this->authorizeFile();
        $this->fileInfo['mode'] = $mode;
        $this->fileInfo['size'] = 0;
        $this->fileInfo['url_private_download'] = 'https://files-origin.slack.com/files-pri/TTEAM01-FTEST01/original';
        $this->downloadBody = '';
        $this->assertSame('', $this->client->file(['id' => self::FILE])['bytes']);
    }

    public static function invalidFileMetadata(): array
    {
        return [
            'different-id' => [['id' => 'FOTHER01']], 'external' => [['is_external' => true]],
            'external-mode' => [['mode' => 'external']], 'negative-size' => [['size' => -1]],
            'string-size' => [['size' => '5']], 'fractional-size' => [['size' => 5.5]], 'missing-size' => [['size' => null]],
            'over-50mb' => [['size' => self::MAX_BYTES + 1]],
        ];
    }

    #[DataProvider('invalidFileMetadata')]
    public function test_invalid_fresh_metadata_is_rejected_before_download(array $changes): void
    {
        $this->authorizeFile();
        $this->fileInfo = array_replace($this->fileInfo, $changes);
        $this->failure(fn () => $this->client->file(['id' => self::FILE]));
        $this->assertSame([], $this->downloadCalls());
    }

    public static function unsafeUrls(): array
    {
        return [
            'http' => ['http://files.slack.com/files-pri/TTEAM01-FTEST01/original'],
            'other-host' => ['https://attacker.example/files-pri/TTEAM01-FTEST01/original'],
            'suffix-host' => ['https://files.slack.com.attacker.example/files-pri/TTEAM01-FTEST01/original'],
            'userinfo' => ['https://owner:password@files.slack.com/files-pri/TTEAM01-FTEST01/original'],
            'fragment' => ['https://files.slack.com/files-pri/TTEAM01-FTEST01/original#secret'],
            'port' => ['https://files.slack.com:8443/files-pri/TTEAM01-FTEST01/original'],
            'protocol-relative' => ['//files.slack.com/files-pri/TTEAM01-FTEST01/original'],
            'different-file-id' => ['https://files.slack.com/files-pri/TOTHER01-FOTHER01/original'],
            'dot-segment' => ['https://files.slack.com/files-pri/TTEAM01-FTEST01/./original'],
            'parent-segment' => ['https://files.slack.com/files-pri/TTEAM01-FTEST01/../original'],
            'encoded-dot' => ['https://files.slack.com/files-pri/TTEAM01-FTEST01/%2e/original'],
            'encoded-parent' => ['https://files.slack.com/files-pri/TTEAM01-FTEST01/%2e%2e/original'],
            'encoded-slash' => ['https://files.slack.com/files-pri/TTEAM01-FTEST01/folder%2foriginal'],
            'encoded-backslash' => ['https://files.slack.com/files-pri/TTEAM01-FTEST01/folder%5coriginal'],
            'encoded-nul' => ['https://files.slack.com/files-pri/TTEAM01-FTEST01/original%00.bin'],
        ];
    }

    #[DataProvider('unsafeUrls')]
    public function test_untrusted_download_addresses_are_never_requested(string $url): void
    {
        $this->authorizeFile();
        $before = count($this->calls);
        $this->fileInfo['url_private_download'] = $url;
        $this->failure(fn () => $this->client->file(['id' => self::FILE]));
        $after = array_slice($this->calls, $before);
        $this->assertCount(1, $after, 'Only fresh files.info metadata may be requested.');
        $this->assertSame('/api/files.info', parse_url($after[0]['url'], PHP_URL_PATH));
    }

    public function test_download_redirect_is_not_followed(): void
    {
        $this->authorizeFile();
        $this->downloadStatus = 302;
        $this->downloadHeaders = ['Location' => 'https://attacker.example/PRIVATE_PROVIDER_DETAIL'];
        $this->failure(fn () => $this->client->file(['id' => self::FILE]));
        $this->assertCount(1, $this->downloadCalls());
        foreach ($this->calls as $call) {
            $this->assertStringNotContainsString('attacker.example', $call['url']);
        }
    }

    public function test_explicit_https_port_443_on_the_slack_file_host_is_allowed(): void
    {
        $this->authorizeFile();
        $this->fileInfo['url_private_download'] = 'https://files.slack.com:443/files-pri/TTEAM01-FTEST01/original';
        $this->assertSame($this->downloadBody, $this->client->file(['id' => self::FILE])['bytes']);
        $this->assertCount(1, $this->downloadCalls());
    }

    public function test_slack_connect_file_origin_may_use_another_workspace_with_the_same_verified_file_id(): void
    {
        $this->authorizeFile();
        $this->fileInfo['url_private_download'] = 'https://files.slack.com/files-pri/TOTHER01-FTEST01/original';
        $file = $this->client->file(['id' => self::FILE]);
        $this->assertSame(self::FILE, $file['id']);
        $this->assertSame($this->downloadBody, $file['bytes']);
        $this->assertCount(1, $this->downloadCalls());
    }

    public static function mismatchedBodies(): array
    {
        return ['shorter' => [6], 'longer' => [4], 'nonempty-claimed-zero' => [0]];
    }

    #[DataProvider('mismatchedBodies')]
    public function test_download_length_must_equal_fresh_declared_size(int $size): void
    {
        $this->authorizeFile();
        $this->fileInfo['size'] = $size;
        $this->failure(fn () => $this->client->file(['id' => self::FILE]));
    }

    public function test_oversized_stream_stops_after_at_most_the_limit_plus_one_byte(): void
    {
        $this->authorizeFile();
        $this->fileInfo['size'] = self::MAX_BYTES;
        $stream = new SlackOriginalBoundedReadStream(new PumpStream(fn (int $length): string => str_repeat('x', $length)));
        $this->downloadBody = $stream;
        $this->failure(fn () => $this->client->file(['id' => self::FILE]));
        $this->assertGreaterThan(0, $stream->bytesRead, 'The byte limit must be checked while reading the PSR stream.');
        $this->assertLessThanOrEqual(self::MAX_BYTES + 1, $stream->bytesRead);
    }

    public static function providerFailures(): array
    {
        return ['api-not-ok' => ['api'], 'rate-limit' => ['429'], 'non-json' => ['html'], 'malformed-json' => ['json'], 'transport' => ['transport']];
    }

    #[DataProvider('providerFailures')]
    public function test_api_failures_are_sanitized_and_do_not_trigger_unbounded_retries(string $kind): void
    {
        $this->overrides['conversations.replies'] = function () use ($kind) {
            if ($kind === 'transport') {
                throw new ConnectionException('PRIVATE_PROVIDER_DETAIL '.self::TOKEN.' private-person@example.test');
            }

            return match ($kind) {
                'api' => Http::response(['ok' => false, 'error' => 'PRIVATE_PROVIDER_DETAIL '.self::TOKEN]),
                '429' => Http::response(['ok' => false, 'error' => 'PRIVATE_PROVIDER_DETAIL'], 429, ['Retry-After' => '3600']),
                'html' => Http::response('<html>PRIVATE_PROVIDER_DETAIL</html>', 200, ['Content-Type' => 'text/html']),
                default => Http::response('{"ok":true,"PRIVATE_PROVIDER_DETAIL":', 200, ['Content-Type' => 'application/json']),
            };
        };
        $this->failure(fn () => $this->client->thread(self::CHANNEL, self::ANCHOR));
        $this->assertCount(1, $this->apiCalls('conversations.replies'));
        $this->failure(fn () => $this->client->file(['id' => self::FILE]));
        $this->assertSame([], $this->apiCalls('files.info'));
    }
}

/** Prevent an apparently bounded client from eagerly casting or draining the entire body. */
class SlackOriginalBoundedReadStream implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;

    public int $bytesRead = 0;

    public function __toString(): string
    {
        throw new LogicException('Unbounded stream cast is forbidden in this fixture.');
    }

    public function getContents(): string
    {
        throw new LogicException('Unbounded stream drain is forbidden in this fixture.');
    }

    public function read($length): string
    {
        if ($length > 50 * 1024 * 1024 + 1 - $this->bytesRead) {
            throw new LogicException('Read exceeded the maximum original-file budget.');
        }
        $bytes = $this->stream->read($length);
        $this->bytesRead += strlen($bytes);

        return $bytes;
    }
}
