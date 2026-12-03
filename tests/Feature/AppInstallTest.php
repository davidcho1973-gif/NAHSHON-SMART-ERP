<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Site;
use App\Models\User;
use App\Support\WorkerLang;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 작업자가 이 화면을 자기 휴대폰에 "앱으로" 놓을 수 있는가.
 *
 * 왜 이걸 시험하나 — 설치는 조용히 실패한다. 매니페스트를 못 읽으면 안드로이드는 설치를
 * 아예 제안하지 않고, 아이폰은 추가는 되는데 아이콘 자리에 회색 화면 조각이 붙는다.
 * 둘 다 오류 화면이 없어서, 우리는 잘 되는 줄 알고 작업자는 앱이 없는 채로 지낸다.
 */
class AppInstallTest extends TestCase
{
    use RefreshDatabase;

    private function company(): Company
    {
        return Company::firstOrCreate(['code' => 'C1'], ['name' => 'ABC ENG', 'status' => 'active']);
    }

    private function site(string $code = 'LG_ESS_PH', string $name = 'LG ESS Phoenix'): Site
    {
        return Site::create([
            'company_id' => $this->company()->id,
            'code' => $code,
            'name' => $name,
            'timezone' => 'America/Phoenix',
            'status' => 'active',
        ]);
    }

    public function test_the_gate_manifest_opens_without_logging_in(): void
    {
        // 게이트는 로그인 없이 쓰는 화면이다. 매니페스트가 로그인 뒤에 있으면 브라우저가
        // 로그인 페이지를 매니페스트로 읽고 설치가 통째로 무산된다.
        $this->get(route('gate.manifest', ['site' => $this->site()]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/manifest+json');
    }

    public function test_the_gate_icon_opens_that_sites_screen(): void
    {
        // 아이콘을 눌렀을 때 홈이 아니라 그 현장 출퇴근 화면이 떠야 한다.
        $site = $this->site();

        $m = $this->get(route('gate.manifest', ['site' => $site]))->json();

        $this->assertSame(route('gate.show', ['site' => $site]), $m['start_url']);
        $this->assertSame('standalone', $m['display']);   // 주소창을 숨긴다
        $this->assertStringContainsString('LG_ESS_PH', $m['name']);
    }

    public function test_two_sites_do_not_collide_into_one_icon(): void
    {
        // 두 현장을 오가는 사람은 아이콘이 둘이어야 한다. id 가 같으면 하나로 합쳐진다.
        $a = $this->site();
        $b = $this->site('KSA_TX', 'KSA Texas');

        $ma = $this->get(route('gate.manifest', ['site' => $a]))->json();
        $mb = $this->get(route('gate.manifest', ['site' => $b]))->json();

        $this->assertNotSame($ma['id'], $mb['id']);
        $this->assertNotSame($ma['start_url'], $mb['start_url']);
    }

    public function test_the_icons_are_png_files_that_actually_exist(): void
    {
        // SVG 를 가리키면 아이폰이 무시한다. 파일이 없으면 안드로이드가 설치를 거부한다.
        $m = $this->get(route('gate.manifest', ['site' => $this->site()]))->json();

        $this->assertNotEmpty($m['icons']);

        foreach ($m['icons'] as $icon) {
            $this->assertSame('image/png', $icon['type']);
            $file = public_path('images/'.basename($icon['src']));
            $this->assertFileExists($file, "아이콘 파일이 없습니다: {$icon['src']}");
            [$w, $h] = getimagesize($file);
            $this->assertSame($icon['sizes'], "{$w}x{$h}", '적힌 크기와 실제 그림 크기가 다릅니다.');
        }
    }

    public function test_android_gets_a_maskable_icon(): void
    {
        // 안드로이드는 아이콘을 원·눈물방울 모양으로 깎는다. maskable 이 없으면 시계가 잘린다.
        $m = $this->get(route('gate.manifest', ['site' => $this->site()]))->json();

        $purposes = array_column($m['icons'], 'purpose');

        $this->assertContains('maskable', $purposes);
        $this->assertContains('any', $purposes);
    }

    public function test_apple_touch_icon_has_no_transparent_corners(): void
    {
        // 아이폰은 apple-touch-icon 에 자기 마스크를 씌운다. 투명 모서리를 주면
        // 홈 화면에서 그 자리가 검게 남는다.
        $im = imagecreatefrompng(public_path('images/apple-touch-icon.png'));

        foreach ([[0, 0], [179, 0], [0, 179], [179, 179]] as [$x, $y]) {
            $alpha = (imagecolorat($im, $x, $y) >> 24) & 0x7F;
            $this->assertSame(0, $alpha, "모서리({$x},{$y})가 투명합니다.");
        }
    }

    public function test_the_gate_screen_does_not_offer_app_installation(): void
    {
        // 매니페스트가 있어도 화면이 가리키지 않으면 브라우저는 찾아가지 않는다.
        $site = $this->site();

        $this->get(route('gate.show', ['site' => $site]))
            ->assertOk()
            ->assertDontSee('rel="manifest"', false)
            ->assertDontSee('apple-mobile-web-app-capable', false)
            ->assertDontSee('id="install-button"', false);
    }

    public function test_the_gate_links_to_the_full_app_instead_of_offering_gate_installation(): void
    {
        $this->get(route('gate.show', $this->site()))->assertOk()
            ->assertSee('Registrar trabajador nuevo', false)
            ->assertDontSee('href="/attendance-app"', false)
            ->assertDontSee('href="/"', false);
    }

    public function test_every_install_string_exists_in_every_language(): void
    {
        // 한 언어만 키가 빠지면 그 언어에서 안내가 빈칸으로 뜬다 — 화면은 안 깨져서 모른다.
        $dict = WorkerLang::install();
        $keys = array_keys($dict[WorkerLang::DEFAULT]);

        foreach (WorkerLang::OPTIONS as $code => $_) {
            $this->assertSame($keys, array_keys($dict[$code]), "[{$code}] 문구 키가 다릅니다.");

            foreach ($dict[$code] as $key => $text) {
                $this->assertNotSame('', trim($text), "[{$code}.{$key}] 가 비어 있습니다.");
            }
        }
    }

    // 벽에 붙는 종이의 문구를 여기서도 붙잡고 있었다. 이름은 «앱 설치를 알린다» 인데
    // 실제로는 PIN 을 찾고 있었고, 그래서 PIN 을 걷어낸 날 이 시험만 남아 포스터가
    // 없어진 기능을 계속 가르치게 만들었다. 문구 규칙은 한 곳에서만 지킨다 —
    // PosterMatchesTheScreenItOpensTest. 앱 설치 안내는 화면 쪽 시험이 위에서 지킨다.

    public function test_the_logged_in_worker_app_is_installable_too(): void
    {
        // 반장·계정 있는 작업자가 쓰는 화면. 게이트와 아이콘이 달라야 홈 화면에서 섞이지 않는다.
        $gate = $this->get(route('gate.manifest', ['site' => $this->site()]))->json();
        $worker = $this->get(route('worker-app.manifest'))->json();

        $this->assertNotSame($gate['id'], $worker['id']);
        $this->assertStringEndsWith('/attendance-app', $worker['start_url']);
        $this->assertSame('worker-app', $worker['id']);
        $this->assertSame(url('/'), $worker['scope']);
        $this->assertNull(parse_url($worker['start_url'], PHP_URL_QUERY));
    }

    public function test_chat_installation_uses_a_permanent_authenticated_entry_and_distinct_icons(): void
    {
        $manifest = $this->get(route('chat-app.manifest'))->assertOk()
            ->assertHeader('Content-Type', 'application/manifest+json')->json();

        $this->assertSame('chat-app', $manifest['id']);
        $this->assertSame(route('communication.index'), $manifest['start_url']);
        $this->assertSame(url('/'), $manifest['scope']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('#4a5cf0', $manifest['theme_color']);
        $this->assertNull(parse_url($manifest['start_url'], PHP_URL_QUERY));
        foreach ($manifest['icons'] as $icon) {
            $file = public_path('images/'.basename($icon['src']));
            $this->assertStringContainsString('/images/chat-icon-', $icon['src']);
            [$width, $height] = getimagesize($file);
            $this->assertSame("{$width}x{$height}", $icon['sizes']);
        }
        // A public manifest carries no access grant: launching it still requires login.
        $this->get($manifest['start_url'])->assertRedirect();
    }

    public function test_the_worker_app_screen_points_at_its_manifest(): void
    {
        $employee = Employee::create([
            'company_id' => $this->company()->id,
            'site_id' => $this->site()->id,
            'name' => 'Cristian rosas',
            'employment_status' => 'active',
            'preferred_language' => 'es',
        ]);
        $user = User::factory()->create([
            'access_role' => 'foreman', 'access_scope' => 'self', 'account_status' => 'active',
            'employee_id' => $employee->id,
        ]);

        $this->actingAsPersonalAppUser($user)
            ->get(route('attendance-app.index'))
            ->assertOk()
            ->assertSee(route('worker-app.manifest'), false)
            ->assertSee('attendance-apple-touch.png', false)
            // 스페인어 사용자로 등록됐으면 설치 안내도 스페인어로 시작해야 한다.
            ->assertSee('"es"', false);
    }

    // ── 안드로이드 쪽 필수 조건 ────────────────────────────────────

    public function test_a_service_worker_exists_so_android_offers_to_install(): void
    {
        // 크롬은 fetch 를 처리하는 서비스워커가 없으면 beforeinstallprompt 를 주지 않는다.
        // 그러면 우리 설치 버튼은 영영 안 뜨고 — 오류도 안 나서 되는 줄 알게 된다.
        $sw = public_path('sw.js');

        $this->assertFileExists($sw, '서비스워커가 없으면 안드로이드 설치가 제안되지 않습니다.');
        $this->assertStringContainsString("addEventListener('fetch'", file_get_contents($sw));
    }

    public function test_the_install_sheet_registers_the_service_worker(): void
    {
        // 파일만 있고 등록하지 않으면 없는 것과 같다.
        $blade = file_get_contents(resource_path('views/partials/install-app.blade.php'));

        $this->assertStringContainsString("serviceWorker.register('/sw.js'", $blade);
    }

    public function test_the_service_worker_never_caches_a_page_with_a_csrf_token(): void
    {
        // 이 파일에서 가장 위험한 실수. 출퇴근 화면을 캐시했다가 다시 띄우면 CSRF 토큰이
        // 만료돼 있어 출근 버튼이 419 로 죽는다 — 작업자에게는 "눌렀는데 안 찍힌다" 다.
        $sw = file_get_contents(public_path('sw.js'));

        // 화면 이동은 언제나 서버를 먼저 보고, 실패했을 때만 안내 페이지를 내준다.
        $this->assertMatchesRegularExpression(
            "/navigate[\s\S]{0,400}fetch\(request\)[\s\S]{0,200}catch/",
            $sw,
            '화면 이동을 network-first 로 처리하지 않습니다.'
        );
        // POST(출퇴근 기록)는 손대지 않는다.
        $this->assertStringContainsString("request.method !== 'GET'", $sw);
    }

    public function test_the_offline_page_exists_and_does_not_promise_a_record(): void
    {
        // 신호가 없을 때 "나중에 자동으로 기록됩니다" 라고 쓰면 거짓말이 된다.
        // 기록은 서버까지 가야 남는다.
        $html = file_get_contents(public_path('offline.html'));

        $this->assertStringContainsString('아직 기록되지 않았습니다', $html);
        $this->assertStringContainsString('Español', $html);   // 세 언어를 한 장에
        $this->assertStringContainsString('English', $html);
    }

    public function test_the_ios_note_does_not_claim_safari_is_the_only_way(): void
    {
        // iOS 16.4 부터는 아이폰 크롬에서도 홈 화면에 추가된다. "사파리에서만 된다" 는
        // 사실이 아니고, 크롬만 쓰는 작업자를 되돌려 보내게 된다.
        foreach (WorkerLang::install() as $code => $t) {
            $this->assertMatchesRegularExpression(
                '/안 보이면|do not see|no ve/u',
                $t['iosSafari'],
                "[{$code}] 아이폰 안내가 사파리 전용이라고 단정합니다."
            );
        }
    }
}
