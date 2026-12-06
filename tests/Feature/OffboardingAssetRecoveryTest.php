<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Equipment;
use App\Models\EquipmentRental;
use App\Models\Site;
use App\Models\UnifiedAlert;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleRental;
use App\Models\WorkFollowup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * 퇴사 캐스케이드는 열쇠만이 아니라 몸에 지닌 회사 자산도 챙긴다.
 *
 * 2026-12-06 통합 점검: 퇴사 처리는 계정·배지·기기·방·푸시를 회수했지만, 그 사람
 * 앞으로 열린 장비·차량 수불은 그대로 남아 대장에는 퇴사자가 계속 들고 있었고
 * 아무도 회수를 요청받지 않았다.
 *
 * 지키는 것:
 *  1. 열린 장비·차량 수불이 있으면 회수 알림이 한 건 올라간다(목록 포함).
 *  2. 자산은 자동 반납되지 않는다 — 실물이 안 돌아왔는데 대장만 바뀌면 거짓이 된다.
 *  3. 처리한 관리자가 볼 수 있는 현장이면 장비 수불마다 후속 추적이 열린다.
 *  4. 들고 있는 자산이 없으면 알림을 만들지 않는다.
 */
class OffboardingAssetRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->company = Company::create(['code' => 'OWN', 'name' => '자사', 'status' => 'active', 'company_type' => Company::TYPE_OWN]);
        $this->site = Site::create(['code' => 'S1', 'name' => '1현장', 'status' => 'active', 'company_id' => $this->company->id, 'timezone' => 'America/New_York']);
    }

    private function worker(): Employee
    {
        return Employee::create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'first_name' => '철수', 'last_name' => '김', 'name' => '김철수',
            'employment_status' => 'active',
        ]);
    }

    private function heldEquipment(Employee $employee): EquipmentRental
    {
        $equipment = Equipment::create([
            'equipment_code' => 'EQ-LIFT-1', 'equipment_type' => 'Scissor lift', 'model' => 'GS-1930',
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'employee_id' => $employee->id, 'status' => '사용중',
        ]);

        return EquipmentRental::create([
            'equipment_id' => $equipment->id, 'company_id' => $this->company->id,
            'employee_id' => $employee->id, 'site_id' => $this->site->id,
            'rented_at' => now(), 'status' => 'active',
        ]);
    }

    private function heldVehicle(Employee $employee): VehicleRental
    {
        $vehicle = Vehicle::create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'plate_number' => 'AZ-1234', 'model' => 'Ford Transit',
            'current_mileage' => 20000, 'status' => '운행중',
        ]);

        return VehicleRental::create([
            'vehicle_id' => $vehicle->id, 'employee_id' => $employee->id,
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'rented_at' => now(), 'start_mileage' => 20000, 'status' => 'active',
        ]);
    }

    private function recoveryAlert(Employee $employee): ?UnifiedAlert
    {
        return UnifiedAlert::query()->where('fingerprint', 'offboarding-asset-recovery:'.$employee->id)->first();
    }

    public function test_offboarding_raises_one_recovery_alert_listing_held_equipment_and_vehicles(): void
    {
        $employee = $this->worker();
        $equipmentRental = $this->heldEquipment($employee);
        $vehicleRental = $this->heldVehicle($employee);

        $employee->update(['employment_status' => 'terminated']);

        $alert = $this->recoveryAlert($employee);
        $this->assertNotNull($alert, '퇴사자가 장비·차량을 들고 있으면 회수 알림이 있어야 합니다.');
        $this->assertSame('offboarding_asset_recovery', $alert->event_type);
        $this->assertStringContainsString('EQ-LIFT-1', (string) $alert->content);
        $this->assertStringContainsString('AZ-1234', (string) $alert->content);
        $this->assertStringContainsString('(2건)', (string) $alert->title);

        // 자동 반납 금지 — 실물 회수 전에는 대장이 그대로여야 한다.
        $this->assertNull($equipmentRental->fresh()->returned_at);
        $this->assertNull($vehicleRental->fresh()->returned_at);
        $this->assertSame('사용중', $equipmentRental->equipment->fresh()->status);

        // 같은 퇴사를 다시 저장해도 알림은 한 건이다.
        $employee->update(['employment_status' => 'inactive']);
        $this->assertSame(1, UnifiedAlert::query()->where('fingerprint', 'offboarding-asset-recovery:'.$employee->id)->count());
    }

    public function test_an_authorized_actor_opens_a_rental_followup_for_each_held_equipment(): void
    {
        $admin = User::factory()->create(['access_role' => 'super_admin', 'account_status' => 'active', 'access_scope' => 'all_sites']);
        $employee = $this->worker();
        $rental = $this->heldEquipment($employee);

        $this->actingAs($admin);
        $employee->update(['employment_status' => 'terminated']);

        $followup = WorkFollowup::query()->where('source_type', 'equipment_rental')->where('source_id', (string) $rental->id)->first();
        $this->assertNotNull($followup, '처리한 관리자가 볼 수 있는 현장이면 장비 회수 후속 추적이 열려야 합니다.');
        $this->assertSame('rental', $followup->workflow_kind);
        $this->assertNull($followup->completed_at, '반납 기록 전에는 후속 추적이 닫히면 안 됩니다.');
    }

    public function test_offboarding_without_held_assets_raises_no_recovery_alert(): void
    {
        $employee = $this->worker();

        $employee->update(['employment_status' => 'terminated']);

        $this->assertNull($this->recoveryAlert($employee));
    }
}
