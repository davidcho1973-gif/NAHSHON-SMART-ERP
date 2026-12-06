<?php

namespace Tests\Feature;

use App\Models\BoqItem;
use App\Models\ClaimWorkRecord;
use App\Models\Company;
use App\Models\ContractBoqLine;
use App\Models\Employee;
use App\Models\MaterialReceipt;
use App\Models\MaterialReceiptLine;
use App\Models\PayrollTimesheet;
use App\Models\Project;
use App\Models\ProjectContract;
use App\Models\Site;
use App\Models\User;
use App\Models\WbsItem;
use App\Models\WbsLaborAllocation;
use App\Services\Finance\ReceiptClaimConnector;
use App\Services\Finance\SiteCostLedger;
use App\Services\Wbs\WbsTimeAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * 현장 손익표 — 계약 줄마다 받을 돈 대 들어간 돈. 기준 줄은 원청 계약 줄이다.
 *
 * 2026-12-06: 기성은 계약 줄에, 견적은 BOQ 에, 노무비는 공정(WBS)에 따로 쌓여 «이 줄에서
 * 남았나» 를 답할 수 없었다. 703K 대조 결과 BOQ 와 계약 줄은 1:1 이 아니므로 합치지 않고
 * 다대일로 잇는다.
 *
 * 지키는 것:
 *  1. BOQ 여러 줄이 한 계약 줄에 붙고, 그 금액 합이 «우리 견적» 이 된다. 다른 현장 줄에는 못 붙는다.
 *  2. 이름이 닮은 계약 줄이 후보로 나오지만 자동으로 붙이지는 않는다.
 *  3. 송장 입고로 계약 줄에 생긴 반입 기록 × 송장 단가 = 실투입 자재(반려는 제외, 같은 송장 줄은 한 번).
 *  4. 공정 노무비는 그 공정에 묶인 BOQ 금액 비율로 계약 줄에 나뉘고, 근거 없는 공정의 노무비는
 *     «미배분» 으로 남는다(지어내지 않는다).
 *  5. 손익표는 숫자를 저장하지 않는다 — 원장을 바꾸면 바로 바뀐다.
 */
class SiteCostLedgerTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private User $admin;

    private ProjectContract $contract;

    private ContractBoqLine $emt;

    private ContractBoqLine $wall;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-06 12:00:00');
        $company = Company::create(['code' => 'DH', 'name' => '대한설비', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $company->id, 'code' => 'S1', 'name' => '현장1', 'status' => 'active']);
        $this->admin = User::factory()->create(['access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active']);
        $this->actingAs($this->admin);
        $this->project = Project::firstOrCreate(['project_code' => 'S1-P'], ['name' => 'S1', 'site_id' => $this->site->id, 'construction_type' => 'equipment_setting']);
        $this->contract = ProjectContract::create(['company_id' => $company->id, 'site_id' => $this->site->id, 'title' => 'Prime',
            'direction' => 'receivable', 'original_amount' => 40000, 'currency' => 'USD']);
        $this->emt = ContractBoqLine::create(['project_contract_id' => $this->contract->id, 'line_no' => '3.2',
            'description' => 'EMT conduit 3/4 inch with fittings', 'unit' => 'LF', 'contract_qty' => 1000, 'unit_price' => 30, 'status' => 'accepted']);
        $this->wall = ContractBoqLine::create(['project_contract_id' => $this->contract->id, 'line_no' => '15',
            'description' => 'Dry Wall water resistant', 'unit' => 'LF2', 'contract_qty' => 100, 'unit_price' => 100, 'status' => 'accepted']);
    }

    private function boq(int $seq, string $nameEn, float $qty, float $price, ?string $activity = null, ?int $siteId = null): BoqItem
    {
        return BoqItem::create(['site_id' => $siteId ?? $this->site->id, 'project_id' => $this->project->id, 'seq' => $seq,
            'discipline_code' => '07', 'discipline' => '전기', 'name_kr' => $nameEn, 'name_en' => $nameEn, 'unit' => 'LF',
            'qty' => $qty, 'qty_basis' => '문서확정', 'unit_price' => $price, 'wbs_activity_id' => $activity]);
    }

    private function link(BoqItem $b, ?ContractBoqLine $line): array
    {
        return app(SiteCostLedger::class)->link(['boqItemId' => $b->id, 'contractLineId' => $line?->id]);
    }

    private function row(array $report, ContractBoqLine $line): array
    {
        return collect($report['rows'])->firstWhere('lineId', $line->id);
    }

    public function test_many_boq_lines_hang_on_one_contract_line_as_our_estimate(): void
    {
        $pipe = $this->boq(1, 'EMT conduit 3/4"', 1000, 9);
        $fittings = $this->boq(2, 'EMT fittings and straps', 1, 2500);
        $this->boq(3, 'Lighting fixtures', 10, 300);

        $this->assertTrue($this->link($pipe, $this->emt)['success']);
        $this->assertTrue($this->link($fittings, $this->emt)['success']);

        $report = app(SiteCostLedger::class)->report($this->contract->id);
        $this->assertTrue($report['success'], $report['error'] ?? '');
        $this->assertSame(11500.0, $this->row($report, $this->emt)['estimate']);
        $this->assertSame(2, $this->row($report, $this->emt)['boqCount']);
        $this->assertNull($this->row($report, $this->wall)['estimate']);
        $this->assertSame(1, $report['gaps']['boqUnlinkedCount'], '연결 안 된 BOQ 는 견적에서 빠졌다고 알려야 합니다.');
        $this->assertSame(3000.0, $report['gaps']['boqUnlinkedAmount']);

        $this->assertTrue($this->link($fittings, null)['success'], '연결은 풀 수 있습니다.');
        $this->assertSame(9000.0, $this->row(app(SiteCostLedger::class)->report($this->contract->id), $this->emt)['estimate']);
    }

    public function test_a_boq_line_cannot_hang_on_another_sites_contract(): void
    {
        $other = Site::create(['company_id' => $this->site->company_id, 'code' => 'S2', 'name' => '현장2', 'status' => 'active']);
        $foreign = $this->boq(9, 'EMT conduit', 10, 1, siteId: $other->id);

        $r = $this->link($foreign, $this->emt);

        $this->assertFalse($r['success']);
        $this->assertNull($foreign->fresh()->contract_boq_line_id);
    }

    public function test_similar_contract_lines_are_suggested_but_never_linked_automatically(): void
    {
        $this->boq(1, 'EMT conduit 3/4"', 1000, 9);

        $links = app(SiteCostLedger::class)->links($this->contract->id);

        $row = $links['rows'][0];
        $this->assertSame($this->emt->id, $row['candidates'][0]['lineId']);
        $this->assertNull($row['linkedLineId']);
        $this->assertSame(0, $links['summary']['linkedCount']);
        $this->assertSame(1, $links['summary']['suggestedCount']);
        $this->assertNull(BoqItem::query()->first()->contract_boq_line_id);
    }

    public function test_received_material_on_a_contract_line_is_its_actual_material_cost(): void
    {
        $receipt = MaterialReceipt::create(['company_id' => $this->site->company_id, 'site_id' => $this->site->id,
            'received_on' => '2026-12-05', 'vendor' => 'ABC Supply', 'status' => 'confirmed']);
        $priced = MaterialReceiptLine::create(['material_receipt_id' => $receipt->id, 'name' => 'EMT 3/4 10FT', 'quantity' => 30, 'unit' => 'EA', 'unit_price' => 8.5, 'seq' => 1]);
        $noPrice = MaterialReceiptLine::create(['material_receipt_id' => $receipt->id, 'name' => 'EMT strap', 'quantity' => 5, 'unit' => 'BOX', 'seq' => 2]);
        $rejected = MaterialReceiptLine::create(['material_receipt_id' => $receipt->id, 'name' => 'EMT coupling', 'quantity' => 10, 'unit' => 'EA', 'unit_price' => 100, 'seq' => 3]);
        $record = fn (MaterialReceiptLine $l, string $status, int $n = 1) => ClaimWorkRecord::create([
            'contract_boq_line_id' => $this->emt->id, 'record_kind' => 'actual', 'stage' => 'stored', 'work_date' => '2026-12-05',
            'location' => '송장', 'reported_qty' => 10, 'status' => $status,
            'source_ref' => ReceiptClaimConnector::PREFIX.$receipt->id.':'.$l->id.':'.$n]);
        $record($priced, 'pending');
        $record($priced, 'pending', 2);   // 같은 송장 줄의 정정 회차 — 한 번만 센다
        $record($noPrice, 'pending');
        $record($rejected, 'rejected');

        $row = $this->row(app(SiteCostLedger::class)->report($this->contract->id), $this->emt);

        $this->assertSame(255.0, $row['material']);
        $this->assertSame(1, $row['materialUnpriced']);
        $this->assertContains('단가 없는 송장 줄 1개(금액 미포함)', $row['flags']);
        $this->assertSame(-255.0, $row['margin'], '인정 기성 0 에 자재만 들어갔으면 손익은 마이너스입니다.');
    }

    public function test_labor_is_split_by_boq_share_and_unbacked_labor_stays_unassigned(): void
    {
        $this->mock(WbsTimeAllocationService::class, function ($m): void {
            $m->shouldReceive('canMoney')->andReturn(true);
            $m->shouldReceive('authorize')->andReturnNull();
            $m->shouldReceive('isCurrent')->andReturn(true);
        });
        $wbs = fn (string $activity) => WbsItem::create(['project_code' => 'S1-P', 'site_id' => $this->site->id, 'level' => 'subtask',
            'wbs_code' => 'S1-P-'.$activity, 'activity_id' => $activity, 'name' => '작업 '.$activity, 'status' => '진행중']);
        $rough = $wbs('E100');
        $orphan = $wbs('E900');
        $this->link($this->boq(1, 'EMT conduit', 1000, 9, 'E100'), $this->emt);   // 9,000
        $this->link($this->boq(2, 'Drywall', 10, 300, 'E100'), $this->wall);       // 3,000

        $employee = Employee::create(['company_id' => $this->site->company_id, 'site_id' => $this->site->id, 'name' => '작업자', 'employment_status' => 'active']);
        $sheet = PayrollTimesheet::create(['employee_id' => $employee->id, 'company_id' => $this->site->company_id, 'site_id' => $this->site->id,
            'work_date' => '2026-12-05', 'check_in_at' => Carbon::parse('2026-12-05 07:00'), 'check_out_at' => Carbon::parse('2026-12-05 15:00'),
            'regular_minutes' => 480, 'overtime_minutes' => 0, 'status' => 'approved']);
        $allocation = WbsLaborAllocation::create(['payroll_timesheet_id' => $sheet->id, 'site_id' => $this->site->id, 'employee_id' => $employee->id,
            'revision' => 1, 'status' => 'approved', 'basis' => 'test', 'created_by_id' => $this->admin->id]);
        $allocation->lines()->create(['wbs_item_id' => $rough->id, 'regular_minutes' => 360, 'overtime_minutes' => 0, 'amount' => 400]);
        $allocation->lines()->create(['wbs_item_id' => $orphan->id, 'regular_minutes' => 120, 'overtime_minutes' => 0, 'amount' => 100]);

        $report = app(SiteCostLedger::class)->report($this->contract->id);

        $this->assertSame(300.0, $this->row($report, $this->emt)['labor'], '공정 E100 노무 400 중 BOQ 금액 비율 9,000:3,000 → 300');
        $this->assertSame(100.0, $this->row($report, $this->wall)['labor']);
        $this->assertSame(100.0, $report['gaps']['laborUnassigned'], 'BOQ 근거가 없는 공정의 노무비는 나누지 않고 미배분으로 남깁니다.');
        $this->assertSame(400.0, $report['totals']['labor']);
    }

    public function test_labor_is_hidden_without_money_permission(): void
    {
        $this->mock(WbsTimeAllocationService::class, fn ($m) => $m->shouldReceive('canMoney')->andReturn(false));

        $report = app(SiteCostLedger::class)->report($this->contract->id);

        $this->assertFalse($report['gaps']['laborVisible']);
        $this->assertNull($this->row($report, $this->emt)['labor']);
    }

    public function test_api_endpoints_are_wired(): void
    {
        $b = $this->boq(1, 'EMT conduit', 1000, 9);

        $this->postJson('/smart-company-api/api_linkBoqToContractLine', ['args' => [['boqItemId' => $b->id, 'contractLineId' => $this->emt->id]]])
            ->assertOk()->assertJsonPath('success', true);
        $this->postJson('/smart-company-api/api_getSiteCostReport', ['args' => [$this->contract->id]])
            ->assertOk()->assertJsonPath('totals.estimate', 9000.0);
    }
}
