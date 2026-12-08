<?php

namespace Tests\Feature;

use App\Models\AttendanceLog;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Site;
use App\Models\User;
use App\Services\Communication\CommunicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Option 2 unified workspace ("Work") + read-only QR attendance log lookup & search.
 *
 * Verifies:
 * - Unified workspace combines operational shortcuts and chat rooms without QR punch/scan controls.
 * - Explicit room scope chips filter all / site / company+1:1 rooms cleanly.
 * - QR attendance log lookup supports search, date/range, site, and event_type filters,
 *   excludes rejected logs, and strictly enforces site, self, and worker role boundaries.
 */
class UnifiedWorkChatAndQrLogTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{Company, Site, Site, Employee, Employee, User, User, User, User} */
    private function fixtures(): array
    {
        $company = Company::create(['code' => 'UNIFIED-CO', 'name' => 'Unified Test Co', 'status' => 'active']);
        $siteA = Site::create([
            'company_id' => $company->id,
            'code' => 'SITE-A',
            'name' => 'Alpha Plant',
            'timezone' => 'America/New_York',
            'status' => 'active',
        ]);
        $siteB = Site::create([
            'company_id' => $company->id,
            'code' => 'SITE-B',
            'name' => 'Bravo Depot',
            'timezone' => 'America/New_York',
            'status' => 'active',
        ]);

        $empA = Employee::create([
            'company_id' => $company->id,
            'site_id' => $siteA->id,
            'employee_number' => 'EMP-1001',
            'name' => 'Minho Park',
            'role' => 'Pipefitter',
            'employment_status' => 'active',
        ]);
        $empB = Employee::create([
            'company_id' => $company->id,
            'site_id' => $siteB->id,
            'employee_number' => 'EMP-2002',
            'name' => 'Carlos Rivera',
            'role' => 'Electrician',
            'employment_status' => 'active',
        ]);

        $admin = User::factory()->create([
            'employee_id' => $empA->id,
            'email' => 'admin-unified@example.test',
            'access_role' => 'super_admin',
            'access_scope' => 'all_sites',
            'account_status' => 'active',
        ]);
        $siteManager = User::factory()->create([
            'employee_id' => $empA->id,
            'email' => 'sm-unified@example.test',
            'access_role' => 'site_manager',
            'access_scope' => 'site',
            'allowed_company_id' => $company->id,
            'allowed_site_id' => $siteA->id,
            'account_status' => 'active',
        ]);
        $selfForeman = User::factory()->create([
            'employee_id' => $empA->id,
            'email' => 'foreman-self@example.test',
            'access_role' => 'foreman',
            'access_scope' => 'self',
            'allowed_company_id' => $company->id,
            'allowed_site_id' => $siteA->id,
            'account_status' => 'active',
        ]);
        $worker = User::factory()->create([
            'employee_id' => $empB->id,
            'email' => 'worker-unified@example.test',
            'access_role' => 'worker',
            'access_scope' => 'self',
            'allowed_company_id' => $company->id,
            'allowed_site_id' => $siteB->id,
            'account_status' => 'active',
        ]);

        return [$company, $siteA, $siteB, $empA, $empB, $admin, $siteManager, $selfForeman, $worker];
    }

    public function test_unified_workspace_renders_option_2_layout_without_qr_punch_and_supports_scope_filters(): void
    {
        [$company, $siteA, $siteB, $empA, , $admin] = $this->fixtures();
        $service = app(CommunicationService::class);

        $roomA = CommunicationRoom::create([
            'company_id' => $company->id,
            'site_id' => $siteA->id,
            'type' => CommunicationRoom::TYPE_GROUP,
            'name' => 'Alpha Ops Room',
            'status' => 'active',
        ]);
        $roomCommon = CommunicationRoom::create([
            'company_id' => $company->id,
            'site_id' => null,
            'type' => CommunicationRoom::TYPE_GROUP,
            'name' => 'Company Procurement Room',
            'status' => 'active',
        ]);
        $service->addMember($roomA, $admin, 'owner');
        $service->addMember($roomCommon, $admin, 'owner');

        $now = Carbon::now('America/New_York')->setTime(8, 15);
        AttendanceLog::create([
            'company_id' => $company->id,
            'site_id' => $siteA->id,
            'employee_id' => $empA->id,
            'attendance_date' => $now->toDateString(),
            'event_type' => 'clock_in',
            'event_at' => $now->copy()->setTimezone(config('app.timezone')),
            'source' => 'gate_qr',
            'status' => 'approved',
        ]);

        $html = $this->actingAsPersonalAppUser($admin)
            ->get(route('communication.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('QR 출퇴근 내역', $html);
        $this->assertStringContainsString('내역 조회 · 검색', $html);
        $this->assertStringContainsString('data-att-panel', $html);
        $this->assertStringContainsString('일일보고 · 상황실', $html);
        $this->assertStringContainsString('구매신청', $html);
        $this->assertStringContainsString('자재 입고', $html);
        $this->assertStringContainsString('work-site-chips', $html);
        $this->assertStringContainsString('Alpha Ops Room', $html);
        $this->assertStringContainsString('Company Procurement Room', $html);
        $this->assertStringContainsString('Minho Park', $html);

        // QR punch/scan controls must NOT exist on the unified workspace screen.
        $this->assertStringNotContainsString('/attendance-app/punch', $html);
        $this->assertStringNotContainsString('data-act="scan"', $html);

        // Company/1:1 scope chip filters out site rooms cleanly.
        $commonHtml = $this->actingAsPersonalAppUser($admin)
            ->get(route('communication.index', ['scope' => 'common']))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Company Procurement Room', $commonHtml);
        $this->assertStringNotContainsString('Alpha Ops Room', $commonHtml);

        // Site filter shows only that site's rooms.
        $siteHtml = $this->actingAsPersonalAppUser($admin)
            ->get(route('communication.index', ['site_id' => $siteA->id]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Alpha Ops Room', $siteHtml);
        $this->assertStringNotContainsString('Company Procurement Room', $siteHtml);
    }

    public function test_qr_attendance_logs_endpoint_supports_search_and_filters_and_excludes_rejected(): void
    {
        [$company, $siteA, $siteB, $empA, $empB, $admin] = $this->fixtures();

        $todayNy = Carbon::now('America/New_York');
        $fiveDaysAgo = $todayNy->copy()->subDays(5);

        AttendanceLog::create([
            'company_id' => $company->id,
            'site_id' => $siteA->id,
            'employee_id' => $empA->id,
            'attendance_date' => $todayNy->toDateString(),
            'event_type' => 'clock_in',
            'event_at' => $todayNy->copy()->setTime(7, 30)->setTimezone(config('app.timezone')),
            'source' => 'gate_qr',
            'status' => 'approved',
        ]);
        AttendanceLog::create([
            'company_id' => $company->id,
            'site_id' => $siteA->id,
            'employee_id' => $empA->id,
            'attendance_date' => $todayNy->toDateString(),
            'event_type' => 'clock_out',
            'event_at' => $todayNy->copy()->setTime(16, 45)->setTimezone(config('app.timezone')),
            'source' => 'qr',
            'status' => 'approved',
        ]);
        // Rejected record must not appear in summary or items.
        AttendanceLog::create([
            'company_id' => $company->id,
            'site_id' => $siteB->id,
            'employee_id' => $empB->id,
            'attendance_date' => $todayNy->toDateString(),
            'event_type' => 'clock_in',
            'event_at' => $todayNy->copy()->setTime(8, 0)->setTimezone(config('app.timezone')),
            'source' => 'gate_qr',
            'status' => 'rejected',
        ]);
        // Historical record 5 days ago at Site B.
        AttendanceLog::create([
            'company_id' => $company->id,
            'site_id' => $siteB->id,
            'employee_id' => $empB->id,
            'attendance_date' => $fiveDaysAgo->toDateString(),
            'event_type' => 'clock_in',
            'event_at' => $fiveDaysAgo->copy()->setTime(7, 15)->setTimezone(config('app.timezone')),
            'source' => 'site_qr',
            'status' => 'approved',
        ]);

        // Default today view excludes rejected & historical rows.
        $this->actingAsPersonalAppUser($admin)
            ->getJson(route('communication.attendance-logs'))
            ->assertOk()
            ->assertJsonPath('summary.total', 2)
            ->assertJsonPath('summary.clockIn', 1)
            ->assertJsonPath('summary.clockOut', 1)
            ->assertJsonPath('summary.uniqueWorkers', 1)
            ->assertJsonPath('items.0.sourceLabel', 'QR 스캔');

        // Filter by event_type=clock_in.
        $this->actingAsPersonalAppUser($admin)
            ->getJson(route('communication.attendance-logs', ['event_type' => 'clock_in']))
            ->assertOk()
            ->assertJsonPath('summary.total', 1)
            ->assertJsonPath('items.0.eventType', 'clock_in');

        // 7-day range + search by employee number finds Carlos Rivera at Site B.
        $this->actingAsPersonalAppUser($admin)
            ->getJson(route('communication.attendance-logs', ['range' => '7d', 'q' => 'EMP-2002']))
            ->assertOk()
            ->assertJsonPath('summary.total', 1)
            ->assertJsonPath('items.0.employeeName', 'Carlos Rivera')
            ->assertJsonPath('items.0.siteCode', 'SITE-B');

        // Exact date lookup finds the 5-day-old record only.
        $this->actingAsPersonalAppUser($admin)
            ->getJson(route('communication.attendance-logs', ['range' => 'date', 'date' => $fiveDaysAgo->toDateString()]))
            ->assertOk()
            ->assertJsonPath('summary.total', 1)
            ->assertJsonPath('items.0.employeeName', 'Carlos Rivera');
    }

    public function test_qr_attendance_logs_enforce_site_self_and_worker_role_boundaries(): void
    {
        [$company, $siteA, $siteB, $empA, $empB, , $siteManager, $selfForeman, $worker] = $this->fixtures();
        $coworkerA = Employee::create([
            'company_id' => $company->id,
            'site_id' => $siteA->id,
            'employee_number' => 'EMP-1099',
            'name' => 'Jisoo Han',
            'employment_status' => 'active',
        ]);

        $todayNy = Carbon::now('America/New_York');
        foreach ([[$siteA, $empA], [$siteA, $coworkerA], [$siteB, $empB]] as [$site, $emp]) {
            AttendanceLog::create([
                'company_id' => $company->id,
                'site_id' => $site->id,
                'employee_id' => $emp->id,
                'attendance_date' => $todayNy->toDateString(),
                'event_type' => 'clock_in',
                'event_at' => $todayNy->copy()->setTime(7, 40)->setTimezone(config('app.timezone')),
                'source' => 'gate_qr',
                'status' => 'approved',
            ]);
        }

        // Site manager sees Site A workers only, never Site B, and gets 404 when probing Site B.
        $smResp = $this->actingAsPersonalAppUser($siteManager)
            ->getJson(route('communication.attendance-logs'))
            ->assertOk()
            ->assertJsonPath('summary.total', 2);
        $names = array_column($smResp->json('items'), 'employeeName');
        $this->assertContains('Minho Park', $names);
        $this->assertContains('Jisoo Han', $names);
        $this->assertNotContains('Carlos Rivera', $names);

        $this->actingAsPersonalAppUser($siteManager)
            ->getJson(route('communication.attendance-logs', ['site_id' => $siteB->id]))
            ->assertNotFound();

        // Self-scoped foreman sees only their own record, never a coworker's record on the same site.
        $selfResp = $this->actingAsPersonalAppUser($selfForeman)
            ->getJson(route('communication.attendance-logs'))
            ->assertOk()
            ->assertJsonPath('summary.total', 1);
        $this->assertSame(['Minho Park'], array_column($selfResp->json('items'), 'employeeName'));

        // Worker role remains forbidden from /attendance-app/messages* endpoints.
        $this->actingAsPersonalAppUser($worker)
            ->getJson(route('communication.attendance-logs'))
            ->assertForbidden();
    }
}
