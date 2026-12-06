<?php

namespace App\Services\Finance;

use App\Models\MaterialReceipt;
use App\Models\MobileExpense;
use App\Models\ProcurementItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Both entry routes must recognize the same PO before creating a second cost. */
final class MaterialCostSources
{
    public function lock(MaterialReceipt|ProcurementItem $source): void
    {
        // Transaction-scoped PostgreSQL lock also covers the absence of an expense row.
        // Include source identity when no PO exists; unrelated suppliers may serialize,
        // but are never deduplicated solely because their PO strings happen to match.
        $key = filled($source->po_no) && $source->site_id
            ? 'material-cost:'.$source->site_id.':'.mb_strtoupper(trim($source->po_no))
            : 'material-cost:'.$source->getTable().':'.$source->id;
        DB::select('select pg_advisory_xact_lock(hashtext(?))', [$key]);
    }

    public function oppositeExpense(MaterialReceipt|ProcurementItem $source): ?MobileExpense
    {
        $prefix = $source instanceof MaterialReceipt ? 'procurement:' : 'material-receipt:';

        return MobileExpense::query()->whereIn('source_ref', $this->matchingOppositeSources($source)->pluck('id')->map(fn ($id) => $prefix.$id))
            ->whereIn('status', ['pending', 'approved', 'paid'])->orderBy('id')->first();
    }

    public function matchingOppositeSources(MaterialReceipt|ProcurementItem $source): Collection
    {
        $po = trim((string) $source->po_no);
        if ($po === '' || ! $source->site_id) {
            return collect();
        }
        $receipt = $source instanceof MaterialReceipt;
        $class = $receipt ? ProcurementItem::class : MaterialReceipt::class;

        return $class::query()->where('site_id', $source->site_id)
            ->whereRaw('upper(trim(po_no)) = ?', [mb_strtoupper($po)])->get()
            ->filter(fn ($candidate) => $this->sameVendor($source, $candidate));
    }

    private function sameVendor(MaterialReceipt|ProcurementItem $a, MaterialReceipt|ProcurementItem $b): bool
    {
        if ($a->vendor_id && $b->vendor_id) {
            return (int) $a->vendor_id === (int) $b->vendor_id;
        }
        $name = fn ($value) => mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $value)));

        return $name($a->vendor) !== '' && $name($a->vendor) === $name($b->vendor);
    }
}
