<?php

namespace Tests\Feature;

use App\Services\Finance\PlaidSandbox\Client;
use App\Services\Finance\PlaidSandbox\Scenario;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** HTTP-only contracts: no database records, live requests or real credentials. */
class PlaidSandboxClientTest extends TestCase
{
    private const CLIENT_ID = 'synthetic-client-id';

    private const SECRET = 'synthetic-secret-do-not-print';

    private const PUBLIC_TOKEN = 'public-sandbox-synthetic-token';

    private const ACCESS_TOKEN = 'access-sandbox-synthetic-token';

    private array $calls = [];

    private array $overrides = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('UTC')->setDate(2026, 12, 13)->setTime(12, 0));
        config(['plaid-sandbox.enabled' => true, 'plaid-sandbox.client_id' => self::CLIENT_ID,
            'plaid-sandbox.secret' => self::SECRET]);
        DB::shouldReceive('connection')->never();
        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake(function ($request, array $options) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $this->calls[] = ['path' => $path, 'url' => $request->url(), 'method' => $request->method(),
                'data' => $request->data(), 'headers' => $request->headers(), 'options' => $options];
            if ($request->url() !== 'https://sandbox.plaid.com'.$path) {
                throw new RuntimeException('Unexpected test destination.');
            }
            if (array_key_exists($path, $this->overrides)) {
                $override = $this->overrides[$path];

                return is_callable($override) ? $override() : Http::response($override);
            }

            return match ($path) {
                '/sandbox/public_token/create' => Http::response(['public_token' => self::PUBLIC_TOKEN]),
                '/item/public_token/exchange' => Http::response(['access_token' => self::ACCESS_TOKEN, 'item_id' => 'synthetic-item']),
                '/transactions/get' => Http::response($this->snapshot()),
                '/item/remove' => Http::response(['request_id' => 'synthetic-removal']),
                default => throw new RuntimeException('Unexpected test endpoint.'),
            };
        });
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
        parent::tearDown();
    }

    private function snapshot(): array
    {
        $rows = [];
        foreach (Scenario::transactions() as $index => $row) {
            $rows[] = [
                'transaction_id' => 'synthetic-transaction-'.$index,
                'account_id' => 'synthetic-checking',
                'name' => $row['name'],
                'merchant_name' => 'Synthetic enriched merchant',
                'original_description' => $row['name'],
                'amount' => $row['amount'],
                'date' => $row['date'],
                'pending' => $row['pending'],
                'iso_currency_code' => 'USD',
                'unofficial_currency_code' => null,
            ];
        }

        $snapshot = [
            'accounts' => [['account_id' => 'synthetic-checking', 'type' => 'depository', 'subtype' => 'checking',
                'balances' => ['iso_currency_code' => 'USD']]],
            'item' => ['item_id' => 'synthetic-item', 'error' => null],
            'transactions' => $rows,
            'total_transactions' => count($rows),
        ];

        // Match JSON decoding of whole-number amounts instead of requiring PHP-only float identity.
        return json_decode(json_encode($snapshot, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }

    private function callsTo(string $path): array
    {
        return array_values(array_filter($this->calls, static fn (array $call): bool => $call['path'] === $path));
    }

    private function failure(): RuntimeException
    {
        try {
            app(Client::class)->fetch();
        } catch (RuntimeException $error) {
            $this->assertNull($error->getPrevious());
            foreach ([self::CLIENT_ID, self::SECRET, self::PUBLIC_TOKEN, self::ACCESS_TOKEN, 'PRIVATE_PROVIDER_DETAIL'] as $secret) {
                $this->assertStringNotContainsString($secret, $error->getMessage());
            }

            return $error;
        }
        $this->fail('An incomplete, unsafe or uncleaned Sandbox result was returned as successful.');
    }

    public static function blockedConfiguration(): array
    {
        return [
            'production' => ['production', 'enabled', true],
            'staging' => ['staging', 'enabled', true],
            'unknown environment' => ['sandbox', 'enabled', true],
            'disabled' => ['testing', 'enabled', false],
            'string enabled' => ['testing', 'enabled', 'true'],
            'missing enabled' => ['testing', 'enabled', null],
            'missing id' => ['testing', 'client_id', null],
            'empty id' => ['testing', 'client_id', ''],
            'missing secret' => ['testing', 'secret', null],
            'empty secret' => ['testing', 'secret', ''],
            'invalid secret type' => ['testing', 'secret', ['synthetic']],
            'whitespace secret' => ['testing', 'secret', "synthetic\nsecret"],
        ];
    }

    #[DataProvider('blockedConfiguration')]
    public function test_guard_rejects_configuration_before_any_http_request(string $environment, string $key, mixed $value): void
    {
        $this->app->instance('env', $environment);
        config(['plaid-sandbox.'.$key => $value]);
        $this->failure();
        Http::assertNothingSent();
        Sleep::assertNeverSlept();
    }

    public function test_fetch_uses_only_fixed_synthetic_data_and_returns_raw_verified_transactions_after_removal(): void
    {
        // A config URL must not be able to redirect credentials to another environment or host.
        config(['plaid-sandbox.url' => 'https://production.plaid.com', 'app.name' => 'PRIVATE_ERP_NAME']);
        $this->expectOutputString('');
        $actual = app(Client::class)->fetch();
        $this->assertSame($this->snapshot()['transactions'], $actual);
        $this->assertSame(['/sandbox/public_token/create', '/item/public_token/exchange', '/transactions/get', '/item/remove'],
            array_column($this->calls, 'path'));
        foreach ($this->calls as $call) {
            $this->assertSame('POST', $call['method']);
            $this->assertSame('https://sandbox.plaid.com'.$call['path'], $call['url']);
            $this->assertSame(self::CLIENT_ID, $call['data']['client_id']);
            $this->assertSame(self::SECRET, $call['data']['secret']);
            $this->assertSame(['2020-09-14'], $call['headers']['Plaid-Version']);
            $this->assertFalse($call['options']['allow_redirects']);
            $this->assertTrue($call['options']['verify']);
            $this->assertSame(5, $call['options']['connect_timeout']);
            $this->assertSame(20, $call['options']['timeout']);
            $this->assertStringNotContainsString('PRIVATE_ERP_NAME', json_encode($call['data'], JSON_THROW_ON_ERROR));
        }
        $create = $this->calls[0]['data'];
        $this->assertSame(['client_id', 'secret', 'institution_id', 'initial_products', 'options'], array_keys($create));
        $this->assertSame('ins_109508', $create['institution_id']);
        $this->assertSame(['transactions'], $create['initial_products']);
        $this->assertSame(['override_username', 'override_password', 'transactions'], array_keys($create['options']));
        $this->assertSame('user_custom', $create['options']['override_username']);
        $custom = json_decode($create['options']['override_password'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['version', 'seed', 'roll_dates_forward', 'override_accounts'], array_keys($custom));
        $this->assertSame(2, $custom['version']);
        $this->assertFalse($custom['roll_dates_forward']);
        $this->assertEquals([[
            'type' => 'depository', 'subtype' => 'checking', 'currency' => 'USD', 'starting_balance' => 10000,
            'meta' => ['name' => 'Synthetic Sandbox Checking'],
            'transactions' => array_map(static fn (array $row): array => [
                'description' => $row['name'], 'amount' => $row['amount'], 'currency' => 'USD',
                'date_transacted' => $row['date'], 'date_posted' => $row['pending'] ? '2026-12-14' : $row['date'],
            ], Scenario::transactions()),
        ]], $custom['override_accounts']);
        $this->assertSame(['client_id' => self::CLIENT_ID, 'secret' => self::SECRET, 'public_token' => self::PUBLIC_TOKEN], $this->calls[1]['data']);
        $this->assertSame(['client_id' => self::CLIENT_ID, 'secret' => self::SECRET, 'access_token' => self::ACCESS_TOKEN,
            'start_date' => min(array_column(Scenario::transactions(), 'date')), 'end_date' => '2026-12-13',
            'options' => ['count' => 500, 'offset' => 0, 'include_original_description' => true]], $this->calls[2]['data']);
        $this->assertSame(['client_id' => self::CLIENT_ID, 'secret' => self::SECRET, 'access_token' => self::ACCESS_TOKEN], $this->calls[3]['data']);
        Sleep::assertNeverSlept();
    }

    public function test_local_is_allowed_and_enrichment_and_order_do_not_replace_original_transaction_evidence(): void
    {
        $this->app->instance('env', 'local');
        $snapshot = $this->snapshot();
        $snapshot['transactions'][0]['name'] = 'Enriched display name';
        $snapshot['transactions'] = array_reverse($snapshot['transactions']);
        $this->overrides['/transactions/get'] = $snapshot;
        $this->assertSame($snapshot['transactions'], app(Client::class)->fetch());
        $this->assertCount(1, $this->callsTo('/item/remove'));
    }

    public function test_product_not_ready_is_retried_without_recreating_the_item(): void
    {
        $attempt = 0;
        $this->overrides['/transactions/get'] = function () use (&$attempt) {
            return ++$attempt < 3
                ? Http::response(['error_code' => 'PRODUCT_NOT_READY', 'error_message' => 'PRIVATE_PROVIDER_DETAIL'], 400)
                : Http::response($this->snapshot());
        };
        $this->assertSame($this->snapshot()['transactions'], app(Client::class)->fetch());
        $this->assertCount(3, $this->callsTo('/transactions/get'));
        $this->assertCount(1, $this->callsTo('/sandbox/public_token/create'));
        $this->assertCount(1, $this->callsTo('/item/public_token/exchange'));
        $this->assertCount(1, $this->callsTo('/item/remove'));
        Sleep::assertSleptTimes(2);
    }

    public static function incompleteSnapshots(): array
    {
        return ['not yet reflected' => [0, false], 'partial total' => [2, false], 'truncated page' => [2, true]];
    }

    #[DataProvider('incompleteSnapshots')]
    public function test_valid_partial_results_are_retried_until_the_whole_scenario_is_present(int $count, bool $fullTotal): void
    {
        $partial = $this->snapshot();
        $partial['transactions'] = array_slice($partial['transactions'], 0, $count);
        if (! $fullTotal) {
            $partial['total_transactions'] = $count;
        }
        $attempt = 0;
        $this->overrides['/transactions/get'] = function () use (&$attempt, $partial) {
            return Http::response(++$attempt === 1 ? $partial : $this->snapshot());
        };
        $this->assertSame($this->snapshot()['transactions'], app(Client::class)->fetch());
        $this->assertCount(2, $this->callsTo('/transactions/get'));
        $this->assertCount(1, $this->callsTo('/item/remove'));
        Sleep::assertSleptTimes(1);
    }

    public function test_not_ready_retries_have_a_fixed_limit_and_cleanup_still_runs(): void
    {
        $this->overrides['/transactions/get'] = fn () => Http::response(['error_code' => 'PRODUCT_NOT_READY'], 400);
        $this->failure();
        $this->assertCount(5, $this->callsTo('/transactions/get'));
        $this->assertCount(1, $this->callsTo('/item/remove'));
        Sleep::assertSleptTimes(4);
    }

    public function test_empty_successful_responses_cannot_be_mistaken_for_a_complete_scenario(): void
    {
        $empty = $this->snapshot();
        $empty['transactions'] = [];
        $empty['total_transactions'] = 0;
        $this->overrides['/transactions/get'] = $empty;
        $this->failure();
        $this->assertCount(5, $this->callsTo('/transactions/get'));
        $this->assertCount(1, $this->callsTo('/item/remove'));
    }

    public static function corruptSnapshots(): array
    {
        $cases = ['missing total', 'string total', 'negative total', 'extra total', 'count exceeds total', 'missing account',
            'extra account', 'wrong subtype', 'wrong account currency', 'wrong item', 'item error', 'missing transaction id',
            'duplicate transaction id', 'wrong transaction account', 'wrong currency', 'unofficial currency',
            'missing name', 'wrong description', 'wrong amount', 'numeric string amount', 'wrong date', 'invalid date', 'wrong pending',
            'nonboolean pending', 'duplicate transaction content', 'non-list transactions'];

        return array_combine($cases, array_map(static fn (string $case): array => [$case], $cases));
    }

    #[DataProvider('corruptSnapshots')]
    public function test_corrupt_or_unexpected_transactions_fail_closed_and_are_removed(string $case): void
    {
        $snapshot = $this->snapshot();
        switch ($case) {
            case 'missing total': unset($snapshot['total_transactions']);
                break;
            case 'string total': $snapshot['total_transactions'] = (string) $snapshot['total_transactions'];
                break;
            case 'negative total': $snapshot['total_transactions'] = -1;
                break;
            case 'extra total': $snapshot['total_transactions']++;
                break;
            case 'count exceeds total': $snapshot['total_transactions']--;
                break;
            case 'missing account': unset($snapshot['accounts']);
                break;
            case 'extra account': $snapshot['accounts'][] = $snapshot['accounts'][0];
                break;
            case 'wrong subtype': $snapshot['accounts'][0]['subtype'] = 'savings';
                break;
            case 'wrong account currency': $snapshot['accounts'][0]['balances']['iso_currency_code'] = 'CAD';
                break;
            case 'wrong item': $snapshot['item']['item_id'] = 'another-item';
                break;
            case 'item error': $snapshot['item']['error'] = ['error_message' => 'PRIVATE_PROVIDER_DETAIL'];
                break;
            case 'missing transaction id': unset($snapshot['transactions'][0]['transaction_id']);
                break;
            case 'duplicate transaction id': $snapshot['transactions'][1]['transaction_id'] = $snapshot['transactions'][0]['transaction_id'];
                break;
            case 'wrong transaction account': $snapshot['transactions'][0]['account_id'] = 'another-account';
                break;
            case 'wrong currency': $snapshot['transactions'][0]['iso_currency_code'] = 'CAD';
                break;
            case 'unofficial currency': $snapshot['transactions'][0]['unofficial_currency_code'] = 'BTC';
                break;
            case 'missing name': unset($snapshot['transactions'][0]['name']);
                break;
            case 'wrong description': $snapshot['transactions'][0]['original_description'] = 'PRIVATE_PROVIDER_DETAIL';
                break;
            case 'wrong amount': $snapshot['transactions'][0]['amount'] += 0.01;
                break;
            case 'numeric string amount': $snapshot['transactions'][0]['amount'] = (string) $snapshot['transactions'][0]['amount'];
                break;
            case 'wrong date': $snapshot['transactions'][0]['date'] = '2001-01-01';
                break;
            case 'invalid date': $snapshot['transactions'][0]['date'] = '2026-02-30';
                break;
            case 'wrong pending': $snapshot['transactions'][0]['pending'] = ! $snapshot['transactions'][0]['pending'];
                break;
            case 'nonboolean pending': $snapshot['transactions'][0]['pending'] = 'false';
                break;
            case 'duplicate transaction content':
                $id = $snapshot['transactions'][1]['transaction_id'];
                $snapshot['transactions'][1] = $snapshot['transactions'][0];
                $snapshot['transactions'][1]['transaction_id'] = $id;
                break;
            case 'non-list transactions': $snapshot['transactions'] = ['unexpected' => $snapshot['transactions'][0]];
                break;
        }
        $this->overrides['/transactions/get'] = $snapshot;
        $this->failure();
        $this->assertCount(1, $this->callsTo('/transactions/get'));
        $this->assertCount(1, $this->callsTo('/item/remove'));
        Sleep::assertNeverSlept();
    }

    public static function providerFailures(): array
    {
        return [
            'create redirect' => ['/sandbox/public_token/create', 302, false],
            'create failure' => ['/sandbox/public_token/create', 500, false],
            'exchange redirect' => ['/item/public_token/exchange', 307, false],
            'exchange failure' => ['/item/public_token/exchange', 500, false],
            'get redirect' => ['/transactions/get', 302, true],
            'get unauthorized' => ['/transactions/get', 401, true],
            'get throttled' => ['/transactions/get', 429, true],
            'get failure' => ['/transactions/get', 500, true],
            'remove redirect' => ['/item/remove', 307, true],
            'remove failure' => ['/item/remove', 500, true],
        ];
    }

    #[DataProvider('providerFailures')]
    public function test_http_errors_and_redirects_never_expose_response_bodies_or_return_transactions(string $path, int $status, bool $cleanup): void
    {
        $this->overrides[$path] = fn () => Http::response(['error_message' => 'PRIVATE_PROVIDER_DETAIL '.self::SECRET], $status,
            ['Location' => 'https://production.plaid.com/collect']);
        $this->failure();
        $this->assertCount(1, $this->callsTo($path));
        $this->assertCount($cleanup ? 1 : 0, $this->callsTo('/item/remove'));
        foreach ($this->calls as $call) {
            $this->assertFalse($call['options']['allow_redirects']);
            $this->assertSame('sandbox.plaid.com', parse_url($call['url'], PHP_URL_HOST));
        }
        Sleep::assertNeverSlept();
    }

    public static function malformedResponses(): array
    {
        return [
            'invalid public token' => ['/sandbox/public_token/create', ['public_token' => 'public-production-no-use'], false],
            'no public token' => ['/sandbox/public_token/create', ['request_id' => 'synthetic'], false],
            'invalid access token' => ['/item/public_token/exchange', ['access_token' => 'access-production-no-use'], false],
            'missing access token' => ['/item/public_token/exchange', ['item_id' => 'synthetic-item'], false],
            'missing item with usable token' => ['/item/public_token/exchange', ['access_token' => self::ACCESS_TOKEN], true],
            'non-JSON get' => ['/transactions/get', '<html>PRIVATE_PROVIDER_DETAIL</html>', true],
            'scalar get' => ['/transactions/get', 'null', true],
            'list get' => ['/transactions/get', [], true],
            'malformed removal' => ['/item/remove', ['removed' => true], true],
        ];
    }

    #[DataProvider('malformedResponses')]
    public function test_malformed_contracts_fail_closed_and_cleanup_when_a_usable_token_was_received(string $path, mixed $body, bool $cleanup): void
    {
        $this->overrides[$path] = fn () => Http::response($body);
        $this->failure();
        $this->assertCount($cleanup ? 1 : 0, $this->callsTo('/item/remove'));
        Sleep::assertNeverSlept();
    }

    public function test_connection_exception_is_sanitized_without_retaining_its_previous_exception(): void
    {
        $this->overrides['/transactions/get'] = static fn () => throw new ConnectionException('PRIVATE_PROVIDER_DETAIL '.self::SECRET.' '.self::ACCESS_TOKEN);
        $this->failure();
        $this->assertCount(1, $this->callsTo('/transactions/get'));
        $this->assertCount(1, $this->callsTo('/item/remove'));
    }

    public function test_cleanup_failure_overrides_success_without_returning_the_raw_snapshot(): void
    {
        $this->overrides['/item/remove'] = static fn () => throw new ConnectionException('PRIVATE_PROVIDER_DETAIL '.self::ACCESS_TOKEN);
        $error = $this->failure();
        $this->assertSame('Plaid Sandbox temporary Item cleanup could not be confirmed.', $error->getMessage());
        $this->assertCount(1, $this->callsTo('/transactions/get'));
        $this->assertCount(1, $this->callsTo('/item/remove'));
    }
}
