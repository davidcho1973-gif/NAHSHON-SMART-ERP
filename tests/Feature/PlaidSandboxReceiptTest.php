<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\MobileExpense;
use App\Models\Project;
use App\Models\Site;
use App\Models\User;
use App\Services\Finance\ExpenseRegistrationService;
use App\Services\Finance\PlaidSandbox\ReceiptMatcher;
use App\Services\Finance\PlaidSandbox\Scenario;
use App\Services\Finance\PlaidSandbox\Transactions;
use App\Support\ReceiptFilePayload;
use App\Support\WorkerDeviceSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use UnexpectedValueException;

class PlaidSandboxReceiptTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private User $manager;

    private const URL = '/mobile-expense/plaid-sandbox';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('UTC')->setDate(2026, 12, 13)->setTime(12, 0));
        Queue::fake();
        Http::preventStrayRequests();
        Storage::fake('public');
        Storage::fake('local');
        $company = Company::create(['code' => 'SB', 'name' => 'Synthetic', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $company->id, 'code' => 'A', 'name' => 'Site Alpha', 'status' => 'active']);
        $this->manager = User::factory()->create(['access_role' => 'admin', 'access_scope' => 'site',
            'allowed_company_id' => $company->id, 'allowed_site_id' => $this->site->id, 'account_status' => 'active']);
        config(['plaid-sandbox.enabled' => true, 'plaid-sandbox.site_id' => $this->site->id,
            'plaid-sandbox.project_id' => null, 'plaid-sandbox.secret' => null, 'plaid-sandbox.client_id' => null]);
    }

    public function test_new_erp_receipts_match_on_read_and_changes_never_create_or_approve_expenses(): void
    {
        Http::fake();
        $this->actingAsPersonalAppUser($this->manager);
        $this->get(route('mobile-expense.index'))->assertOk()->assertSee(self::URL);
        $this->assertSame('missing', $this->report()['rows'][0]['state']);
        Storage::disk('public')->put('receipts/materials.jpg', 'synthetic-receipt');
        $this->post(route('mobile-expense.store'), [
            'payment_type' => 'corporate', 'category' => '5201 Job Materials',
            'description' => 'Materials', 'amount' => '385.72', 'expense_date' => '2026-12-05',
            'site_id' => $this->site->id, 'receipt_path' => '/storage/receipts/materials.jpg',
            'ocr_data' => ['vendor_name' => 'HOME DEPOT', 'amount' => 385.72],
        ])->assertRedirect(route('mobile-expense.index'));

        $expense = MobileExpense::sole();
        $this->assertSame('pending', $expense->status);
        $before = $expense->getRawOriginal();
        unset($before['receipt_file']);
        $row = $this->report()['rows'][0];
        $this->assertSame('matched', $row['state']);
        $this->assertSame([$expense->id], array_keys($row['receipts']));
        $this->get(route('mobile-expense.receipt', $expense))->assertOk()->assertContent('synthetic-receipt');
        $this->assertSame($row, $this->report()['rows'][0]);
        $after = $expense->fresh()->getRawOriginal();
        unset($after['receipt_file']);
        $this->assertSame($before, $after);
        $expense->update(['amount' => 385.71]);
        $this->assertSame('금액 차이', $this->report()['rows'][0]['reason']);
        $expense->update(['status' => 'rejected']);
        $this->assertSame('missing', $this->report()['rows'][0]['state']);
        $this->assertDatabaseCount('mobile_expenses', 1);
        Http::assertNothingSent();
    }

    public function test_scenario_reports_two_matches_two_reviews_one_missing_pending_credit_and_unpaired_receipt(): void
    {
        $this->actingAsPersonalAppUser($this->manager);
        $this->receipt();
        $this->receipt(['amount' => '215.30', 'expense_date' => '2026-12-07', 'ocr_data' => [
            'source' => 'chat-reviewed', 'confirmed_currency' => 'USD', 'suggested_money' => ['payee' => 'LOWES'],
        ]]);
        foreach ([1, 2] as $number) {
            $this->receipt(['amount' => 1250, 'expense_date' => '2026-12-09', 'ocr_data' => ['vendor_name' => 'Ferguson']]);
        }
        $this->receipt(['amount' => 125, 'expense_date' => '2026-12-10', 'ocr_data' => ['vendor_name' => 'Grainger']]);
        $other = $this->receipt(['amount' => 49, 'ocr_data' => ['vendor_name' => '<script>bad()</script>']]);
        $response = $this->get(self::URL)->assertOk()->assertSee('오프라인 모의 거래')
            ->assertDontSee('Plaid Sandbox 거래 가져오기')->assertDontSee('<script>bad()</script>', false);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $report = $response->viewData('report');
        $this->assertSame(['matched', 'matched', 'missing', 'review', 'review', 'credit', 'pending'], array_column($report['rows'], 'state'));
        $this->assertCount(2, $report['rows'][3]['receipts']);
        $this->assertSame('금액 차이', $report['rows'][4]['reason']);
        $this->assertSame([$other->id], array_keys($report['unpaired']));
        $this->assertSame(0, MobileExpense::whereNotNull('reviewed_at')->count());
    }

    public function test_only_scoped_corporate_receipts_with_evidence_are_candidates(): void
    {
        $this->actingAsPersonalAppUser($this->manager);
        $otherCompany = Company::create(['code' => 'OTHER', 'name' => 'Other', 'status' => 'active']);
        $other = Site::create(['company_id' => $otherCompany->id, 'code' => 'B', 'name' => 'Other Site', 'status' => 'active']);
        $project = Project::create(['company_id' => $this->site->company_id, 'site_id' => $this->site->id,
            'project_code' => 'P-1', 'name' => 'Only this project', 'construction_type' => 'electrical']);
        $projectReceipt = $this->receipt(['project_id' => $project->id]);
        foreach ([['company_id' => $otherCompany->id], ['site_id' => $other->id], ['payment_type' => 'personal'],
            ['status' => 'draft'], ['status' => 'rejected'], ['receipt_file' => null, 'receipt_path' => '/storage/receipts/missing.jpg'],
            ['ocr_data' => ['document_type' => 'invoice', 'vendor_name' => 'Home Depot']], ['expense_date' => '2025-01-01']] as $excluded) {
            $this->receipt($excluded);
        }
        $report = $this->report();
        $this->assertSame('missing', $report['rows'][0]['state']);
        $this->assertEmpty($report['unpaired']);
        config(['plaid-sandbox.project_id' => $project->id]);
        $this->assertSame([$projectReceipt->id], array_keys($this->report()['rows'][0]['receipts']));
        config(['plaid-sandbox.site_id' => $other->id]);
        $this->get(self::URL)->assertForbidden();
        $this->post(self::URL, ['source' => 'sandbox'])->assertForbidden();
    }

    public function test_review_flags_currency_and_duplicate_suspicions_survive_a_precise_match(): void
    {
        $this->actingAsPersonalAppUser($this->manager);
        $receipt = $this->receipt(['ocr_data' => ['document_type' => 'receipt', 'requires_review' => true,
            'receipt_analysis' => ['payee' => 'Home Depot', 'currency' => 'USD', 'review_reasons' => ['uncertain']]]]);
        $this->assertSame('review', $this->report()['rows'][0]['state']);
        $receipt->update(['ocr_data' => ['vendor_name' => 'Home Depot', 'currency' => 'EUR']]);
        $this->assertSame('영수증 통화 확인', $this->report()['rows'][0]['reason']);
        $receipt->update(['ocr_data' => ['vendor_name' => 'Home Depot', 'duplicate_suspect_id' => 42]]);
        $this->assertSame('기존 중복 의심 표시', $this->report()['rows'][0]['reason']);
        $receipt->update(['ocr_data' => ['vendor_name' => 'Home Depot Hardware']]);
        $this->assertSame('가맹점 확인', $this->report()['rows'][0]['reason']);
    }

    public function test_one_receipt_cannot_clear_two_transactions_and_posting_replaces_a_hold(): void
    {
        $this->receipt();
        $tx = Scenario::offline()[0];
        $second = array_replace($tx, ['transaction_id' => 'other']);
        $matcher = app(ReceiptMatcher::class);
        $report = $matcher->compare($this->site, null, Transactions::snapshot([$tx, $second, $tx]));
        $this->assertSame(['review', 'review'], array_column($report['rows'], 'state'));
        $pending = array_replace($tx, ['pending' => true, 'amount' => 400]);
        $second['pending_transaction_id'] = $tx['transaction_id'];
        $second['authorized_date'] = $tx['date'];
        $second['date'] = '2026-12-12';
        $report = $matcher->compare($this->site, null, Transactions::snapshot([$second, $pending]));
        $this->assertSame(['matched'], array_column($report['rows'], 'state'));
        $this->assertSame(38572, $report['rows'][0]['cents']);
        $this->expectException(UnexpectedValueException::class);
        Transactions::snapshot([$pending, $tx]);
    }

    public function test_access_requires_an_enabled_local_test_database_strong_login_and_finance_permissions(): void
    {
        Http::fake();
        $this->getJson(self::URL)->assertUnauthorized();
        $this->actingAs($this->manager)->get(self::URL)->assertForbidden();
        $this->actingAsPersonalAppUser($this->manager);
        $this->withSession([WorkerDeviceSession::FLAG => true])->getJson(self::URL)->assertForbidden();
        $this->withSession([WorkerDeviceSession::FLAG => false]);
        $this->manager->update(['access_role' => 'viewer']);
        $this->get(self::URL)->assertForbidden();
        $this->post(self::URL, ['source' => 'sandbox'])->assertForbidden();
        $this->manager->update(['access_role' => 'admin']);
        config(['plaid-sandbox.enabled' => false]);
        $this->get(self::URL)->assertNotFound();
        $this->post(self::URL, ['source' => 'sandbox'])->assertNotFound();
        $this->get(route('mobile-expense.index'))->assertDontSee(self::URL);
        config(['plaid-sandbox.enabled' => true]);
        $this->app['env'] = 'production';
        $this->get(self::URL)->assertNotFound();
        $this->app['env'] = 'staging';
        $this->withSession(['_token' => 'synthetic-csrf'])
            ->post(self::URL, ['source' => 'sandbox', '_token' => 'synthetic-csrf'])->assertNotFound();
        $this->app['env'] = 'testing';
        config(['database.connections.pgsql.host' => 'db.example.test']);
        $this->get(self::URL)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_unconfigured_sandbox_does_not_call_out_or_present_an_offline_result_as_remote(): void
    {
        Http::fake();
        $this->actingAsPersonalAppUser($this->manager);
        $this->post(self::URL, ['source' => 'sandbox'])->assertSessionHas('plaid_error');
        $this->get(self::URL)->assertOk()->assertSee('오프라인 모의 거래')->assertSee('갱신되지 않았습니다');
        $this->postJson(self::URL, ['source' => 'production'])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_reference_date_boundary_and_missing_merchant_never_match_on_amount_alone(): void
    {
        $this->actingAsPersonalAppUser($this->manager);
        $receipt = $this->receipt(['expense_date' => '2026-12-09']);
        $this->assertSame('matched', $this->report()['rows'][0]['state']);
        $receipt->update(['expense_date' => '2026-12-10']);
        $this->assertSame('missing', $this->report()['rows'][0]['state']);
        $receipt->update(['expense_date' => '2026-12-06', 'ocr_data' => []]);
        $this->assertSame('review', $this->report()['rows'][0]['state']);
    }

    public function test_sandbox_import_replaces_snapshot_preserves_last_verified_results_on_failure_and_does_not_submit_receipts(): void
    {
        $this->actingAsPersonalAppUser($this->manager);
        $this->receipt(['description' => 'NEVER-SHARE-ERP-SOURCE']);
        config(['plaid-sandbox.client_id' => 'local-fixture', 'plaid-sandbox.secret' => 'local-fixture-secret']);
        $rows = array_reverse(Scenario::offline());
        $result = ['accounts' => [['account_id' => 'offline-checking', 'type' => 'depository', 'subtype' => 'checking',
            'balances' => ['iso_currency_code' => 'USD']]], 'transactions' => $rows, 'total_transactions' => count($rows),
            'item' => ['item_id' => 'test-item']];
        Http::fake([
            'sandbox.plaid.com/sandbox/public_token/create' => Http::sequence()
                ->push(['public_token' => 'public-sandbox-demo'])->push(['error_code' => 'INVALID'], 400),
            'sandbox.plaid.com/item/public_token/exchange' => Http::response(['access_token' => 'access-sandbox-demo', 'item_id' => 'test-item']),
            'sandbox.plaid.com/transactions/get' => Http::response($result),
            'sandbox.plaid.com/item/remove' => Http::response(['request_id' => 'cleaned']),
        ]);

        $this->post(self::URL, ['source' => 'sandbox', 'site_id' => -1, 'transactions' => [['amount' => 10]]])
            ->assertRedirect(self::URL)->assertSessionMissing('plaid_error');
        $response = $this->get(self::URL)->assertOk()->assertSee('Plaid Sandbox 가상 거래')
            ->assertDontSee('access-sandbox-demo')->assertDontSee('local-fixture-secret');
        $this->assertSame('pending', $response->viewData('report')['rows'][0]['state']);
        $this->assertSame('matched', $response->viewData('report')['rows'][6]['state']);
        $this->post(self::URL, ['source' => 'sandbox'])->assertSessionHas('plaid_error');
        $this->get(self::URL)->assertSee('갱신되지 않았습니다')->assertSee('Plaid Sandbox 가상 거래');
        $this->post(self::URL, ['source' => 'offline'])->assertRedirect(self::URL);
        $this->get(self::URL)->assertSee('오프라인 모의 거래');
        Http::assertSentCount(5);
        Http::assertNotSent(fn ($request) => str_contains($request->body(), 'NEVER-SHARE-ERP-SOURCE'));
        $this->assertDatabaseCount('mobile_expenses', 1);
    }

    private function report(): array
    {
        return $this->get(self::URL)->assertOk()->viewData('report');
    }

    private function receipt(array $changes = []): MobileExpense
    {
        $expense = MobileExpense::withoutEvents(fn () => app(ExpenseRegistrationService::class)->registerPending(array_replace([
            'company_id' => $this->site->company_id, 'site_id' => $this->site->id,
            'payment_type' => 'corporate', 'category' => 'Materials', 'description' => 'Synthetic materials',
            'amount' => '385.72', 'expense_date' => '2026-12-06',
            'ocr_data' => ['vendor_name' => 'Home Depot'], 'receipt_file' => ReceiptFilePayload::encode('synthetic'),
        ], $changes)));
        if (isset($changes['status'])) {
            $expense->update(['status' => $changes['status']]);
        }

        return $expense;
    }
}
