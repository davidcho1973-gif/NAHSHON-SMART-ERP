<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Site;
use App\Models\User;
use App\Support\AppLocale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 첫 화면에서 고른 언어가 <b>그 아래 화면까지</b> 따라가는지 지킨다.
 *
 * 2026-09-06: 사장이 앱 첫 화면에서 EN 을 골랐는데, 거기서 들어간 «현장 기록» 은
 * 한국어로 나왔다. 원인은 첫 화면이 고른 언어를 브라우저 안(localStorage)에만 두어서
 * 서버가 그 선택을 아예 몰랐던 것이다 — 서버가 그리는 화면은 전부 기본 언어로 나왔다.
 *
 * 그리고 가입할 때 고른 언어도 첫 화면의 자동 전환에만 쓰였을 뿐, 서버 렌더 화면은
 * 그것마저 몰랐다. 스페인어로 가입한 작업자가 매번 버튼부터 찾아야 했다.
 */
class AppLocaleFollowsChoiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_cookie_decides_when_it_is_set(): void
    {
        $user = $this->worker('ko');

        $this->actingAsPersonalAppUser($user)
            ->withUnencryptedCookie(AppLocale::COOKIE, 'en')
            ->get('/attendance-app')
            ->assertOk();

        $this->assertSame('en', app()->getLocale());
    }

    public function test_an_unknown_cookie_value_is_ignored(): void
    {
        // 쿠키는 화면이 평문으로 쓴다 — 값을 그대로 믿으면 안 된다.
        $user = $this->worker('es');

        $this->actingAsPersonalAppUser($user)
            ->withUnencryptedCookie(AppLocale::COOKIE, 'zz')
            ->get('/attendance-app')
            ->assertOk();

        $this->assertSame('es', app()->getLocale(), '엉뚱한 값이면 가입 언어로 떨어져야 한다.');
    }

    public function test_the_signup_language_is_used_when_no_cookie_exists(): void
    {
        $user = $this->worker('es');

        $response = $this->actingAsPersonalAppUser($user)->get('/attendance-app')->assertOk();

        $this->assertSame('es', app()->getLocale());
        // 다음 요청부터는 사용자를 몰라도 같은 언어가 나와야 한다.
        $response->assertCookie(AppLocale::COOKIE, 'es', false);
    }

    public function test_it_falls_back_to_the_deployment_default(): void
    {
        // 직원 기록이 아직 안 붙은 계정 — 따를 가입 언어가 없다.
        config(['app.locale' => 'en']);

        $user = User::query()->create([
            'name' => 'No Employee',
            'email' => 'none-'.uniqid().'@example.com',
            'password' => bcrypt('password'),
            'access_role' => 'super_admin',
            'access_scope' => 'all_sites',
            'account_status' => 'active',
        ]);

        $this->actingAsPersonalAppUser($user)->get('/attendance-app')->assertOk();

        $this->assertSame('en', app()->getLocale());
    }

    public function test_choosing_a_language_saves_it_on_the_person_and_in_the_cookie(): void
    {
        $user = $this->worker('ko');

        $this->actingAsPersonalAppUser($user)
            ->postJson(route('attendance-app.language'), ['lang' => 'en'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertCookie(AppLocale::COOKIE, 'en', false);

        // 폰을 바꿔도 따라오도록 사람에게도 남는다.
        $this->assertSame('en', $user->employee->fresh()->preferred_language);
    }

    public function test_an_unsupported_language_is_refused(): void
    {
        $user = $this->worker('ko');

        $this->actingAsPersonalAppUser($user)
            ->postJson(route('attendance-app.language'), ['lang' => 'fr'])
            ->assertStatus(422);

        $this->assertSame('ko', $user->employee->fresh()->preferred_language);
    }

    public function test_viewing_someone_elses_screen_does_not_change_their_language(): void
    {
        // 관리자가 남의 화면을 들여다보다 언어를 바꾸면 그 사람 폰의 말이 바뀐다.
        $admin = $this->worker('ko', role: 'super_admin');
        $other = $this->worker('es');

        $this->actingAsPersonalAppUser($admin)
            ->postJson(route('attendance-app.language').'?as='.$other->employee->id, ['lang' => 'en'])
            ->assertOk()
            ->assertCookie(AppLocale::COOKIE, 'en', false);

        $this->assertSame('es', $other->employee->fresh()->preferred_language);
    }

    public function test_the_home_screen_tells_the_server_what_was_picked(): void
    {
        // 예전에는 localStorage 에만 두어서 서버가 선택을 몰랐다. 그 구조로 돌아가면
        // 아래 화면들이 다시 한국어가 된다.
        $html = $this->actingAsPersonalAppUser($this->worker('ko'))->get('/attendance-app')->assertOk()->getContent();

        $this->assertStringContainsString('rememberLangOnServer', $html);
        $this->assertStringContainsString('app_locale=', $html);
        $this->assertStringContainsString('attendance-app\\/language', $html, '@json 은 슬래시를 이스케이프한다.');
    }

    public function test_the_site_log_screen_follows_the_chosen_language(): void
    {
        // 사장이 겪은 바로 그 화면이다 — 첫 화면에서 EN 을 골랐는데 여기가 한글이었다.
        $user = $this->worker('ko');

        $korean = $this->actingAsPersonalAppUser($user)
            ->withUnencryptedCookie(AppLocale::COOKIE, 'ko')
            ->get('/attendance-app/ops-room')->assertOk()->getContent();
        $this->assertStringContainsString('현장 기록', $korean);
        $this->assertStringContainsString('눌러서 말하기', $korean);

        $english = $this->actingAsPersonalAppUser($user)
            ->withUnencryptedCookie(AppLocale::COOKIE, 'en')
            ->get('/attendance-app/ops-room')->assertOk()->getContent();
        $this->assertStringContainsString('Site log', $english);
        $this->assertStringContainsString('Press to speak', $english);
        $this->assertStringContainsString('Attach a photo', $english);
        // 화면에 «그려지는» 자리에 한글이 남으면 안 된다. 사전(TR)은 열쇠가 한국어라
        // 페이지 원문에는 한글이 들어 있다 — 그것은 보이는 글이 아니다.
        $this->assertStringNotContainsString('>눌러서 말하기<', $english, '영어 화면의 버튼에 한글이 남으면 안 된다.');
        $this->assertStringNotContainsString('>현장 기록<', $english);

        $spanish = $this->actingAsPersonalAppUser($user)
            ->withUnencryptedCookie(AppLocale::COOKIE, 'es')
            ->get('/attendance-app/ops-room')->assertOk()->getContent();
        $this->assertStringContainsString('Registro de obra', $spanish);
        $this->assertStringContainsString('Pulse para hablar', $spanish);
    }

    public function test_the_worker_screen_starts_in_the_chosen_language_not_the_signup_one(): void
    {
        // 한 화면에 두 언어가 섞이던 자리다. 블레이드는 쿠키를 따랐는데 화면 JS 는
        // 쿠키를 안 보고, localStorage 가 비면 <b>가입 언어</b>로 덮어썼다. 그래서
        // 가입은 스페인어로 하고 영어를 고른 사람은 제목만 영어, 버튼은 스페인어를
        // 봤다. 새 폰으로 열 때마다 그랬다 — localStorage 는 폰마다 따로이기 때문이다.
        $user = $this->worker('es');

        $html = $this->actingAsPersonalAppUser($user)
            ->withUnencryptedCookie(AppLocale::COOKIE, 'en')
            ->get('/attendance-app')->assertOk()->getContent();

        // 화면 JS 가 시작하는 언어는 서버가 정한 그 언어여야 한다.
        $this->assertStringContainsString('var SERVER_LANG = "en"', $html);
        // 고른 적이 있다는 사실도 넘겨야 한다 — 안 그러면 가입 언어가 다시 덮는다.
        $this->assertStringContainsString('var LANG_PICKED = true', $html);
        $this->assertStringContainsString('DICT[SERVER_LANG]', $html);
    }

    public function test_without_a_cookie_the_signup_language_still_wins(): void
    {
        // 반대쪽도 지켜야 한다. 한 번도 안 고른 스페인어 작업자는 버튼을 찾기 전에
        // 이미 자기 말로 보여야 한다 — 쿠키가 없다고 한국어로 떨어지면 안 된다.
        $user = $this->worker('es');

        $html = $this->actingAsPersonalAppUser($user)->get('/attendance-app')->assertOk()->getContent();

        $this->assertStringContainsString('var SERVER_LANG = "es"', $html);
        $this->assertStringContainsString('var LANG_PICKED = false', $html);
    }

    public function test_the_bottom_tabs_are_translated_too(): void
    {
        // 탭 세 칸도 선택한 언어를 따른다. 화면 전체가 스페인어인데 맨 아래 «출퇴근»
        // 이 한글이면, 그 앱은 자기 말로 만들어진 앱이 아니다.
        $user = $this->worker('ko');

        $spanish = $this->actingAsPersonalAppUser($user)
            ->withUnencryptedCookie(AppLocale::COOKIE, 'es')
            ->get('/attendance-app')->assertOk()->getContent();

        foreach (['Asistencia', 'Trabajo', 'Yo'] as $word) {
            $this->assertStringContainsString($word, $spanish);
        }
        $this->assertStringNotContainsString('data-tab="pay"', $spanish);
        $this->assertStringNotContainsString(">\n            출퇴근\n", $spanish, '탭에 한글이 그대로 남으면 안 된다.');
    }

    public function test_the_screen_and_its_script_read_the_same_dictionary(): void
    {
        // 사전이 두 벌이면 «버튼은 영어인데 알림 문구는 한글» 이 된다.
        $html = $this->actingAsPersonalAppUser($this->worker('ko'))
            ->withUnencryptedCookie(AppLocale::COOKIE, 'en')
            ->get('/attendance-app/ops-room')->assertOk()->getContent();

        $this->assertStringContainsString('const TR =', $html);
        $this->assertStringContainsString('Sorting it out', $html, '화면 안 JS 문구도 같은 사전에서 나와야 한다.');
    }

    public function test_chat_creation_and_installation_follow_the_selected_language(): void
    {
        $user = $this->worker('ko', role: 'super_admin');
        foreach ([
            'en' => ['New room', 'Room name', 'Private · invited people only', 'Open this page in Safari.'],
            'es' => ['Nueva sala', 'Nombre de la sala', 'Privada · solo personas invitadas', 'Abra esta página en Safari.'],
        ] as $locale => $phrases) {
            $html = $this->actingAsPersonalAppUser($user)
                ->withUnencryptedCookie(AppLocale::COOKIE, $locale)
                ->get(route('communication.index'))->assertOk()->getContent();

            foreach ($phrases as $phrase) {
                $this->assertStringContainsString($phrase, $html);
            }
            $this->assertStringNotContainsString('>앱 설치<', $html);
            $this->assertStringNotContainsString('>새 대화방<', $html);
        }
    }

    /** 번역을 켠 화면들 — 여기 없는 화면은 아직 한국어다. */
    private const TRANSLATED_SCREENS = [
        'attendance-app/ask',
        'attendance-app/badge',
        'attendance-app/badge-qr',
        'attendance-app/crew',
        'attendance-app/docs',
        'attendance-app/install-card',
        'attendance-app/ops-room',
        'attendance-app/share',
        'attendance-app/team',
        'communication/activity',
        'communication/browse',
        'communication/index',
        'communication/drive',
        'communication/partials/rail',
        'communication/partials/sidebar',
        'communication/search',
        'communication/show',
        'expense-app/index',
        'partials/chat-install',
    ];

    /** 한 줄이라도 빠지면 그 자리만 한글로 남는다 — 반쯤 번역된 화면이 가장 나쁘다. */
    public function test_every_phrase_a_translated_screen_uses_is_in_both_dictionaries(): void
    {
        $dictionaries = [
            'en' => array_keys(AppLocale::dictionary('en')),
            'es' => array_keys(AppLocale::dictionary('es')),
        ];

        foreach (self::TRANSLATED_SCREENS as $screen) {
            $keys = $this->phrasesIn($screen);
            $this->assertNotEmpty($keys, $screen.' 에서 번역할 문구를 찾지 못했습니다.');

            foreach ($dictionaries as $locale => $known) {
                $missing = array_values(array_diff($keys, $known));
                $this->assertSame([], $missing, $screen.' — '.$locale.' 사전에 빠짐: '.implode(' | ', array_slice($missing, 0, 3)));
            }
        }
    }

    /** @return array<int, string> */
    private function phrasesIn(string $screen): array
    {
        $blade = (string) file_get_contents(resource_path('views/'.$screen.'.blade.php'));

        preg_match_all("/__\\('((?:[^'\\\\]|\\\\.)*)'\\s*[,)]/", $blade, $a);
        preg_match_all("/(?<![\\w.])t\\('((?:[^'\\\\]|\\\\.)*)'\\)/", $blade, $b);

        return array_values(array_filter(
            array_unique(array_map(
                fn (string $k): string => str_replace("\\'", "'", $k),
                array_merge($a[1], $b[1]),
            )),
            fn (string $k): bool => preg_match('/[가-힣]/u', $k) === 1,
        ));
    }

    public function test_the_two_dictionaries_cover_the_same_phrases(): void
    {
        // 한쪽에만 있으면 그 언어에서만 한글이 튀어나온다.
        $en = array_keys(AppLocale::dictionary('en'));
        $es = array_keys(AppLocale::dictionary('es'));

        $this->assertSame([], array_values(array_diff($en, $es)), '스페인어 사전에 빠진 문구가 있습니다.');
        $this->assertSame([], array_values(array_diff($es, $en)), '영어 사전에 빠진 문구가 있습니다.');
    }

    private function worker(string $lang, string $role = 'foreman'): User
    {
        $company = Company::query()->firstOrCreate(
            ['code' => 'XYZ'],
            ['name' => 'XYZ MEP', 'status' => 'active'],
        );
        $site = Site::query()->firstOrCreate(
            ['code' => 'SITE-1'],
            [
                'company_id' => $company->id,
                'name' => 'Test Site',
                'country' => 'US',
                'timezone' => 'America/Phoenix',
                'status' => 'active',
            ],
        );

        $user = User::query()->create([
            'name' => 'Worker '.uniqid(),
            'email' => 'w-'.uniqid().'@example.com',
            'password' => bcrypt('password'),
            'access_role' => $role,
            'access_scope' => 'all_sites',
            'account_status' => 'active',
        ]);

        // 연결은 users.employee_id 쪽이다(User::employee 가 belongsTo).
        $employee = Employee::query()->create([
            'company_id' => $company->id,
            'site_id' => $site->id,
            'name' => $user->name,
            'employment_status' => 'active',
            'preferred_language' => $lang,
        ]);
        $user->forceFill(['employee_id' => $employee->id])->save();

        return $user->fresh();
    }
}
