<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\UnifiedAlert;
use App\Models\User;
use App\Services\Admin\UserAccessService;
use App\Services\Auth\EmailPasswordAuthService;
use App\Services\Auth\PersonalAppAccessService;
use App\Support\PurchaseAccess;
use App\Support\WorkerDeviceSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class EmailPasswordAuthTest extends TestCase
{
    use RefreshDatabase;

    private function employeeUser(string $role = 'worker', string $email = 'worker@yahoo.com'): User
    {
        $company = Company::firstOrCreate(['code' => 'AUTH'], ['name' => 'Auth Test', 'status' => 'active']);
        $employee = Employee::create([
            'company_id' => $company->id, 'name' => 'Test Employee', 'email' => $email,
            'phone' => '+1 (480) 555-0072', 'employment_status' => 'active', 'employment_type' => 'direct',
        ]);

        return User::factory()->create([
            'employee_id' => $employee->id, 'email' => $email, 'access_role' => $role,
            'account_status' => 'active', 'access_scope' => 'self', 'google_id' => null, 'email_verified_at' => null,
        ]);
    }

    private function signIn(string $password = '0072', string $email = 'worker@yahoo.com')
    {
        return $this->post('/auth/password/login', compact('email', 'password'));
    }

    private function savePassword(string $password = 'MySite2026')
    {
        return $this->post('/auth/password/setup', ['password' => $password, 'password_confirmation' => $password]);
    }

    public function test_login_has_email_form_google_option_and_no_dead_password_link(): void
    {
        $this->get('/login')->assertOk()->assertSee('name="email"', false)
            ->assertSee('/auth/password/login')->assertSee('/auth/google')->assertDontSee('/admin/login');
    }

    public function test_anonymous_personal_app_recovery_keeps_login_intent_without_offering_installation(): void
    {
        $this->withSession([EmailPasswordAuthService::ERP_LOGIN_SESSION => true])
            ->get('/login?app=1')->assertOk()->assertViewHas('appLogin', true)
            ->assertDontSee('worker-app.webmanifest')->assertDontSee('erp.webmanifest')
            ->assertSee('name="app" value="1"', false)->assertSee('auth/google?app=1', false)
            ->assertSessionHas(EmailPasswordAuthService::APP_LOGIN_SESSION, true)
            ->assertSessionMissing(EmailPasswordAuthService::ERP_LOGIN_SESSION);
        $this->post('/auth/password/login', ['email' => 'unknown@example.test', 'password' => 'invalid'])
            ->assertRedirect(route('login', ['app' => 1]))->assertSessionHasErrors('email_login')
            ->assertSessionHas(EmailPasswordAuthService::APP_LOGIN_SESSION, true);
        $this->assertGuest();
    }

    public function test_admin_password_recovery_returns_only_to_the_personal_app_without_changing_permissions(): void
    {
        $user = $this->employeeUser('admin');
        $user->forceFill(['password' => Hash::make('MySite2026'), 'password_set_at' => now()])->save();
        $this->withSession(['url.intended' => 'https://untrusted.example/steal'])
            ->post('/auth/password/login', ['email' => $user->email, 'password' => 'MySite2026',
                'app' => '1', 'return_to' => '/manager-invitation/used'])
            ->assertRedirect('/attendance-app')
            ->assertSessionHas(EmailPasswordAuthService::STRONG_AUTH_SESSION, $user->id)
            ->assertSessionMissing(EmailPasswordAuthService::APP_LOGIN_SESSION)
            ->assertSessionMissing('url.intended');
        $this->assertAuthenticatedAs($user);
        $this->assertSame('admin', $user->fresh()->access_role);
        $this->assertSame('self', $user->fresh()->access_scope);
        $this->get('/attendance-app')->assertOk();
    }

    public function test_explicit_erp_login_takes_priority_over_a_personal_app_request(): void
    {
        $user = $this->employeeUser('admin');
        $user->forceFill(['password' => Hash::make('MySite2026'), 'password_set_at' => now()])->save();
        $this->withSession([EmailPasswordAuthService::APP_LOGIN_SESSION => true])
            ->get('/login?erp=1&app=1')->assertOk()->assertViewHas('erpLogin', true)
            ->assertViewHas('appLogin', false)->assertSee('erp.webmanifest')
            ->assertSessionMissing(EmailPasswordAuthService::APP_LOGIN_SESSION);
        $this->signIn('MySite2026')->assertRedirect('/')
            ->assertSessionMissing(EmailPasswordAuthService::APP_LOGIN_SESSION)
            ->assertSessionMissing(EmailPasswordAuthService::ERP_LOGIN_SESSION);
    }

    public function test_chat_icon_reauthentication_returns_to_the_original_room_without_changing_roles(): void
    {
        $user = $this->employeeUser('foreman');
        $user->forceFill(['password' => Hash::make('MySite2026'), 'password_set_at' => now()])->save();
        $this->get('/attendance-app/messages')->assertRedirect(route('login', ['app' => 1]));
        $this->get('/login?app=1')->assertOk();
        $this->signIn('MySite2026')->assertRedirect('/attendance-app/messages')
            ->assertSessionMissing('url.intended');
        $this->assertSame('foreman', $user->fresh()->access_role);

        // A remembered but weak app session is required to reauthenticate, with the same destination.
        $this->withSession([EmailPasswordAuthService::STRONG_AUTH_SESSION => null, WorkerDeviceSession::FLAG => true]);
        $this->get('/attendance-app/messages/123?focus=456')->assertRedirect(route('login', ['app' => 1]))
            ->assertSessionHas('url.intended', '/attendance-app/messages/123?focus=456');
        $this->get('/login?app=1')->assertOk();
        $this->signIn('MySite2026')->assertRedirect('/attendance-app/messages/123?focus=456');
    }

    public function test_chat_return_path_rejects_external_and_nonchat_destinations(): void
    {
        config(['app.url' => 'https://erp.example.com']);
        $request = Request::create('https://erp.example.com/login?app=1');
        foreach (['https://external.example/attendance-app/messages', '//external.example/attendance-app/messages',
            'https://erp.example.com:444/attendance-app/messages', 'https://user@erp.example.com/attendance-app/messages',
            '/attendance-app/messages/1/files/2', '/attendance-app/messages/1/../2', '/attendance-app/messages%2f1',
            '/manager-invitation/used', '/attendance-app/messages\\evil', "/attendance-app/messages\n"] as $destination) {
            $this->assertNull(EmailPasswordAuthService::chatDestination($request, $destination), $destination);
        }
        $this->assertSame('/attendance-app/messages/123?focus=456', EmailPasswordAuthService::chatDestination($request,
            'https://erp.example.com/attendance-app/messages/123?focus=456&return_to=https://external.example'));
        $this->assertSame('/attendance-app/messages', EmailPasswordAuthService::chatDestination($request,
            '/attendance-app/messages?focus[]=1'));
        $this->assertSame('/attendance-app/ai', EmailPasswordAuthService::chatDestination($request,
            '/attendance-app/ai?company_id=99&focus=42&return_to=https://external.example'));
        $this->assertNull(EmailPasswordAuthService::chatDestination($request, 'https://external.example/attendance-app/ai'));
        $this->assertNull(EmailPasswordAuthService::chatDestination($request, '/attendance-app/ai/1'));
    }

    public function test_personal_ai_icon_returns_to_its_safe_entry_after_staff_login(): void
    {
        $user = $this->employeeUser('foreman');
        $user->forceFill(['password' => Hash::make('MySite2026'), 'password_set_at' => now()])->save();
        $this->get('/attendance-app/ai?company_id=999')->assertRedirect(route('login', ['app' => 1]));
        $this->get('/login?app=1')->assertOk();
        $this->signIn('MySite2026')->assertRedirect('/attendance-app/ai')->assertSessionMissing('url.intended');
        $this->assertSame('foreman', $user->fresh()->access_role);
    }

    public function test_guest_chat_screens_open_staff_login_without_changing_worker_or_api_entry(): void
    {
        foreach (['/attendance-app/ai', '/attendance-app/messages', '/attendance-app/messages/123?focus=456',
            '/attendance-app/messages/activity', '/attendance-app/messages/browse',
            '/attendance-app/messages/search?q=material'] as $path) {
            $this->get($path)->assertRedirect(route('login', ['app' => 1]));
            $this->assertGuest();
        }

        foreach (['/attendance-app', '/attendance-app?tab=home',
            '/attendance-app/messages/123/files/456'] as $path) {
            $this->get($path)->assertRedirect(route('worker-app.entry'));
        }

        foreach (['/attendance-app/ai', '/attendance-app/messages', '/attendance-app/messages/123/stream',
            '/attendance-app/messages/123/files/456'] as $path) {
            $this->getJson($path)->assertUnauthorized();
        }
        $this->postJson('/attendance-app/messages/123', ['body' => 'Guest cannot send'])
            ->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_worker_cannot_gain_personal_app_access_from_a_chat_return_path(): void
    {
        $user = $this->employeeUser();
        $user->forceFill(['password' => Hash::make('MySite2026'), 'password_set_at' => now()])->save();
        $this->withSession(['url.intended' => '/attendance-app/messages'])
            ->post('/auth/password/login', ['email' => $user->email, 'password' => 'MySite2026', 'app' => '1']);
        $this->get('/attendance-app/messages')->assertRedirect(route('worker-app.entry'));
        $this->assertSame('worker', $user->fresh()->access_role);
    }

    public function test_personal_app_request_does_not_upgrade_a_remembered_admin_session(): void
    {
        $user = $this->employeeUser('admin');
        $user->forceFill(['remember_token' => str_repeat('r', 60)])->save();
        $cookie = $user->getAuthIdentifier().'|'.$user->getRememberToken().'|'.$user->getAuthPassword();
        $this->withCookie(Auth::guard()->getRecallerName(), $cookie)->get('/attendance-app')
            ->assertOk()->assertSessionHas(WorkerDeviceSession::FLAG, true)
            ->assertSessionHas(PersonalAppAccessService::LEGACY_SESSION, true)
            ->assertSessionMissing(EmailPasswordAuthService::STRONG_AUTH_SESSION);
        $this->assertAuthenticatedAs($user);
        $this->get('/login?app=1')->assertOk()->assertViewHas('appLogin', true)
            ->assertSessionMissing(EmailPasswordAuthService::STRONG_AUTH_SESSION);
        $this->get('/')->assertRedirect(route('login', ['erp' => 1]));
    }

    public function test_old_unflagged_manager_session_must_reauthenticate_before_entering_the_personal_app(): void
    {
        $user = $this->employeeUser('admin');
        $user->forceFill(['password' => Hash::make('MySite2026'), 'password_set_at' => now()])->save();

        // A session created before device-only tracking is not evidence of a verified login.
        $this->actingAs($user)->get('/attendance-app')->assertRedirect(route('login', ['app' => 1]));
        $this->get('/login?app=1')->assertOk()->assertViewHas('appLogin', true)
            ->assertSessionHas(EmailPasswordAuthService::APP_LOGIN_SESSION, true)
            ->assertSessionMissing(WorkerDeviceSession::FLAG)
            ->assertSessionMissing(EmailPasswordAuthService::STRONG_AUTH_SESSION);
        $this->signIn('wrong-password')->assertRedirect(route('login', ['app' => 1]))
            ->assertSessionHasErrors('email_login')
            ->assertSessionHas(EmailPasswordAuthService::APP_LOGIN_SESSION, true)
            ->assertSessionMissing(EmailPasswordAuthService::STRONG_AUTH_SESSION);
        $this->assertAuthenticatedAs($user);
        $this->get('/attendance-app')->assertRedirect(route('login', ['app' => 1]));

        $this->signIn('MySite2026')->assertRedirect('/attendance-app')
            ->assertSessionHas(EmailPasswordAuthService::STRONG_AUTH_SESSION, $user->id)
            ->assertSessionMissing(EmailPasswordAuthService::APP_LOGIN_SESSION)
            ->assertSessionMissing(WorkerDeviceSession::FLAG);
        $this->get('/attendance-app')->assertOk();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('admin', $user->fresh()->access_role);
        $this->assertSame('self', $user->fresh()->access_scope);
    }

    public function test_verified_worker_can_open_management_login_and_switch_only_after_valid_credentials(): void
    {
        $worker = $this->employeeUser();
        $manager = $this->employeeUser('admin', 'manager@example.com');
        foreach ([$worker, $manager] as $user) {
            $user->forceFill(['password' => Hash::make('MySite2026'), 'password_set_at' => now()])->save();
        }

        $this->signIn('MySite2026')->assertRedirect('/app')
            ->assertSessionHas(EmailPasswordAuthService::STRONG_AUTH_SESSION, $worker->id);
        $this->get('/login?app=1')->assertOk()->assertViewHas('appLogin', true);
        $this->signIn('MySite2026')->assertRedirect('/attendance-app');
        $this->get('/attendance-app')->assertRedirect('/app');
        $this->get('/login?app=1')->assertOk();

        $this->signIn('wrong-password', $manager->email)
            ->assertRedirect(route('login', ['app' => 1]))->assertSessionHasErrors('email_login')
            ->assertSessionMissing(EmailPasswordAuthService::STRONG_AUTH_SESSION);
        $this->assertAuthenticatedAs($worker);
        $this->signIn('MySite2026', $manager->email)->assertRedirect('/attendance-app')
            ->assertSessionHas(EmailPasswordAuthService::STRONG_AUTH_SESSION, $manager->id);
        $this->assertAuthenticatedAs($manager);
        $this->get('/attendance-app')->assertOk();
        $this->assertSame('worker', $worker->fresh()->access_role);
        $this->assertSame('admin', $manager->fresh()->access_role);
        $this->assertSame('self', $manager->fresh()->access_scope);
    }

    public function test_phone_digits_sign_a_worker_in_for_gate_guidance_without_business_app_access(): void
    {
        $user = $this->employeeUser();

        // 이메일은 앞뒤 공백·대소문자가 달라도 같은 사람으로 읽는다.
        $this->signIn('0072', ' WORKER@YAHOO.COM ')->assertRedirect('/app')
            ->assertSessionHas(WorkerDeviceSession::FLAG, true)
            ->assertSessionMissing(EmailPasswordAuthService::STRONG_AUTH_SESSION);
        $this->assertAuthenticatedAs($user);
        $this->get('/attendance-app')->assertRedirect('/app');

        // 들어왔다고 권한이 달라지지 않는다.
        $this->assertSame('worker', $user->fresh()->access_role);
        $this->assertSame('self', $user->fresh()->access_scope);
        $this->assertNull($user->fresh()->email_verified_at);

        // 넣은 값이 기록에 남으면 그 기록을 보는 사람이 곧 그 사람 열쇠를 갖게 된다.
        $this->assertDatabaseMissing('auth_events', ['note' => '0072']);
    }

    public function test_the_digits_keep_working_after_a_password_is_set(): void
    {
        $user = $this->employeeUser();
        $user->forceFill(['password' => Hash::make('MySite2026'), 'password_set_at' => now()])->save();

        // Ordinary workers retain their legacy login, but it only leads to gate guidance.
        $this->signIn('0072')->assertRedirect('/app');
        $this->assertAuthenticatedAs($user);
        Auth::logout();

        $this->signIn('MySite2026')->assertRedirect('/app');
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_old_digits_stop_working_when_the_phone_number_changes(): void
    {
        // 번호를 바꾼 이유가 폰을 잃어버린 것일 수 있다. 예전 번호가 계속 열쇠면
        // 그 폰을 주운 사람이 계속 들어온다.
        $user = $this->employeeUser();
        $user->employee->update(['phone' => '4805559911']);

        $this->signIn('0072')->assertSessionHasErrors('email_login');
        $this->assertGuest();

        $this->signIn('9911')->assertRedirect('/app');
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_google_manager_uses_a_real_password_when_google_is_unavailable(): void
    {
        $user = $this->employeeUser('site_manager');
        $user->forceFill(['google_id' => 'registered-google',
            'password' => Hash::make('MySite2026'), 'password_set_at' => now()])->save();

        $this->signIn()->assertSessionHasErrors('email_login')
            ->assertSessionMissing(EmailPasswordAuthService::STRONG_AUTH_SESSION);
        $this->assertGuest();
        $this->signIn('MySite2026')->assertRedirect($user->fresh()->landingPath())
            ->assertSessionHas(EmailPasswordAuthService::STRONG_AUTH_SESSION, $user->id);
        $this->assertAuthenticatedAs($user->fresh());

        // 구글 연결은 건드리지 않는다 — 나중에 지메일이 다시 되면 그대로 쓴다.
        $this->assertSame('registered-google', $user->fresh()->google_id);
    }

    public function test_managers_and_foremen_reject_phone_digits_even_after_setting_a_password(): void
    {
        foreach (['site_manager', 'foreman'] as $role) {
            $email = $role.'@example.com';
            $user = $this->employeeUser($role, $email);
            $user->forceFill(['google_id' => 'google-'.$role,
                'password' => Hash::make('MySite2026'), 'password_set_at' => now()])->save();

            $this->signIn('0072', $email)->assertSessionHasErrors('email_login')
                ->assertSessionMissing(EmailPasswordAuthService::STRONG_AUTH_SESSION);
            $this->assertGuest();
            $this->signIn('MySite2026', $email)->assertRedirect($user->fresh()->landingPath())
                ->assertSessionHas(EmailPasswordAuthService::STRONG_AUTH_SESSION, $user->id);
            $this->assertAuthenticatedAs($user->fresh());
            $this->assertSame($role, $user->fresh()->access_role);
            $this->assertSame('self', $user->fresh()->access_scope);
            $this->post('/logout');
        }
    }

    public function test_getting_in_with_the_digits_is_reported_once(): void
    {
        // 4자리는 명부·단톡방에 적혀 있는 값이라 아는 사람이 여럿이다. 상시 열쇠로 쓰는
        // 이상 잠금만으로는 «번호를 아는 사람» 을 막을 수 없으니, 들어온 사실을 보이게 한다.
        $user = $this->employeeUser();

        $this->signIn()->assertRedirect('/app');

        $this->assertDatabaseHas('unified_alerts', [
            'fingerprint' => "signed-in-with-phone-digits:{$user->id}",
            'event_type' => 'signed_in_with_phone_digits',
            'severity' => 'warning',
        ]);

        // 로그인할 때마다 울리면 곧 안 읽는 알림이 된다 — 계정당 한 줄이다.
        Auth::logout();
        $this->signIn();
        $this->assertSame(1, UnifiedAlert::query()
            ->where('fingerprint', "signed-in-with-phone-digits:{$user->id}")->count());
    }

    public function test_signing_in_with_a_real_password_is_not_reported(): void
    {
        $user = $this->employeeUser('admin');
        $user->forceFill(['password' => Hash::make('MySite2026'), 'password_set_at' => now()])->save();

        $this->signIn('MySite2026');

        $this->assertDatabaseMissing('unified_alerts', [
            'fingerprint' => "signed-in-with-phone-digits:{$user->id}",
        ]);
    }

    public function test_buyers_and_superadmins_require_a_real_password_and_receive_strong_session_proof(): void
    {
        foreach (['admin', 'super_admin'] as $role) {
            $email = $role.'@example.com';
            $user = $this->employeeUser($role, $email);
            $user->forceFill(['purchase_buy_enabled' => $role === 'admin',
                'password' => Hash::make('MySite2026'), 'password_set_at' => now()])->save();

            $this->signIn('0072', $email)->assertSessionHasErrors('email_login')
                ->assertSessionMissing(EmailPasswordAuthService::STRONG_AUTH_SESSION);
            $this->assertGuest();

            $this->withSession([WorkerDeviceSession::FLAG => true]);
            $this->signIn('MySite2026', $email)
                ->assertSessionHas(EmailPasswordAuthService::STRONG_AUTH_SESSION, $user->id)
                ->assertSessionMissing(WorkerDeviceSession::FLAG);
            $this->assertAuthenticatedAs($user);
            $this->assertTrue(PurchaseAccess::canBuy($user, request()));
            $this->post('/logout');
        }
    }

    public function test_ordinary_phone_digit_login_does_not_create_remember_cookie_or_retain_strong_proof(): void
    {
        $user = $this->employeeUser();
        $this->withSession([EmailPasswordAuthService::STRONG_AUTH_SESSION => $user->id]);

        $this->signIn()->assertRedirect('/app')
            ->assertSessionMissing(EmailPasswordAuthService::STRONG_AUTH_SESSION)
            ->assertSessionHas(WorkerDeviceSession::FLAG, true)
            ->assertCookieMissing(Auth::guard()->getRecallerName());
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('auth_events', ['user_id' => $user->id, 'event' => 'login_success', 'method' => 'phone4']);

        // A grant made while the person is signed in does not upgrade a phone-only session.
        $user->forceFill(['purchase_buy_enabled' => true])->save();
        $this->assertFalse(PurchaseAccess::canBuy($user, request()));
        $this->savePassword()->assertSessionHasErrors('password');
        $this->assertNull($user->fresh()->password_set_at);
    }

    public function test_explicit_erp_login_reauthenticates_a_weak_manager_instead_of_reusing_phone_digits(): void
    {
        $user = $this->employeeUser('site_manager');
        $user->forceFill(['password' => Hash::make('MySite2026'), 'password_set_at' => now()])->save();
        $this->actingAs($user);
        $this->assertAuthenticatedAs($user);

        // A pre-existing email/phone login is authenticated but has no device flag or strong proof.
        $this->withSession(['url.intended' => '/attendance-app'])
            ->get('/login?erp=1')->assertOk()->assertViewHas('erpLogin', true)
            ->assertSessionHas(EmailPasswordAuthService::ERP_LOGIN_SESSION, true);
        $this->signIn('0072')->assertRedirect(route('login', ['erp' => 1]))
            ->assertSessionHasErrors('email_login')
            ->assertSessionHas(EmailPasswordAuthService::ERP_LOGIN_SESSION, true)
            ->assertSessionMissing(EmailPasswordAuthService::STRONG_AUTH_SESSION);
        $this->assertAuthenticatedAs($user);

        $this->signIn('MySite2026')->assertRedirect('/')
            ->assertSessionHas(EmailPasswordAuthService::STRONG_AUTH_SESSION, $user->id)
            ->assertSessionMissing(EmailPasswordAuthService::ERP_LOGIN_SESSION)
            ->assertSessionMissing('url.intended');
        $this->get('/')->assertOk();
    }

    public function test_legacy_and_device_sessions_cannot_bootstrap_a_buyer_password(): void
    {
        $user = $this->employeeUser('admin');
        $user->forceFill(['purchase_buy_enabled' => true])->save();
        $this->actingAs($user);
        $this->savePassword()->assertSessionHasErrors('password');
        $this->assertNull($user->fresh()->password_set_at);

        $this->withSession([EmailPasswordAuthService::STRONG_AUTH_SESSION => $user->id, WorkerDeviceSession::FLAG => true]);
        $this->savePassword()->assertSessionHasErrors('password');
        $this->assertNull($user->fresh()->password_set_at);

        // A verified Google login can bootstrap a password; merely having google_id cannot.
        $this->withSession([WorkerDeviceSession::FLAG => false]);
        $this->savePassword()->assertRedirect('/');
        $this->assertTrue(Hash::check('MySite2026', $user->fresh()->password));
    }

    public function test_unproven_superadmin_session_cannot_delegate_via_purchase_flags_or_role_promotion(): void
    {
        $user = $this->employeeUser('super_admin');
        $this->actingAs($user);
        $this->get('/login')->assertRedirect('/');
        $service = app(UserAccessService::class);
        $this->assertFalse($service->canManagePurchasingGrants());
        $result = $service->save(['name' => 'New Super', 'email' => 'new-super@example.com',
            'role' => 'super_admin', 'scope' => 'all_sites', 'status' => 'active']);
        $this->assertFalse($result['success']);
        $this->assertArrayHasKey('role', $result['errors']);
        $this->assertDatabaseMissing('users', ['email' => 'new-super@example.com']);

        $this->withSession([EmailPasswordAuthService::STRONG_AUTH_SESSION => $user->id + 1]);
        $this->assertFalse($service->canManagePurchasingGrants());
        $this->assertFalse(PurchaseAccess::canBuy($user, request()));
    }

    /**
     * 예전에 PIN 을 정해 둔 사람도 이메일 + 전화 뒷 4자리로 들어온다.
     *
     * PIN 은 2026-09-23 에 사라졌다(사장님 지시). 그런데 이 문은 «PIN 이 있으면 닫는다»
     * 는 조건을 갖고 있었다 — 그 줄을 남겨 두면 예전에 PIN 을 정해 둔 사람만 조용히
     * 막힌 채 남고, 본인은 이유를 알 수 없다. 남은 pin_hash 는 지워진 기능의 흔적일 뿐
     * 문을 닫는 근거가 아니다.
     */
    public function test_an_old_pin_value_no_longer_closes_the_email_door(): void
    {
        $user = $this->employeeUser();
        $user->forceFill(['google_id' => null, 'pin_hash' => Hash::make('7392')])->save();

        $this->signIn();

        $this->assertAuthenticatedAs($user->fresh());
    }

    public function test_signed_in_google_user_can_set_email_password_without_phone_fallback(): void
    {
        $user = $this->employeeUser('admin');
        $user->forceFill(['google_id' => 'existing-google'])->save();
        // Matching strong proof represents the verified Google callback, not google_id alone.
        $this->withSession([EmailPasswordAuthService::STRONG_AUTH_SESSION => $user->id])
            ->actingAs($user)->get('/auth/password/setup')->assertOk();
        $this->savePassword()->assertRedirect('/');
        $this->assertSame('existing-google', $user->fresh()->google_id);
        Auth::logout();
        $this->signIn('MySite2026')->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_inactive_users_and_unlinked_or_mismatched_contact_details_are_rejected(): void
    {
        $user = $this->employeeUser();
        foreach (['pending', 'suspended', 'disabled'] as $status) {
            $user->forceFill(['account_status' => $status])->save();
            $this->signIn()->assertSessionHasErrors('email_login');
            $this->assertGuest();
        }
        $user->forceFill(['account_status' => 'active'])->save();
        $user->employee->update(['email' => 'different@example.com']);
        $this->signIn()->assertSessionHasErrors('email_login');
        $user->employee->update(['email' => $user->email, 'phone' => null]);
        $this->signIn('')->assertSessionHasErrors('password');
        $this->signIn()->assertSessionHasErrors('email_login');
        $user->forceFill(['employee_id' => null])->save();
        $this->signIn()->assertSessionHasErrors('email_login');
        $this->assertGuest();
    }

    public function test_employee_registration_alone_does_not_create_login_or_grant_role(): void
    {
        $user = $this->employeeUser();
        $user->delete();
        $this->signIn()->assertSessionHasErrors('email_login');
        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_five_failed_attempts_lock_account_across_ip_addresses_for_fifteen_minutes(): void
    {
        $user = $this->employeeUser();
        for ($i = 1; $i <= 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$i]);
            $this->signIn('9999')->assertSessionHasErrors('email_login');
        }
        $this->assertTrue($user->fresh()->password_login_locked_until->isFuture());
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.100']);
        $this->signIn()->assertSessionHasErrors('email_login');
        $this->travel(16)->minutes();
        // 4자리는 10,000 가지뿐이다. 이 잠금이 «전부 시도하면 언젠가 열린다» 를 막는다
        // (5회/15분이면 다 해보는 데 500시간이 걸린다).
        $this->signIn()->assertRedirect('/app');
        $this->assertSame(0, $user->fresh()->password_login_failures);
        $this->assertAuthenticatedAs($user->fresh());
    }

    public function test_nobody_can_set_a_password_without_signing_in_first(): void
    {
        // 비밀번호 설정 화면은 «들어온 사람» 만 쓴다. 로그인하지 않고 여기에 바로 던지면
        // 이메일만 아는 사람이 남의 비밀번호를 정해 버릴 수 있다.
        $user = $this->employeeUser();

        $this->get('/auth/password/setup')->assertRedirect('/login');
        $this->savePassword()->assertRedirect('/login');

        $this->assertNull($user->fresh()->password_set_at);
        $this->assertGuest();
    }

    /**
     * 심어 놓은 «비밀번호 설정 세션» 으로는 아무것도 못 한다.
     *
     * 예전에는 4자리를 맞히면 서버가 5분짜리 설정 세션을 내줬고, 그 세션을 복사해
     * 두었다가 나중에 다시 쓰는 것이 위험이었다. 4자리가 바로 로그인이 된 지금은
     * 그 세션을 서버가 아예 내주지 않는다 — 그래도 <b>손으로 만들어 넣는</b> 길은
     * 여전히 막혀 있어야 한다. 로그인하지 않았으면 비밀번호를 정할 수 없다.
     */
    public function test_a_planted_setup_session_cannot_set_a_password(): void
    {
        $user = $this->employeeUser();
        $this->signIn();
        $this->savePassword();
        Auth::logout();

        $this->withSession([EmailPasswordAuthService::SETUP_SESSION => [
            'user_id' => $user->id,
            'expires_at' => now()->addMinutes(5)->timestamp,
            'contact' => 'forged',
        ]]);
        $this->savePassword('Attacker2026')->assertRedirect('/login');

        $this->assertTrue(Hash::check('MySite2026', $user->fresh()->password));
        $this->assertGuest();
    }

    public function test_a_suspended_account_cannot_get_in_or_set_a_password(): void
    {
        $user = $this->employeeUser();
        $this->signIn();
        $this->assertAuthenticatedAs($user->fresh());

        // 정지된 뒤에는 이미 열려 있던 화면으로도 비밀번호를 정할 수 없다.
        $user->forceFill(['account_status' => 'suspended'])->save();
        $this->savePassword();
        $this->assertNull($user->fresh()->password_set_at);

        Auth::logout();
        $this->signIn()->assertSessionHasErrors('email_login');
        $this->assertGuest();
    }

    public function test_password_requires_letters_numbers_and_matching_confirmation(): void
    {
        $user = $this->employeeUser();
        $this->signIn();

        foreach (['0072', 'abcdefgh', '12345678'] as $password) {
            $this->savePassword($password)->assertSessionHasErrors('password');
        }
        $this->post('/auth/password/setup', ['password' => 'MySite2026', 'password_confirmation' => 'Other2026'])
            ->assertSessionHasErrors('password');

        // 약한 값은 하나도 저장되지 않았다.
        $this->assertNull($user->fresh()->password_set_at);
    }

    public function test_password_change_requires_current_password(): void
    {
        $user = $this->employeeUser();
        $user->forceFill(['password' => 'MySite2026', 'password_set_at' => now()])->save();
        $this->actingAs($user)->get('/auth/password/setup')->assertSee('current_password');
        $this->savePassword('NewSite2026')->assertSessionHasErrors('current_password');
        $this->post('/auth/password/setup', [
            'current_password' => 'wrong', 'password' => 'NewSite2026', 'password_confirmation' => 'NewSite2026',
        ])->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check('MySite2026', $user->fresh()->password));
        $this->post('/auth/password/setup', [
            'current_password' => 'MySite2026', 'password' => 'NewSite2026', 'password_confirmation' => 'NewSite2026',
        ])->assertRedirect('/app');
        $this->assertTrue(Hash::check('NewSite2026', $user->fresh()->password));
    }

    public function test_placeholder_password_is_not_a_valid_login_and_bad_password_is_not_flashed(): void
    {
        $this->employeeUser();
        $this->signIn('password')->assertSessionHasErrors('email_login')->assertSessionMissing('_old_input.password');
        $this->assertGuest();
    }

    public function test_active_manager_without_google_cannot_bootstrap_a_password_using_phone_digits(): void
    {
        $user = $this->employeeUser('site_manager', 'manager@outlook.com');
        $this->signIn('0072', 'manager@outlook.com')->assertSessionHasErrors('email_login')
            ->assertSessionMissing(EmailPasswordAuthService::STRONG_AUTH_SESSION);
        $this->assertGuest();
        $this->savePassword()->assertRedirect('/login');
        $this->actingAs($user);
        $this->savePassword()->assertSessionHasErrors('password');
        $this->assertNull($user->fresh()->password_set_at);
        $this->assertSame('site_manager', $user->fresh()->access_role);
        $this->assertSame('self', $user->fresh()->access_scope);
    }

    public function test_existing_password_cannot_bypass_suspension_or_employee_offboarding(): void
    {
        $user = $this->employeeUser();
        $user->forceFill(['password' => 'MySite2026', 'password_set_at' => now(), 'account_status' => 'suspended'])->save();
        $this->signIn('MySite2026')->assertSessionHasErrors('email_login');
        $user->forceFill(['account_status' => 'active'])->save();
        $user->employee->update(['employment_status' => 'inactive']);
        $this->signIn('MySite2026')->assertSessionHasErrors('email_login');
        $this->assertGuest();
    }

    public function test_ip_throttle_limits_attempts_against_unknown_accounts(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->signIn('9999', 'unknown'.$i.'@example.com')->assertRedirect('/login');
        }
        $this->signIn('9999', 'unknown@example.com')->assertStatus(429);
    }
}
