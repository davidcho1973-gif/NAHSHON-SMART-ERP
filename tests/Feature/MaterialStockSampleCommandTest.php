<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MaterialStockSampleCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_rollback_sample_reports_real_service_totals_and_removes_every_synthetic_record_and_file(): void
    {
        Storage::fake('local');
        config(['app.url' => 'http://localhost']);
        $code = Artisan::call('material-stock:sample', ['--allow-synthetic' => true]);
        $data = json_decode(Artisan::output(), true);
        $this->assertSame(0, $code, Artisan::output());
        $this->assertTrue($data['rolled_back']);
        $this->assertSame(1, $data['steps'][0]['remaining_source']);
        $this->assertSame(2, $data['steps'][0]['remaining_target']);
        $this->assertSame(45, $data['steps'][1]['net_approved_cost']);
        $this->assertSame(50, $data['steps'][2]['net_approved_cost']);
        $this->assertSame(0, $data['steps'][2]['construction_progress']);
        $this->assertDatabaseCount('material_stock_movements', 0);
        $this->assertDatabaseCount('material_return_credits', 0);
        $this->assertDatabaseCount('mobile_expenses', 0);
        $this->assertDatabaseMissing('companies', ['code' => $data['sample']]);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_sample_requires_explicit_opt_in_and_refuses_production_host(): void
    {
        config(['app.url' => 'http://localhost']);
        $this->artisan('material-stock:sample')->assertExitCode(1);
        config(['app.url' => 'https://erp.customer.example.com']);
        $this->artisan('material-stock:sample', ['--allow-synthetic' => true])->assertExitCode(1);
        config(['material-stock.sample_hosts' => ['erp.customer.example.com']]);
        $this->app->instance('env', 'production');
        $this->artisan('material-stock:sample', ['--allow-synthetic' => true])->assertExitCode(1);
        $this->assertDatabaseCount('companies', 0);
    }
}
