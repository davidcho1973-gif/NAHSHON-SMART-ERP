<?php

namespace App\Services\Finance\PlaidSandbox;

use UnexpectedValueException;

/** Keep only the fields needed by the preview. Never put a Plaid response or token in the session. */
final class Transactions
{
    public static function snapshot(array $transactions): array
    {
        if (! array_is_list($transactions) || ! $transactions || count($transactions) > 100) {
            throw new UnexpectedValueException('Invalid Sandbox batch.');
        }

        $rows = $superseded = [];
        $account = null;
        foreach ($transactions as $tx) {
            $id = $tx['transaction_id'] ?? null;
            $account ??= $tx['account_id'] ?? null;
            $date = $tx['authorized_date'] ?? $tx['date'] ?? null;
            $merchant = $tx['original_description'] ?? $tx['merchant_name'] ?? $tx['name'] ?? null;
            $previous = $tx['pending_transaction_id'] ?? null;
            if (! is_string($id) || trim($id) === '' || strlen($id) > 150
                || ! is_string($account) || trim($account) === '' || ($tx['account_id'] ?? null) !== $account
                || ! is_string($merchant) || trim($merchant) === '' || mb_strlen($merchant) > 250
                || ! is_bool($tx['pending'] ?? null) || ($tx['iso_currency_code'] ?? '') !== 'USD'
                || ! self::validDate($date) || ! self::validDate($tx['date'] ?? null)
                || ($previous !== null && (! is_string($previous) || $previous === $id || $tx['pending']))) {
                throw new UnexpectedValueException('Invalid Sandbox transaction.');
            }
            $row = [
                'merchant' => trim($merchant), 'date' => $date, 'posted' => $tx['date'],
                'cents' => self::cents($tx['amount'] ?? null), 'pending' => $tx['pending'],
                'previous' => $previous,
            ];
            if (isset($rows[$id]) && $rows[$id] !== $row) {
                throw new UnexpectedValueException('Conflicting Sandbox transaction.');
            }
            $rows[$id] = $row;
            if ($previous !== null) {
                $superseded[$previous] = true;
            }
        }

        foreach ($superseded as $id => $_) {
            if (isset($rows[$id]) && $rows[$id]['pending']) {
                unset($rows[$id]);
            }
        }

        return array_values(array_map(static function ($row) {
            unset($row['previous']);

            return $row;
        }, $rows));
    }

    public static function cents(mixed $amount): int
    {
        if (! (is_string($amount) || is_float($amount) || is_int($amount))
            || ! preg_match('/^(-?)(\d{1,12})(?:\.(\d{1,2}))?$/D', (string) $amount, $parts)) {
            throw new UnexpectedValueException('Invalid USD amount.');
        }

        $cents = (int) $parts[2] * 100 + (int) str_pad($parts[3] ?? '', 2, '0');

        return $parts[1] === '-' ? -$cents : $cents;
    }

    private static function validDate(mixed $date): bool
    {
        return is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}
