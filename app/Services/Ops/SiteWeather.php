<?php

namespace App\Services\Ops;

use App\Models\Site;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 현장 위치의 그날 예보 — 아침 계획서의 «날씨 / 기온» 칸.
 *
 * 원인(2026-12-06): 계획서 기본 정보의 날씨·기온은 늘 빈칸이었다. 무료·무인증 예보(Open-Meteo)로
 * 그날 하루 예보를 받아 채운다. 미국 현장은 °F. 같은 현장·날짜는 3시간 동안 다시 묻지 않는다.
 *
 * 위치: 현장의 위도·경도가 있으면 그것, 없으면 <b>현장 주소</b>를 미국 인구조사국 주소 검색(무료)으로
 * 좌표로 바꿔 쓴다(나손 운영 현장 4곳 모두 위도·경도가 비어 있고 주소만 있다). 찾은 좌표는 현장
 * 위도·경도 칸에 <b>쓰지 않는다</b> — 그 칸은 출퇴근 지오펜스가 쓰므로, 채우는 순간 출근 위치
 * 검사가 켜진다. 주소가 바뀌면 다시 찾는다. 못 찾으면 아무것도 지어내지 않고 null — 사람이 적는다.
 */
class SiteWeather
{
    private const URL = 'https://api.open-meteo.com/v1/forecast';

    private const GEOCODER = 'https://geocoding.geo.census.gov/geocoder/locations/onelineaddress';

    /** WMO 날씨 코드 → 계획서에 쓰는 말 */
    private const CODES = [
        0 => '맑음', 1 => '대체로 맑음', 2 => '구름 조금', 3 => '흐림', 45 => '안개', 48 => '안개',
        51 => '이슬비', 53 => '이슬비', 55 => '이슬비', 56 => '어는 이슬비', 57 => '어는 이슬비',
        61 => '비', 63 => '비', 65 => '강한 비', 66 => '어는 비', 67 => '어는 비',
        71 => '눈', 73 => '눈', 75 => '강한 눈', 77 => '싸락눈',
        80 => '소나기', 81 => '소나기', 82 => '강한 소나기', 85 => '눈', 86 => '강한 눈',
        95 => '뇌우', 96 => '뇌우(우박)', 99 => '뇌우(우박)',
    ];

    /** @return array{0: float, 1: float}|null [위도, 경도] */
    public function coordinates(Site $site): ?array
    {
        if ($site->latitude !== null && $site->longitude !== null) {
            return [(float) $site->latitude, (float) $site->longitude];
        }
        $address = trim((string) $site->address);
        if ($address === '') {
            return null;
        }
        $key = 'site-geocode:'.$site->id.':'.md5($address);
        if (Cache::has($key)) {
            return Cache::get($key) ?: null;
        }
        try {
            $res = Http::timeout(4)->get(self::GEOCODER, [
                'address' => $address, 'benchmark' => 'Public_AR_Current', 'format' => 'json',
            ]);
            $c = $res->successful() ? $res->json('result.addressMatches.0.coordinates') : null;
            $point = is_array($c) && isset($c['x'], $c['y']) ? [(float) $c['y'], (float) $c['x']] : null;
        } catch (Throwable $e) {
            report($e);

            return null; // 통신 실패는 기억하지 않는다 — 다음에 다시 찾는다.
        }
        // 주소로 못 찾은 것도 하루 기억한다 — 계획서를 열 때마다 묻지 않게.
        Cache::put($key, $point ?? false, $point ? now()->addDays(30) : now()->addDay());

        return $point;
    }

    /** @return array{weather: string, temperature: string}|null */
    public function forecast(?Site $site, string $date): ?array
    {
        if (! $site || ! config('ops.weather.enabled')) {
            return null;
        }
        $point = $this->coordinates($site);
        if ($point === null) {
            return null;
        }
        $fahrenheit = str_starts_with((string) ($site->timezone ?: config('app.timezone')), 'America/');

        return Cache::remember("site-weather:{$site->id}:{$date}", now()->addHours(3), function () use ($site, $date, $fahrenheit, $point): ?array {
            try {
                $res = Http::timeout(4)->get(self::URL, [
                    'latitude' => $point[0],
                    'longitude' => $point[1],
                    'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_probability_max',
                    'timezone' => $site->timezone ?: 'auto',
                    'start_date' => $date,
                    'end_date' => $date,
                    'temperature_unit' => $fahrenheit ? 'fahrenheit' : 'celsius',
                ]);
                $d = $res->successful() ? $res->json('daily') : null;
                if (! is_array($d) || ! isset($d['weather_code'][0], $d['temperature_2m_min'][0], $d['temperature_2m_max'][0])) {
                    return null;
                }
                $weather = self::CODES[(int) $d['weather_code'][0]] ?? '';
                $rain = $d['precipitation_probability_max'][0] ?? null;
                if ($rain !== null && (int) $rain >= 30) {
                    $weather .= ' (강수 '.(int) $rain.'%)';
                }

                return [
                    'weather' => trim($weather),
                    'temperature' => sprintf('%d~%d°%s', round($d['temperature_2m_min'][0]), round($d['temperature_2m_max'][0]), $fahrenheit ? 'F' : 'C'),
                ];
            } catch (Throwable $e) {
                report($e);

                return null;
            }
        });
    }
}
