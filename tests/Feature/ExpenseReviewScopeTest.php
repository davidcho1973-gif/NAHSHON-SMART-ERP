<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\MobileExpense;
use App\Models\Site;
use App\Models\User;
use App\Services\Finance\ExpenseReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpenseReviewScopeTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(bool $managed = false): array
    {
        $company = Company::create(['code' => 'REVIEW', 'name' => 'Review', 'status' => 'active']);
        $site = Site::create(['company_id' => $company->id, 'code' => 'OWN', 'name' => 'Own', 'status' => 'active']);
        $other = Site::create(['company_id' => $company->id, 'code' => 'OTHER', 'name' => 'Other', 'status' => 'active']);
        $actor = User::factory()->create(['access_role' => 'admin', 'account_status' => 'active', 'access_scope' => 'site',
            'allowed_company_id' => $company->id, 'allowed_site_id' => $site->id,
            'job_role' => $managed ? 'accounting' : null, 'job_site_ids' => $managed ? [$site->id] : null,
            'job_permissions' => $managed ? ['finance' => ['view', 'approve', 'pay']] : null]);
        $expense = MobileExpense::create(['company_id' => $company->id, 'site_id' => $other->id, 'payment_type' => 'corporate',
            'category' => 'material', 'description' => 'Synthetic scope test', 'amount' => 12, 'expense_date' => now()->toDateString(), 'status' => 'pending']);

        return [$actor, $expense, $site];
    }

    public function test_site_scoped_legacy_admin_cannot_review_foreign_site_via_receipt_http_route(): void
    {
        [$actor, $expense] = $this->fixture();
        $this->actingAsPersonalAppUser($actor)->patch('/mobile-expense/'.$expense->id.'/review', ['decision' => 'approved'])->assertForbidden();
        $this->assertSame('pending', $expense->fresh()->status);
    }

    public function test_site_scoped_legacy_admin_cannot_review_foreign_site_via_finance_api(): void
    {
        [$actor, $expense] = $this->fixture();
        $response = $this->actingAsPersonalAppUser($actor)->postJson('/smart-company-api/api_reviewExpense', ['args' => [$expense->id, 'approved'], 'siteId' => 'ALL']);
        $this->assertFalse($response->json('success'));
        $this->assertSame('pending', $expense->fresh()->status);
    }

    public function test_managed_finance_http_lookup_already_rejects_foreign_site(): void
    {
        [$actor, $expense] = $this->fixture(true);
        $response = $this->actingAsPersonalAppUser($actor)->patch('/mobile-expense/'.$expense->id.'/review', ['decision' => 'approved']);
        $this->assertContains($response->status(), [403, 404]);
        $this->assertSame('pending', MobileExpense::withoutGlobalScopes()->findOrFail($expense->id)->status);
    }

    public function test_service_uses_explicit_managed_reviewer_scope_without_an_http_actor(): void
    {
        [$actor, $expense] = $this->fixture(true);
        $result = app(ExpenseReviewService::class)->review($expense, 'approved', $actor);
        $this->assertFalse($result['success']);
        $this->assertSame('pending', $expense->fresh()->status);
    }

    public function test_allowed_site_can_be_reviewed_and_null_site_cannot_bypass_a_site_grant(): void
    {
        [$actor, $expense, $site] = $this->fixture();
        $expense->update(['site_id' => null]);
        $service = app(ExpenseReviewService::class);
        $this->assertFalse($service->review($expense, 'approved', $actor)['success']);
        $expense->update(['site_id' => $site->id]);
        $this->assertTrue($service->review($expense, 'approved', $actor)['success']);
    }

    public function test_persisted_scope_wins_over_forged_model_and_managed_own_site_still_works(): void
    {
        [$actor, $expense, $site] = $this->fixture(true);
        $service = app(ExpenseReviewService::class);
        $expense->site_id = $site->id;
        $this->assertFalse($service->review($expense, 'approved', $actor)['success']);
        $expense->refresh()->update(['site_id' => $site->id]);
        $this->assertTrue($service->review($expense, 'approved', $actor)['success']);
    }

    public function test_company_scope_cannot_approve_another_company_or_inconsistent_company_site(): void
    {
        [$actor, $expense, $site] = $this->fixture();
        $actor->update(['access_scope' => 'company']);
        $otherCompany = Company::create(['code' => 'FOREIGN', 'name' => 'Foreign', 'status' => 'active']);
        $expense->update(['site_id' => null, 'company_id' => $otherCompany->id]);
        $service = app(ExpenseReviewService::class);
        $this->assertFalse($service->review($expense, 'approved', $actor)['success']);
        $expense->update(['site_id' => $site->id]);
        $this->assertFalse($service->review($expense, 'approved', $actor)['success']);
        $this->assertSame('pending', $expense->fresh()->status);
    }

    public function test_revoked_reviewer_cannot_use_a_stale_authorized_user_instance(): void
    {
        [$actor, $expense, $site] = $this->fixture();
        $expense->update(['site_id' => $site->id]);
        $stale = clone $actor;
        $actor->update(['account_status' => 'inactive']);
        $this->assertFalse(app(ExpenseReviewService::class)->review($expense, 'approved', $stale)['success']);
        $this->assertSame('pending', $expense->fresh()->status);
    }
}
