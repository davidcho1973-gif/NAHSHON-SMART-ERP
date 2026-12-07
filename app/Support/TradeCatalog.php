<?php

namespace App\Support;

use App\Models\Employee;

/**
 * 직종(공정) 목록 — 직원 등록에서 고르는 값.
 *
 * 원인: 직종이 자유 입력이라 «배관»·«Piping»·«piping» 이 서로 다른 공정이 됐고,
 * 공종별 인원·작업반·일일보고가 그 표기대로 갈렸다. 저장값을 이 목록의 한국어 이름
 * 하나로 정하고, 영어는 보여 줄 때만 붙인다.
 *
 * 이미 저장된 다른 표기는 지우지 않는다 — 목록 뒤에 «기존 표기» 로 남겨 고를 수 있게
 * 한다. 지우면 그 사람들의 작업반·보고가 한순간에 끊긴다.
 */
final class TradeCatalog
{
    /** 저장값(한국어) => 영어 표기. MEP 하도급 현장에서 실제로 쓰는 직종. */
    public const PRESET = [
        '배관' => 'Piping',
        '덕트' => 'Duct / Sheet Metal',
        '전기' => 'Electrical',
        '용접' => 'Welding',
        '보온' => 'Insulation',
        '계장' => 'Instrumentation',
        '소방' => 'Fire Protection',
        '공조' => 'HVAC',
        '배관 지지·행거' => 'Pipe Support / Hanger',
        '철골' => 'Structural Steel',
        '목공' => 'Carpentry',
        '리깅·신호수' => 'Rigging / Signal',
        '장비운전' => 'Equipment Operator',
        '도장' => 'Painting',
        '일반노무' => 'General Labor',
    ];

    public static function label(?string $trade): ?string
    {
        if ($trade === null || $trade === '') {
            return null;
        }

        return isset(self::PRESET[$trade]) ? $trade.' · '.self::PRESET[$trade] : $trade;
    }

    /**
     * 선택지 — 기본 목록 뒤에 이미 쓰이는 다른 표기를 붙인다.
     *
     * @return array<int, array{value: string, label: string, preset: bool}>
     */
    public static function options(): array
    {
        $out = [];
        foreach (self::PRESET as $value => $en) {
            $out[] = ['value' => $value, 'label' => $value.' · '.$en, 'preset' => true];
        }
        $existing = Employee::query()->whereNotNull('role')->where('role', '!=', '')
            ->distinct()->orderBy('role')->pluck('role');
        foreach ($existing as $role) {
            if (! isset(self::PRESET[$role])) {
                $out[] = ['value' => (string) $role, 'label' => $role.' (기존 표기)', 'preset' => false];
            }
        }

        return $out;
    }
}
