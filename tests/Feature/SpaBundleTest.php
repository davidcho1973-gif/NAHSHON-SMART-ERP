<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * ERP 본체 스크립트는 캐시되는 파일 하나(public/js/erp-app.js)에 있다.
 *
 * 2026-12-03: 약 1MB 의 본체가 뷰 안에 인라인으로 들어 있었다. 뷰는 로그인 사용자별이라
 * `no-cache, private` 로 나가므로, 화면을 열 때마다 1MB 를 새로 받았다. 같은 날 쓰지 않는
 * 가짜 데이터(MockAPI, 약 35KB)도 함께 실려 나가고 있었다.
 *
 * 다시 들어오기 쉬운 길이 셋이라 셋 다 막는다.
 *  1. 뷰에 큰 인라인 스크립트를 다시 쌓는 것
 *  2. 본체 파일에 Blade 문법을 쓰는 것 — 정적 파일이라 해석되지 않고 글자 그대로 나간다
 *  3. 가짜 데이터 층을 되살리는 것
 */
class SpaBundleTest extends TestCase
{
    /** 서버 값 전달용 작은 블록은 괜찮다. 화면 로직이 쌓이면 이 선을 넘는다. */
    private const MAX_INLINE_SCRIPT_BYTES = 120_000;

    private const VIEW = 'resources/views/smart-company/index.blade.php';

    private const BUNDLE = 'public/js/erp-app.js';

    public function test_the_view_loads_the_cached_bundle_and_keeps_inline_scripts_small(): void
    {
        $view = (string) file_get_contents(base_path(self::VIEW));

        $this->assertStringContainsString("asset('js/erp-app.js')", $view);
        $this->assertStringContainsString('window.ERP_BOOT = {', $view);

        preg_match_all('/<script(?![^>]*\bsrc=)[^>]*>(.*?)<\/script>/s', $view, $blocks);
        foreach ($blocks[1] as $i => $body) {
            $this->assertLessThan(
                self::MAX_INLINE_SCRIPT_BYTES,
                strlen($body),
                "뷰의 인라인 스크립트 #{$i} 가 너무 큽니다 — 화면 로직은 ".self::BUNDLE.' 에 두세요(캐시됨).',
            );
        }
    }

    public function test_the_bundle_contains_no_blade_syntax(): void
    {
        $bundle = (string) file_get_contents(base_path(self::BUNDLE));

        foreach (['@json(', '{{ ', '{!!', '@if(', '@if (', '@endif', '@php', 'auth()->user()'] as $blade) {
            $this->assertStringNotContainsString(
                $blade,
                $bundle,
                "erp-app.js 는 정적 파일이라 {$blade} 가 해석되지 않습니다 — 서버 값은 뷰의 window.ERP_BOOT 로 넘기세요.",
            );
        }
    }

    public function test_every_boot_value_the_bundle_reads_is_provided_by_the_view(): void
    {
        $view = (string) file_get_contents(base_path(self::VIEW));
        $bundle = (string) file_get_contents(base_path(self::BUNDLE));

        preg_match_all('/window\.ERP_BOOT\.([A-Za-z]+)/', $bundle, $used);
        $this->assertNotEmpty($used[1]);
        foreach (array_unique($used[1]) as $key) {
            $this->assertMatchesRegularExpression('/^\s+'.$key.': @json\(/m', $view, "ERP_BOOT.{$key} 를 뷰가 넘기지 않습니다.");
        }
    }

    public function test_no_demo_data_layer_ships_to_the_browser(): void
    {
        foreach (array_merge([base_path(self::VIEW)], glob(public_path('js/*.js'))) as $file) {
            $this->assertStringNotContainsString('MockAPI', (string) file_get_contents($file), basename($file).' 에 가짜 데이터 층이 있습니다.');
        }
    }
}
