<?php

namespace Tests\Feature;

use App\Jobs\SyncMailboxJob;
use App\Models\ChatDriveDestination;
use App\Models\Company;
use App\Models\MailboxConnection;
use App\Models\User;
use App\Services\Communication\ChatDriveArchive;
use App\Services\Mail\MicrosoftMailboxClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ChatSharedDriveAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private MailboxConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        config(['services.microsoft_mail.client_id' => 'synthetic-id', 'services.microsoft_mail.client_secret' => 'synthetic-secret']);
        $company = Company::create(['name' => 'Shared drive', 'code' => 'SHARED', 'status' => 'active']);
        $this->owner = User::factory()->create(['access_role' => 'super_admin', 'account_status' => 'active']);
        $this->connection = MailboxConnection::create(['user_id' => $this->owner->id, 'company_id' => $company->id,
            'provider' => 'microsoft', 'provider_user_id' => 'same-account', 'email' => 'owner@example.test',
            'access_token' => 'old-token', 'refresh_token' => 'old-refresh', 'token_expires_at' => now()->addHour(),
            'status' => 'active', 'granted_scopes' => 'Files.ReadWrite', 'selected_folders' => ['inbox'], 'sync_cursor' => 'existing-cursor']);
    }

    public function test_drive_settings_render_content_versioned_assets(): void
    {
        // Cloud assets share a normalized 1980 mtime and are cached immutable for
        // a year. A timestamp URL left the new form running the previous script.
        $response = $this->actingAsPersonalAppUser($this->owner)->get(route('communication.drive'))->assertOk();
        foreach (['js/chat-drive.js', 'css/chat-messenger.css'] as $asset) {
            $response->assertSee($asset.'?v='.hash_file('sha256', public_path($asset)), false);
        }
    }

    private function connect(): string
    {
        $response = $this->actingAsPersonalAppUser($this->owner)->get('/email-ai/microsoft/connect?shared_drive=1&connection_id='.$this->connection->id)->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertContains('Files.ReadWrite.All', explode(' ', $query['scope']));
        $this->assertSame('select_account', $query['prompt']);

        return $query['state'];
    }

    private function token(string $identity = 'same-account', string $scope = 'Mail.Read Files.ReadWrite Files.ReadWrite.All'): void
    {
        Http::fake(['*/oauth2/v2.0/token' => Http::response(['access_token' => 'new-token', 'scope' => $scope, 'expires_in' => 3600]),
            ChatDriveArchive::GRAPH.'/me?*' => Http::response(['id' => $identity, 'mail' => 'owner@example.test'])]);
    }

    public function test_shared_consent_preserves_company_mail_preferences_and_does_not_enable_archiving(): void
    {
        $state = $this->connect();
        $before = $this->connection->only(['company_id', 'selected_folders', 'sync_cursor', 'provider_user_id']);
        $this->token();
        $this->get('/email-ai/microsoft/callback?'.http_build_query(['state' => $state, 'code' => 'synthetic-code']))
            ->assertRedirect(route('communication.drive'))->assertSessionHas('drive_notice');
        $fresh = $this->connection->fresh();
        $this->assertSame($before, $fresh->only(array_keys($before)));
        $this->assertSame('new-token', $fresh->access_token);
        $this->assertSame('old-refresh', $fresh->refresh_token);
        $this->assertSame(0, ChatDriveDestination::count());
        Queue::assertNotPushed(SyncMailboxJob::class);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/token')
            && in_array('Files.ReadWrite.All', explode(' ', $request['scope']), true));
    }

    public function test_private_email_and_personal_archive_do_not_request_shared_access(): void
    {
        foreach ([false, true] as $archive) {
            parse_str(parse_url(app(MicrosoftMailboxClient::class)->authorizationUrl('state', $archive), PHP_URL_QUERY), $query);
            $this->assertNotContains('Files.ReadWrite.All', explode(' ', $query['scope']));
            $this->assertSame($archive, in_array('Files.ReadWrite', explode(' ', $query['scope']), true));
        }
    }

    public function test_wrong_microsoft_account_cannot_replace_the_existing_connection(): void
    {
        $state = $this->connect();
        $this->token('different-account');
        $this->get('/email-ai/microsoft/callback?'.http_build_query(['state' => $state, 'code' => 'synthetic-code']))->assertUnprocessable();
        $this->assertSame('old-token', $this->connection->fresh()->access_token);
    }

    public function test_missing_shared_scope_does_not_replace_the_existing_token(): void
    {
        $state = $this->connect();
        $this->token(scope: 'Files.ReadWrite');
        $this->get('/email-ai/microsoft/callback?'.http_build_query(['state' => $state, 'code' => 'synthetic-code']))->assertUnprocessable();
        $this->assertSame('old-token', $this->connection->fresh()->access_token);
    }

    public function test_cancelled_consent_returns_to_settings_without_external_requests(): void
    {
        $state = $this->connect();
        $this->get('/email-ai/microsoft/callback?'.http_build_query(['state' => $state, 'error' => 'access_denied']))
            ->assertRedirect(route('communication.drive'))->assertSessionHas('drive_error');
        $this->assertSame('old-token', $this->connection->fresh()->access_token);
        Http::assertNothingSent();
    }

    public function test_callback_rechecks_authority_and_validates_state_before_token_exchange(): void
    {
        $state = $this->connect();
        $this->get('/email-ai/microsoft/callback?state=wrong&code=synthetic')->assertStatus(419);
        $state = $this->connect();
        $this->owner->update(['account_status' => 'suspended']);
        $this->get('/email-ai/microsoft/callback?'.http_build_query(['state' => $state, 'code' => 'synthetic']))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_only_the_connection_owner_with_company_management_access_can_request_consent(): void
    {
        $other = User::factory()->create(['access_role' => 'foreman', 'account_status' => 'active']);
        $url = '/email-ai/microsoft/connect?shared_drive=1&connection_id='.$this->connection->id;
        $this->actingAsPersonalAppUser($other)->get($url)->assertForbidden();
        $other->update(['access_role' => 'super_admin']);
        $this->actingAsPersonalAppUser($other)->get($url)->assertNotFound();
        $company = Company::create(['name' => 'Other', 'code' => 'OTHER']);
        $this->owner->forceFill(['access_role' => 'admin', 'job_role' => 'office', 'job_permissions' => ['system' => ['edit']],
            'access_scope' => 'company', 'allowed_company_id' => $company->id])->save();
        $this->actingAsPersonalAppUser($this->owner)->get($url)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_lookup_resolves_a_shortcut_omitted_from_the_root_listing_to_its_sharepoint_identity(): void
    {
        $this->connection->update(['granted_scopes' => 'Files.ReadWrite.All']);
        $path = 'Communication site - 회사 공용';
        Http::fake([
            ChatDriveArchive::GRAPH.'/me/drive/root:/'.rawurlencode($path) => Http::response(['id' => 'local-shortcut', 'name' => $path,
                'remoteItem' => ['id' => 'library-root', 'parentReference' => ['driveId' => 'shared-drive'], 'root' => [], 'folder' => []]]),
            ChatDriveArchive::GRAPH.'/drives/shared-drive/items/library-root' => Http::response(['id' => 'library-root', 'name' => '회사 공용', 'root' => [], 'folder' => []]),
            ChatDriveArchive::GRAPH.'/drives/shared-drive/items/library-root/children?*' => Http::response(['value' => [
                ['id' => 'chat-folder', 'name' => '채팅자료', 'folder' => []],
                ['id' => 'another-shortcut', 'name' => 'Shared without remote name', 'remoteItem' => ['id' => 'remote-child', 'folder' => [], 'parentReference' => ['driveId' => 'another-drive']]],
            ]]),
        ]);
        $this->actingAsPersonalAppUser($this->owner)->getJson(route('communication.drive.folders', ['connection_id' => $this->connection->id, 'path' => $path]))
            ->assertOk()->assertJsonPath('current.id', 'library-root')->assertJsonPath('current.drive_id', 'shared-drive')
            ->assertJsonPath('current.is_root', true)->assertJsonPath('folders.0.id', 'chat-folder')
            ->assertJsonPath('folders.1.name', 'Shared without remote name')->assertJsonPath('folders.1.drive_id', 'another-drive');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'sharedWithMe') || $request->method() !== 'GET');
    }

    public function test_shared_library_root_cannot_be_activated_and_denied_access_does_not_leak_provider_details(): void
    {
        Http::fake([ChatDriveArchive::GRAPH.'/drives/shared/items/root' => Http::response(['id' => 'root', 'name' => 'Library', 'root' => [], 'folder' => []]),
            '*' => Http::response(['error' => ['message' => 'private-provider-detail']], 403)]);
        $this->actingAsPersonalAppUser($this->owner)->postJson(route('communication.drive.store'),
            ['connection_id' => $this->connection->id, 'drive_id' => 'shared', 'folder_id' => 'root'])->assertUnprocessable();
        $this->getJson(route('communication.drive.folders', ['connection_id' => $this->connection->id, 'path' => 'Shared']))
            ->assertUnprocessable()->assertDontSee('private-provider-detail');
        $this->assertSame(0, ChatDriveDestination::count());
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }
}
