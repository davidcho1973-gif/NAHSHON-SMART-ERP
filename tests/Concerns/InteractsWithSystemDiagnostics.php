<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Services\Auth\EmailPasswordAuthService;
use Illuminate\Testing\TestResponse;

trait InteractsWithSystemDiagnostics
{
    protected function getSystemDiagnostics(): TestResponse
    {
        $user = User::factory()->create([
            'access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active',
        ]);

        return $this->actingAs($user)
            ->withSession([EmailPasswordAuthService::STRONG_AUTH_SESSION => $user->id])
            ->getJson('/system/diagnostics');
    }
}
