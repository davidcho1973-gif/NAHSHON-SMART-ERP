<?php

namespace App\Services\WorkFollowup;

use App\Models\User;
use App\Services\Inventory\MaterialReturnFinanceService;
use App\Services\ReceiptInbox\ReceiptInboxService;
use App\Services\Wbs\WbsTimeAllocationService;
use Illuminate\Auth\Access\AuthorizationException;

/** Reads domain-owned evidence; this class does not create a second stock/payroll/receipt ledger. */
class OperationalFollowupSources
{
    public const TYPES = ['material_return', 'labor_allocation', 'receipt_inbox', 'receipt_inbox_health'];

    private const PROVIDERS = [
        'material_return' => MaterialReturnFinanceService::class,
        'labor_allocation' => WbsTimeAllocationService::class,
        'receipt_inbox' => ReceiptInboxService::class,
        'receipt_inbox_health' => ReceiptInboxService::class,
    ];

    public function snapshot(User $actor, string $type, int $id): array
    {
        abort_unless(isset(self::PROVIDERS[$type]), 422, '연결할 업무 종류를 확인하세요.');
        try {
            $method = $type === 'receipt_inbox_health' ? 'followupInboxState' : 'followupState';
            $state = app(self::PROVIDERS[$type])->{$method}($actor, $id);
        } catch (AuthorizationException $e) {
            abort(403, '연결된 업무의 현재 조회 권한을 확인하세요.');
        }
        foreach (['company_id', 'site_id', 'title', 'stage', 'next_action', 'complete', 'cancelled', 'fingerprint', 'source_url'] as $key) {
            if (! array_key_exists($key, $state)) {
                throw new \LogicException('Incomplete operational followup contract: '.$type.'/'.$key);
            }
        }
        if (! is_bool($state['complete']) || ! is_bool($state['cancelled']) || ! is_string($state['fingerprint']) || $state['fingerprint'] === '') {
            throw new \LogicException('Invalid operational completion evidence: '.$type);
        }
        if (! is_string($state['source_url']) || ! str_starts_with($state['source_url'], '/') || str_starts_with($state['source_url'], '//')) {
            throw new \LogicException('Operational source links must remain inside ERP.');
        }

        return $state;
    }

    /** Domain services enforce their own current permissions before exposing candidate identifiers. */
    public function candidates(User $actor, string $type, int $siteId, int $afterId, int $limit = 50): array
    {
        abort_unless(isset(self::PROVIDERS[$type]), 422);

        try {
            $method = $type === 'receipt_inbox_health' ? 'followupInboxCandidates' : 'followupCandidates';

            return app(self::PROVIDERS[$type])->{$method}($actor, $siteId, $afterId, min(50, max(1, $limit)));
        } catch (AuthorizationException $e) {
            abort(403, '연결된 업무의 현재 조회 권한을 확인하세요.');
        }
    }
}
