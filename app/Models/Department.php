<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 본사 부서 — 회사에 붙는다. 현장에 붙는 «팀»(공종 작업반)과 다른 단위다.
 *
 * 사람은 부서 하나에 속하고, 현장에 배치되면 현장·직종이 따로 정해진다. 그래서
 * «공무부 소속이면서 지금은 W202 현장 배치» 가 한 사람 안에서 함께 성립한다.
 */
class Department extends Model
{
    public const ADMIN = 'ADMIN';

    public const ENGINEERING = 'ENGINEERING';

    public const SAFETY = 'SAFETY';

    public const OPERATIONS = 'OPERATIONS';

    /** 자사 회사가 처음 갖는 네 부서. */
    public const DEFAULTS = [
        self::ADMIN => ['name' => '경영지원부', 'sort' => 10],
        self::ENGINEERING => ['name' => '공무부', 'sort' => 20],
        self::SAFETY => ['name' => '안전부', 'sort' => 30],
        self::OPERATIONS => ['name' => '현장운영부', 'sort' => 40],
    ];

    /**
     * 부서를 고르지 않았을 때 직책에서 따라 나오는 부서.
     * 총괄관리자는 대표 직속이라 비워 둔다.
     */
    public const POSITION_DEFAULTS = [
        'office' => self::ADMIN,
        'engineer' => self::ENGINEERING,
        'safety' => self::SAFETY,
        'worker' => self::OPERATIONS,
        'foreman' => self::OPERATIONS,
        'trade_manager' => self::OPERATIONS,
        'superintendent' => self::OPERATIONS,
    ];

    protected $fillable = ['company_id', 'code', 'name', 'sort', 'head_employee_id', 'status'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function head(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'head_employee_id');
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    /**
     * 자사 회사에 기본 부서가 있게 한다. 협력사·원청에는 만들지 않는다 —
     * 그 회사 사람의 조직은 그 회사가 정한다.
     */
    public static function ensureDefaults(Company $company): void
    {
        if ($company->company_type !== Company::TYPE_OWN) {
            return;
        }
        foreach (self::DEFAULTS as $code => $d) {
            static::query()->firstOrCreate(
                ['company_id' => $company->id, 'code' => $code],
                ['name' => $d['name'], 'sort' => $d['sort'], 'status' => 'active'],
            );
        }
    }

    /** 직책에서 따라 나오는 부서 — 그 회사에 해당 부서가 있을 때만. */
    public static function defaultFor(?int $companyId, ?string $position): ?self
    {
        if (! $companyId) {
            return null;
        }
        $code = $position ? (self::POSITION_DEFAULTS[$position] ?? null) : self::OPERATIONS;

        return $code ? static::query()->where('company_id', $companyId)->where('code', $code)
            ->where('status', 'active')->first() : null;
    }
}
