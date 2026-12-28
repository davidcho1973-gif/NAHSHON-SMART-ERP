<?php

namespace App\Services\Finance\PlaidSandbox;

use DateTimeImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/** A disposable Sandbox Item containing only the fixed synthetic scenario. */
final class Client
{
    private const ORIGIN = 'https://sandbox.plaid.com';

    private const ATTEMPTS = 5;

    /** @return list<array<string, mixed>> Raw Plaid transactions, after complete verification and cleanup. */
    public function fetch(): array
    {
        if (! Access::enabled()) {
            throw new RuntimeException('Plaid Sandbox requires an enabled local or testing environment.');
        }

        $credentials = [];
        foreach (['client_id', 'secret'] as $key) {
            $value = config('plaid-sandbox.'.$key);
            if (! is_string($value) || $value === '' || preg_match('/\s/', $value)) {
                throw new RuntimeException('Plaid Sandbox credentials are not configured.');
            }
            $credentials[$key] = $value;
        }

        $accessToken = null;
        try {
            $today = now('UTC')->toDateString();
            $tomorrow = (new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
            $scenario = Scenario::transactions();
            $expected = $this->scenarioFingerprints($scenario, $today);
            // user_custom has no pending flag: a future date_posted produces a pending transaction.
            // https://plaid.com/docs/sandbox/user-custom/
            $custom = [
                'version' => 2,
                'seed' => 'erp-synthetic-receipts-v1',
                'roll_dates_forward' => false,
                'override_accounts' => [[
                    'type' => 'depository',
                    'subtype' => 'checking',
                    'currency' => 'USD',
                    'starting_balance' => 10000,
                    'meta' => ['name' => 'Synthetic Sandbox Checking'],
                    'transactions' => array_map(static fn (array $row): array => [
                        'description' => $row['name'],
                        'amount' => $row['amount'],
                        'currency' => 'USD',
                        'date_transacted' => $row['date'],
                        'date_posted' => $row['pending'] ? $tomorrow : $row['date'],
                    ], $scenario),
                ]],
            ];
            $created = $this->post('/sandbox/public_token/create', $credentials, [
                'institution_id' => 'ins_109508',
                'initial_products' => ['transactions'],
                'options' => [
                    'override_username' => 'user_custom',
                    'override_password' => json_encode($custom, JSON_THROW_ON_ERROR),
                    'transactions' => ['days_requested' => 30],
                ],
            ]);
            $publicToken = $created['public_token'] ?? null;
            if (! $this->sandboxToken($publicToken, 'public')) {
                throw new RuntimeException('Invalid Sandbox token response.');
            }

            $exchanged = $this->post('/item/public_token/exchange', $credentials, ['public_token' => $publicToken]);
            $token = $exchanged['access_token'] ?? null;
            if (! $this->sandboxToken($token, 'access')) {
                throw new RuntimeException('Invalid Sandbox exchange response.');
            }
            // Retain the token before validating anything else, so malformed responses still trigger cleanup.
            $accessToken = $token;
            $itemId = $exchanged['item_id'] ?? null;
            if (! is_string($itemId) || $itemId === '') {
                throw new RuntimeException('Invalid Sandbox Item response.');
            }

            for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
                if ($attempt > 0) {
                    Sleep::for(2 ** ($attempt - 1))->seconds();
                }
                $snapshot = $this->post('/transactions/get', $credentials, [
                    'access_token' => $accessToken,
                    'start_date' => min(array_column($scenario, 'date')),
                    'end_date' => $today,
                    'options' => ['count' => 500, 'offset' => 0, 'include_original_description' => true],
                ]);
                // Only PRODUCT_NOT_READY and an otherwise valid, incomplete scenario are retried.
                if ($snapshot !== null && $this->complete($snapshot, $expected, $itemId)) {
                    return $snapshot['transactions'];
                }
            }
            throw new RuntimeException('The complete Sandbox scenario was not available in time.');
        } catch (Throwable) {
            // Never retain provider exceptions: their messages, bodies or trace arguments can contain credentials.
            throw new RuntimeException('Plaid Sandbox transaction verification failed.');
        } finally {
            if ($accessToken !== null) {
                try {
                    $removed = $this->post('/item/remove', $credentials, ['access_token' => $accessToken]);
                    // API 2020-09-14 returns request_id, not the legacy removed boolean.
                    if (! is_string($removed['request_id'] ?? null) || $removed['request_id'] === '') {
                        throw new RuntimeException('Invalid Sandbox removal response.');
                    }
                } catch (Throwable) {
                    throw new RuntimeException('Plaid Sandbox temporary Item cleanup could not be confirmed.');
                }
            }
        }
    }

    private function sandboxToken(mixed $token, string $kind): bool
    {
        return is_string($token) && preg_match('/\A'.$kind.'-sandbox-[A-Za-z0-9-]+\z/', $token) === 1;
    }

    /** @return array<string, mixed>|null Null means the Transactions product is not ready. */
    private function post(string $path, #[SensitiveParameter] array $credentials, #[SensitiveParameter] array $payload): ?array
    {
        $response = Http::acceptJson()->asJson()
            ->withHeaders(['Plaid-Version' => '2020-09-14'])
            ->withoutRedirecting()->connectTimeout(5)->timeout(20)
            ->withOptions(['verify' => true])
            ->post(self::ORIGIN.$path, $credentials + $payload);
        $body = $response->json();
        if ($path === '/transactions/get' && $response->status() === 400
            && is_array($body) && ($body['error_code'] ?? null) === 'PRODUCT_NOT_READY') {
            return null;
        }
        if (! $response->successful() || ! is_array($body) || array_is_list($body)
            || array_key_exists('error_code', $body)) {
            throw new RuntimeException('Invalid Plaid Sandbox response.');
        }

        return $body;
    }

    /** @return list<string> */
    private function scenarioFingerprints(array $rows, string $today): array
    {
        // A single 500-row page suffices only because the fixed scenario is explicitly bounded here.
        if (! array_is_list($rows) || count($rows) < 1 || count($rows) > 500) {
            throw new RuntimeException('Invalid synthetic scenario.');
        }
        $earliest = (new DateTimeImmutable($today))->modify('-10 days')->format('Y-m-d');
        $result = [];
        foreach ($rows as $row) {
            $fingerprint = $this->fingerprint($row);
            if ($row['date'] < $earliest || $row['date'] > $today) {
                throw new RuntimeException('Synthetic scenario dates are outside the allowed window.');
            }
            $result[] = $fingerprint;
        }
        sort($result);

        return $result;
    }

    /** Validate the entire response, including partial snapshots, before deciding whether to retry. */
    private function complete(#[SensitiveParameter] array $snapshot, array $expected, string $itemId): bool
    {
        $accounts = $snapshot['accounts'] ?? null;
        $rows = $snapshot['transactions'] ?? null;
        $total = $snapshot['total_transactions'] ?? null;
        if (! is_array($accounts) || ! array_is_list($accounts) || count($accounts) !== 1
            || ($accounts[0]['type'] ?? null) !== 'depository' || ($accounts[0]['subtype'] ?? null) !== 'checking'
            || ($accounts[0]['balances']['iso_currency_code'] ?? null) !== 'USD'
            || ! is_string($accounts[0]['account_id'] ?? null) || $accounts[0]['account_id'] === ''
            || ($snapshot['item']['item_id'] ?? null) !== $itemId || ($snapshot['item']['error'] ?? null) !== null
            || ! is_array($rows) || ! array_is_list($rows) || ! is_int($total)
            || $total < 0 || $total > count($expected) || count($rows) > $total) {
            throw new RuntimeException('Invalid Sandbox snapshot.');
        }
        $remaining = array_count_values($expected);
        $ids = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['transaction_id'] ?? null) || $row['transaction_id'] === ''
                || isset($ids[$row['transaction_id']]) || ($row['account_id'] ?? null) !== $accounts[0]['account_id']
                || ! is_string($row['name'] ?? null) || trim($row['name']) === ''
                || ($row['iso_currency_code'] ?? null) !== 'USD' || ($row['unofficial_currency_code'] ?? null) !== null) {
                throw new RuntimeException('Invalid Sandbox transaction.');
            }
            $ids[$row['transaction_id']] = true;
            // Plaid may enrich name/merchant_name; compare the requested original description when present.
            $fingerprint = $this->fingerprint([
                'name' => $row['original_description'] ?? $row['name'] ?? null,
                'amount' => $row['amount'] ?? null,
                'date' => $row['date'] ?? null,
                'pending' => $row['pending'] ?? null,
            ]);
            if (($remaining[$fingerprint] ?? 0) < 1) {
                throw new RuntimeException('Unexpected Sandbox transaction.');
            }
            $remaining[$fingerprint]--;
        }

        return count($rows) === count($expected) && $total === count($expected);
    }

    private function fingerprint(#[SensitiveParameter] mixed $row): string
    {
        $date = is_array($row) && is_string($row['date'] ?? null)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $row['date']) : false;
        if (! is_array($row) || ! is_string($row['name'] ?? null) || trim($row['name']) === ''
            || (! is_int($row['amount'] ?? null) && ! is_float($row['amount'] ?? null))
            || ! is_finite((float) $row['amount']) || abs($row['amount']) > 1000000000
            || abs(round($row['amount'], 2) - $row['amount']) > 0.000001
            || ! is_string($row['date'] ?? null) || ! is_bool($row['pending'] ?? null)
            || ! $date instanceof DateTimeImmutable || $date->format('Y-m-d') !== $row['date']) {
            throw new RuntimeException('Invalid synthetic transaction fields.');
        }

        return json_encode([$row['name'], number_format($row['amount'], 2, '.', ''), $row['date'], $row['pending']], JSON_THROW_ON_ERROR);
    }
}
