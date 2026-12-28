<?php

namespace Tests\Feature;

use App\Models\BillingReceipt;
use App\Models\ClaimWorkRecord;
use App\Models\Company;
use App\Models\ContractBoqLine;
use App\Models\ContractChange;
use App\Models\IntelligentDocument;
use App\Models\MaterialReceipt;
use App\Models\MaterialReceiptLine;
use App\Models\MobileExpense;
use App\Models\PayApplication;
use App\Models\ProcurementItem;
use App\Models\Project;
use App\Models\ProjectContract;
use App\Models\Site;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WorkSection;
use App\Services\Admin\BillingAdminService;
use App\Services\Admin\ContractAdminService;
use App\Services\Finance\BillingCalculator;
use App\Services\Finance\BillingInflowConnector;
use App\Services\Finance\ClaimToCashControlService;
use App\Services\Finance\ContractChangeService;
use App\Services\Finance\SiteCostLedger;
use App\Services\Finance\TransactionCostDeduplicator;
use App\Services\Inventory\MaterialReceiptService;
use App\Services\Ocr\OcrEngine;
use App\Support\SmartCompanyData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * End-to-end PostgreSQL verification for the Claim-to-Cash 6-Lock architecture
 * and all 4 January 2027 pilot verification scenarios:
 *
 *  - Lock #0: Contract pricing model (Lump Sum / Unit Price / T&M / GMP-NTE / Milestone) & baseline readiness
 *  - Lock #1: Receipt != Installed work, cost != claimable revenue, deferred foreman receipt sync queue
 *  - Lock #2: Stored material (F) continuity invariant (D = prevG - prevF, zero double-billing)
 *  - Lock #3: Unapproved CO cost stays in actual cost while revenue stays locked until approval + NTE cap guard
 *  - Lock #4: Multi-channel duplicate cost merge (equipment invoice + card receipt -> $1,000 once) + Open PO reduction + EAC
 *  - Lock #5: Intake-day proof hash (SHA-256) & missing evidence detection before month-end packet failure
 *  - Lock #6: Partial payment, retainage separation, GC shortfall, disputed deduction, overdue AR owner/date, multi-contract inflow match
 */
class ClaimToCashLocksTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $gc;

    private Site $site;

    private Project $project;

    private User $admin;

    private User $collector;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-27 12:00:00');
        Storage::fake('public');

        $this->company = Company::create(['code' => 'MEP', 'name' => 'Sample MEP LLC', 'status' => 'active']);
        $this->gc = Company::create(['code' => 'GC1', 'name' => 'General Contractor A', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $this->company->id, 'code' => 'S1', 'name' => 'Site Alpha', 'status' => 'active']);
        $this->project = Project::create(['project_code' => 'S1-MEP', 'name' => 'Site Alpha MEP', 'site_id' => $this->site->id, 'construction_type' => 'equipment_setting']);
        $this->admin = User::factory()->create(['access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active']);
        $this->collector = User::factory()->create(['name' => '수금담당자', 'access_role' => 'admin', 'access_scope' => 'all_sites', 'account_status' => 'active']);
        $this->actingAs($this->admin);
    }

    private function confirmedClaimProfile(bool $stored = true): array
    {
        return [
            'version' => 1,
            'confirmed_at' => now()->toIso8601String(),
            'confirmed_by' => $this->admin->id,
            'basis_note' => 'Subcontract §7.2 progress billing terms',
            'stored_materials' => $stored,
            'submission_day' => 25,
            'preparation_days' => 5,
            'template_label' => 'AIA G702/G703',
            'requirements' => [],
        ];
    }

    public function test_pilot_case_1_eac_margin_markup_separation_and_zero_contract_pending_state(): void
    {
        // Pilot Verification Case #1: Contract $500,000, Actual $250,000, Open PO $50,000, ETC $140,000
        // Expected: EAC $440,000, Profit $60,000, Margin 12.0%, Markup 20% -> implied revenue margin 16.67%
        $calc = ClaimToCashControlService::calculateEac(500000, 250000, 50000, 140000, 20.0);

        $this->assertSame(440000.0, $calc['eac']);
        $this->assertSame(60000.0, $calc['projectedProfit']);
        $this->assertSame(12.0, $calc['projectedMarginPercent']);
        $this->assertSame('12.00%', $calc['marginLabel']);
        $this->assertSame(20.0, $calc['markupPercent']);
        $this->assertSame(16.67, $calc['impliedRevenueMarginFromMarkup']);

        // Contract $0 must report '산정 대기' (never divide-by-zero or fake 0%)
        $zero = ClaimToCashControlService::calculateEac(0, 4200, 0, 0, 20.0);
        $this->assertNull($zero['projectedMarginPercent']);
        $this->assertSame('pending_contract', $zero['marginStatus']);
        $this->assertSame('산정 대기', $zero['marginLabel']);

        // Verify contract save persists pricingModel, nteCapAmount, markupPercent, collectionOwnerUserId
        $saved = app(ContractAdminService::class)->save([
            'companyId' => $this->company->id,
            'counterpartyId' => $this->gc->id,
            'siteId' => $this->site->id,
            'projectId' => $this->project->id,
            'collectionOwnerUserId' => $this->collector->id,
            'title' => '703K Main MEP Subcontract',
            'direction' => 'receivable',
            'contractType' => 'subcontract',
            'pricingModel' => 'gmp_nte',
            'status' => 'active',
            'originalAmount' => 500000,
            'nteCapAmount' => 550000,
            'retainagePercent' => 10,
            'markupPercent' => 20,
            'paymentTerms' => 'Net 30',
        ]);
        $this->assertTrue($saved['success'], json_encode($saved));
        $contract = ProjectContract::findOrFail($saved['id']);
        $this->assertSame('gmp_nte', $contract->pricing_model);
        $this->assertSame(550000.0, (float) $contract->nte_cap_amount);
        $this->assertSame(20.0, (float) $contract->markup_percent);
        $this->assertSame($this->collector->id, $contract->collection_owner_user_id);
    }

    public function test_pilot_case_2_and_lock_6_partial_payment_retainage_shortfall_dispute_and_overdue_collection(): void
    {
        $contract = ProjectContract::create([
            'company_id' => $this->company->id,
            'counterparty_company_id' => $this->gc->id,
            'site_id' => $this->site->id,
            'project_id' => $this->project->id,
            'title' => '703K Lump Sum',
            'contract_number' => 'GC-703K-001',
            'direction' => 'receivable',
            'pricing_model' => 'lump_sum',
            'status' => 'active',
            'original_amount' => 500000,
            'retainage_percent' => 10,
            'payment_terms' => 'Net 30',
            'lien_notice_required' => true,
            'payload' => ['claim_profile' => $this->confirmedClaimProfile(false)],
        ]);

        // Pay App #1: Progress $100,000, Retainage 10% ($10,000) -> Amount Due $90,000
        $billing = app(BillingAdminService::class);
        $created = $billing->saveBilling([
            'projectContractId' => $contract->id,
            'type' => 'progress',
            'periodStart' => '2026-10-01',
            'periodEnd' => '2026-10-31',
            'thisPeriodAmount' => 100000,
            'storedMaterialsAmount' => 0,
            'retainagePercent' => 10,
        ]);
        $this->assertTrue($created['success'], json_encode($created));
        $app = PayApplication::findOrFail($created['id']);
        $this->assertSame(10000.0, (float) $app->retainage_held);
        $this->assertSame(90000.0, (float) $app->amount_due);

        // Submit & approve with overdue due date (2026-12-01 < 2026-12-27 -> 26 days overdue)
        $app->update([
            'status' => 'approved',
            'submitted_on' => '2026-11-01',
            'approved_on' => '2026-11-10',
            'due_on' => '2026-12-01',
            'approved_amount' => 90000,
        ]);

        // Actual partial payment $60,000 + disputed GC deduction $5,000 (not accepted -> stays in outstanding!)
        $receipt = $billing->saveBillingReceipt([
            'projectContractId' => $contract->id,
            'payApplicationId' => $app->id,
            'receivedOn' => '2026-12-10',
            'amount' => 60000,
            'method' => 'ach',
            'deductionAmount' => 5000,
            'deductionReason' => 'backcharge',
            'deductionAccepted' => '0',
        ]);
        $this->assertTrue($receipt['success'], json_encode($receipt));

        // Assign overdue collection owner and next action date
        $followup = $billing->updateCollectionFollowup([
            'payApplicationId' => $app->id,
            'collectionOwnerUserId' => $this->collector->id,
            'nextCollectionActionOn' => '2026-12-30',
        ]);
        $this->assertTrue($followup['success'], json_encode($followup));

        $report = app(ClaimToCashControlService::class)->evaluateContract($contract->id);
        $this->assertTrue($report['success']);
        $col = $report['locks']['collectionCompletion'];
        $this->assertSame(30000.0, $col['arOutstanding'], '부분 입금 $60k 후 받을 잔액은 $30k (분쟁 차감 $5k 미차감)');
        $this->assertSame(10000.0, $col['retainageHeld'], '유보금 $10k 분리 유지');
        $this->assertSame(5000.0, $col['disputedDeductions']);
        $this->assertCount(1, $col['overdueApplications']);
        $this->assertSame(26, $col['overdueApplications'][0]['overdueDays']);
        $this->assertSame($this->collector->id, $col['overdueApplications'][0]['collectionOwnerUserId']);
        $this->assertSame('2026-12-30', $col['overdueApplications'][0]['nextCollectionActionOn']);
        $this->assertCount(1, $col['missingWaivers'], 'lien_notice_required 계약은 Conditional Waiver 미제출 경보');

        // Multi-contract site inflow disambiguation via explicit contract_number
        $secondContract = ProjectContract::create([
            'company_id' => $this->company->id,
            'counterparty_company_id' => $this->gc->id,
            'site_id' => $this->site->id,
            'project_id' => $this->project->id,
            'title' => '703K Phase 2',
            'contract_number' => 'GC-703K-002',
            'direction' => 'receivable',
            'status' => 'active',
            'original_amount' => 200000,
        ]);
        $inflowDoc = IntelligentDocument::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'project_id' => $this->project->id,
            'file_path' => 'documents/remit_002.pdf',
            'stored_file_name' => 'remit_002.pdf',
            'sha256' => hash('sha256', 'remit_002.pdf'),
            'title' => 'Remittance Advice for GC-703K-002',
            'original_file_name' => 'remit_002.pdf',
            'document_type' => 'remittance',
            'ai_payload' => ['money' => ['flow' => 'in', 'amount' => 15000, 'paid_on' => '2026-12-20']],
        ]);
        app(BillingInflowConnector::class)->sync($inflowDoc);
        $this->assertSame(1, BillingReceipt::where('project_contract_id', $secondContract->id)->where('source_ref', 'document:'.$inflowDoc->id)->count());

        // Ambiguous inflow document without contract ref on a 2-contract site must NOT guess
        $ambiguousDoc = IntelligentDocument::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'project_id' => $this->project->id,
            'file_path' => 'documents/wire.pdf',
            'stored_file_name' => 'wire.pdf',
            'sha256' => hash('sha256', 'wire.pdf'),
            'title' => 'Wire Transfer Advice',
            'original_file_name' => 'wire.pdf',
            'document_type' => 'remittance',
            'ai_payload' => ['money' => ['flow' => 'in', 'amount' => 12000, 'paid_on' => '2026-12-21']],
        ]);
        app(BillingInflowConnector::class)->sync($ambiguousDoc);
        $this->assertSame(0, BillingReceipt::where('source_ref', 'document:'.$ambiguousDoc->id)->count());
    }

    public function test_pilot_case_3_and_lock_3_unapproved_co_cost_and_approval_revenue_gate_with_hybrid_override(): void
    {
        $contract = ProjectContract::create([
            'company_id' => $this->company->id,
            'counterparty_company_id' => $this->gc->id,
            'site_id' => $this->site->id,
            'project_id' => $this->project->id,
            'title' => 'Site Alpha Base Lump Sum',
            'direction' => 'receivable',
            'pricing_model' => 'lump_sum',
            'status' => 'active',
            'original_amount' => 500000,
            'current_amount' => 500000,
            'payload' => ['claim_profile' => $this->confirmedClaimProfile(false)],
        ]);
        $section = WorkSection::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'project_contract_id' => $contract->id,
            'division' => 'Mechanical',
            'code' => 'M-2F',
            'name' => '2F Mechanical Room',
        ]);
        $approvalDoc = IntelligentDocument::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'project_id' => $this->project->id,
            'file_path' => 'documents/co14_signed.pdf',
            'stored_file_name' => 'co14_signed.pdf',
            'sha256' => hash('sha256', 'co14_signed.pdf'),
            'title' => 'Signed CO-014 Approval',
            'original_file_name' => 'co14_signed.pdf',
            'access_level' => 'site',
        ]);

        // Submit Hybrid CO: Base contract is lump_sum, CO is gmp_nte ($20,000, markup 15%)
        $changeSvc = app(ContractChangeService::class);
        $sub = $changeSvc->submit([
            'sectionId' => $section->id,
            'rfiNo' => 'CO-014',
            'kind' => 'add',
            'pricingModel' => 'gmp_nte',
            'nteCapAmount' => 20000,
            'markupPercent' => 15,
            'title' => '2F Bypass Chilled Water Piping',
            'items' => [
                ['description' => '4in Bypass Pipe', 'unit' => 'LS', 'qty' => 1, 'materialPrice' => 10000, 'laborPrice' => 10000],
            ],
        ]);
        $this->assertTrue($sub['success'], json_encode($sub));
        $change = ContractChange::findOrFail($sub['id']);
        $this->assertSame('gmp_nte', $change->pricing_model);
        $this->assertSame(500000.0, (float) $contract->fresh()->current_amount, '승인 전 계약액은 $500,000 유지');

        // Record pre-approval actual spend $14,000 linked to the unapproved CO
        $coExpense = MobileExpense::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'project_id' => $this->project->id,
            'payment_type' => 'corporate',
            'category' => '5201 Job Materials',
            'accounting_account' => '5201 Job Materials',
            'description' => 'Bypass pipe valves for CO-014',
            'amount' => 14000,
            'expense_date' => '2026-12-15',
            'status' => 'approved',
        ]);
        $linked = $changeSvc->linkExpense(['expenseId' => $coExpense->id, 'changeId' => $change->id]);
        $this->assertTrue($linked['success'], json_encode($linked));

        // Before approval: actual cost includes $14,000 AND unapprovedCoCost reports $14,000 separately; contract remains $500k
        $before = app(ClaimToCashControlService::class)->evaluateContract($contract->id);
        $this->assertSame(500000.0, $before['eac']['approvedContractAmount']);
        $this->assertSame(14000.0, $before['eac']['actualCost']);
        $this->assertSame(14000.0, $before['locks']['changeOrderSeparation']['unapprovedCoCost']);
        $this->assertSame(20000.0, $before['locks']['changeOrderSeparation']['unapprovedCoRequestedAmount']);

        // Approve CO with signed GC approval document -> contract increases from $500,000 to $520,000
        $approved = $changeSvc->decide([
            'id' => $change->id,
            'action' => 'approve',
            'approvalDocumentId' => $approvalDoc->id,
            'decidedOn' => '2026-12-20',
        ]);
        $this->assertTrue($approved['success'], json_encode($approved));
        $this->assertSame(520000.0, (float) $contract->fresh()->current_amount, '승인 후 계약액은 $520,000으로 변경');

        $after = app(ClaimToCashControlService::class)->evaluateContract($contract->id);
        $this->assertSame(520000.0, $after['eac']['approvedContractAmount']);
        $this->assertSame(0.0, $after['locks']['changeOrderSeparation']['unapprovedCoCost']);
        $this->assertSame(14000.0, $after['locks']['changeOrderSeparation']['approvedCoCost']);
    }

    public function test_pilot_case_4_and_lock_4_equipment_duplicate_merge_and_open_po_commitment_reduction(): void
    {
        $vendor = Vendor::create(['company_id' => $this->company->id, 'name' => 'Sunbelt Rentals', 'status' => 'active']);
        $contract = ProjectContract::create([
            'company_id' => $this->company->id,
            'counterparty_company_id' => $this->gc->id,
            'site_id' => $this->site->id,
            'project_id' => $this->project->id,
            'title' => 'Site Alpha Main',
            'direction' => 'receivable',
            'pricing_model' => 'lump_sum',
            'status' => 'active',
            'original_amount' => 500000,
            'current_amount' => 500000,
            'payload' => ['claim_profile' => $this->confirmedClaimProfile(false)],
        ]);

        // Equipment rental $1,000 entered twice: once via equipment auto-accrual invoice, once via corporate card receipt
        $equipInvoice = MobileExpense::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'project_id' => $this->project->id,
            'vendor_id' => $vendor->id,
            'source_ref' => 'equipment:9:2026-12',
            'payment_type' => 'corporate',
            'category' => '5401 Equipment Rental',
            'accounting_account' => '5401 Equipment Rental',
            'description' => '[자동] 시저리프트 SL-09 임대료 2026-12 · Sunbelt Rentals',
            'amount' => 1000,
            'expense_date' => '2026-12-15',
            'status' => 'approved',
        ]);
        $cardReceipt = MobileExpense::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'project_id' => $this->project->id,
            'vendor_id' => $vendor->id,
            'source_ref' => 'document:881',
            'payment_type' => 'corporate',
            'category' => '5401 Equipment Rental',
            'accounting_account' => '5401 Equipment Rental',
            'description' => 'Sunbelt Rentals card receipt #881',
            'amount' => 1000,
            'expense_date' => '2026-12-16',
            'status' => 'approved',
        ]);

        // PO $10,000 with partial receipt $6,000 posted -> open PO commitment must drop to $4,000 (total $10,000, never $16,000)
        ProcurementItem::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'project_code' => $this->project->project_code,
            'wbs_code' => 'M-100',
            'contract_id' => $contract->id,
            'po_no' => 'PO-2026-101',
            'vendor' => 'Ferguson',
            'item_name' => 'Copper Pipe 2in',
            'status' => '발주완료',
            'amount' => 10000,
        ]);
        MobileExpense::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'project_id' => $this->project->id,
            'source_ref' => 'material-receipt:501',
            'transaction_group_key' => 'PO-2026-101',
            'payment_type' => 'corporate',
            'category' => '5201 Job Materials',
            'accounting_account' => '5201 Job Materials',
            'description' => '[자동] 자재 입고 · Copper Pipe 2in · PO PO-2026-101',
            'amount' => 6000,
            'expense_date' => '2026-12-18',
            'status' => 'approved',
        ]);

        $dedup = app(TransactionCostDeduplicator::class);
        $suspects = $dedup->findDuplicateSuspects($this->site->id);
        $this->assertCount(1, $suspects, '장비 인보이스와 카드 영수증 중복을 즉시 감지해야 함');
        $this->assertSame(8000.0, $dedup->canonicalCostTotal($this->site->id, $this->project->id), '병합 전에는 $1k+$1k+$6k = $8k');

        // Merge duplicate card receipt into canonical equipment invoice under shared transaction_group_key
        $merged = $dedup->linkAsSupportingEvidence($equipInvoice->id, $cardReceipt->id, 'TXN-SUNBELT-12', 'Same Dec lift rental');
        $this->assertTrue($merged['success'], json_encode($merged));
        $this->assertSame('supporting_evidence', $cardReceipt->fresh()->cost_dedup_role);
        $this->assertSame($equipInvoice->id, $cardReceipt->fresh()->canonical_expense_id);
        $this->assertSame('TXN-SUNBELT-12', $equipInvoice->fresh()->transaction_group_key);
        $this->assertSame('TXN-SUNBELT-12', $cardReceipt->fresh()->transaction_group_key);

        // After merge: actual cost is $7,000 ($1,000 rental once + $6,000 partial pipe), open PO is $4,000 -> total EAC $11,000
        $report = app(ClaimToCashControlService::class)->evaluateContract($contract->id);
        $this->assertTrue($report['locks']['costDeduplication']['passed']);
        $this->assertSame(7000.0, $report['eac']['actualCost']);
        $this->assertSame(4000.0, $report['eac']['openPoCommitment']);
        $this->assertSame(11000.0, $report['eac']['eac']);

        // SiteCostLedger::report() also surfaces deduplicated EAC summary
        $ledger = app(SiteCostLedger::class)->report($contract->id);
        $this->assertTrue($ledger['success']);
        $this->assertSame(7000.0, $ledger['eac']['canonicalExpenseTotal']);
        $this->assertSame(4000.0, $ledger['eac']['openPoCommitment']);
    }

    public function test_locks_1_2_and_5_foreman_deferred_receipt_queue_stored_continuity_and_intake_hash_gate(): void
    {
        $contract = ProjectContract::create([
            'company_id' => $this->company->id,
            'counterparty_company_id' => $this->gc->id,
            'site_id' => $this->site->id,
            'project_id' => $this->project->id,
            'title' => '703K Stored Materials Contract',
            'direction' => 'receivable',
            'pricing_model' => 'unit_price',
            'status' => 'active',
            'original_amount' => 100000,
            'current_amount' => 100000,
            'payload' => ['claim_profile' => $this->confirmedClaimProfile(true)],
        ]);
        $line = ContractBoqLine::create([
            'project_contract_id' => $contract->id,
            'line_no' => '1',
            'description' => 'Copper Pipe 2in',
            'unit' => 'LF',
            'contract_qty' => 500,
            'unit_price' => 100,
            'material_price' => 40,
            'labor_price' => 60,
            'recognition_basis' => 'milestone',
            'stage_weights' => ['stored' => 40, 'installed' => 60],
            'status' => 'accepted',
        ]);

        // Lock #2: Stored Material F continuity check — Round 1 (E=50k, F=20k -> G=70k); Round 2 (E=20k, F=0 -> D=50k, G=70k)
        $r1 = BillingCalculator::derive(0, 0, 50000, 20000, 10, 0, 0);
        $this->assertSame(70000.0, $r1['G']);
        $r2 = BillingCalculator::derive($r1['G'], 20000, 20000, 0, 10, 0, $r1['line6']);
        $this->assertSame(50000.0, $r2['D'], '보관자재(F)는 D로 이월 금지');
        $this->assertSame(70000.0, $r2['G'], '보관→설치 전환 시 이중청구 $0');
        $this->assertSame(0.0, $r2['due']);

        // Lock #5: Intake-day proof without SHA-256 hash is caught BEFORE month-end packet generation
        ClaimWorkRecord::create([
            'contract_boq_line_id' => $line->id,
            'record_kind' => 'actual',
            'stage' => 'installed',
            'work_date' => '2026-12-20',
            'location' => '2F',
            'reported_qty' => 10,
            'status' => 'pending',
            'evidence' => [['type' => 'photo', 'id' => 999, 'locator' => 'missing-hash-photo']],
        ]);

        // Lock #1: Foreman confirms material receipt (no billing permission -> deferred), surfaced in ClaimToCashControlService
        Storage::disk('public')->put('material-receipts/pipe.jpg', 'pipe-invoice-bytes');
        $receipt = MaterialReceipt::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'received_on' => '2026-12-22',
            'vendor' => 'Ferguson',
            'status' => 'draft',
            'photo_disk' => 'public',
            'photo_path' => 'material-receipts/pipe.jpg',
            'photo_name' => 'pipe.jpg',
        ]);
        $rLine = MaterialReceiptLine::create([
            'material_receipt_id' => $receipt->id,
            'name' => 'Copper Pipe 2in 10FT',
            'quantity' => 5,
            'unit' => 'EA',
            'unit_price' => 350,
            'seq' => 1,
        ]);

        $engine = \Mockery::mock(OcrEngine::class);
        $engine->shouldReceive('analyze')->andReturn([
            'data' => ['matches' => [[
                'receipt_line' => 'r'.$rLine->id,
                'contract_line_id' => $line->id,
                'factor' => 10,
                'confidence' => 0.95,
                'reason' => '10ft stick = 10 LF',
            ]]],
        ]);
        $engine->shouldReceive('name')->andReturn('fake');
        $this->app->instance(OcrEngine::class, $engine);

        $foreman = User::factory()->create(['access_role' => 'safety_manager', 'access_scope' => 'all_sites', 'account_status' => 'active']);
        $this->actingAs($foreman);
        $confirmed = app(MaterialReceiptService::class)->confirm($receipt->id, true);
        $this->assertTrue($confirmed['success']);
        $this->assertSame(0, ClaimWorkRecord::where('stage', 'stored')->count(), '권한 없는 반장 확정은 기성 기록을 직접 생성하지 않음');

        // Manager opens Claim-to-Cash Control Gate: sees deferred receipt + Lock #5 missing hash immediately!
        $this->actingAs($this->admin);
        $control = app(ClaimToCashControlService::class);
        $gate = $control->evaluateContract($contract->id);
        $this->assertFalse($gate['locks']['receiptEntitlement']['passed']);
        $this->assertSame(1, $gate['locks']['receiptEntitlement']['deferredReceiptCount']);
        $this->assertFalse($gate['locks']['evidenceReadiness']['passed']);
        $this->assertSame(1, $gate['locks']['evidenceReadiness']['missingHashCount']);

        // 1-click manager batch sync converts deferred foreman receipt into a pending stored-material record (never installed, never auto-verified)
        $synced = $control->syncDeferredReceipts($contract->id);
        $this->assertTrue($synced['success']);
        $this->assertSame(1, $synced['processedReceipts']);
        $this->assertSame(1, $synced['createdRecords']);

        $storedRec = ClaimWorkRecord::where('stage', 'stored')->sole();
        $this->assertSame('pending', $storedRec->status, '반입 후보도 반드시 검토 대기로 생성');
        $this->assertEquals(50.0, (float) $storedRec->reported_qty, '5 EA × 10 LF');
    }

    public function test_nte_cap_guard_permission_isolation_and_api_wiring(): void
    {
        $contract = ProjectContract::create([
            'company_id' => $this->company->id,
            'counterparty_company_id' => $this->gc->id,
            'site_id' => $this->site->id,
            'project_id' => $this->project->id,
            'title' => 'T&M NTE Contract',
            'direction' => 'receivable',
            'pricing_model' => 'gmp_nte',
            'status' => 'active',
            'original_amount' => 50000,
            'current_amount' => 50000,
            'nte_cap_amount' => 50000,
            'markup_percent' => 20,
            'payload' => ['claim_profile' => $this->confirmedClaimProfile(false)],
        ]);

        // Cost $43,000 + 20% markup = $51,600 billable (> 100% of $50,000 NTE cap -> hard block alert!)
        $exp1 = MobileExpense::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'project_id' => $this->project->id,
            'payment_type' => 'corporate',
            'category' => '5201 Job Materials',
            'accounting_account' => '5201 Job Materials',
            'description' => 'T&M materials batch 1',
            'amount' => 43000,
            'expense_date' => '2026-12-20',
            'status' => 'approved',
        ]);
        $exp2 = MobileExpense::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'project_id' => $this->project->id,
            'payment_type' => 'corporate',
            'category' => '5201 Job Materials',
            'accounting_account' => '5201 Job Materials',
            'description' => 'T&M materials batch 1 duplicate',
            'amount' => 43000,
            'expense_date' => '2026-12-21',
            'status' => 'approved',
        ]);

        // Unauthorized field worker cannot merge expenses or sync deferred receipt claims
        $worker = User::factory()->create(['access_role' => 'worker', 'access_scope' => 'self', 'account_status' => 'active']);
        $this->actingAs($worker);
        $this->assertFalse(app(TransactionCostDeduplicator::class)->linkAsSupportingEvidence($exp1->id, $exp2->id)['success']);
        $this->assertFalse(app(ClaimToCashControlService::class)->syncDeferredReceipts($contract->id)['success']);

        // Authorized manager uses SmartCompanyData API endpoints end-to-end
        $this->actingAs($this->admin);
        $merged = SmartCompanyData::handle('api_mergeDuplicateExpense', [[
            'canonicalExpenseId' => $exp1->id,
            'supportingExpenseId' => $exp2->id,
            'transactionGroupKey' => 'TXN-NTE-1',
        ]]);
        $this->assertTrue($merged['success'], json_encode($merged));

        $report = SmartCompanyData::handle('api_getClaimToCashReport', [$contract->id, 0]);
        $this->assertTrue($report['success']);
        $this->assertFalse($report['locks']['changeOrderSeparation']['passed']);
        $this->assertSame('block', $report['locks']['changeOrderSeparation']['nteAlerts'][0]['level']);
        $this->assertSame(43000.0, $report['eac']['actualCost']);
    }
}
