<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\MobileExpense;
use App\Models\Site;
use App\Models\User;
use App\Services\Finance\ExpenseReviewService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ExpenseReviewConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_approval_waits_for_mapping_lock_then_rechecks_committed_scope(): void
    {
        $company = Company::create(['code' => 'REVIEW-LOCK', 'name' => 'Review lock', 'status' => 'active']);
        $site = Site::create(['company_id' => $company->id, 'code' => 'LOCK-OWN', 'name' => 'Own', 'status' => 'active']);
        $other = Site::create(['company_id' => $company->id, 'code' => 'LOCK-OTHER', 'name' => 'Other', 'status' => 'active']);
        $actor = User::factory()->create(['access_role' => 'admin', 'account_status' => 'active', 'access_scope' => 'site',
            'allowed_company_id' => $company->id, 'allowed_site_id' => $site->id]);
        $expense = MobileExpense::create(['company_id' => $company->id, 'site_id' => $site->id, 'amount' => 10, 'payment_type' => 'corporate',
            'category' => 'material', 'description' => 'Synthetic lock test', 'expense_date' => now()->toDateString(), 'status' => 'pending']);
        $service = app(ExpenseReviewService::class);
        $primary = DB::getDefaultConnection();
        config(['database.connections.expense_parallel' => config('database.connections.'.$primary)]);
        $parallel = DB::connection('expense_parallel');
        $parallel->statement("SET lock_timeout = '150ms'");
        try {
            DB::connection($primary)->beginTransaction();
            DB::connection($primary)->table('mobile_expenses')->where('id', $expense->id)->lockForUpdate()->first();
            DB::setDefaultConnection('expense_parallel');
            try {
                $service->review($expense, 'approved', $actor);
                $this->fail('Approval must wait for the material mapping transaction.');
            } catch (QueryException $e) {
                $this->assertSame('55P03', $e->errorInfo[0]);
            } finally {
                DB::setDefaultConnection($primary);
            }
            DB::connection($primary)->table('mobile_expenses')->where('id', $expense->id)->update(['site_id' => $other->id]);
            DB::connection($primary)->commit();
            $this->assertFalse($service->review($expense, 'approved', $actor)['success']);
            $this->assertSame('pending', $expense->fresh()->status);
            $expense->refresh()->update(['site_id' => $site->id]);
            $this->assertTrue($service->review($expense, 'approved', $actor)['success']);
        } finally {
            DB::setDefaultConnection($primary);
            while (DB::connection($primary)->transactionLevel() > 0) {
                DB::connection($primary)->rollBack();
            }
            DB::purge('expense_parallel');
        }
    }
}
