<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\ProcurementItem;
use App\Models\SafetyWorkIssue;
use App\Models\SafetyWorkItem;
use App\Models\Site;
use App\Models\UnifiedAlert;
use App\Models\User;
use App\Models\WbsItem;
use App\Services\Alerts\UnifiedAlertService;
use App\Services\DashboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * "긴급" 의 원본은 원장(unified_alerts) 하나다.
 *
 * 2026-12-06 운영 점검: 대시보드 즉시조치 0건, 같은 순간 알림 센터 미처리 긴급 362건.
 *  ① 수집기가 알림을 만들기만 하고 닫지 않아 입고된 자재·갱신된 서류·조치완료된 안전
 *     이슈가 영원히 "미처리 긴급" 으로 쌓였다.
 *  ② 대시보드는 원장을 보지 않고 자체 규칙으로 따로 셌다.
 *
 * 지키는 것:
 *  1. 조건이 풀리면 수집기 알림은 자동 완료되고, 다시 생기면 다시 열린다.
 *  2. 갱신으로 만료일이 바뀌면 옛 날짜의 알림은 닫힌다.
 *  3. 수집기가 만들지 않은 사건 알림(발송 실패 등)은 자동으로 닫지 않는다.
 *  4. 화면의 [조치완료] 상태인 안전 이슈는 미조치 알림이 아니다.
 *  5. 대시보드 즉시조치 = 알림 센터의 미처리 긴급(같은 사람·같은 범위).
 *  6. 종료일이 지난 임계경로 작업이 실제로 잡힌다(예전 규칙은 항상 0건이었다).
 *  7. 현장 사용자는 자기 현장 + 전사 알림만 본다.
 */
class AlertLedgerOneSourceTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        $company = Company::create(['code' => 'C1', 'name' => '대한설비', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $company->id, 'code' => 'ST1', 'name' => '현장1', 'timezone' => 'America/Phoenix', 'status' => 'active']);
    }

    private function admin(): User
    {
        return User::factory()->create(['access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active']);
    }

    private function refresh(): void
    {
        app(UnifiedAlertService::class)->refreshKnownModules();
    }

    public function test_alert_closes_when_its_condition_clears_and_reopens_when_it_returns(): void
    {
        $po = ProcurementItem::create(['project_code' => 'P1', 'site_id' => $this->site->id, 'wbs_code' => 'P1-A300', 'po_no' => 'PO-7',
            'status' => '선적중', 'eta' => Carbon::today()->subDays(9)->toDateString()]);
        $this->refresh();
        $alert = UnifiedAlert::query()->where('event_type', 'procurement_late')->sole();
        $this->assertSame('unresolved', $alert->status);

        $po->update(['status' => '입고완료']);
        $this->refresh();
        $alert->refresh();
        $this->assertSame('completed', $alert->status, '입고된 자재의 지연 알림이 영원히 미처리로 남으면 안 됩니다.');
        $this->assertTrue($alert->metadata['auto_resolved'] ?? false);
        $this->assertNotNull($alert->resolved_at);

        $po->update(['status' => '선적중']);
        $this->refresh();
        $this->assertSame('unresolved', $alert->fresh()->status, '조건이 다시 생기면 자동 완료된 알림은 다시 열립니다.');
    }

    public function test_renewed_expiry_closes_the_old_dated_alert(): void
    {
        $employee = Employee::create(['company_id' => $this->site->company_id, 'site_id' => $this->site->id,
            'name' => '김철수', 'employee_number' => 'E-1', 'employment_status' => 'active',
            'visa_expires_on' => Carbon::today()->addDays(3)]);
        $this->refresh();
        $old = UnifiedAlert::query()->where('event_type', 'visa_expiry')->sole();

        $employee->update(['visa_expires_on' => Carbon::today()->addYear()]);
        $this->refresh();

        $this->assertSame('completed', $old->fresh()->status, '비자를 갱신했는데 옛 만료 알림이 긴급으로 남아 있었습니다.');
        $this->assertSame(0, UnifiedAlert::query()->where('event_type', 'visa_expiry')->where('status', 'unresolved')->count());
    }

    public function test_event_alerts_not_made_by_collectors_stay_open(): void
    {
        $event = app(UnifiedAlertService::class)->emit('daily-report-send-failed:closing:2026-12-01', [
            'source_module' => 'OPS', 'event_type' => 'daily_report_send_failed', 'severity' => 'critical',
            'title' => '마감 보고 자동 발송 실패',
        ]);
        $this->refresh();

        $this->assertSame('unresolved', $event->fresh()->status, '사건 알림은 사람이 확인하고 닫습니다.');
    }

    public function test_safety_issue_marked_done_on_screen_is_not_an_open_alert(): void
    {
        $card = SafetyWorkItem::create(['work_code' => 'W-1', 'site_id' => $this->site->id, 'title' => '덕트 설치',
            'work_date' => Carbon::today()->toDateString()]);
        $issue = SafetyWorkIssue::create(['safety_work_item_id' => $card->id, 'type' => '위험상황', 'body' => '개구부', 'status' => '조치중']);
        $this->refresh();
        $alert = UnifiedAlert::query()->where('event_type', 'safety_issue')->sole();
        $this->assertSame('critical', $alert->severity);

        $issue->update(['status' => '조치완료']);
        $this->refresh();
        $this->assertSame('completed', $alert->fresh()->status);
    }

    public function test_dashboard_immediate_actions_equal_the_alert_center_urgent_items(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        Employee::create(['company_id' => $this->site->company_id, 'site_id' => $this->site->id,
            'name' => '박영희', 'employee_number' => 'E-2', 'employment_status' => 'active',
            'visa_expires_on' => Carbon::today()->addDays(2)]);
        $event = app(UnifiedAlertService::class)->emit('daily-report-send-failed:plan:2026-12-05', [
            'source_module' => 'OPS', 'event_type' => 'daily_report_send_failed', 'severity' => 'critical',
            'title' => '작업계획 자동 발송 실패',
        ]);

        $center = collect(app(UnifiedAlertService::class)->forUser($admin))
            ->where('level', 'critical')->where('status', '미처리')->pluck('id')->sort()->values()->all();
        $dashboard = app(DashboardService::class)->overview('ALL');

        $this->assertSame(count($center), $dashboard['risk']['counts']['critical']);
        $this->assertEqualsCanonicalizing($center, array_column($dashboard['risk']['critical'], 'id'));
        $this->assertContains('인사', array_column($dashboard['risk']['critical'], 'module'));

        app(UnifiedAlertService::class)->updateStatus($admin, $event->alert_code, '완료');
        $after = app(DashboardService::class)->overview('ALL');
        $this->assertSame(count($center) - 1, $after['risk']['counts']['critical'], '알림 센터에서 처리하면 대시보드에서도 빠집니다.');
    }

    public function test_overdue_critical_path_work_is_caught(): void
    {
        WbsItem::create(['project_code' => 'P1', 'level' => 'subtask', 'wbs_code' => 'P1-A200', 'activity_id' => 'A200',
            'name' => '주배관 수압시험', 'trade' => 'MECH', 'status' => '진행중', 'crew_size' => 4, 'is_critical' => true,
            'site_id' => $this->site->id, 'planned_start' => Carbon::today()->subDays(10)->toDateString(),
            'planned_end' => Carbon::today()->subDays(2)->toDateString()]);
        $this->actingAs($this->admin());

        $d = app(DashboardService::class)->overview('ST1');

        $this->assertContains('주배관 수압시험 · 임계경로 지연', array_column($d['risk']['critical'], 'title'));
        $this->assertSame('공정', collect($d['risk']['critical'])->firstWhere('title', '주배관 수압시험 · 임계경로 지연')['module']);
    }

    public function test_site_user_sees_only_own_site_and_company_wide_alerts(): void
    {
        $other = Site::create(['company_id' => $this->site->company_id, 'code' => 'ST2', 'name' => '현장2', 'timezone' => 'America/Phoenix', 'status' => 'active']);
        $svc = app(UnifiedAlertService::class);
        $svc->emit('test-own', ['site_id' => $this->site->id, 'source_module' => 'OPS', 'event_type' => 't', 'severity' => 'critical', 'title' => '내 현장']);
        $svc->emit('test-other', ['site_id' => $other->id, 'source_module' => 'OPS', 'event_type' => 't', 'severity' => 'critical', 'title' => '남의 현장']);
        $svc->emit('test-global', ['company_id' => $this->site->company_id, 'source_module' => 'OPS', 'event_type' => 't', 'severity' => 'critical', 'title' => '전사']);
        $manager = User::factory()->create(['access_role' => 'site_manager', 'access_scope' => 'site',
            'allowed_site_id' => $this->site->id, 'account_status' => 'active']);

        $titles = array_column($svc->openTriage($manager, $this->site->id)['critical'], 'title');

        $this->assertEqualsCanonicalizing(['내 현장', '전사'], $titles);
    }
}
