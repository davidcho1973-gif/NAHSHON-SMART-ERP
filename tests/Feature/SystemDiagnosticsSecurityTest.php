<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\EmailPasswordAuthService;
use App\Support\AccessPolicy;
use App\Support\WorkerDeviceSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SystemDiagnosticsSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_probe_has_an_exact_allowlist_without_querying_business_data(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $response = $this->getJson('/build-version')->assertOk();

        $this->assertSame(['commit', 'commit_short', 'built_at', 'checked_at', 'diagnostics'], array_keys($response->json()));
        $response->assertJsonPath('diagnostics.restricted', true)
            ->assertJsonPath('diagnostics.path', '/system/diagnostics');
        $this->assertSame([], $queries, 'Anonymous deployment probes must not query the database.');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_public_probe_does_not_expand_for_an_authenticated_administrator(): void
    {
        $user = $this->administrator();
        $response = $this->actingAs($user)
            ->withSession([EmailPasswordAuthService::STRONG_AUTH_SESSION => $user->id])
            ->getJson('/build-version')->assertOk();

        foreach (['ai', 'queue', 'org', 'mail', 'scheduler', 'migrations', 'storage', 'domain', 'push', 'env', 'has'] as $field) {
            $this->assertArrayNotHasKey($field, $response->json());
        }
    }

    public function test_guest_cannot_read_detailed_diagnostics(): void
    {
        $this->getJson('/system/diagnostics')->assertUnauthorized();
    }

    #[DataProvider('deniedAccounts')]
    public function test_roles_and_scopes_cannot_bypass_the_global_admin_boundary(string $role, string $scope): void
    {
        $user = $this->administrator(['access_role' => $role, 'access_scope' => $scope]);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->actingAs($user)
            ->withSession([EmailPasswordAuthService::STRONG_AUTH_SESSION => $user->id])
            ->getJson('/system/diagnostics')->assertForbidden();

        $this->assertDoesNotMatchRegularExpression('/ai_usage_logs|system_heartbeats|report_recipients|failed_jobs/i', implode(' ', $queries));
    }

    public static function deniedAccounts(): array
    {
        return [
            'viewer with broad scope' => ['viewer', 'all_sites'],
            'payroll is not a system administrator' => ['payroll', 'all_sites'],
            'site manager with broad scope' => ['site_manager', 'all_sites'],
            'vendor administrator' => ['vendor_admin', 'all_sites'],
            'site-limited administrator' => ['admin', 'site'],
            'company-limited administrator' => ['admin', 'company'],
            'restricted super administrator' => ['super_admin', 'site'],
        ];
    }

    public function test_administrator_needs_a_strong_login_and_not_a_device_session(): void
    {
        $user = $this->administrator();
        $this->actingAs($user)->getJson('/system/diagnostics')->assertForbidden();

        $this->withSession([
            EmailPasswordAuthService::STRONG_AUTH_SESSION => $user->id,
            WorkerDeviceSession::FLAG => true,
        ])->getJson('/system/diagnostics')->assertForbidden();
    }

    public function test_job_specific_admin_cannot_expand_its_boundary_with_legacy_global_grants(): void
    {
        $user = $this->administrator([
            'job_role' => 'office',
            'job_permissions' => ['system' => ['view', 'edit'], 'finance' => ['view', 'edit']],
        ]);
        $this->assertFalse(AccessPolicy::canViewSystemDiagnostics($user));
        $this->actingAs($user)
            ->withSession([EmailPasswordAuthService::STRONG_AUTH_SESSION => $user->id])
            ->getJson('/system/diagnostics')->assertForbidden();
    }

    public function test_global_super_admin_remains_authorized_with_a_job_profile(): void
    {
        $user = $this->administrator(['access_role' => 'super_admin', 'job_role' => 'office']);
        $this->assertTrue(AccessPolicy::canViewSystemDiagnostics($user));
        $this->actingAs($user)
            ->withSession([EmailPasswordAuthService::STRONG_AUTH_SESSION => $user->id])
            ->getJson('/system/diagnostics')->assertOk();
    }

    public function test_diagnostics_remain_available_to_authorized_admins_without_writes_or_public_cache(): void
    {
        $user = $this->administrator();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $response = $this->actingAs($user)
            ->withSession([EmailPasswordAuthService::STRONG_AUTH_SESSION => $user->id])
            ->getJson('/system/diagnostics')->assertOk();

        $response->assertJsonStructure(['ai' => ['spend_30d'], 'queue', 'scheduler', 'migrations', 'org']);
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertContains('Cookie', $response->headers->all('Vary'));
        foreach ($queries as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|alter|create|drop|truncate)\b/i', $query);
        }
    }

    public function test_removing_admin_scope_revokes_access_with_the_same_strong_login(): void
    {
        $user = $this->administrator();
        $this->actingAs($user)
            ->withSession([EmailPasswordAuthService::STRONG_AUTH_SESSION => $user->id])
            ->getJson('/system/diagnostics')->assertOk();

        $user->update(['access_scope' => 'site']);
        $this->getJson('/system/diagnostics')->assertForbidden();
    }

    public function test_a_suspended_administrator_cannot_read_diagnostics(): void
    {
        $user = $this->administrator(['account_status' => 'suspended']);
        $response = $this->actingAs($user)
            ->withSession([EmailPasswordAuthService::STRONG_AUTH_SESSION => $user->id])
            ->getJson('/system/diagnostics');

        $this->assertContains($response->status(), [401, 403]);
        $this->assertArrayNotHasKey('ai', $response->json());
    }

    private function administrator(array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'access_role' => 'admin', 'access_scope' => 'all_sites', 'account_status' => 'active',
        ], $overrides));
    }
}
