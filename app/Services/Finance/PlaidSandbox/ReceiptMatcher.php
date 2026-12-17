<?php

namespace App\Services\Finance\PlaidSandbox;

use App\Models\MobileExpense;
use App\Models\Project;
use App\Models\Site;
use App\Services\Finance\DuplicateExpenseSentry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

final class ReceiptMatcher
{
    private const DAYS = 3;

    /** Recompute on every read so a late, corrected, or rejected receipt cannot leave a stale match. */
    public function compare(Site $site, ?Project $project, array $transactions): array
    {
        $dates = array_column($transactions, 'date');
        $from = CarbonImmutable::parse(min($dates), 'UTC')->subDays(self::DAYS)->toDateString();
        $to = CarbonImmutable::parse(max($dates), 'UTC')->addDays(self::DAYS)->toDateString();
        $receipts = $this->receipts($site, $project, $from, $to);

        // A match must be unique in BOTH directions. Never let row order pick a winner.
        $exact = $owners = $near = [];
        foreach ($transactions as $index => $tx) {
            if ($tx['pending'] || $tx['cents'] <= 0) {
                continue;
            }
            $merchant = self::merchantKey($tx['merchant']);
            $date = CarbonImmutable::parse($tx['date'], 'UTC');
            $start = $date->subDays(self::DAYS)->toDateString();
            $end = $date->addDays(self::DAYS)->toDateString();
            foreach ($receipts as $id => $receipt) {
                if ($receipt['date'] < $start || $receipt['date'] > $end) {
                    continue;
                }
                $sameMerchant = $merchant !== '' && $receipt['key'] === $merchant;
                $sameAmount = $receipt['cents'] === $tx['cents'];
                if ($sameMerchant && $sameAmount) {
                    $exact[$index][] = $id;
                    $owners[$id][] = $index;
                } elseif ($sameMerchant || $sameAmount) {
                    $near[$index][$id] = $sameMerchant ? '금액 차이' : '가맹점 확인';
                }
            }
        }

        $rows = $linked = [];
        foreach ($transactions as $index => $tx) {
            $ids = $exact[$index] ?? [];
            if ($tx['pending']) {
                [$state, $reason] = ['pending', '출금 확정 후 다시 비교'];
            } elseif ($tx['cents'] <= 0) {
                [$state, $reason] = ['credit', '입금·환불은 지출 대사에서 제외'];
            } elseif (count($ids) > 1) {
                [$state, $reason] = ['review', '같은 조건의 영수증이 여러 건'];
            } elseif ($ids) {
                $id = $ids[0];
                if (count($owners[$id]) > 1) {
                    [$state, $reason] = ['review', '같은 영수증에 거래가 여러 건'];
                } elseif ($receipts[$id]['flag']) {
                    [$state, $reason] = ['review', $receipts[$id]['flag']];
                } else {
                    [$state, $reason] = ['matched', '금액·가맹점 일치, 날짜 차이 3일 이내'];
                }
            } else {
                $possible = array_diff_key($near[$index] ?? [], $owners);
                $ids = array_keys($possible);
                [$state, $reason] = $possible
                    ? ['review', count($possible) === 1 ? reset($possible) : '여러 후보의 금액·가맹점 확인']
                    : ['missing', '조건에 맞는 회사카드 영수증 없음'];
            }

            $candidates = array_intersect_key($receipts, array_flip($ids));
            $linked += $candidates;
            $rows[] = $tx + ['state' => $state, 'reason' => $reason, 'receipts' => $candidates];
        }

        return [
            'rows' => $rows, 'unpaired' => array_diff_key($receipts, $linked),
            'counts' => array_count_values(array_column($rows, 'state')),
            'from' => $from, 'to' => $to,
        ];
    }

    private function receipts(Site $site, ?Project $project, string $from, string $to): array
    {
        $expenses = MobileExpense::query()
            ->where('company_id', $site->company_id)->where('site_id', $site->id)
            ->where('project_id', $project?->id)
            ->where('payment_type', 'corporate')->whereIn('status', ['pending', 'submitted', 'approved', 'paid'])
            ->where('amount', '>', 0)->whereBetween('expense_date', [$from, $to])
            ->select(['id', 'expense_date', 'amount', 'ocr_data', 'receipt_path'])
            ->selectRaw('octet_length(receipt_file) > 0 AS has_file')
            ->selectRaw('strpos(description, ?) > 0 AS duplicate_flag', [DuplicateExpenseSentry::MARK])
            ->orderBy('expense_date')->orderBy('id')->cursor();

        $receipts = [];
        foreach ($expenses as $expense) {
            $data = (array) $expense->ocr_data;
            $analysis = (array) ($data['receipt_analysis'] ?? []);
            if (($data['document_type'] ?? 'receipt') !== 'receipt'
                || (! $expense->has_file && ! $this->storedReceipt($expense->receipt_path))) {
                continue;
            }

            // These are the ERP camera, document inbox and reviewed chat receipt schemas.
            $merchant = $data['vendor_name'] ?? $analysis['payee'] ?? data_get($data, 'suggested_money.payee');
            $merchant = is_string($merchant) ? trim($merchant) : '';
            $currency = $data['confirmed_currency'] ?? $analysis['currency'] ?? $data['currency'] ?? 'USD';
            $flag = match (true) {
                $expense->duplicate_flag || ! empty($data['duplicate_suspect_id']) => '기존 중복 의심 표시',
                $currency !== 'USD' => '영수증 통화 확인',
                ! empty($data['requires_review']) || ! empty($data['review_reasons']) || ! empty($analysis['review_reasons']) => '영수증 판독·검토 필요',
                default => null,
            };
            $receipts[$expense->id] = [
                'id' => $expense->id, 'date' => $expense->expense_date->toDateString(),
                'merchant' => $merchant ?: '가맹점 미확인', 'key' => self::merchantKey($merchant),
                'cents' => Transactions::cents($expense->amount), 'flag' => $flag,
            ];
        }

        return $receipts;
    }

    private function storedReceipt(?string $path): bool
    {
        $path = preg_replace('~^/?storage/~', '', (string) $path);

        return preg_match('~^receipts/[a-zA-Z0-9_./-]+$~D', $path)
            && ! str_contains($path, '..') && Storage::disk('public')->exists($path);
    }

    private static function merchantKey(string $name): string
    {
        $name = preg_replace('/^the\s+/iu', '', trim($name));
        $key = preg_replace('/[^\pL\pN]+/u', '', mb_strtolower($name));

        return mb_strlen($key) >= 3 ? $key : '';
    }
}
