<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Services\Auth\EmailPasswordAuthService;
use App\Support\Org;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InitialAdministratorSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'initial-admin@example.test';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'smart_company.seed_admin' => false,
            'smart_company.admin_email' => null,
            'smart_company.admin_name' => null,
            'smart_company.admin_password' => null,
            'org.admin_email' => null,
            'org.name' => 'Synthetic setup company',
            'org.code' => 'SYNTH-INITIAL',
        ]);
        Org::forget();
    }

    protected function tearDown(): void
    {
        Org::forget();
        parent::tearDown();
    }

    public function test_default_seed_creates_business_reference_data_without_an_account(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseHas('companies', ['code' => 'SYNTH-INITIAL', 'company_type' => Company::TYPE_OWN]);
    }

    public function test_explicit_local_fixture_creates_a_hashed_password_account_and_can_sign_in(): void
    {
        $password = $this->configureFixture();
        $this->seed(DatabaseSeeder::class);
        $user = User::query()->where('email', self::EMAIL)->sole();

        $this->assertTrue(Hash::check($password, $user->password));
        $this->assertNotNull($user->password_set_at);
        $this->assertSame('super_admin', $user->access_role);
        $this->post('/auth/password/login', ['email' => self::EMAIL, 'password' => $password])
            ->assertRedirect()->assertSessionHas(EmailPasswordAuthService::STRONG_AUTH_SESSION, $user->id);
        $this->assertAuthenticatedAs($user);
    }

    public function test_fixture_settings_alone_do_not_enable_account_creation(): void
    {
        $this->configureFixture();
        config(['smart_company.seed_admin' => false]);
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_reseed_preserves_existing_password_permissions_status_and_login_state(): void
    {
        $this->configureFixture();
        foreach ([['super_admin', 'active', 'all_sites'], ['viewer', 'suspended', 'self']] as $index => [$role, $status, $scope]) {
            $email = 'existing-'.$index.'@example.test';
            $user = User::factory()->create(['email' => Str::upper($email), 'access_role' => $role,
                'access_scope' => $scope, 'account_status' => $status]);
            $user->forceFill(['password' => Hash::make(Str::password(32)), 'password_set_at' => now()->subDays(2),
                'remember_token' => Str::random(60), 'password_login_failures' => 3,
                'password_login_locked_until' => now()->addMinutes(10)])->save();
            $before = $user->fresh()->getRawOriginal();
            config(['smart_company.admin_email' => $email, 'smart_company.admin_name' => 'Must not replace the name',
                'smart_company.admin_password' => Str::password(32)]);

            $this->seed(DatabaseSeeder::class);

            $this->assertTrue($before === $user->fresh()->getRawOriginal(), 'A repeated seed changed an existing account.');
        }
        $this->assertDatabaseCount('users', 2);
    }

    public function test_enabled_fixture_with_missing_settings_fails_without_creating_an_account(): void
    {
        foreach (['admin_email', 'admin_name', 'admin_password'] as $missing) {
            $this->configureFixture();
            config(['smart_company.'.$missing => null]);
            try {
                app(DatabaseSeeder::class)->run();
                $this->fail('An incomplete explicitly enabled fixture must fail validation.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('users', 0);
            }
        }
    }

    public function test_forced_seed_in_deployed_environments_never_creates_an_account_from_fixture_settings(): void
    {
        $this->configureFixture();
        $environment = $this->app->environment();
        try {
            foreach (['production', 'staging'] as $deployedEnvironment) {
                $this->app->instance('env', $deployedEnvironment);
                $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])->assertSuccessful();
                $this->assertDatabaseCount('users', 0);
            }
        } finally {
            $this->app->instance('env', $environment);
        }
        $this->assertDatabaseHas('companies', ['code' => 'SYNTH-INITIAL']);
    }

    public function test_google_initial_account_requires_verified_google_login_before_choosing_a_password(): void
    {
        $this->artisan('org:provision', ['--admin' => self::EMAIL])->assertSuccessful();
        $user = User::query()->where('email', self::EMAIL)->sole();
        $this->assertNull($user->password_set_at);
        $this->assertNull($user->email_verified_at);
        $this->assertNull($user->google_id);
        $this->post('/auth/password/login', ['email' => self::EMAIL, 'password' => Str::password(32)])
            ->assertSessionHasErrors('email_login');
        $this->assertGuest();

        $this->fakeGoogleProfiles();
        $this->withSession(['google_oauth_state' => 'synthetic-unverified-state'])
            ->get('/auth/google/callback?state=synthetic-unverified-state&code=synthetic-code')
            ->assertRedirect('/login')->assertSessionHasErrors('google');
        $this->assertGuest();
        $this->assertNull($user->fresh()->google_id);

        $this->withSession(['google_oauth_state' => 'synthetic-verified-state'])
            ->get('/auth/google/callback?state=synthetic-verified-state&code=synthetic-code')
            ->assertRedirect()->assertSessionHas(EmailPasswordAuthService::STRONG_AUTH_SESSION, $user->id);
        $this->assertAuthenticatedAs($user->fresh());
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertNull($user->fresh()->password_set_at);
        Http::assertSentCount(4);

        $password = Str::password(32);
        $this->post('/auth/password/setup', ['password' => $password, 'password_confirmation' => $password])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($user->fresh()->password_set_at);
        $this->assertTrue(Hash::check($password, $user->fresh()->password));
    }

    public function test_explicit_provisioning_does_not_promote_or_reactivate_an_existing_account(): void
    {
        $user = User::factory()->create(['email' => Str::upper(self::EMAIL), 'access_role' => 'viewer',
            'access_scope' => 'self', 'account_status' => 'suspended']);
        $before = $user->fresh()->getRawOriginal();

        $this->artisan('org:provision', ['--admin' => self::EMAIL])->assertFailed();

        $this->assertTrue($before === $user->fresh()->getRawOriginal(), 'Initial setup changed an existing account.');
        $this->assertDatabaseCount('users', 1);
    }

    public function test_existing_administrator_blocks_another_initial_account_in_both_entry_points(): void
    {
        User::factory()->create(['email' => 'existing-owner@example.test', 'access_role' => 'super_admin',
            'account_status' => 'suspended']);
        $this->configureFixture();
        $this->seed(DatabaseSeeder::class);
        $this->artisan('org:provision', ['--admin' => self::EMAIL])->assertFailed();

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);
    }

    public function test_dry_run_and_repeated_provisioning_do_not_mutate_accounts(): void
    {
        $this->artisan('org:provision', ['--admin' => self::EMAIL, '--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('companies', 0);

        $this->artisan('org:provision', ['--admin' => self::EMAIL])->assertSuccessful();
        $user = User::query()->where('email', self::EMAIL)->sole();
        $before = $user->getRawOriginal();
        $this->artisan('org:provision', ['--admin' => self::EMAIL])->assertSuccessful();

        $this->assertTrue($before === $user->fresh()->getRawOriginal(), 'Repeated initial setup changed the account.');
        $this->assertDatabaseCount('users', 1);
    }

    public function test_invalid_initial_email_is_rejected(): void
    {
        $this->artisan('org:provision', ['--admin' => 'not-an-email'])->assertFailed();
        $this->assertDatabaseCount('users', 0);
    }

    private function configureFixture(): string
    {
        $password = Str::password(32);
        config(['smart_company.seed_admin' => true, 'smart_company.admin_email' => self::EMAIL,
            'smart_company.admin_name' => 'Synthetic initial administrator', 'smart_company.admin_password' => $password]);

        return $password;
    }

    private function fakeGoogleProfiles(): void
    {
        config(['services.google.client_id' => 'synthetic-client', 'services.google.client_secret' => Str::random(32),
            'services.google.redirect' => 'http://localhost/auth/google/callback',
            'services.google.token_url' => 'https://oauth.example.test/token',
            'services.google.userinfo_url' => 'https://oauth.example.test/profile']);
        Http::fake([
            'https://oauth.example.test/token' => Http::response(['access_token' => Str::random(32)]),
            'https://oauth.example.test/profile' => Http::sequence()
                ->push(['sub' => 'synthetic-google-subject', 'email' => self::EMAIL, 'email_verified' => false])
                ->push(['sub' => 'synthetic-google-subject', 'email' => self::EMAIL, 'email_verified' => true]),
        ]);
    }
}
