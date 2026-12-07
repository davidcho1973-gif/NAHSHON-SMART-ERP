<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Employee extends Model
{
    use HasFactory;

    /** 직접고용 — 우리 회사가 시급 지급. 시간 관리가 핵심(퇴근 자동마감 금지). */
    public const TYPE_DIRECT = 'direct';

    /** 간접고용 — 하청업체 직원. 출역 인원이 핵심(퇴근 누락 시 16:00 자동마감). */
    public const TYPE_INDIRECT = 'indirect';

    /** 관리직(현장/시스템 관리자). */
    public const TYPE_STAFF = 'staff';

    /** 원청 담당자 — 출퇴근 대상 아님. */
    public const TYPE_CLIENT = 'client';

    /**
     * 아직 누가 임금을 주는지 모른다 — 현장 QR 로 스스로 등록한 사람의 시작 상태.
     *
     * 예전에는 이 상태를 적을 자리가 없어서 코드가 «자사 직영(시급)» 으로 찍었다.
     * 그래서 협력사 인원까지 우리 급여 대장에 올라 시트가 생기고 «임금률 미설정»
     * 경고가 떴다. 묻지 않은 것을 아는 척한 값이었다.
     *
     * 이 상태에서는 출역 인원만 센다(급여 시트를 만들지 않는다). 인사가 소속 회사를
     * 확인하는 순간 진짜 값이 되고, 그때 이미 일한 날의 급여 시트가 따라 생긴다
     * (EmployeeTimesheetPolicyObserver).
     */
    public const TYPE_UNVERIFIED = 'unverified';

    public const EMPLOYMENT_TYPES = [
        self::TYPE_DIRECT => '직접고용 (시급)',
        self::TYPE_INDIRECT => '간접고용 (협력사)',
        self::TYPE_STAFF => '관리직',
        self::TYPE_CLIENT => '원청',
        self::TYPE_UNVERIFIED => '미확인 (인사 확인 전)',
    ];

    /**
     * 사람이 고를 수 있는 고용형태 — «미확인» 은 시작 상태일 뿐 답이 아니다.
     *
     * 관리자 화면의 선택지에 넣으면 그게 결론으로 저장될 수 있고, 그러면 그 사람은
     * 영원히 급여 대상 밖에 남는다. 보여 주기는 하되 고르게 하지는 않는다.
     *
     * @var array<string, string>
     */
    public const ASSIGNABLE_EMPLOYMENT_TYPES = [
        self::TYPE_DIRECT => '직접고용 (시급)',
        self::TYPE_INDIRECT => '간접고용 (협력사)',
        self::TYPE_STAFF => '관리직',
        self::TYPE_CLIENT => '원청',
    ];

    /** 출퇴근 정책 — 정밀 시간관리(시급/일급 직영). 퇴근 시각이 임금에 직결된다. */
    public const POLICY_HOURLY = 'hourly';

    /** 출퇴근 정책 — 출석 확인만(관리직·월급제). 급여는 정액이라 퇴근 시각은 참고용. */
    public const POLICY_PRESENCE = 'presence';

    /** 출퇴근 정책 — 출역 인원체크만(협력사). 임금은 소속사가 지급한다. */
    public const POLICY_HEADCOUNT = 'headcount';

    /** 출퇴근 정책 — 대상 아님(원청). */
    public const POLICY_NONE = 'none';

    public function employmentTypeLabel(): string
    {
        return self::EMPLOYMENT_TYPES[$this->employment_type] ?? (string) $this->employment_type;
    }

    /** 이 직원과 연결된 가장 최근 등록 기록(추가정보 보안 링크 발급용). */
    public function memberRegistration(): HasOne
    {
        return $this->hasOne(MemberRegistration::class)->latestOfMany();
    }

    /**
     * 이 직원의 출퇴근 관리 정책.
     *
     * 협력사(간접고용)=인원체크만, 관리직 또는 월급제(pay_type=salary)=출석만,
     * 그 외 직영=정밀 시간관리. 급여 프로필이 없는 직영은 시급으로 본다(기본값과 일치).
     */
    public function attendancePolicy(): string
    {
        return match (true) {
            $this->employment_type === self::TYPE_CLIENT => self::POLICY_NONE,
            $this->employment_type === self::TYPE_INDIRECT => self::POLICY_HEADCOUNT,
            // 누가 임금을 주는지 아직 모르는 사람 — 인원만 센다. 이 줄이 없으면 아래
            // default 가 시급으로 받아 버려서, «모른다» 를 적어 둔 의미가 사라진다.
            $this->employment_type === self::TYPE_UNVERIFIED => self::POLICY_HEADCOUNT,
            $this->employment_type === self::TYPE_STAFF => self::POLICY_PRESENCE,
            $this->payrollProfile?->pay_type === 'salary' => self::POLICY_PRESENCE,
            default => self::POLICY_HOURLY,
        };
    }

    /** 시급 계산 대상인가(퇴근 시각이 임금에 직결되는가). */
    public function isHourly(): bool
    {
        return $this->attendancePolicy() === self::POLICY_HOURLY;
    }

    /**
     * 직책 — 현장에서 어떤 자리인가. 공정(role, 무슨 일을 하는가)과 다르다.
     *
     * 코드로 저장한다. 화면은 세 언어로 보여 주지만 저장값이 언어마다 달라지면
     * 급여·집계가 같은 직책을 다른 것으로 읽게 된다.
     */
    public const POSITIONS = [
        'worker' => '작업자',
        'foreman' => '반장',
        'trade_manager' => '공정팀장',
        'engineer' => '기사 · 엔지니어',
        'superintendent' => '현장소장',
        'safety' => '안전관리자',
        'office' => '사무 · 관리',
        'general_manager' => '총괄관리자',
    ];

    /**
     * 급여에서 "관리자" 구분으로 보는 직책.
     *
     * 예전에는 공정 글자에서 'foreman' 같은 낱말을 찾아 짐작했다. 그래서 "Piping"
     * 이라고 적은 반장은 작업자로 계산됐고, 공정 이름에 그 낱말이 우연히 들어가면
     * 반대로 관리자가 됐다. 직책을 따로 받으면 짐작할 일이 없다.
     *
     * @var array<int, string>
     */
    public const SUPERVISORY_POSITIONS = ['foreman', 'trade_manager', 'engineer', 'superintendent', 'safety', 'office', 'general_manager'];

    public function positionLabel(): ?string
    {
        return self::POSITIONS[$this->position] ?? ($this->position ?: null);
    }

    protected $fillable = [
        'company_id',
        'site_id',
        'team_id',
        'employee_number',
        'badge_number',
        'badge_printed_number',
        'first_name',
        'last_name',
        'name',
        'email',
        'phone',
        'badge_company_name',
        'badge_issued_on',
        'badge_photo_path',
        'badge_analysis_model',
        'badge_analyzed_at',
        'badge_analysis_payload',
        'nationality',
        'preferred_language',
        'role',
        'position',
        'start_date',
        'employment_status',
        'employment_type',
        'visa_expires_on',
        'visa_type',
        'arrived_on',
        'departure_planned_on',
        'arrival_flight',
        'departure_flight',
        'department_id',
        'safety_training_expires_on',
        'attendance_app_role',
        'attendance_app_scope',
        'payload',
    ];

    /**
     * 왓츠앱·문자 링크에 쓰는 번호 — 숫자만, 미국 번호면 국가번호 1 을 붙인다.
     *
     * wa.me 는 "+1 480-555-0100" 같은 표기를 못 읽는다. 그렇다고 사람이 보는 칸에
     * 숫자만 저장하게 하면 읽기 나빠진다 — 보이는 것은 그대로 두고 여기서 정리한다.
     */
    public function dialNumber(): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $this->phone) ?: '';

        return match (true) {
            strlen($digits) === 10 => '1'.$digits,          // 미국 지역번호부터 적은 경우
            strlen($digits) >= 11 => $digits,
            default => null,                                 // 너무 짧으면 번호가 아니다
        };
    }

    protected function casts(): array
    {
        return [
            'badge_issued_on' => 'date',
            'badge_analyzed_at' => 'datetime',
            'badge_analysis_payload' => 'array',
            'start_date' => 'date',
            'visa_expires_on' => 'date',
            'arrived_on' => 'date',
            'departure_planned_on' => 'date',
            'safety_training_expires_on' => 'date',
            'payload' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Employee $employee): void {
            $employee->normalizeOptionalTextFields();

            if (blank($employee->employee_number)) {
                $employee->employee_number = self::makeEmployeeNumber();
            } else {
                $employee->employee_number = trim((string) $employee->employee_number);
            }

            if (blank($employee->name)) {
                $fullName = trim(implode(' ', array_filter([
                    $employee->first_name,
                    $employee->last_name,
                ])));

                $employee->name = $fullName !== ''
                    ? $fullName
                    : 'Employee '.$employee->employee_number;
            }

            if (blank($employee->start_date) && filled($employee->badge_issued_on)) {
                $employee->start_date = $employee->badge_issued_on;
            }
        });
    }

    private function normalizeOptionalTextFields(): void
    {
        foreach ([
            'badge_number',
            'badge_printed_number',
            'first_name',
            'last_name',
            'email',
            'badge_company_name',
            'nationality',
            'role',
            'visa_type',
            'arrival_flight',
            'departure_flight',
            'attendance_app_role',
            'attendance_app_scope',
        ] as $field) {
            if (! is_string($this->{$field})) {
                continue;
            }

            $value = trim($this->{$field});
            $this->{$field} = $value === '' ? null : $value;
        }

        if (filled($this->email)) {
            $this->email = Str::lower((string) $this->email);
        }
    }

    private static function makeEmployeeNumber(): string
    {
        do {
            $employeeNumber = 'EMP-'.now()->format('ymd').'-'.Str::upper(Str::random(5));
        } while (self::query()->where('employee_number', $employeeNumber)->exists());

        return $employeeNumber;
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** 본사 부서 — 회사에 붙는다. 현장 작업반(team)과 다른 단위다. */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * 직원에 연결된 로그인 계정(있으면). 직접 등록 시 관리자/작업자 권한이 여기에 부여된다.
     */
    public function user(): HasOne
    {
        return $this->hasOne(User::class);
    }

    public function attendanceLogs(): HasMany
    {
        return $this->hasMany(AttendanceLog::class);
    }

    /** 급여 프로필 — pay_type(시급/연봉/일급)이 출퇴근 정책 판별에도 쓰인다. */
    public function payrollProfile(): HasOne
    {
        return $this->hasOne(EmployeePayrollProfile::class);
    }

    /** 제출된 W-9 — 1099 지급의 전제조건. 없으면 24% backup withholding 대상. */
    public function w9Form(): HasOne
    {
        return $this->hasOne(W9Form::class);
    }

    public function communicationRoomMemberships(): HasMany
    {
        return $this->hasMany(CommunicationRoomMember::class);
    }

    public function communicationMessages(): HasMany
    {
        return $this->hasMany(CommunicationMessage::class, 'sender_employee_id');
    }

    public function badgeQrTokens(): HasMany
    {
        return $this->hasMany(EmployeeBadgeQrToken::class);
    }

    /** 기억해 둔 작업자 휴대폰들 — 게이트 QR 을 스캔하면 본인으로 바로 인식된다. */
    public function devices(): HasMany
    {
        return $this->hasMany(WorkerDevice::class);
    }

    public function dailyWorkAssignments(): HasMany
    {
        return $this->hasMany(DailyWorkAssignment::class);
    }
}
