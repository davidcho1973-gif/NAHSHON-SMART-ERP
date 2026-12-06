<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\MaterialReceipt;
use App\Models\Site;
use App\Models\User;
use App\Services\Inventory\MaterialStockService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MaterialStockConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_concurrent_outbound_waits_for_receipt_lock_and_rechecks_remaining_quantity(): void
    {
        $company = Company::create(['code' => 'STOCK-LOCK', 'name' => 'Stock lock', 'status' => 'active']);
        $site = Site::create(['company_id' => $company->id, 'code' => 'STOCK-LOCK', 'name' => 'Stock lock', 'status' => 'active']);
        $actor = User::factory()->create(['access_role' => 'admin', 'account_status' => 'active', 'access_scope' => 'site', 'allowed_site_id' => $site->id, 'allowed_company_id' => $company->id]);
        $receipt = MaterialReceipt::create(['site_id' => $site->id, 'company_id' => $company->id, 'status' => 'confirmed', 'received_on' => now()->toDateString(), 'confirmed_at' => now(), 'confirmed_by_id' => $actor->id]);
        $line = $receipt->lines()->create(['name' => 'Lock sample', 'quantity' => 10, 'unit' => 'EA']);
        $data = ['site_id' => $site->id, 'line_id' => $line->id, 'kind' => 'return', 'quantity' => 4, 'occurred_on' => now()->toDateString(), 'note' => 'Synthetic supplier return', 'request_key' => (string) Str::uuid()];
        $service = app(MaterialStockService::class);
        $primary = DB::getDefaultConnection();
        config(['database.connections.stock_parallel' => config('database.connections.'.$primary)]);
        DB::connection('stock_parallel')->statement("SET lock_timeout = '150ms'");
        try {
            DB::connection($primary)->beginTransaction();
            DB::connection($primary)->table('material_receipts')->where('id', $receipt->id)->lockForUpdate()->first();
            DB::setDefaultConnection('stock_parallel');
            try {
                $service->move($actor, $data);
                $this->fail('Concurrent outbound must wait for the receipt lock.');
            } catch (QueryException $e) {
                $this->assertSame('55P03', $e->errorInfo[0]);
            } finally {
                DB::setDefaultConnection($primary);
            }
            $service->move($actor, array_replace($data, ['quantity' => 8, 'request_key' => (string) Str::uuid()]));
            DB::connection($primary)->commit();
            try {
                $service->move($actor, $data);
                $this->fail('The committed outbound leaves only two units.');
            } catch (HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
            $this->assertSame(2000, $service->balances($line->fresh())[$site->id]);
            $this->assertDatabaseCount('material_stock_movements', 1);
        } finally {
            DB::setDefaultConnection($primary);
            while (DB::connection($primary)->transactionLevel() > 0) {
                DB::connection($primary)->rollBack();
            }
            DB::purge('stock_parallel');
        }
    }
}
