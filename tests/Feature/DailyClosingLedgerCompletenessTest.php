<?php

namespace Tests\Feature;

use App\Models\AttendanceLog;
use App\Models\ClaimSubmission;
use App\Models\Company;
use App\Models\DailyClosingReport;
use App\Models\Employee;
use App\Models\MaterialReceipt;
use App\Models\MaterialReceiptLine;
use App\Models\MaterialStockMovement;
use App\Models\PayApplication;
use App\Models\ProjectContract;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestAttachment;
use App\Models\PurchaseRequestLine;
use App\Models\PurchaseRequestOrder;
use App\Models\Site;
use App\Models\Submittal;
use App\Models\User;
use App\Models\WbsItem;
use App\Models\WorkFollowup;
use App\Services\Attendance\DailyHeadcountService;
use App\Services\Ops\DailyClosingService;
use App\Services\Ops\DailyReportComposer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * 일일 마감 보고서가 공식 ERP 원장(자재·구매·입고·수불, 제출물·기성·후속추적,
 * 금일·누적 공수, STEP 1 날씨 승계)을 누락 없이 반영하는지 잠근다.
 */
class DailyClosingLedgerCompletenessTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-12-06';

    private Company $company;

    private Site $site;

    private Site $otherSite;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'code' => 'LC-CO',
            'name' => 'Ledger Complete Co',
            'status' => 'active',
        ]);
        $this->site = Site::create([
            'company_id' => $this->company->id,
            'code' => 'LC-01',
            'name' => '완결 테스트 현장',
            'timezone' => 'America/New_York',
            'status' => 'active',
        ]);
        $this->otherSite = Site::create([
            'company_id' => $this->company->id,
            'code' => 'LC-02',
            'name' => '다른 현장',
            'timezone' => 'America/New_York',
            'status' => 'active',
        ]);
        $this->user = User::factory()->create([
            'name' => '김현장',
            'access_role' => 'admin',
            'access_scope' => 'all_sites',
            'account_status' => 'active',
        ]);
    }

    public function test_man_hours_summary_computes_daily_and_cumulative_closed_hours_without_counting_rejected_or_open(): void
    {
        $emp = Employee::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'name' => '박작업',
            'employment_status' => 'active',
            'employment_type' => Employee::TYPE_DIRECT,
        ]);

        // 어제 8시간 (07:00 ~ 15:00)
        AttendanceLog::create([
            'employee_id' => $emp->id, 'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'attendance_date' => '2026-12-05', 'event_type' => 'clock_in',
            'event_at' => Carbon::parse('2026-12-05 07:00:00', 'America/New_York'),
            'source' => 'gate_qr', 'status' => 'approved',
        ]);
        AttendanceLog::create([
            'employee_id' => $emp->id, 'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'attendance_date' => '2026-12-05', 'event_type' => 'clock_out',
            'event_at' => Carbon::parse('2026-12-05 15:00:00', 'America/New_York'),
            'source' => 'gate_qr', 'status' => 'approved',
        ]);

        // 오늘 9.5시간 (07:00 ~ 16:30)
        AttendanceLog::create([
            'employee_id' => $emp->id, 'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'attendance_date' => self::DATE, 'event_type' => 'clock_in',
            'event_at' => Carbon::parse(self::DATE.' 07:00:00', 'America/New_York'),
            'source' => 'gate_qr', 'status' => 'approved',
        ]);
        AttendanceLog::create([
            'employee_id' => $emp->id, 'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'attendance_date' => self::DATE, 'event_type' => 'clock_out',
            'event_at' => Carbon::parse(self::DATE.' 16:30:00', 'America/New_York'),
            'source' => 'gate_qr', 'status' => 'approved',
        ]);

        // 반려된 기록과 미퇴근 출근은 공수에 추측 합산되면 안 된다.
        $otherEmp = Employee::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'name' => '미퇴근자',
            'employment_status' => 'active',
            'employment_type' => Employee::TYPE_INDIRECT,
        ]);
        AttendanceLog::create([
            'employee_id' => $otherEmp->id, 'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'attendance_date' => self::DATE, 'event_type' => 'clock_in',
            'event_at' => Carbon::parse(self::DATE.' 07:00:00', 'America/New_York'),
            'source' => 'gate_qr', 'status' => 'approved',
        ]);
        AttendanceLog::create([
            'employee_id' => $otherEmp->id, 'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'attendance_date' => self::DATE, 'event_type' => 'clock_out',
            'event_at' => Carbon::parse(self::DATE.' 17:00:00', 'America/New_York'),
            'source' => 'gate_qr', 'status' => 'rejected',
        ]);

        $summary = app(DailyHeadcountService::class)->manHoursSummary($this->site->id, self::DATE);
        $this->assertSame(9.5, $summary['todayHours']);
        $this->assertSame(17.5, $summary['cumulativeHours']);
        $this->assertSame(2, $summary['workDays']);
    }

    public function test_closing_metrics_and_composer_include_canonical_materials_ledgers_weather_and_signoff(): void
    {
        $dayNoon = Carbon::parse(self::DATE.' 12:00:00', 'America/New_York')->setTimezone(config('app.timezone'));

        // STEP 1 계획서에만 날씨가 입력돼 있고 현장앱 날씨는 비어 있는 경우 → 마감으로 승계돼야 한다.
        $report = DailyClosingReport::create([
            'site_id' => $this->site->id,
            'report_date' => self::DATE,
            'status' => DailyClosingReport::DONE,
            'closed_by_id' => $this->user->id,
            'closed_at' => $dayNoon,
            'plan_status' => DailyClosingReport::PLAN_SUBMITTED,
            'plan' => [
                'weather' => '맑음',
                'temperature' => '12~20°C',
                'workScope' => '3층 주배관 입상 및 행거 설치',
                'crews' => [['company' => '나손', 'trade' => '배관', 'headcount' => 6, 'location' => '3F', 'work' => '주배관']],
            ],
        ]);

        $wbs = WbsItem::create([
            'site_id' => $this->site->id,
            'project_code' => 'LC-01',
            'wbs_code' => 'M-101',
            'name' => '3층 주배관',
            'level' => WbsItem::LEVEL_SUBTASK,
            'status' => WbsItem::STATUS_IN_PROGRESS,
        ]);

        // 1) 자재 입고(확정 1건 + 확인대기 1건) + 다른 현장 입고(제외돼야 함)
        $confirmedReceipt = MaterialReceipt::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'received_on' => self::DATE,
            'vendor' => 'Ferguson Supply',
            'po_no' => 'PO-703-11',
            'delivery_no' => 'DLV-901',
            'status' => MaterialReceipt::STATUS_CONFIRMED,
            'created_by_id' => $this->user->id,
        ]);
        $receiptLine = MaterialReceiptLine::create([
            'material_receipt_id' => $confirmedReceipt->id,
            'name' => '2인치 동관',
            'quantity' => 40,
            'unit' => 'EA',
            'seq' => 1,
        ]);

        $draftReceipt = MaterialReceipt::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'received_on' => self::DATE,
            'vendor' => 'Grainger',
            'po_no' => 'PO-703-12',
            'status' => MaterialReceipt::STATUS_DRAFT,
            'created_by_id' => $this->user->id,
        ]);
        MaterialReceiptLine::create([
            'material_receipt_id' => $draftReceipt->id,
            'name' => '행거 볼트',
            'quantity' => 100,
            'unit' => 'EA',
            'seq' => 1,
        ]);

        MaterialReceipt::create([
            'company_id' => $this->company->id,
            'site_id' => $this->otherSite->id,
            'received_on' => self::DATE,
            'vendor' => 'Other Site Vendor',
            'status' => MaterialReceipt::STATUS_CONFIRMED,
            'created_by_id' => $this->user->id,
        ]);

        // 2) 자재 수불: 활성 사용 1건 + 역거래된 1건(집계에서 제외돼야 함)
        MaterialStockMovement::create([
            'material_receipt_line_id' => $receiptLine->id,
            'company_id' => $this->company->id,
            'from_site_id' => $this->site->id,
            'kind' => 'use',
            'quantity' => 12,
            'wbs_item_id' => $wbs->id,
            'created_by_id' => $this->user->id,
            'occurred_on' => self::DATE,
            'note' => '3층 구간 투입',
            'request_key' => 'mv-use-1',
            'request_hash' => hash('sha256', 'mv-use-1'),
        ]);
        $mistake = MaterialStockMovement::create([
            'material_receipt_line_id' => $receiptLine->id,
            'company_id' => $this->company->id,
            'from_site_id' => $this->site->id,
            'kind' => 'use',
            'quantity' => 5,
            'created_by_id' => $this->user->id,
            'occurred_on' => self::DATE,
            'note' => '오입력 취소 대상',
            'request_key' => 'mv-use-mistake',
            'request_hash' => hash('sha256', 'mv-use-mistake'),
        ]);
        MaterialStockMovement::create([
            'material_receipt_line_id' => $receiptLine->id,
            'company_id' => $this->company->id,
            'from_site_id' => $this->site->id,
            'kind' => 'reversal',
            'quantity' => 5,
            'reversal_of_id' => $mistake->id,
            'created_by_id' => $this->user->id,
            'occurred_on' => self::DATE,
            'note' => '역거래 정정',
            'request_key' => 'mv-rev-1',
            'request_hash' => hash('sha256', 'mv-rev-1'),
        ]);

        // 3) 구매요청 + 발주
        $pr = PurchaseRequest::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'requested_by_id' => $this->user->id,
            'request_key' => 'pr-key-1',
            'request_fingerprint' => hash('sha256', 'pr-key-1'),
            'status' => 'ordered',
            'need_by' => '2026-12-08',
        ]);
        $pr->forceFill(['created_at' => $dayNoon, 'updated_at' => $dayNoon])->save();
        PurchaseRequestLine::create([
            'purchase_request_id' => $pr->id,
            'name' => '밸브 세트',
            'quantity' => 10,
            'unit' => 'SET',
            'seq' => 1,
        ]);
        $att = PurchaseRequestAttachment::create([
            'purchase_request_id' => $pr->id,
            'uploaded_by_id' => $this->user->id,
            'purpose' => 'order',
            'disk' => 'local',
            'path' => 'orders/po.pdf',
            'name' => 'po.pdf',
            'mime' => 'application/pdf',
            'size' => 1024,
        ]);
        PurchaseRequestOrder::create([
            'purchase_request_id' => $pr->id,
            'ordered_by_id' => $this->user->id,
            'evidence_id' => $att->id,
            'order_number' => 'ORD-2026-88',
            'vendor' => 'Valve Co',
            'amount' => 1250.50,
            'currency' => 'USD',
            'ordered_at' => $dayNoon,
        ]);

        // 4) 공식 원장: 지연 필수 제출물 + 기성 제출 + 후속추적(샘플 제외)
        Submittal::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'seq' => 1,
            'csi' => '23 05 00',
            'section' => '기계설비',
            'category' => 'Action 제출물',
            'title' => '주방 후드 샵드로잉',
            'gate' => true,
            'status' => '작성중',
            'planned_on' => '2026-12-05',
        ]);

        $contract = ProjectContract::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'internal_reference' => 'CTR-LC-01',
            'contract_number' => '703K-MEP',
            'title' => '703K 주방 MEP 본계약',
            'status' => 'active',
        ]);
        $payApp = PayApplication::create([
            'project_contract_id' => $contract->id,
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'internal_reference' => 'PA-LC-01',
            'application_no' => 1,
            'period_end' => self::DATE,
            'status' => 'submitted',
        ]);
        ClaimSubmission::create([
            'project_contract_id' => $contract->id,
            'pay_application_id' => $payApp->id,
            'created_by' => $this->user->id,
            'revision' => 1,
            'status' => 'sent',
            'profile_version' => 1,
            'evidence' => [],
            'profile_snapshot' => [],
            'application_snapshot' => [],
            'manifest' => [],
            'disk' => 'local',
            'file_path' => 'claims/rev1.pdf',
            'file_name' => 'rev1.pdf',
            'sha256' => hash('sha256', 'rev1'),
            'file_size' => 512,
            'prepared_at' => $dayNoon,
            'sent_at' => self::DATE,
            'sent_reference' => 'CLM-2026-01',
            'history' => [],
        ]);

        WorkFollowup::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'owner_id' => $this->user->id,
            'source_type' => 'purchase_request',
            'source_id' => (string) $pr->id,
            'title' => '리프트 반납 확인',
            'workflow_kind' => 'rental',
            'status' => 'attention',
            'stage' => 'rental_return_verification',
            'next_action' => '반납 증빙 사진 확인 필요',
            'due_at' => Carbon::parse('2026-12-05 17:00:00', 'America/New_York'),
            'is_sample' => false,
        ]);
        // 샘플 추적은 보고서에 절대 섞이면 안 된다.
        WorkFollowup::create([
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'owner_id' => $this->user->id,
            'source_type' => 'sample',
            'source_id' => 'sample-1',
            'title' => '샘플 추적(제외 대상)',
            'workflow_kind' => 'general',
            'status' => 'attention',
            'stage' => 'awaiting_response',
            'next_action' => '제외돼야 함',
            'is_sample' => true,
        ]);

        $metrics = app(DailyClosingService::class)->metrics($this->site->id, self::DATE);

        // 날씨 승계 검증
        $this->assertSame('맑음', $metrics['weather']['weather']);
        $this->assertSame('12~20°C', $metrics['weather']['temperature']);
        $this->assertSame('작업계획서', $metrics['weather']['source']);

        // 자재 원장 검증 (다른 현장·역거래 제외)
        $mat = $metrics['materials'];
        $this->assertTrue($mat['hasActivity']);
        $this->assertSame(2, $mat['receiptCount']);
        $this->assertSame(1, $mat['confirmedReceiptCount']);
        $this->assertSame(1, $mat['movementCount']);
        $this->assertSame('M-101', $mat['movements'][0]['wbsCode']);
        $this->assertSame('12', $mat['movements'][0]['quantity']);
        $this->assertSame(1, $mat['requestCount']);
        $this->assertSame(1, $mat['orderCount']);
        $this->assertSame('ORD-2026-88', $mat['orders'][0]['orderNumber']);

        // 공식 원장 검증 (샘플 제외)
        $ledgers = $metrics['ledgers'];
        $this->assertTrue($ledgers['hasActivity']);
        $this->assertSame(1, $ledgers['submittalCount']);
        $this->assertSame(1, $ledgers['overdueGateSubmittals']);
        $this->assertSame(1, $ledgers['claimCount']);
        $this->assertSame(1, $ledgers['followupAttentionCount']);
        $this->assertSame('리프트 반납 확인', $ledgers['followups'][0]['title']);

        // 원청 발송 HTML 및 평문 본문 검증
        $report->update([
            'metrics' => $metrics,
            'narrative' => ['headline' => '배관 6명 출역, 자재 반입 및 투입 진행', 'done' => ['3층 주배관 12본 투입']],
        ]);
        $composed = app(DailyReportComposer::class)->closing($report->fresh(['site', 'closedBy']));

        $this->assertStringContainsString('맑음 12~20°C (작업계획서 기준)', $composed['html']);
        $this->assertStringContainsString('계획 대비 실적', $composed['html']);
        $this->assertStringContainsString('자재 · 구매 · 입고 · 수불', $composed['html']);
        $this->assertStringContainsString('Ferguson Supply', $composed['html']);
        $this->assertStringContainsString('시공 완료를 뜻하지 않습니다', $composed['html']);
        $this->assertStringContainsString('ORD-2026-88', $composed['html']);
        $this->assertStringContainsString('주방 후드 샵드로잉', $composed['html']);
        $this->assertStringContainsString('703K 주방 MEP 본계약', $composed['html']);
        $this->assertStringContainsString('리프트 반납 확인', $composed['html']);
        $this->assertStringNotContainsString('샘플 추적(제외 대상)', $composed['html']);
        $this->assertStringNotContainsString('Other Site Vendor', $composed['html']);
        $this->assertStringNotContainsString('오입력 취소 대상', $composed['html']);
        $this->assertStringContainsString('확인 · 서명', $composed['html']);
        $this->assertStringContainsString('김현장', $composed['html']);

        // 평문 fallback 도 동일하게 포함
        $this->assertStringContainsString('■ 날씨: 맑음 12~20°C (작업계획서 기준)', $composed['text']);
        $this->assertStringContainsString('■ 자재 · 구매 · 입고 · 수불', $composed['text']);
        $this->assertStringContainsString('■ 공식 원장 현황', $composed['text']);
    }
}
