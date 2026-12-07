<?php

namespace App\Services\Hr;

use App\Models\Company;
use App\Models\Site;
use App\Models\Team;
use Illuminate\Support\Str;

/**
 * 현장 + 회사 + 직종 → 작업반(팀).
 *
 * 직원 등록 화면에서 «팀» 을 고르게 하지 않는다. 작업반은 사람이 따로 정할 것이 아니라
 * 그 사람이 어느 현장에서 어떤 직종으로 일하느냐에서 따라 나오기 때문이다. 팀을 따로
 * 고르게 하면 «배관 직종인데 덕트팀» 같은 어긋남이 생기고, 그게 출퇴근·일일보고·
 * 공종 권한(JobAccess 의 trade 범위)까지 갈라 놓는다.
 *
 * 그 현장·회사에 같은 직종의 활성 팀이 이미 있으면(회사·팀 등록 화면에서 반장까지
 * 정해 둔 팀) 그 팀을 쓰고, 없으면 만든다. 출퇴근·급여·장비는 지금처럼 팀을 그대로
 * 읽는다 — 팀은 없어진 것이 아니라 화면에서 사람이 고를 필요가 없어진 것이다.
 */
final class CrewTeamResolver
{
    public function resolve(?int $companyId, ?int $siteId, ?string $trade): ?Team
    {
        $trade = trim((string) $trade);
        if (! $companyId || ! $siteId || $trade === '') {
            return null;
        }

        $existing = Team::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)->where('site_id', $siteId)
            ->where('trade_type', $trade)->where('status', 'active')
            ->orderBy('id')->first();
        if ($existing) {
            return $existing;
        }

        $site = Site::query()->withoutGlobalScopes()->find($siteId);
        $company = Company::query()->withoutGlobalScopes()->find($companyId);
        if (! $site || ! $company) {
            return null;
        }

        return Team::query()->withoutGlobalScopes()->create([
            'site_id' => $site->id,
            'company_id' => $company->id,
            'code' => $this->code($site, $company, $trade),
            'name' => $trade.($company->company_type === Company::TYPE_OWN ? '' : ' · '.$company->name),
            'contract_company_name' => $company->name,
            'trade_type' => $trade,
            'status' => 'active',
            'payload' => ['auto_created' => 'crew_from_trade'],
        ]);
    }

    /** 팀 코드는 전역 고유(회사·팀 등록 화면의 규칙)이고 영문 대문자·숫자·-_ 만 쓴다. */
    private function code(Site $site, Company $company, string $trade): string
    {
        $tradeKey = strtoupper(Str::slug(\App\Support\TradeCatalog::PRESET[$trade] ?? Str::ascii($trade), '-'));
        if ($tradeKey === '') {
            $tradeKey = 'T'.substr(md5($trade), 0, 6);
        }
        $base = substr(preg_replace('/[^A-Z0-9_-]/', '', strtoupper($site->code.'-'.$company->code.'-'.$tradeKey)) ?: 'CREW', 0, 34);
        $code = $base;
        for ($i = 2; Team::query()->withoutGlobalScopes()->where('code', $code)->exists(); $i++) {
            $code = $base.'-'.$i;
        }

        return $code;
    }
}
