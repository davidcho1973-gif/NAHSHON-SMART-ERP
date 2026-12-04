<?php

namespace Tests;

use App\Services\Auth\EmailPasswordAuthService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    /**
     * ERP SPA 를 이루는 소스 파일 — 화면 문구·버튼·창구 호출을 소스에서 확인하는 시험은
     * 이 목록 하나를 본다. 2026-12-03 에 본체 스크립트가 뷰에서 public/js/erp-app.js 로
     * 옮겨졌다. 시험마다 경로를 따로 적어 두면 다음에 또 옮길 때 몇 개만 고쳐지고
     * 나머지는 «없는 데서 찾는» 시험이 된다.
     *
     * @var array<int, string>
     */
    public const SPA_SOURCE_FILES = [
        'resources/views/smart-company/index.blade.php',
        'public/js/erp-app.js',
    ];

    /**
     * 브라우저가 ERP 화면에서 실제로 받는 것 — 렌더된 HTML 과 그 HTML 이 부르는 본체
     * 스크립트(erp-app.js). 화면이 어떤 동작을 «내려보내는지» 보는 시험은 이것을 본다.
     * HTML 만 보면, 본체로 옮긴 코드에 대한 «없어야 한다» 검사가 아무것도 안 보고 통과한다.
     */
    protected function spaPage(TestResponse $response): string
    {
        $html = (string) $response->getContent();
        $this->assertStringContainsString('js/erp-app.js', $html, 'ERP 화면이 본체 스크립트를 부르지 않습니다.');

        return $html."\n".(string) file_get_contents(public_path('js/erp-app.js'));
    }

    protected function spaSource(): string
    {
        return implode("\n", array_map(
            fn (string $path): string => (string) file_get_contents(base_path($path)),
            self::SPA_SOURCE_FILES,
        ));
    }

    /** Explicit app-business fixture; authentication-boundary tests use the actual login routes. */
    protected function actingAsPersonalAppUser(Authenticatable $user, $guard = null): static
    {
        $this->withSession([EmailPasswordAuthService::STRONG_AUTH_SESSION => $user->getAuthIdentifier()]);
        $this->app['request']->setLaravelSession($this->app['session.store']);
        $this->app['request']->setUserResolver(fn () => $this->app['auth']->user());

        return parent::actingAs($user, $guard);
    }

    /** Business-permission fixtures model a verified login; auth tests use the real login endpoint. */
    protected function actingAsPurchaseUser(Authenticatable $user, $guard = null): static
    {
        $this->withSession([EmailPasswordAuthService::STRONG_AUTH_SESSION => $user->getAuthIdentifier()]);
        $this->app['request']->setLaravelSession($this->app['session.store']);
        $this->app['request']->setUserResolver(fn () => $this->app['auth']->user());

        return parent::actingAs($user, $guard);
    }
}
