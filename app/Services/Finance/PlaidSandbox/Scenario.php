<?php

namespace App\Services\Finance\PlaidSandbox;

/** Only fixed fictional purchases go to Plaid. Never derive the scenario from an ERP receipt. */
final class Scenario
{
    public static function transactions(): array
    {
        $today = now('UTC')->toImmutable();

        return array_map(static fn (array $entry): array => [
            'name' => $entry[0], 'amount' => $entry[1],
            'date' => $today->subDays($entry[2])->toDateString(), 'pending' => $entry[3],
        ], [
            ['The Home Depot', 385.72, 7, false],
            ["Lowe's", 215.30, 6, false],
            ['Shell', 87.50, 5, false],
            ['Ferguson', 1250.00, 4, false],
            ['Grainger', 152.00, 3, false],
            ['United Rentals', -65.00, 2, false],
            ['Harbor Freight', 320.00, 1, true],
        ]);
    }

    public static function offline(): array
    {
        $rows = [];
        foreach (self::transactions() as $i => $entry) {
            $rows[] = $entry + [
                'account_id' => 'offline-checking',
                'transaction_id' => 'offline-'.$i,
                'merchant_name' => $entry['name'],
                'iso_currency_code' => 'USD',
            ];
        }

        return $rows;
    }
}
