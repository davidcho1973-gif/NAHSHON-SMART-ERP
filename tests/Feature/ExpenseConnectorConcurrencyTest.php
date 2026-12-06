<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\IntelligentDocument;
use App\Models\MaterialReceipt;
use App\Models\MobileExpense;
use App\Models\ProcurementItem;
use App\Models\Site;
use App\Services\Finance\DocumentExpenseConnector;
use App\Services\Finance\MaterialReceiptExpenseConnector;
use App\Services\Finance\ProcurementExpenseConnector;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExpenseConnectorConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_each_connector_locks_before_pending_check_and_never_rewrites_committed_approval(): void
    {
        $company = Company::create(['code' => 'CONNECTOR-LOCK', 'name' => 'Synthetic', 'status' => 'active']);
        $site = Site::create(['company_id' => $company->id, 'code' => 'CONNECTOR-LOCK', 'name' => 'Synthetic', 'status' => 'active']);
        $doc = IntelligentDocument::create(['uuid' => Str::uuid(), 'company_id' => $company->id, 'site_id' => $site->id,
            'source' => 'dropzone', 'disk' => 'local', 'file_path' => 'synthetic-missing.pdf', 'original_file_name' => 'synthetic.pdf',
            'stored_file_name' => 'synthetic.pdf', 'extension' => 'pdf', 'mime_type' => 'application/pdf', 'sha256' => hash('sha256', 'synthetic'),
            'document_type' => 'invoice', 'ai_status' => 'ready', 'ai_payload' => ['money' => ['flow' => 'out', 'amount' => 90, 'currency' => 'USD', 'paid_on' => '2026-12-05']]]);
        $receipt = MaterialReceipt::create(['company_id' => $company->id, 'site_id' => $site->id, 'received_on' => '2026-12-05', 'status' => 'confirmed']);
        $receipt->lines()->create(['name' => 'Synthetic material', 'quantity' => 1, 'unit_price' => 90]);
        $procurement = ProcurementItem::create(['project_code' => 'SYNTHETIC', 'site_id' => $site->id, 'wbs_code' => 'LOCK', 'status' => '입고완료', 'amount' => 90, 'currency' => 'USD']);
        $cases = [
            ['document:'.$doc->id, fn () => app(DocumentExpenseConnector::class)->sync($doc), fn () => $doc->update(['ai_payload' => ['money' => ['flow' => 'out', 'amount' => 180]]])],
            ['material-receipt:'.$receipt->id, fn () => app(MaterialReceiptExpenseConnector::class)->sync($receipt), fn () => $receipt->lines()->update(['unit_price' => 180])],
            ['procurement:'.$procurement->id, fn () => app(ProcurementExpenseConnector::class)->sync($procurement), fn () => $procurement->update(['amount' => 180])],
        ];
        $primary = DB::getDefaultConnection();
        config(['database.connections.connector_approval' => config('database.connections.'.$primary)]);
        $parallel = DB::connection('connector_approval');
        $parallel->statement("SET lock_timeout = '150ms'");
        $attempted = false;
        $blocked = false;
        $activeId = null;
        DB::listen(function (QueryExecuted $query) use ($primary, $parallel, &$attempted, &$blocked, &$activeId): void {
            if ($activeId && ! $attempted && $query->connectionName === $primary && str_starts_with(strtolower($query->sql), 'select')
                && str_contains($query->sql, 'mobile_expenses') && str_contains($query->sql, 'source_ref')) {
                $attempted = true;
                try {
                    $parallel->table('mobile_expenses')->where('id', $activeId)->update(['status' => 'approved']);
                } catch (QueryException $e) {
                    $this->assertSame('55P03', $e->errorInfo[0]);
                    $blocked = true;
                }
            }
        });
        try {
            foreach ($cases as [$ref, $sync, $change]) {
                $expense = MobileExpense::create(['company_id' => $company->id, 'site_id' => $site->id, 'source_ref' => $ref,
                    'amount' => 10, 'payment_type' => 'corporate', 'category' => 'material', 'description' => 'Synthetic',
                    'expense_date' => '2026-12-05', 'status' => 'pending', 'ocr_data' => ['source' => 'document-hub']]);
                $activeId = $expense->id;
                $attempted = $blocked = false;
                $sync();
                $this->assertTrue($attempted, $ref.' must read the existing expense.');
                $this->assertTrue($blocked, $ref.' must lock before inspecting pending status.');
                $this->assertSame(90.0, (float) $expense->fresh()->amount);
                $activeId = null;
                $parallel->table('mobile_expenses')->where('id', $expense->id)->update(['status' => 'approved']);
                $change();
                $sync();
                $this->assertSame('approved', $expense->fresh()->status);
                $this->assertSame(90.0, (float) $expense->fresh()->amount);
            }
        } finally {
            $activeId = null;
            DB::purge('connector_approval');
        }
    }
}
