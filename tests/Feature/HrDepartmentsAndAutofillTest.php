<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\IntelligentDocument;
use App\Models\PersonnelDocumentFact;
use App\Models\Site;
use App\Models\Team;
use App\Models\UnifiedAlert;
use App\Models\User;
use App\Services\Admin\EmployeeAdminService;
use App\Services\Documents\DocumentCrossCheck;
use App\Services\Documents\DocumentIntelligenceAnalyzer;
use App\Services\Documents\DocumentIntelligenceService;
use App\Services\Documents\KnowledgeKeeper;
use App\Services\Hr\PersonnelAutofill;
use App\Support\TradeCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 부서 · 직종 · 서류 자동 입력 (오너 지시 2026-12-06).
 *
 * 1) 조직은 회사의 «부서» 로 묶고, 현장 작업반(팀)은 현장 + 직종에서 따라 나온다.
 * 2) 직종은 목록에서 고른다 — 표기가 갈리면 공종별 인원·작업반이 갈린다.
 * 3) 여권·비자·I-94·항공권에서 AI 가 읽은 값은 빈칸을 바로 채우고, 사람이 넣은 값은
 *    덮지 않고 알린다. 직원이 아직 없으면 기다렸다가 등록되는 순간 채운다.
 */
class HrDepartmentsAndAutofillTest extends TestCase
{
    use RefreshDatabase;

    private Company $own;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        config(['document-intelligence.disk' => 'local']);
        Storage::fake('local');
        $this->own = Company::create(['code' => 'NAHSHON', 'name' => 'NAHSHON MEP', 'status' => 'active', 'company_type' => Company::TYPE_OWN]);
        $this->site = Site::create(['company_id' => $this->own->id, 'code' => 'W202', 'name' => 'LGES W202',
            'timezone' => 'America/Phoenix', 'status' => 'active']);
        $this->actingAs(User::query()->create([
            'name' => 'Super', 'email' => 'super@example.test', 'password' => bcrypt('x'),
            'access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active',
        ]));
    }

    public function test_an_own_company_gets_the_four_default_departments_and_a_partner_gets_none(): void
    {
        $this->assertSame(['경영지원부', '공무부', '안전부', '현장운영부'],
            Department::where('company_id', $this->own->id)->orderBy('sort')->pluck('name')->all());

        $partner = Company::create(['code' => 'SUB', 'name' => 'Sub Co', 'status' => 'active', 'company_type' => Company::TYPE_PARTNER]);
        $this->assertSame(0, Department::where('company_id', $partner->id)->count());

        // 나중에 자사로 바뀌면 그때 생긴다.
        $partner->update(['company_type' => Company::TYPE_OWN]);
        $this->assertSame(4, Department::where('company_id', $partner->id)->count());
    }

    public function test_a_new_employee_defaults_to_site_operations_and_a_foreign_department_is_rejected(): void
    {
        $res = $this->save(['name' => 'Kim Worker']);
        $this->assertTrue($res['success'], json_encode($res, JSON_UNESCAPED_UNICODE));
        $this->assertSame('OPERATIONS', Employee::find($res['id'])->department->code);

        $engineering = Department::where('company_id', $this->own->id)->where('code', 'ENGINEERING')->first();
        $res = $this->save(['name' => 'Lee Engineer', 'departmentId' => $engineering->id]);
        $this->assertSame($engineering->id, Employee::find($res['id'])->department_id);

        $other = Company::create(['code' => 'OTHER', 'name' => 'Other Own', 'status' => 'active', 'company_type' => Company::TYPE_OWN]);
        $foreign = Department::where('company_id', $other->id)->first();
        $res = $this->save(['name' => 'Wrong Dept', 'departmentId' => $foreign->id]);
        $this->assertFalse($res['success']);
        $this->assertArrayHasKey('departmentId', $res['errors']);
    }

    public function test_the_crew_follows_site_and_trade_instead_of_being_picked(): void
    {
        $first = $this->save(['name' => 'Pipe One', 'role' => '배관']);
        $second = $this->save(['name' => 'Pipe Two', 'role' => '배관']);
        $duct = $this->save(['name' => 'Duct One', 'role' => '덕트']);

        $a = Employee::find($first['id']);
        $this->assertNotNull($a->team_id);
        $this->assertSame('배관', $a->team->trade_type);
        $this->assertSame($a->team_id, Employee::find($second['id'])->team_id, '같은 현장·직종은 같은 작업반');
        $this->assertNotSame($a->team_id, Employee::find($duct['id'])->team_id);

        // 회사·팀 등록에서 반장까지 정해 둔 팀이 있으면 그 팀을 쓴다 — 새로 만들지 않는다.
        $manual = Team::create(['code' => 'W202-ELEC-1', 'name' => '전기 1팀', 'site_id' => $this->site->id,
            'company_id' => $this->own->id, 'trade_type' => '전기', 'status' => 'active']);
        $elec = $this->save(['name' => 'Elec One', 'role' => '전기']);
        $this->assertSame($manual->id, Employee::find($elec['id'])->team_id);

        // 이름만 고치면 작업반은 그대로다.
        $this->save(['id' => $elec['id'], 'name' => 'Elec One Renamed', 'role' => '전기']);
        $this->assertSame($manual->id, Employee::find($elec['id'])->team_id);

        // 직종을 바꾸면 작업반도 따라간다.
        $this->save(['id' => $elec['id'], 'name' => 'Elec One Renamed', 'role' => '배관']);
        $this->assertSame($a->team_id, Employee::find($elec['id'])->team_id);
    }

    public function test_trade_options_start_with_the_preset_and_keep_existing_spellings(): void
    {
        Employee::create(['company_id' => $this->own->id, 'name' => 'Legacy', 'role' => 'Piping', 'employment_status' => 'active']);
        $options = app(EmployeeAdminService::class)->options();

        $values = array_column($options['trades'], 'value');
        $this->assertSame(array_keys(TradeCatalog::PRESET), array_slice($values, 0, count(TradeCatalog::PRESET)));
        $this->assertContains('Piping', $values, '기존 표기는 지우지 않고 고를 수 있게 남긴다');
        $this->assertNotEmpty($options['departments']);
    }

    public function test_passport_and_ticket_fill_empty_fields_with_their_source(): void
    {
        $employee = Employee::create(['company_id' => $this->own->id, 'site_id' => $this->site->id,
            'name' => '김철수', 'first_name' => 'Chulsoo', 'last_name' => 'Kim', 'employment_status' => 'active']);

        $this->harvest([$this->person('passport', ['nationality' => 'Korea'])], 'passport_kim.pdf');
        $this->harvest([$this->person('flight_itinerary', [
            'arrival_date' => '2026-12-01', 'arrival_flight' => 'KE035',
            'departure_date' => '2027-03-01', 'departure_flight' => 'KE036',
        ])], 'eticket_kim.pdf');
        $this->harvest([$this->person('i94', ['visa_type' => 'B-1', 'visa_expires_on' => '2027-05-31'])], 'i94_kim.pdf');

        $employee->refresh();
        $this->assertSame('Korea', $employee->nationality);
        $this->assertSame('B-1', $employee->visa_type);
        $this->assertSame('2027-05-31', $employee->visa_expires_on->toDateString());
        $this->assertSame('2026-12-01', $employee->arrived_on->toDateString());
        $this->assertSame('2027-03-01', $employee->departure_planned_on->toDateString());
        $this->assertSame('KE036', $employee->departure_flight);
        $this->assertSame('eticket_kim.pdf', data_get($employee->payload, 'autofill.departure_planned_on.file'));
    }

    public function test_a_value_typed_by_a_person_is_never_overwritten_but_raised(): void
    {
        $employee = Employee::create(['company_id' => $this->own->id, 'name' => 'Chulsoo Kim',
            'visa_expires_on' => '2027-01-15', 'employment_status' => 'active']);

        $this->harvest([$this->person('i94', ['visa_expires_on' => '2027-05-31'])]);

        $this->assertSame('2027-01-15', $employee->fresh()->visa_expires_on->toDateString());
        $alert = UnifiedAlert::where('fingerprint', "hr-autofill-conflict:{$employee->id}:visa_expires_on")->first();
        $this->assertNotNull($alert);
        $this->assertSame('HR', $alert->source_module);

        // 사람이 서류 값으로 고치면 알림이 닫힌다.
        $employee->update(['visa_expires_on' => '2027-05-31']);
        app(PersonnelAutofill::class)->apply($employee);
        $this->assertSame('completed', $alert->fresh()->status);
    }

    public function test_a_newer_ticket_replaces_a_value_the_ai_put_but_not_one_a_person_changed(): void
    {
        $employee = Employee::create(['company_id' => $this->own->id, 'name' => 'Kim Chulsoo', 'employment_status' => 'active']);
        $this->harvest([$this->person('flight_itinerary', ['departure_date' => '2027-03-01'])], 'old.pdf', '2026-11-01');
        $this->harvest([$this->person('flight_itinerary', ['departure_date' => '2027-04-10'])], 'changed.pdf', '2026-12-05');
        $this->assertSame('2027-04-10', $employee->fresh()->departure_planned_on->toDateString());

        // 사람이 화면에서 고치면 그 칸은 이제 사람 값이다.
        $fresh = $employee->fresh();
        $res = $this->save(['id' => $fresh->id, 'name' => $fresh->name, 'departurePlannedOn' => '2027-04-20']);
        $this->assertTrue($res['success'], json_encode($res, JSON_UNESCAPED_UNICODE));
        $this->assertNull(data_get($employee->fresh()->payload, 'autofill.departure_planned_on'));
        $this->harvest([$this->person('flight_itinerary', ['departure_date' => '2027-05-01'])], 'newest.pdf', '2026-12-06');
        $this->assertSame('2027-04-20', $employee->fresh()->departure_planned_on->toDateString());
    }

    public function test_documents_that_arrive_before_the_person_is_registered_wait_for_them(): void
    {
        $this->harvest([$this->person('passport', ['nationality' => 'Korea', 'visa_type' => 'E-2'])]);
        $this->assertSame(PersonnelDocumentFact::WAITING, PersonnelDocumentFact::first()->match_status);

        // 등록 화면은 이름만 쳐도 미리 채울 값을 받는다.
        $look = app(EmployeeAdminService::class)->lookupPersonnelFacts(['name' => 'Kim Chulsoo', 'companyId' => $this->own->id]);
        $this->assertTrue($look['found']);
        $this->assertSame('E-2', $look['values']['visa_type']);

        // 어느 길로 등록되든(여기서는 모델 생성) 등록되는 순간 채워진다.
        $employee = Employee::create(['company_id' => $this->own->id, 'name' => 'KIM CHULSOO', 'employment_status' => 'active']);
        $this->assertSame('E-2', $employee->fresh()->visa_type);
        $this->assertSame(PersonnelDocumentFact::MATCHED, PersonnelDocumentFact::first()->match_status);
    }

    public function test_same_name_twice_fills_nobody_and_asks(): void
    {
        Employee::create(['company_id' => $this->own->id, 'name' => 'Kim Chulsoo', 'employment_status' => 'active', 'employee_number' => 'E-1']);
        Employee::create(['company_id' => $this->own->id, 'name' => 'Chulsoo Kim', 'employment_status' => 'active', 'employee_number' => 'E-2']);

        $this->harvest([$this->person('passport', ['nationality' => 'Korea'])]);

        $this->assertSame(0, Employee::whereNotNull('nationality')->count());
        $this->assertSame(PersonnelDocumentFact::AMBIGUOUS, PersonnelDocumentFact::first()->match_status);
        $this->assertTrue(UnifiedAlert::where('fingerprint', 'like', 'hr-autofill-ambiguous:%')->exists());
    }

    public function test_an_unsure_reading_is_kept_out(): void
    {
        $employee = Employee::create(['company_id' => $this->own->id, 'name' => 'Kim Chulsoo', 'employment_status' => 'active']);
        $this->harvest([$this->person('visa', ['visa_type' => 'L-1', 'confidence' => 40])]);
        $this->assertNull($employee->fresh()->visa_type);
    }

    public function test_document_analysis_flows_into_the_employee_record(): void
    {
        $employee = Employee::create(['company_id' => $this->own->id, 'name' => 'Kim Chulsoo', 'employment_status' => 'active']);
        $document = $this->document('visa_kim.pdf', ['ai_status' => 'queued']);
        $this->mock(DocumentIntelligenceAnalyzer::class)->shouldReceive('analyze')->once()->andReturn([
            'data' => ['title' => 'Visa', 'category' => 'hr', 'document_type' => 'certificate', 'summary' => 'US visa.',
                'confidence' => 95, 'action_items' => [], 'evidence' => ['kind' => 'general'],
                'people' => [$this->person('visa', ['visa_type' => 'E-2', 'visa_expires_on' => '2028-06-30'])]],
            'engine' => 'test', 'model' => 'test', 'extracted_text' => 'VISA E-2',
        ]);
        $this->mock(DocumentCrossCheck::class)->shouldReceive('check')->andReturnNull();
        $this->mock(KnowledgeKeeper::class)->shouldReceive('harvest');

        app(DocumentIntelligenceService::class)->process($document);

        $this->assertSame('E-2', $employee->fresh()->visa_type);
        $this->assertSame('2028-06-30', $employee->fresh()->visa_expires_on->toDateString());
    }

    public function test_the_hourly_sweep_picks_up_missed_documents_and_reports_what_is_still_empty(): void
    {
        $kim = Employee::create(['company_id' => $this->own->id, 'name' => 'Kim Chulsoo', 'nationality' => 'Korea', 'employment_status' => 'active']);
        Employee::create(['company_id' => $this->own->id, 'name' => 'Park Younghee', 'nationality' => 'Korea', 'employment_status' => 'active']);
        // 분석은 끝났는데 거두지 못한 서류.
        $this->document('i94.pdf', ['ai_status' => 'ready', 'company_id' => $this->own->id,
            'ai_payload' => ['people' => [$this->person('i94', ['visa_type' => 'B-1', 'visa_expires_on' => '2027-05-31', 'arrival_date' => '2026-12-01'])]]]);

        $this->artisan('hr:autofill-sweep', ['--reanalyze' => 0])->assertSuccessful();

        $this->assertSame('B-1', $kim->fresh()->visa_type);
        $alert = UnifiedAlert::where('fingerprint', "hr-autofill-missing:{$this->own->id}")->first();
        $this->assertNotNull($alert);
        $this->assertStringContainsString('Park Younghee', $alert->content);
        $this->assertStringNotContainsString('Kim Chulsoo', $alert->content);
    }

    /** @param array<string, mixed> $input */
    private function save(array $input): array
    {
        return app(EmployeeAdminService::class)->save($input + [
            'companyId' => $this->own->id,
            'siteId' => $this->site->id,
            'employmentType' => Employee::TYPE_DIRECT,
            'status' => 'active',
        ]);
    }

    private function person(string $kind, array $facts = []): array
    {
        return $facts + [
            'document_kind' => $kind, 'surname' => 'KIM', 'given_names' => 'CHULSOO',
            'full_name' => 'KIM CHULSOO', 'confidence' => 95,
        ];
    }

    private function harvest(array $people, string $file = 'doc.pdf', ?string $date = null): void
    {
        $document = $this->document($file, ['ai_status' => 'ready', 'company_id' => $this->own->id,
            'document_date' => $date, 'ai_payload' => ['people' => $people]]);
        app(PersonnelAutofill::class)->harvest($document);
    }

    private function document(string $file, array $attributes = []): IntelligentDocument
    {
        $uuid = (string) Str::uuid();
        $path = 'document-intelligence/inbox/'.$uuid.'/'.$file;
        Storage::disk('local')->put($path, 'source '.$uuid);

        return IntelligentDocument::query()->create([
            'uuid' => $uuid, 'disk' => 'local', 'file_path' => $path, 'original_file_name' => $file, 'stored_file_name' => $file,
            'extension' => 'pdf', 'mime_type' => 'application/pdf', 'sha256' => hash('sha256', 'source '.$uuid), ...$attributes,
        ]);
    }
}
