<?php

namespace Tests\Feature;

use App\Models\Equipment;
use App\Models\EquipmentRental;
use App\Services\Equipment\EquipmentAssignmentService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EquipmentAssignmentConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_assignment_and_return_wait_for_the_same_equipment_lock(): void
    {
        $equipment = Equipment::create(['equipment_code' => 'CONCURRENT', 'equipment_type' => 'Lift', 'model' => 'Synthetic lift', 'status' => '대기중']);
        $service = app(EquipmentAssignmentService::class);
        $primary = DB::getDefaultConnection();
        config(['database.connections.equipment_parallel' => config('database.connections.'.$primary)]);
        $parallel = DB::connection('equipment_parallel');
        $parallel->statement("SET lock_timeout = '150ms'");

        try {
            foreach (['assign', 'returnToStock'] as $action) {
                DB::connection($primary)->beginTransaction();
                DB::connection($primary)->table('equipments')->where('id', $equipment->id)->lockForUpdate()->first();
                DB::setDefaultConnection('equipment_parallel');
                try {
                    $service->{$action}($equipment);
                    $this->fail($action.' must wait for the competing transaction.');
                } catch (QueryException $e) {
                    $this->assertSame('55P03', $e->errorInfo[0]);
                } finally {
                    DB::setDefaultConnection($primary);
                    DB::connection($primary)->rollBack();
                }
                $service->assign($equipment);
            }
            $this->assertSame(1, EquipmentRental::where('equipment_id', $equipment->id)->whereNull('returned_at')->count());
            $service->returnToStock($equipment);
            $this->assertSame(0, EquipmentRental::where('equipment_id', $equipment->id)->whereNull('returned_at')->count());
        } finally {
            DB::setDefaultConnection($primary);
            DB::purge('equipment_parallel');
        }
    }
}
