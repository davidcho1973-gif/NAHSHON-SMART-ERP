<?php

namespace App\Services\Admin;

use App\Models\AuthEvent;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PushSubscription;
use App\Models\Site;
use App\Models\Team;
use App\Models\UnifiedAlert;
use App\Models\User;
use App\Models\WorkerEnrollment;
use App\Services\Attendance\DailyHeadcountService;
use App\Services\Hr\CrewTeamResolver;
use App\Services\Hr\PersonnelAutofill;
use App\Services\Push\WebPushSender;
use App\Support\AccessPolicy;
use App\Support\CurrentCompany;
use App\Support\JobAccess;
use App\Support\TradeCatalog;
use App\Support\WorkerLang;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;

/**
 * 직원 등록 · 수정 — Filament EmployeeResource 를 SPA 로 옮긴 것.
 *
 * 옮기면서 폼 순서를 다시 짰다. 예전 폼은 필드 23개가 구역 없이 한 줄로 늘어서 있었고,
 * 순서가 사번 → NFC → 배지사진 → 배지번호 → 이름 이었다. 사람을 등록하는데 배지부터
 * 물어보니 "등록 폼이 불편하다" 는 말이 나올 수밖에 없었다.
 *
 * 지금은 실제로 묻는 순서대로 다섯 구역이다:
 *   누구인가 → 어디 소속인가 → 출입증 → QR 출퇴근 → 자격 만료
 *
 * 사번은 비워도 된다(모델이 자동 발급). 이름도 성/이름만 넣으면 합쳐진다.
 */
class EmployeeAdminService
{
    /** Update only status; the legacy card must not overwrite the full employee form. */
    public function setStatus(string $uid, string $status): array
    {
        if (! $this->canManage()) {
            return ['success' => false, 'error' => '직원 관리 권한이 없습니다.'];
        }
        $row = Employee::where('employee_number', $uid)->orWhere('badge_number', $uid)->first();
        if (! $row || ! $this->inScope($row)) {
            return ['success' => false, 'error' => '직원을 찾을 수 없거나 접근 권한이 없습니다.'];
        }
        $status = ['파견중' => 'active', '귀국' => 'on_leave', '퇴사' => 'terminated'][$status] ?? $status;
        if (! array_key_exists($status, self::STATUSES)) {
            return ['success' => false, 'error' => '올바른 재직 상태를 선택하세요.'];
        }
        if ($error = $this->protectedPurchaseIdentityChange($row, ['employment_status' => $status])) {
            return ['success' => false, 'error' => $error];
        }
        $row->update(['employment_status' => $status]);

        return ['success' => true, 'messages' => ['재직 상태를 저장했습니다.', '차량·숙소 반납은 실제 반납 확인 후 별도로 처리하세요.']];
    }

    public const VIEW_ROLES = ['super_admin', 'admin', 'hr_manager', 'site_manager', 'payroll', 'safety_manager'];

    public const MANAGE_ROLES = ['super_admin', 'admin', 'hr_manager'];

    /** 지우는 것은 관리자만 — 출퇴근·급여 기록이 이 사람에게 매달려 있다. */
    public const DELETE_ROLES = ['super_admin', 'admin'];

    /** 기존 데이터가 쓰는 다섯 값을 그대로 둔다 — 줄이면 이미 저장된 상태를 못 읽는다. */
    public const STATUSES = [
        'active' => '재직',
        'pending' => '입사 예정',
        'on_leave' => '휴직',
        'inactive' => '비활성',
        'terminated' => '퇴사',
    ];

    public const QR_ROLES = [
        'worker' => '작업자 (본인 출퇴근만)',
        'foreman' => '작업반장 (팀 출퇴근)',
        'safety_manager' => '안전관리자',
        'attendance_admin' => '출퇴근 관리자',
    ];

    public const QR_SCOPES = [
        'self' => '본인만',
        'team' => '소속 팀',
        'site' => '현장 전체',
    ];

    public function canView(?User $actor = null): bool
    {
        $actor ??= auth()->user();
        if (JobAccess::managed($actor) && $actor->access_role !== 'super_admin') {
            return JobAccess::can($actor, 'people', 'view');
        }

        return $actor !== null
            && $actor->account_status === 'active'
            && in_array($actor->access_role, self::VIEW_ROLES, true);
    }

    public function canManage(?User $actor = null): bool
    {
        $actor ??= auth()->user();
        if (JobAccess::managed($actor) && $actor->access_role !== 'super_admin') {
            return JobAccess::can($actor, 'people', 'edit');
        }

        return $actor !== null
            && $actor->account_status === 'active'
            && in_array($actor->access_role, self::MANAGE_ROLES, true);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function list(array $filters = []): array
    {
        if (! $this->canView()) {
            return ['success' => false, 'error' => '직원 정보 조회 권한이 없습니다.'];
        }

        $query = Employee::query()
            ->with(['company:id,name', 'site:id,code', 'team:id,name', 'department:id,name', 'user:id,employee_id,email,access_role,account_status',
                'memberRegistration',
                'w9Form:id,employee_id,tin_last4,certified_at'])
            ->orderBy('name');
        $this->applyScope($query);

        $status = trim((string) ($filters['status'] ?? ''));
        if (array_key_exists($status, self::STATUSES)) {
            $query->where('employment_status', $status);
        }
        if ($siteId = $this->intOrNull($filters['siteId'] ?? null)) {
            $query->where('site_id', $siteId);
        }
        $type = trim((string) ($filters['employmentType'] ?? ''));
        if (array_key_exists($type, Employee::EMPLOYMENT_TYPES)) {
            $query->where('employment_type', $type);
        }

        $today = Carbon::now()->toDateString();
        $soon = Carbon::now()->addDays(30)->toDateString();

        // 알림을 켠 기기 — 한 사람이 폰·태블릿을 함께 쓰면 줄이 여럿이라 세어서 붙인다.
        //
        // 직원 줄마다 세면 인원 수만큼 질의가 나간다(수백 명이면 수백 번). 한 번에
        // 세어 두고 붙인다. 계정이 없는 사람은 애초에 여기 없다 — 구독은 계정에 달린다.
        $pushByUser = PushSubscription::query()
            ->selectRaw('user_id, count(*) as devices, max(last_used_at) as last_used_at')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        $canManage = $this->canManage();
        $employees = $query->get();
        $attendance = collect();
        foreach ($employees->pluck('site_id')->filter()->unique() as $attendanceSiteId) {
            $attendance = $attendance->concat(app(DailyHeadcountService::class)->today((int) $attendanceSiteId)['workers']);
        }
        $attendance = $attendance->keyBy('id');
        $rows = $employees->map(function (Employee $e) use ($today, $soon, $pushByUser, $canManage, $attendance): array {
            // 만료가 지났거나 30일 안에 닥친 것은 목록에서 바로 보여준다. 비자나 안전교육이
            // 끊긴 사람이 현장에 들어가는 것이 실제 사고로 이어진다.
            $expiring = [];
            foreach (['visa_expires_on' => '비자', 'safety_training_expires_on' => '안전교육'] as $f => $label) {
                $d = $e->{$f}?->toDateString();
                if (! $d) {
                    continue;
                }
                if ($d < $today) {
                    $expiring[] = ['label' => $label, 'date' => $d, 'state' => 'expired'];
                } elseif ($d <= $soon) {
                    $expiring[] = ['label' => $label, 'date' => $d, 'state' => 'soon'];
                }
            }

            // 계정이 없는 사람은 구독도 없다 — 알림을 켤 문 자체가 아직 없는 것이다.
            $push = $e->user ? $pushByUser->get($e->user->id) : null;

            return [
                'id' => $e->id,
                'employeeNumber' => $e->employee_number,
                'name' => $e->name,
                'firstName' => $e->first_name,
                'lastName' => $e->last_name,
                'email' => $e->email,
                'phone' => $e->phone,
                'nationality' => $e->nationality,
                'language' => $e->preferred_language,
                'languageLabel' => WorkerLang::OPTIONS[$e->preferred_language] ?? null,
                'companyId' => $e->company_id,
                'company' => $e->company?->name,
                'siteId' => $e->site_id,
                'site' => $e->site?->code ?? (data_get($e->payload, 'registration_scope') === 'global' ? 'Global' : null),
                'siteQrUrl' => $canManage && $e->site_id ? route('gate.qr', $e->site_id) : null,
                'teamId' => $e->team_id,
                'team' => $e->team?->name,
                'departmentId' => $e->department_id,
                'department' => $e->department?->name,
                'todayAttendance' => $attendance->get($e->id),
                'role' => $e->role,
                'roleLabel' => TradeCatalog::label($e->role),
                'startDate' => $e->start_date?->toDateString(),
                'status' => $e->employment_status,
                'statusLabel' => self::STATUSES[$e->employment_status] ?? (string) $e->employment_status,
                'employmentType' => $e->employment_type,
                'employmentTypeLabel' => Employee::EMPLOYMENT_TYPES[$e->employment_type] ?? (string) $e->employment_type,
                'badgeNumber' => $e->badge_number,
                'badgePrintedNumber' => $e->badge_printed_number,
                'badgeCompanyName' => $e->badge_company_name,
                'badgeIssuedOn' => $e->badge_issued_on?->toDateString(),
                'hasBadgePhoto' => filled($e->badge_photo_path),
                'qrRole' => $e->attendance_app_role,
                'qrScope' => $e->attendance_app_scope,
                // 로그인 계정이 있는지 — 없으면 이 사람은 앱에 못 들어온다.
                'hasAccount' => $e->user !== null,
                'canQuickConnect' => $e->employment_status === 'active' && in_array($e->position, [null, '', 'worker'], true),
                // 번호를 정했는지 <b>여부만</b> 내려보낸다 — 값은 관리자도 볼 수 없다.
                // 로그인에 실제로 쓰는 주소. 직원 정보의 이메일과 다를 수 있는데,
                // 다르면 링크를 받은 작업자가 자기 것이 아닌 주소로 로그인하라는
                // 안내를 받게 된다 — 화면이 멀쩡해 보여서 아무도 모른다.
                'loginEmail' => $e->user?->email,
                'accountRole' => $e->user?->access_role,
                'accountStatus' => $e->user?->account_status,
                'visaExpiresOn' => $e->visa_expires_on?->toDateString(),
                'visaType' => $e->visa_type,
                'arrivedOn' => $e->arrived_on?->toDateString(),
                'departurePlannedOn' => $e->departure_planned_on?->toDateString(),
                'arrivalFlight' => $e->arrival_flight,
                'departureFlight' => $e->departure_flight,
                // 서류에서 AI 가 채운 칸과 그 출처 — 화면이 «서류에서 읽음» 을 표시한다.
                'autofilled' => (object) (is_array(data_get($e->payload, 'autofill')) ? data_get($e->payload, 'autofill') : []),
                'safetyExpiresOn' => $e->safety_training_expires_on?->toDateString(),
                'expiring' => $expiring,
                // W-9 제출 여부 — 1099 지급 전제조건. TIN 은 뒤 4자리만 내려간다.
                'w9OnFile' => $e->w9Form !== null,
                'w9TinLast4' => $e->w9Form?->tin_last4,
                'w9CertifiedOn' => $e->w9Form?->certified_at?->toDateString(),
                'hrReviewPending' => (bool) data_get($e->payload, 'self_registered_pending_hr', false),
                // 이름·전화만 받은 현장 등록의 나머지를 작업자 본인이 채우는 만료 링크.
                // 인사관리 권한이 있는 사용자에게만 내려가며, URL 자체도 서명을 검증한다.
                'onboardingRequestUrl' => $canManage && $e->memberRegistration
                    ? URL::temporarySignedRoute('worker-profile.show', now()->addDays(14), [
                        'employee' => $e->id,
                        'registration' => $e->memberRegistration->id,
                    ])
                    : null,
                // 알림을 켰는가 — 출근 독려·퇴근·보고 알림은 이 사람이 자기 폰에서 한 번
                // 허락해야만 닿는다(브라우저 규칙이라 관리자가 대신 켤 수 없다). 켠 사람이
                // 누구인지 안 보이면 «누구를 도와줘야 하는지» 를 알 방법이 없다.
                'pushDevices' => (int) ($push->devices ?? 0),
                'pushLastUsedAt' => $push?->last_used_at ? Carbon::parse($push->last_used_at)->toDateString() : null,
            ];
        })->values()->all();

        return [
            'success' => true,
            'rows' => $rows,
            'canManage' => $canManage,
            // 이 배포에 알림 열쇠가 있는가. 없으면 모두가 «꺼짐» 으로 보이는데, 그건
            // 사람들이 안 켠 게 아니라 서버가 못 보내는 것이다 — 화면이 그 차이를 말해야
            // 소장이 애먼 사람을 쫓아다니지 않는다.
            'pushReady' => app(WebPushSender::class)->available(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function options(): array
    {
        if (! $this->canView()) {
            return ['success' => false, 'error' => '직원 정보 조회 권한이 없습니다.'];
        }

        $pairs = fn (array $map): array => array_map(
            fn ($k, $v): array => ['value' => (string) $k, 'label' => $v],
            array_keys($map),
            array_values($map),
        );

        return [
            'success' => true,
            'statuses' => $pairs(self::STATUSES),
            'defaultCompanyId' => CurrentCompany::id(),
            'employmentTypes' => $pairs(Employee::EMPLOYMENT_TYPES),
            'qrRoles' => $pairs(self::QR_ROLES),
            'qrScopes' => $pairs(self::QR_SCOPES),
            'languages' => $pairs(WorkerLang::OPTIONS),
            // 회사마다 «자사/협력사» 를 함께 내려보낸다 — 확인 줄이 회사를 고르는 순간
            // 고용형태를 보여 주고, 자사일 때만 시급 칸을 띄우기 위해서다.
            'companies' => Company::query()->orderBy('name')->get(['id', 'name', 'company_type'])
                ->map(fn (Company $c): array => [
                    'value' => (string) $c->id,
                    'label' => $c->name,
                    'employmentType' => $c->employmentType(),
                    'typeLabel' => $c->companyTypeLabel(),
                ])->all(),
            // 직종은 고르는 값이다. 자유 입력만 두면 'Piping' 과 'piping' 이 다른 공정이 되어
            // 공종별 인원·작업반·일일보고가 갈린다. 기존 표기는 목록 뒤에 남긴다.
            'trades' => TradeCatalog::options(),
            'departments' => Department::query()->where('status', 'active')->orderBy('company_id')->orderBy('sort')
                ->get(['id', 'company_id', 'name', 'code'])
                ->map(fn (Department $d): array => ['value' => (string) $d->id, 'label' => $d->name,
                    'companyId' => $d->company_id, 'code' => $d->code])->all(),
            'sites' => Site::query()->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn (Site $s): array => ['value' => (string) $s->id, 'label' => $s->code.' — '.$s->name])->all(),
            'teams' => Team::query()->orderBy('name')->get(['id', 'name', 'company_id', 'site_id', 'status'])
                ->map(fn (Team $t): array => ['value' => (string) $t->id, 'label' => $t->name,
                    'companyId' => $t->company_id, 'siteId' => $t->site_id, 'status' => $t->status])->all(),
            // 계정 부여 폼에서 쓴다. 줄 수 있는 역할은 부여하는 사람의 등급에 달렸다.
            'accountRoles' => $pairs(array_intersect_key(
                User::ROLE_LABELS_KO,
                app(UserAccessService::class)->assignableRoles(),
            )),
            'accountScopes' => $pairs(User::SCOPE_OPTIONS),
            'canGrantAccount' => app(UserAccessService::class)->canManage(),
            // 남의 작업자 화면에는 그 사람의 시급과 급여가 그대로 나온다. 그래서 급여를
            // 이미 볼 수 있는 역할에만 연다(같은 상수를 쓴다 — 따로 적으면 어긋난다).
            'canViewAsWorker' => in_array(auth()->user()?->access_role, PayProfileService::VIEW_ROLES, true),
        ];
    }

    /**
     * 직원에게 로그인 계정을 만들어 준다.
     *
     * 이름과 이메일은 이미 직원 정보에 있다 — 계정 화면에서 다시 치게 하면 오타가 나고,
     * 오타가 나면 그 사람은 자기 계정으로 못 들어온다. 그래서 여기서 직원 정보를 그대로
     * 넘긴다. 역할 검증·중복 검사·마지막 슈퍼관리자 보호는 계정 서비스가 그대로 한다 —
     * 규칙을 두 군데 두면 언젠가 어긋난다.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    /**
     * 현장 QR 로 들어온 사람을 «확인» 한다 — 사람이 정할 것은 셋뿐이다.
     *
     * 예전에는 한 명이 등록될 때마다 여덟 가지를 세 화면에서 했다: 회사 고치기,
     * 고용형태 고치기, 공정 고치기, 팀 배정, 계정 만들기, 추가정보 링크 보내기,
     * 임금률 넣기, 그리고 20칸짜리 폼을 열어 저장해야 «확인 필요» 딱지가 사라졌다.
     *
     * 그중 사람만 아는 것은 <b>소속 회사 · 팀 · (자사일 때) 시급</b> 셋이다. 나머지는
     * 이미 정해져 있거나(계정은 등록이 만든다) 고른 회사에서 따라 나온다(고용형태).
     *
     * 직원 표에 쓰는 곳은 늘리지 않는다 — 기존 save() 에 넘긴다. 검증·권한·«확인 필요»
     * 해제가 모두 거기 한 곳에 있고, 규칙이 두 벌이 되는 순간 한쪽만 고쳐진다.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function confirmSelfRegistration(int $employeeId, array $input): array
    {
        if (! $this->canManage()) {
            return ['success' => false, 'error' => '직원 등록 권한이 없습니다.'];
        }

        $employee = Employee::find($employeeId);
        if (! $employee) {
            return ['success' => false, 'error' => '직원을 찾을 수 없습니다.'];
        }
        if (! $this->inScope($employee)) {
            return ['success' => false, 'error' => '다른 현장의 직원은 수정할 수 없습니다.'];
        }

        $company = Company::find($this->intOrNull($input['companyId'] ?? null));
        if (! $company) {
            return ['success' => false, 'errors' => ['companyId' => '이 사람의 소속 회사를 골라 주세요.']];
        }

        // 고용형태는 회사에서 따라 나온다 — 사람이 두 번 답하지 않는다.
        // 회사가 아직 «미지정» 이면 여기서 멈춘다. 그 답이 급여 방식을 정하는데,
        // 회사 분류를 안 한 채로 확인하면 «미확인» 이 그대로 결론이 되어 버린다.
        $type = $company->employmentType();
        if ($type === null) {
            return ['success' => false, 'errors' => [
                'companyId' => $company->name.' 이(가) 자사인지 협력사인지 먼저 정해 주세요. (회사·팀 등록 → 회사 구분)',
            ]];
        }

        $result = $this->save([
            'id' => $employee->id,
            'name' => $employee->name,
            'firstName' => $employee->first_name,
            'lastName' => $employee->last_name,
            'email' => $employee->email,
            'phone' => $employee->phone,
            'nationality' => $employee->nationality,
            'language' => $employee->preferred_language,
            'companyId' => $company->id,
            'employmentType' => $type,
            'siteId' => $employee->site_id,
            // 팀을 넘기지 않으면 현장·회사·직종에서 작업반이 따라 나온다.
            ...(array_key_exists('teamId', $input) ? ['teamId' => $this->intOrNull($input['teamId'])] : []),
            ...(array_key_exists('departmentId', $input) ? ['departmentId' => $this->intOrNull($input['departmentId'])] : []),
            'role' => trim((string) ($input['role'] ?? $employee->role ?? '')),
            'startDate' => $employee->start_date?->toDateString(),
            'status' => $employee->employment_status,
            'employeeNumber' => $employee->employee_number,
            'badgeNumber' => $employee->badge_number,
            'badgePrintedNumber' => $employee->badge_printed_number,
            'badgeCompanyName' => $employee->badge_company_name,
            'badgeIssuedOn' => $employee->badge_issued_on?->toDateString(),
            'qrRole' => $employee->attendance_app_role ?: 'worker',
            'qrScope' => $employee->attendance_app_scope ?: 'self',
            'visaExpiresOn' => $employee->visa_expires_on?->toDateString(),
            'safetyExpiresOn' => $employee->safety_training_expires_on?->toDateString(),
        ]);

        if (($result['success'] ?? false) !== true) {
            return $result;
        }

        // 시급은 자사 직영일 때만 묻는다 — 협력사 인원의 임금은 그 회사가 준다.
        //
        // 임금은 인사 권한이 아니라 급여 권한이다(AccessPolicy 의 «돈 규칙은 한 곳»).
        // 인사담당자가 확인할 때는 시급 칸이 저장되지 않는데, 그렇다고 확인 자체를
        // 막지는 않는다 — 사람은 이미 현장에서 일하고 있고, 확인이 늦어지면 그 사람의
        // 출퇴근이 급여에서 계속 빠진다. 대신 «임금률 미설정» 알림이 급여 담당을 부른다.
        $rate = $input['baseRate'] ?? null;
        $rateSaved = false;
        $payroll = app(PayProfileService::class);
        if ($type === Employee::TYPE_DIRECT && $rate !== null && $rate !== '' && $payroll->canManage()) {
            $profile = $employee->fresh()->payrollProfile;
            $saved = $payroll->save([
                'id' => $profile?->id ?? 0,
                'employee_id' => $employee->id,
                'base_rate' => $rate,
                'pay_type' => $profile?->pay_type ?: 'hourly',
            ]);
            if (($saved['success'] ?? false) !== true) {
                return ['success' => false, 'errors' => ['baseRate' => $saved['error'] ?? '임금률을 저장하지 못했습니다.']];
            }
            $rateSaved = true;
        }

        // 확인했으니 «확인 필요» 알림도 닫는다. 지금까지는 닫는 곳이 없어서
        // 처리된 사람의 알림이 목록에 계속 남았고, 그러면 남은 알림을 아무도 안 본다.
        UnifiedAlert::query()
            ->where('fingerprint', 'worker-self-registration-review:'.$employee->id)
            ->update(['status' => 'completed', 'resolved_at' => now()]);

        return [
            'success' => true,
            'id' => $employee->id,
            'employmentType' => $type,
            'rateSaved' => $rateSaved,
            // 시급을 못 넣은 채로 확인이 끝났으면 화면이 그 사실을 말해 줘야 한다.
            'notice' => $type === Employee::TYPE_DIRECT && ! $rateSaved
                ? '확인했습니다. 시급은 급여 권한이 있는 사람이 임금 프로필에서 정합니다 — 급여 담당에게 알림이 올라갔습니다.'
                : null,
        ];
    }

    public function grantAccount(int $employeeId, array $input): array
    {
        if (! $this->canManage()) {
            return ['success' => false, 'error' => '직원 관리 권한이 없습니다.'];
        }

        $employee = Employee::find($employeeId);
        if (! $employee) {
            return ['success' => false, 'error' => '직원을 찾을 수 없습니다.'];
        }
        if (! $this->inScope($employee)) {
            return ['success' => false, 'error' => '다른 현장의 직원에게는 계정을 만들 수 없습니다.'];
        }
        if ($employee->user) {
            return ['success' => false, 'error' => '이 직원은 이미 로그인 계정이 있습니다. 계정 · 권한 관리에서 수정해 주세요.'];
        }

        $email = mb_strtolower(trim((string) ($input['email'] ?? $employee->email ?? '')));
        if ($email === '' && ! in_array($input['role'] ?? 'worker', ['worker', 'foreman'], true)) {
            return ['success' => false, 'errors' => ['email' => '로그인에 사용할 이메일을 입력하세요. Gmail이 아니어도 됩니다.']];
        }

        $scope = (string) ($input['scope'] ?? 'self');

        return app(UserAccessService::class)->save([
            'name' => $employee->name,
            'email' => $email,
            'role' => (string) ($input['role'] ?? 'worker'),
            'scope' => $scope,
            'status' => 'active',
            'employeeId' => $employee->id,
            // 범위 대상은 직원 정보에서 그대로 가져온다 — 같은 것을 또 고르게 하지 않는다.
            'companyId' => $employee->company_id,
            'siteId' => $employee->site_id,
            'teamId' => $employee->team_id,
            'notes' => $input['notes'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function save(array $input): array
    {
        if (! $this->canManage()) {
            return ['success' => false, 'error' => '직원 등록 권한이 없습니다.'];
        }

        $id = (int) ($input['id'] ?? 0);
        $row = $id > 0 ? Employee::find($id) : null;
        if ($id > 0 && ! $row) {
            return ['success' => false, 'error' => '직원을 찾을 수 없습니다.'];
        }
        if ($row && ! $this->inScope($row)) {
            return ['success' => false, 'error' => '다른 현장의 직원은 수정할 수 없습니다.'];
        }

        $name = trim((string) ($input['name'] ?? ''));
        $first = trim((string) ($input['firstName'] ?? ''));
        $last = trim((string) ($input['lastName'] ?? ''));
        $email = mb_strtolower(trim((string) ($input['email'] ?? '')));
        $number = trim((string) ($input['employeeNumber'] ?? ''));
        $badge = trim((string) ($input['badgeNumber'] ?? ''));

        $errors = [];

        // 이름은 전체 이름이든 성/이름이든 하나는 있어야 한다. 셋 다 비면 모델이
        // "Employee E-0001" 같은 이름을 만들어 버려서 나중에 누군지 알 수 없다.
        if ($name === '' && $first === '' && $last === '') {
            $errors['name'] = '이름을 입력하세요. 성·이름만 넣어도 됩니다.';
        }

        if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = '이메일 형식이 올바르지 않습니다.';
        }

        $companyId = $this->intOrNull($input['companyId'] ?? null);
        if (! $companyId) {
            $errors['companyId'] = '소속 회사를 선택하세요.';
        }

        $type = (string) ($input['employmentType'] ?? Employee::TYPE_DIRECT);
        if (! array_key_exists($type, Employee::EMPLOYMENT_TYPES)) {
            $errors['employmentType'] = '고용 형태를 선택하세요.';
        }

        $status = (string) ($input['status'] ?? 'active');
        if (! array_key_exists($status, self::STATUSES)) {
            $errors['status'] = '재직 상태를 선택하세요.';
        }

        // 사번과 NFC 는 사람을 특정하는 열쇠다. 겹치면 다른 사람의 출퇴근이 찍힌다.
        if ($number !== '' && Employee::query()->where('employee_number', $number)
            ->when($row, fn ($q) => $q->whereKeyNot($row->id))->exists()) {
            $errors['employeeNumber'] = '이미 쓰이는 사번입니다.';
        }
        if ($badge !== '' && Employee::query()->where('badge_number', $badge)
            ->when($row, fn ($q) => $q->whereKeyNot($row->id))->exists()) {
            $errors['badgeNumber'] = '이미 쓰이는 NFC ID 입니다. 다른 사람의 출퇴근이 찍힐 수 있습니다.';
        }

        $qrRole = (string) ($input['qrRole'] ?? 'worker');
        $qrScope = (string) ($input['qrScope'] ?? 'self');
        if (! array_key_exists($qrRole, self::QR_ROLES)) {
            $qrRole = 'worker';
        }
        if (! array_key_exists($qrScope, self::QR_SCOPES)) {
            $qrScope = 'self';
        }
        // 본인 출퇴근만 찍는 작업자에게 현장 전체 범위를 주면 남의 출퇴근을 대신 찍을 수 있다.
        if ($qrRole === 'worker' && $qrScope !== 'self') {
            $errors['qrScope'] = '작업자 역할은 본인만 찍을 수 있습니다. 팀·현장을 찍으려면 역할을 올리세요.';
        }

        $siteId = $this->intOrNull($input['siteId'] ?? null);
        $trade = trim((string) ($input['role'] ?? '')) ?: null;

        // 작업반(팀)은 사람이 고르지 않는다 — 현장·회사·직종에서 따라 나온다(CrewTeamResolver).
        // 팀을 직접 넘기는 호출(회사·팀 등록 화면, 예전 API)은 그 값을 그대로 존중한다.
        $explicitTeam = array_key_exists('teamId', $input);
        $newCrewNeeded = false;
        if ($explicitTeam) {
            $teamId = $this->intOrNull($input['teamId']);
        } elseif ($row && $row->company_id == $companyId && $row->site_id == $siteId && (string) $row->role === (string) $trade
            && ($row->team_id || ! $trade)) {
            // 소속이 그대로면 지금 팀을 지킨다(반장이 손으로 옮긴 팀일 수 있다).
            $teamId = $row->team_id;
        } else {
            $crew = $companyId && $siteId && $trade
                ? Team::query()->where('company_id', $companyId)->where('site_id', $siteId)
                    ->where('trade_type', $trade)->where('status', 'active')->orderBy('id')->first()
                : null;
            $teamId = $crew?->id;
            $newCrewNeeded = ! $crew && $companyId && $siteId && $trade;
        }
        $sameAssignment = $row && $row->company_id == $companyId && $row->site_id == $siteId && $row->team_id == $teamId && ! $newCrewNeeded;
        if ($explicitTeam && $teamId && ! $sameAssignment) {
            $team = Team::find($teamId);
            if (! $team || $team->company_id != $companyId || $team->site_id != $siteId || $team->status !== 'active') {
                $errors['teamId'] = '소속 회사·현장에 맞는 활성 팀을 선택하세요.';
            }
        }
        if ($row && ! $sameAssignment) {
            if (Team::where('foreman_employee_id', $row->id)->exists()) {
                $errors['teamId'] = '회사·팀 등록에서 담당 반장 지정부터 변경하세요.';
            }
            if ($row->user?->access_scope === 'team' && (int) $row->user->allowed_team_id !== (int) $teamId) {
                $errors['teamId'] = '계정·권한 관리에서 팀 접근 범위를 먼저 확인하세요.';
            }
        }
        if (! $this->siteAllowed($siteId)) {
            $errors['siteId'] = '담당하지 않는 현장에는 배정할 수 없습니다.';
        }

        // 부서 — 고르지 않았으면 새 직원은 직책에서 따라 나온다(사무→경영지원, 기사→공무 …).
        $departmentId = $row?->department_id;
        if (array_key_exists('departmentId', $input) || ! $row) {
            $departmentId = $this->intOrNull($input['departmentId'] ?? null);
            if ($departmentId) {
                $department = Department::find($departmentId);
                if (! $department || (int) $department->company_id !== (int) $companyId) {
                    $errors['departmentId'] = '소속 회사의 부서를 선택하세요.';
                }
            } elseif (! $row) {
                $departmentId = Department::defaultFor($companyId, null)?->id;
            }
        }

        foreach (['startDate' => 'start_date', 'badgeIssuedOn' => 'badge_issued_on',
            'visaExpiresOn' => 'visa_expires_on', 'safetyExpiresOn' => 'safety_training_expires_on',
            'arrivedOn' => 'arrived_on', 'departurePlannedOn' => 'departure_planned_on'] as $in => $col) {
            $v = trim((string) ($input[$in] ?? ''));
            if ($v !== '') {
                try {
                    Carbon::parse($v);
                } catch (\Throwable) {
                    $errors[$in] = '날짜 형식이 올바르지 않습니다.';
                }
            }
        }

        if ($errors !== []) {
            return ['success' => false, 'errors' => $errors];
        }

        $date = fn (string $k): ?string => trim((string) ($input[$k] ?? '')) !== ''
            ? Carbon::parse($input[$k])->toDateString() : null;

        $data = [
            'name' => $name ?: trim($first.' '.$last),
            'first_name' => $first ?: null,
            'last_name' => $last ?: null,
            'email' => $email ?: null,
            // 앱 링크를 문자·왓츠앱으로 바로 보낼 때 쓴다. 여기 없으면 반장이 매번
            // 받는 사람을 손으로 고른다 — 등록 폼이 이미 받은 값을 또 묻는 셈이다.
            'phone' => trim((string) ($input['phone'] ?? '')) ?: null,
            'nationality' => trim((string) ($input['nationality'] ?? '')) ?: null,
            'preferred_language' => WorkerLang::resolve($input['language'] ?? null),
            'company_id' => $companyId,
            'site_id' => $siteId,
            'department_id' => $departmentId,
            'team_id' => $teamId,
            'role' => $trade,
            'employment_type' => $type,
            'employment_status' => $status,
            'start_date' => $date('startDate'),
            'employee_number' => $number ?: ($row?->employee_number),
            'badge_number' => $badge ?: null,
            'badge_printed_number' => trim((string) ($input['badgePrintedNumber'] ?? '')) ?: null,
            'badge_company_name' => trim((string) ($input['badgeCompanyName'] ?? '')) ?: null,
            'badge_issued_on' => $date('badgeIssuedOn'),
            'attendance_app_role' => $qrRole,
            'attendance_app_scope' => $qrScope,
            'visa_expires_on' => $date('visaExpiresOn'),
            'safety_training_expires_on' => $date('safetyExpiresOn'),
        ];

        // 입출국·비자 종류 — 화면이 보낸 칸만 바꾼다. 이 칸을 모르는 호출(예: QR 등록 확인)이
        // 서류에서 채워 둔 값을 빈 값으로 지우면 안 된다.
        foreach (['visaType' => 'visa_type', 'arrivalFlight' => 'arrival_flight', 'departureFlight' => 'departure_flight'] as $in => $col) {
            if (array_key_exists($in, $input)) {
                $data[$col] = mb_substr(trim((string) $input[$in]), 0, 60) ?: null;
            }
        }
        foreach (['arrivedOn' => 'arrived_on', 'departurePlannedOn' => 'departure_planned_on'] as $in => $col) {
            if (array_key_exists($in, $input)) {
                $data[$col] = $date($in);
            }
        }

        // 여기까지 왔으면 검증이 끝났다 — 이제야 새 작업반을 만든다(검증 실패로 빈 팀이 남지 않게).
        if ($newCrewNeeded) {
            $data['team_id'] = app(CrewTeamResolver::class)->resolve($companyId, $siteId, $trade)?->id;
        }
        $autofill = app(PersonnelAutofill::class);
        $prefilled = array_values(array_filter((array) ($input['prefilledFromDocuments'] ?? []), 'is_string'));
        $prefillSources = array_values(array_filter((array) ($input['prefillSourceDocumentIds'] ?? []), 'is_numeric'));

        if ($row && data_get($row->payload, 'self_registered_pending_hr', false)) {
            $data['payload'] = array_merge($row->payload ?? [], [
                'self_registered_pending_hr' => false,
                'hr_reviewed_at' => now()->toISOString(),
                'hr_reviewed_by_id' => auth()->id(),
            ]);
        }

        if ($row) {
            if ($error = $this->protectedPurchaseIdentityChange($row, $data, $input)) {
                return ['success' => false, 'error' => $error];
            }

            $before = $autofill->snapshot($row);
            $row->update($data);
            // 사람이 고친 칸은 이제 사람 값이다 — AI 가 다음 서류로 덮지 않는다.
            $autofill->forgetChangedByHuman($row, $before);
            $autofill->markPrefilled($row, $prefilled, $prefillSources);
            $autofill->apply($row);

            $account = $this->syncAccountEmail($row, $email, $input);
            if (isset($account['errors'])) {
                return ['success' => false, 'errors' => $account['errors']];
            }

            return ['success' => true, 'id' => $row->id] + $account;
        }

        $created = Employee::create($data);
        // 화면이 서류 값으로 미리 채운 칸은 출처를 남기고, 아직 빈칸은 서류에서 마저 채운다.
        $autofill->markPrefilled($created, $prefilled, $prefillSources);
        $autofill->apply($created);

        // 사번은 모델이 자동 발급하므로 새로 만든 뒤에야 알 수 있다 — 화면에 알려준다.
        return ['success' => true, 'id' => $created->id, 'employeeNumber' => $created->employee_number];
    }

    /**
     * 직원 등록 화면에서 이름을 치면 — 서류(여권·비자·I-94·항공권)에서 읽어 둔 값을 돌려준다.
     *
     * 화면은 빈칸만 채우고, 사람이 이미 친 값은 건드리지 않는다.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function lookupPersonnelFacts(array $input): array
    {
        if (! $this->canManage()) {
            return ['success' => false, 'error' => '직원 등록 권한이 없습니다.'];
        }
        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 2 && blank($input['firstName'] ?? null)) {
            return ['success' => true, 'found' => false, 'values' => [], 'sources' => []];
        }

        return ['success' => true] + app(PersonnelAutofill::class)->lookup(
            $name,
            $this->intOrNull($input['companyId'] ?? null),
            trim((string) ($input['firstName'] ?? '')) ?: null,
            trim((string) ($input['lastName'] ?? '')) ?: null,
        );
    }

    /**
     * 직원 이메일과 로그인 계정 이메일을 맞춘다.
     *
     * 두 칸이 따로 있다. 직원 정보의 이메일은 연락처고, 로그인 계정의 이메일은 구글
     * 로그인에 쓰는 신원이다. 그런데 화면에서는 "이메일" 한 칸만 보이니, 그것을 고치면
     * 로그인도 따라간다고 믿게 된다.
     *
     * 실제로 어긋난 적이 있다 — 직원 이메일을 고쳤는데 보내기 화면은 옛 계정을 계속
     * 보여 줬고, 그 링크를 받은 작업자는 자기 것이 아닌 주소로 로그인하라는 안내를
     * 받았다. 화면은 어느 쪽도 틀려 보이지 않았다.
     *
     * 다만 <b>조용히 바꾸지는 않는다.</b> 로그인 주소를 바꾸는 것은 "이 사람이 누구인가"
     * 를 바꾸는 일이라, 잘못 바꾸면 그 사람은 앱에 못 들어온다. 화면이 물어보고,
     * 사람이 예라고 한 경우에만(syncAccountEmail) 옮긴다.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function syncAccountEmail(Employee $employee, string $email, array $input): array
    {
        $account = $employee->user()->first();
        if (! $account) {
            return [];
        }

        // 화면에 지금 무엇이 어긋나 있는지 늘 알려 준다 — 이번에 안 바꾸더라도.
        $mismatch = $email !== '' && mb_strtolower((string) $account->email) !== $email
            ? ['loginEmail' => $account->email, 'emailMismatch' => true]
            : ['loginEmail' => $account->email];

        if (! filter_var($input['syncAccountEmail'] ?? false, FILTER_VALIDATE_BOOL)) {
            return $mismatch;
        }

        if ($email === '' || mb_strtolower((string) $account->email) === $email) {
            return $mismatch;
        }

        if (User::query()->where('email', $email)->whereKeyNot($account->id)->exists()) {
            return ['errors' => ['email' => '이 이메일을 쓰는 로그인 계정이 이미 있습니다.']];
        }

        $account->forceFill(['email' => $email])->save();

        return ['loginEmail' => $email, 'accountEmailChanged' => true];
    }

    /** Employee fields also supply account identity and fallback purchase scope. */
    private function protectedPurchaseIdentityChange(Employee $employee, array $data, array $input = [], bool $deleting = false): ?string
    {
        $account = $employee->user()->first();
        if (! $account || ! ($account->purchase_request_enabled || $account->purchase_buy_enabled || $account->access_role === 'super_admin' || JobAccess::managed($account))
            || app(UserAccessService::class)->canManagePurchasingGrants()) {
            return null;
        }

        $message = JobAccess::managed($account)
            ? '직책·업무 권한이 있는 계정의 로그인 정보·소속·접근 범위 변경, 재활성화 또는 삭제는 수퍼관리자만 처리할 수 있습니다.'
            : '구매 권한이 있는 계정의 본인 정보·소속·접근 범위 변경, 재활성화 또는 삭제는 수퍼관리자만 처리할 수 있습니다.';
        if ($deleting) {
            return $message;
        }

        foreach (['name', 'first_name', 'last_name', 'email', 'phone', 'employee_number', 'badge_number',
            'company_id', 'site_id', 'team_id', 'attendance_app_role', 'attendance_app_scope'] as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            $default = match ($field) {
                'attendance_app_role' => 'worker',
                'attendance_app_scope' => 'self',
                default => '',
            };
            if ((string) ($data[$field] ?? $default) !== (string) ($employee->{$field} ?? $default)) {
                return $message;
            }
        }

        if (($data['employment_status'] ?? null) === 'active' && $employee->employment_status !== 'active') {
            return $message;
        }

        // A pre-existing contact/login mismatch must not bypass the employee-field comparison.
        $email = mb_strtolower(trim((string) ($data['email'] ?? '')));
        if (filter_var($input['syncAccountEmail'] ?? false, FILTER_VALIDATE_BOOL)
            && $email !== '' && $email !== mb_strtolower((string) $account->email)) {
            return $message;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(int $id): array
    {
        if (JobAccess::managed(auth()->user()) && ! JobAccess::can(auth()->user(), 'people', 'delete')) {
            return ['success' => false, 'error' => '삭제 권한이 없습니다.'];
        }
        $actor = auth()->user();
        if (! $actor || $actor->account_status !== 'active' || ! in_array($actor->access_role, self::DELETE_ROLES, true)) {
            return ['success' => false, 'error' => '직원 삭제 권한이 없습니다. 퇴사자는 상태를 "퇴사" 로 두세요.'];
        }

        $row = Employee::find($id);
        if (! $row) {
            return ['success' => false, 'error' => '직원을 찾을 수 없습니다.'];
        }

        if ($error = $this->protectedPurchaseIdentityChange($row, [], deleting: true)) {
            return ['success' => false, 'error' => $error];
        }

        $isSuper = $actor->access_role === 'super_admin';

        if (WorkerEnrollment::where('employee_id', $row->id)->exists()) {
            return ['success' => false, 'error' => '앱 가입 승인 이력이 있는 직원입니다. 삭제 대신 재직 상태를 퇴사로 변경하세요.'];
        }

        // 급여명세가 나간 사람은 <b>누구도</b> 지우지 않는다 — 최고관리자도 마찬가지다.
        // 지급 기록은 세무·노동 기록이라 회사가 몇 년을 보관해야 하는 종류이고,
        // 직원 행이 사라지면 명세도 함께 지워진다(payslips 가 cascade 다).
        $payslips = Schema::hasTable('payslips')
            ? DB::table('payslips')->where('employee_id', $row->id)->count()
            : 0;
        if ($payslips > 0) {
            return ['success' => false, 'error' => "급여명세가 {$payslips}건 발행된 직원입니다. 지급 기록은 보관해야 하므로 삭제할 수 없습니다 — 상태를 \"퇴사\" 로 두세요."];
        }

        // 출퇴근 기록이 남아 있으면 보통은 지우지 않는다 — 그 사람의 근무 사실과
        // 급여 근거가 함께 사라지기 때문이다. 다만 잘못 등록한 사람을 치우는 일은
        // 실제로 필요하므로, 그 판단은 최고관리자에게만 맡긴다.
        $logs = $row->attendanceLogs()->count();
        if ($logs > 0 && ! $isSuper) {
            return ['success' => false, 'error' => "출퇴근 기록이 {$logs}건 있습니다. 삭제 대신 상태를 \"퇴사\" 로 두세요. (최고관리자만 삭제할 수 있습니다)"];
        }

        $name = (string) $row->name;
        $row->delete();

        // 지웠다는 사실을 남긴다 — 기록이 사라진 뒤에 "왜 없어졌나" 를 물을 때
        // 답할 수 있어야 한다.
        if ($logs > 0) {
            AuthEvent::record(
                'employee_deleted',
                actor: $actor,
                method: 'admin',
                request: request(),
                note: "{$name}(#{$id}) 삭제 — 출퇴근 {$logs}건 함께 삭제됨",
            );
        }

        return ['success' => true, 'removedLogs' => $logs];
    }

    private function applyScope($query): void
    {
        $user = auth()->user();
        if (! $user) {
            $query->whereRaw('1 = 0');

            return;
        }
        // 협력사 관리자는 자기 회사 사람만 — 범위 설정보다 역할이 우선한다.
        if (AccessPolicy::lockedCompanyId($user) !== null) {
            AccessPolicy::applyCompanyLock($query, $user);

            return;
        }

        if (AccessPolicy::canManageMoney($user)
            || $user->access_scope === 'all_sites') {
            return;
        }
        if ($user->access_scope === 'site' && $user->allowed_site_id) {
            $query->where('site_id', $user->allowed_site_id);

            return;
        }
        if ($user->access_scope === 'company' && $user->allowed_company_id) {
            $query->where('company_id', $user->allowed_company_id);

            return;
        }
        $query->whereRaw('1 = 0');
    }

    private function inScope(Employee $row): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }
        if (in_array($user->access_role, ['super_admin', 'admin', 'hr_manager'], true)
            || $user->access_scope === 'all_sites') {
            return true;
        }
        if ($user->access_scope === 'site' && $user->allowed_site_id) {
            return (int) $row->site_id === (int) $user->allowed_site_id;
        }
        if ($user->access_scope === 'company' && $user->allowed_company_id) {
            return (int) $row->company_id === (int) $user->allowed_company_id;
        }

        return false;
    }

    /** 현장 범위 계정이 남의 현장으로 배정하는 것을 막는다. */
    private function siteAllowed(?int $siteId): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }
        if (in_array($user->access_role, ['super_admin', 'admin', 'hr_manager'], true)
            || $user->access_scope === 'all_sites') {
            return true;
        }
        if ($user->access_scope === 'site' && $user->allowed_site_id) {
            return $siteId === null || (int) $siteId === (int) $user->allowed_site_id;
        }

        return true;
    }

    private function intOrNull(mixed $v): ?int
    {
        $v = is_string($v) ? trim($v) : $v;

        return ($v === null || $v === '' || $v === '0') ? null : (int) $v;
    }
}
