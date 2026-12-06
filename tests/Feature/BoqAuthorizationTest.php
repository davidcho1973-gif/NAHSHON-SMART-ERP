<?php

namespace Tests\Feature;

use App\Models\BoqItem;
use App\Models\Company;
use App\Models\Project;
use App\Models\Site;
use App\Models\Submittal;
use App\Models\User;
use App\Services\Admin\BoqSheetService;
use App\Services\Admin\ProjectRegisterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BoqAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $company = Company::create(['code' => 'BQ-SCOPE', 'name' => 'Scope', 'status' => 'active']);
        $a = Site::create(['company_id' => $company->id, 'code' => 'BQ-A', 'name' => 'A', 'status' => 'active']);
        $b = Site::create(['company_id' => $company->id, 'code' => 'BQ-B', 'name' => 'B', 'status' => 'active']);
        $rows = [];
        foreach ([$a, $b] as $site) {
            $project = Project::create(['company_id' => $company->id, 'site_id' => $site->id, 'project_code' => $site->code, 'name' => $site->name, 'construction_type' => 'electrical']);
            $rows[] = BoqItem::create(['company_id' => $company->id, 'site_id' => $site->id, 'project_id' => $project->id, 'seq' => 1, 'discipline_code' => '01', 'discipline' => 'Mechanical', 'unit' => 'EA', 'name_kr' => 'Pipe', 'qty' => 10, 'qty_basis' => '문서확정', 'unit_price' => 25]);
        }
        $user = User::factory()->create(['access_role' => 'site_manager', 'account_status' => 'active', 'access_scope' => 'site', 'allowed_site_id' => $a->id, 'allowed_company_id' => $company->id]);
        $this->actingAsPersonalAppUser($user);

        return [$user, $rows[0], $rows[1]];
    }

    public function test_foreign_site_row_cannot_be_changed_through_http_even_in_same_company(): void
    {
        [$user,$own,$foreign] = $this->fixture();
        $this->postJson('/smart-company-api/api_saveBoqItem', ['args' => [['id' => $foreign->id, 'qty' => 999]], 'siteId' => 'BQ-A'])->assertOk()->assertJsonPath('success', false);
        $this->assertEquals(10, $foreign->fresh()->qty);
        $this->postJson('/smart-company-api/api_saveBoqItem', ['args' => [['id' => $own->id, 'qty' => 12]], 'siteId' => 'BQ-A'])->assertOk()->assertJsonPath('success', true);
        $this->assertEquals(12, $own->fresh()->qty);
    }

    public function test_sheet_export_append_delete_and_project_choices_share_site_scope(): void
    {
        [$user,$own,$foreign] = $this->fixture();
        $svc = app(BoqSheetService::class);
        $this->assertFalse($svc->export($foreign->project_id)['success']);
        $this->assertFalse($svc->deleteItem($foreign->id)['success']);
        $csv = $svc->export($own->project_id)['csv'];
        $this->assertFalse($svc->import($foreign->project_id, $csv, 'append')['success']);
        $this->assertDatabaseCount('boq_items', 2);
        $this->assertTrue($svc->export($own->project_id)['success']);
    }

    public function test_site_scoped_admin_cannot_clear_or_replace_another_site(): void
    {
        [$user,$own,$foreign] = $this->fixture();
        $user->update(['access_role' => 'admin']);
        $svc = app(BoqSheetService::class);
        $csv = $svc->export($own->project_id)['csv'];
        $this->assertFalse($svc->clear($foreign->project_id, '전부 삭제')['success']);
        $this->assertFalse($svc->import($foreign->project_id, $csv, 'replace')['success']);
        $this->assertEquals(10, $foreign->fresh()->qty);
    }

    public function test_unknown_scope_cannot_read_or_mutate_registers(): void
    {
        [$user,$own] = $this->fixture();
        $user->update(['allowed_site_id' => null, 'allowed_company_id' => null]);
        $this->assertFalse(app(BoqSheetService::class)->export($own->project_id)['success']);
        $this->assertFalse(app(ProjectRegisterService::class)->saveBoqItem(['id' => $own->id, 'qty' => 999])['success']);
    }

    public function test_foreign_submittal_cannot_trigger_updates_research_documents_or_outbound_messages(): void
    {
        [$user, $own, $foreign] = $this->fixture();
        $row = Submittal::create(['company_id' => $foreign->company_id, 'site_id' => $foreign->site_id, 'project_id' => $foreign->project_id, 'seq' => 1, 'csi' => '01', 'section' => '01', 'category' => 'Action 제출물', 'title' => 'Foreign submittal', 'status' => '미착수']);
        Http::preventStrayRequests();
        Mail::fake();
        $svc = app(ProjectRegisterService::class);
        foreach ([
            $svc->saveSubmittal(['id' => $row->id, 'status' => '승인'], $user),
            $svc->requestVendorData($row->id), $svc->researchSubmittal($row->id),
            $svc->fileSubmittalResearch($row->id, 0), $svc->relatedDrawings($row->id),
            $svc->submittalComms('request', $row->id), $svc->submittalComms('transmit', $row->id),
            $svc->submittalComms('contacts', $row->id, ['data' => ['vendorEmail' => 'outside@example.test']]),
        ] as $result) {
            $this->assertFalse($result['success']);
        }
        $this->assertSame('미착수', $row->fresh()->status);
        Mail::assertNothingSent();
    }
}
