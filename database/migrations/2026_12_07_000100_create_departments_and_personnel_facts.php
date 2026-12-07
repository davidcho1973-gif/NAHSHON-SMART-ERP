<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 본사 부서 · 입출국/비자 칸 · 서류에서 읽은 인사 사실.
 *
 * 원인: 지금까지 사람을 묶는 단위가 «팀»(현장마다 붙는 공종 작업반) 하나뿐이었다.
 * 그래서 사무·안전·공무처럼 어느 현장에도 속하지 않는 사람을 묶을 곳이 없었고,
 * 일일보고는 직책 글자로 부서를 짐작했다. 부서를 회사에 붙는 별도 단위로 둔다.
 *
 * 입국일·출국 예정일·비자 종류는 직원 표에 칸이 없어 payload 의 'visa' 글자나 사람의
 * 기억에 흩어져 있었다. 직원 표에 정식 칸을 둔다.
 *
 * personnel_document_facts — 여권·비자·I-94·항공권에서 AI 가 읽은 값. 문서 한 장이
 * 한 줄이고, 직원이 아직 없어도 이름으로 기다렸다가 등록되는 순간 채워진다.
 * 출처 문서를 반드시 남긴다 — 근거 없는 값은 사람이 믿지 않는다.
 */
return new class extends Migration
{
    /** 기본 네 부서. 이 마이그레이션 시점의 값을 고정해 둔다(앱 상수가 바뀌어도 과거 실행은 그대로). */
    private const DEFAULTS = [
        ['code' => 'ADMIN', 'name' => '경영지원부', 'sort' => 10],
        ['code' => 'ENGINEERING', 'name' => '공무부', 'sort' => 20],
        ['code' => 'SAFETY', 'name' => '안전부', 'sort' => 30],
        ['code' => 'OPERATIONS', 'name' => '현장운영부', 'sort' => 40],
    ];

    /** 기존 직원의 직책 → 부서. 총괄관리자는 대표 직속이라 비워 둔다. */
    private const POSITION_TO_DEPARTMENT = [
        'office' => 'ADMIN',
        'engineer' => 'ENGINEERING',
        'safety' => 'SAFETY',
        'worker' => 'OPERATIONS',
        'foreman' => 'OPERATIONS',
        'trade_manager' => 'OPERATIONS',
        'superintendent' => 'OPERATIONS',
    ];

    public function up(): void
    {
        Schema::create('departments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('name');
            $table->unsignedInteger('sort')->default(0);
            $table->foreignId('head_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('status', 30)->default('active')->index();
            $table->timestamps();

            $table->unique(['company_id', 'code']);
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->string('visa_type', 60)->nullable();
            $table->date('arrived_on')->nullable();
            $table->date('departure_planned_on')->nullable();
            $table->string('arrival_flight', 60)->nullable();
            $table->string('departure_flight', 60)->nullable();
        });

        Schema::create('personnel_document_facts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignId('intelligent_document_id')->constrained('intelligent_documents')->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('document_kind', 40);
            $table->string('person_name');
            // 이름 열쇠 — 여권의 영문 표기와 명단의 표기를 같은 사람으로 맞추는 데 쓴다.
            $table->json('name_keys');
            $table->json('facts');
            $table->decimal('confidence', 5, 2)->default(0);
            $table->string('match_status', 30)->default('waiting')->index();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->unique(['intelligent_document_id', 'person_name']);
            $table->index(['company_id', 'match_status']);
        });

        $this->backfill();
    }

    /** 자사 회사마다 기본 부서를 만들고, 직책이 있는 직원을 부서에 넣는다. */
    private function backfill(): void
    {
        $now = now();
        $companies = DB::table('companies')->where('company_type', 'own')->pluck('id');
        foreach ($companies as $companyId) {
            foreach (self::DEFAULTS as $d) {
                DB::table('departments')->insertOrIgnore($d + [
                    'company_id' => $companyId, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $ids = DB::table('departments')->where('company_id', $companyId)->pluck('id', 'code');
            foreach (self::POSITION_TO_DEPARTMENT as $position => $code) {
                DB::table('employees')->where('company_id', $companyId)->whereNull('department_id')
                    ->where('position', $position)->update(['department_id' => $ids[$code]]);
            }
            // 직책을 아직 안 적은 사람은 현장 인원으로 본다 — 사무직은 직책을 적어야 등록된다.
            DB::table('employees')->where('company_id', $companyId)->whereNull('department_id')
                ->whereNull('position')->update(['department_id' => $ids['OPERATIONS']]);
        }

        // 예전 비자 종류는 payload 의 'visa' 글자에만 있었다 — 정식 칸으로 옮긴다.
        DB::table('employees')->whereNull('visa_type')->whereNotNull('payload')->orderBy('id')
            ->each(function (object $row): void {
                $visa = data_get(json_decode((string) $row->payload, true), 'visa');
                if (is_string($visa) && trim($visa) !== '') {
                    DB::table('employees')->where('id', $row->id)->update(['visa_type' => mb_substr(trim($visa), 0, 60)]);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('personnel_document_facts');
        Schema::table('employees', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('department_id');
            $table->dropColumn(['visa_type', 'arrived_on', 'departure_planned_on', 'arrival_flight', 'departure_flight']);
        });
        Schema::dropIfExists('departments');
    }
};
