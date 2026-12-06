<?php

namespace Tests\Feature;

use App\Models\MicrosoftFileConnection;
use App\Models\User;
use App\Services\Storage\MicrosoftFileClient;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class MicrosoftFileClientTest extends TestCase
{
    use RefreshDatabase;

    private MicrosoftFileClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.microsoft_files.client_id' => 'files-client',
            'services.microsoft_files.client_secret' => 'files-secret',
            'services.microsoft_mail.client_id' => 'separate-mail-client',
            'app.url' => 'https://erp.example.test',
        ]);
        Http::preventStrayRequests();
        $this->client = app(MicrosoftFileClient::class);
    }

    public function test_personal_consent_uses_pkce_and_never_requests_mail_or_shared_site_permissions(): void
    {
        // RFC 7636 example verifies the actual SHA256/base64url transform.
        $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
        $url = $this->client->authorizationUrl('one-time-state', $verifier);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertStringStartsWith('https://login.microsoftonline.com/consumers/oauth2/v2.0/authorize?', $url);
        $this->assertSame('files-client', $query['client_id']);
        $this->assertSame('https://erp.example.test/personal-drive/microsoft/callback', $query['redirect_uri']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', $query['code_challenge']);
        $this->assertSame('one-time-state', $query['state']);
        $this->assertSame(MicrosoftFileClient::SCOPES, $query['scope']);
        $this->assertStringNotContainsString('Mail.', $query['scope']);
        $this->assertStringNotContainsString('Files.ReadWrite.All', $query['scope']);
        $this->assertStringNotContainsString($verifier, $url);
        $this->assertStringNotContainsString('files-secret', $url);
        $this->assertRuntimeFailure(fn () => $this->client->authorizationUrl('state', 'too-short'));
        Http::assertNothingSent();
    }

    public function test_code_exchange_sends_verifier_only_to_the_personal_token_endpoint(): void
    {
        Http::fake(['*/oauth2/v2.0/token' => Http::response(['access_token' => 'access', 'refresh_token' => 'refresh',
            'scope' => MicrosoftFileClient::SCOPES, 'expires_in' => 3600])]);
        $verifier = str_repeat('v', 64);
        $result = $this->client->exchangeCode('authorization-code', $verifier);
        $this->assertSame('access', $result['access_token']);
        Http::assertSent(fn ($request) => $request->url() === 'https://login.microsoftonline.com/consumers/oauth2/v2.0/token'
            && $request['client_id'] === 'files-client' && $request['client_secret'] === 'files-secret'
            && $request['code_verifier'] === $verifier && $request['scope'] === MicrosoftFileClient::SCOPES
            && $request['redirect_uri'] === $this->client->redirectUri());
    }

    public function test_missing_file_permission_or_provider_error_is_sanitized(): void
    {
        Http::fake(['*/oauth2/v2.0/token' => Http::sequence()
            ->push(['access_token' => 'sensitive-token', 'scope' => 'User.Read'])
            ->push(['error' => 'invalid_grant', 'error_description' => 'sensitive-token private@example.test'], 400)]);
        for ($i = 0; $i < 2; $i++) {
            $error = $this->assertRuntimeFailure(fn () => $this->client->exchangeCode('code', str_repeat('v', 64)));
            $this->assertStringNotContainsString('sensitive-token', $error->getMessage());
            $this->assertStringNotContainsString('private@example.test', $error->getMessage());
            $this->assertNull($error->getPrevious());
        }
    }

    public function test_tokens_are_encrypted_hidden_and_existing_identity_cannot_be_reassigned(): void
    {
        $connection = $this->connection();
        $row = DB::table('microsoft_file_connections')->find($connection->id);
        $this->assertNotSame('old-access', $row->access_token);
        $this->assertNotSame('old-refresh', $row->refresh_token);
        $this->assertSame('old-access', $connection->fresh()->access_token);
        $this->assertArrayNotHasKey('access_token', $connection->toArray());
        $this->assertArrayNotHasKey('refresh_token', $connection->toArray());
        foreach (['user_id' => User::factory()->create()->id, 'provider_user_id' => 'another-person', 'drive_id' => 'another-drive'] as $key => $value) {
            $copy = $connection->fresh();
            $this->assertRuntimeFailure(fn () => $copy->forceFill([$key => $value])->save());
            $this->assertSame($connection->$key, $connection->fresh()->$key);
        }
        $connection->update(['selected_folder_id' => 'chosen-folder', 'selected_folder_name' => 'Selected']);
        $this->assertSame('chosen-folder', $connection->fresh()->selected_folder_id);
    }

    public function test_request_rechecks_current_owner_status_scope_and_client_instead_of_stale_model(): void
    {
        $connection = $this->connection();
        foreach ([['status' => 'disconnected'], ['client_id' => 'another-app'], ['granted_scopes' => 'User.Read']] as $changes) {
            DB::table('microsoft_file_connections')->where('id', $connection->id)->update($changes);
            $this->assertRuntimeFailure(fn () => $this->client->request($connection));
            DB::table('microsoft_file_connections')->where('id', $connection->id)->update([
                'status' => 'active', 'client_id' => 'files-client', 'granted_scopes' => MicrosoftFileClient::SCOPES,
            ]);
        }
        $connection->load('user');
        $connection->user->update(['account_status' => 'suspended']);
        $this->assertRuntimeFailure(fn () => $this->client->request($connection));
        Http::assertNothingSent();
    }

    public static function conflictingIdentities(): array
    {
        return [
            'same Microsoft account' => [['drive_id' => 'another-drive']],
            'same drive' => [['provider_user_id' => 'another-provider-id']],
        ];
    }

    #[DataProvider('conflictingIdentities')]
    public function test_database_prevents_two_erp_owners_claiming_the_same_account_or_drive(array $changes): void
    {
        $this->connection();
        $this->expectException(QueryException::class);
        $this->connection($changes);
    }

    public function test_disconnect_erases_tokens_without_changing_identity_or_selected_folder(): void
    {
        $connection = $this->connection(['selected_folder_id' => 'selected-folder']);
        $connection->update(['access_token' => null, 'refresh_token' => null, 'token_expires_at' => null, 'status' => 'disconnected']);
        $fresh = $connection->fresh();
        $this->assertNull($fresh->access_token);
        $this->assertNull($fresh->refresh_token);
        $this->assertSame('owner-id', $fresh->provider_user_id);
        $this->assertSame('own-drive', $fresh->drive_id);
        $this->assertSame('selected-folder', $fresh->selected_folder_id);
        $this->assertRuntimeFailure(fn () => $this->client->request($connection));
        Http::assertNothingSent();
    }

    public function test_refresh_rotates_tokens_and_a_stale_second_request_reuses_the_new_token(): void
    {
        $connection = $this->connection(['token_expires_at' => now()->subMinute()]);
        $stale = $connection->fresh();
        Http::fake([
            '*/oauth2/v2.0/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh',
                'expires_in' => 3600, 'scope' => MicrosoftFileClient::SCOPES]),
            MicrosoftFileClient::GRAPH.'/me' => Http::response(['id' => 'owner-id']),
        ]);
        $this->client->request($connection)->get(MicrosoftFileClient::GRAPH.'/me');
        $this->client->request($stale)->get(MicrosoftFileClient::GRAPH.'/me');
        $this->assertSame('new-refresh', $connection->fresh()->refresh_token);
        $this->assertSame('new-access', $stale->access_token);
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/token')));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/token') && $request['refresh_token'] === 'old-refresh');
        $this->assertCount(2, Http::recorded(fn ($request) => $request->url() === MicrosoftFileClient::GRAPH.'/me'
            && $request->hasHeader('Authorization', 'Bearer new-access')));
    }

    public function test_refresh_failure_keeps_credentials_and_does_not_leak_provider_body(): void
    {
        $connection = $this->connection(['token_expires_at' => now()->subMinute()]);
        Http::fake(['*/oauth2/v2.0/token' => Http::response(['error_description' => 'old-refresh private@example.test'], 400)]);
        $error = $this->assertRuntimeFailure(fn () => $this->client->request($connection));
        $this->assertStringNotContainsString('old-refresh', $error->getMessage());
        $this->assertNull($error->getPrevious());
        $this->assertSame('old-access', $connection->fresh()->access_token);
        $this->assertSame('old-refresh', $connection->fresh()->refresh_token);
    }

    public static function refreshRevocations(): array
    {
        return [
            'disconnect during token request' => ['disconnect'],
            'owner suspended during token request' => ['owner'],
            'scope revoked during token request' => ['scope'],
            'client changed during token request' => ['client'],
        ];
    }

    #[DataProvider('refreshRevocations')]
    public function test_revocation_during_refresh_never_restores_credentials_or_sends_a_graph_request(string $change): void
    {
        $connection = $this->connection(['token_expires_at' => now()->subMinute()]);
        Http::fake(function ($request) use ($connection, $change) {
            if (str_ends_with($request->url(), '/token')) {
                $current = $connection->fresh();
                match ($change) {
                    'disconnect' => $current->update(['status' => 'disconnected', 'access_token' => null,
                        'refresh_token' => null, 'token_expires_at' => null]),
                    'owner' => $current->user->update(['account_status' => 'suspended']),
                    'scope' => $current->update(['granted_scopes' => 'User.Read']),
                    'client' => $current->update(['client_id' => 'another-app']),
                };

                return Http::response(['access_token' => 'late-access', 'refresh_token' => 'late-refresh',
                    'scope' => MicrosoftFileClient::SCOPES, 'expires_in' => 3600]);
            }

            return Http::response(['id' => 'should-not-be-read']);
        });
        $this->assertRuntimeFailure(fn () => $this->client->request($connection)->get(MicrosoftFileClient::GRAPH.'/me'));
        $fresh = $connection->fresh();
        $this->assertSame($change === 'disconnect' ? null : 'old-access', $fresh->access_token);
        $this->assertSame($change === 'disconnect' ? null : 'old-refresh', $fresh->refresh_token);
        Http::assertNotSent(fn ($request) => str_starts_with($request->url(), MicrosoftFileClient::GRAPH.'/'));
        Http::assertSentCount(1);
    }

    public function test_reauthentication_during_refresh_keeps_and_uses_the_newer_credentials(): void
    {
        $connection = $this->connection(['token_expires_at' => now()->subMinute()]);
        Http::fake(function ($request) use ($connection) {
            if (str_ends_with($request->url(), '/token')) {
                $connection->fresh()->update(['access_token' => 'reauth-access', 'refresh_token' => 'reauth-refresh',
                    'token_expires_at' => now()->addHour(), 'granted_scopes' => MicrosoftFileClient::SCOPES]);

                return Http::response(['access_token' => 'stale-access', 'refresh_token' => 'stale-refresh',
                    'scope' => MicrosoftFileClient::SCOPES, 'expires_in' => 3600]);
            }

            return Http::response(['id' => 'owner-id']);
        });
        $this->client->request($connection)->get(MicrosoftFileClient::GRAPH.'/me');
        $this->assertSame('reauth-access', $connection->fresh()->access_token);
        $this->assertSame('reauth-refresh', $connection->fresh()->refresh_token);
        Http::assertSent(fn ($request) => $request->url() === MicrosoftFileClient::GRAPH.'/me'
            && $request->hasHeader('Authorization', 'Bearer reauth-access'));
        Http::assertSentCount(2);
    }

    public function test_drive_rejects_business_and_requires_a_personal_drive_id(): void
    {
        Http::fake([MicrosoftFileClient::GRAPH.'/me/drive*' => Http::sequence()
            ->push(['id' => 'business-drive', 'driveType' => 'business'])
            ->push(['driveType' => 'personal'])
            ->push(['id' => 'own-drive', 'driveType' => 'personal'])]);
        for ($i = 0; $i < 2; $i++) {
            $this->assertRuntimeFailure(fn () => $this->client->drive('access'));
        }
        $this->assertSame('own-drive', $this->client->drive('access')['id']);
    }

    public function test_folder_uses_only_fixed_drive_and_rejects_foreign_or_remote_items(): void
    {
        $connection = $this->connection();
        Http::fake([MicrosoftFileClient::GRAPH.'/drives/own-drive/items/folder' => Http::sequence()
            ->push($this->folderItem('folder', 'foreign-drive'))
            ->push($this->folderItem() + ['remoteItem' => ['id' => 'shared']])
            ->push($this->folderItem())]);
        for ($i = 0; $i < 2; $i++) {
            $this->assertRuntimeFailure(fn () => $this->client->folder($connection, 'folder'));
        }
        $this->assertSame('folder', $this->client->folder($connection, 'folder')['id']);
    }

    public function test_folder_listing_excludes_remote_shortcuts_and_files(): void
    {
        $connection = $this->connection();
        Http::fake([
            MicrosoftFileClient::GRAPH.'/drives/own-drive/items/folder' => Http::response($this->folderItem()),
            MicrosoftFileClient::GRAPH.'/drives/own-drive/items/folder/children*' => Http::response(['value' => [
                $this->folderItem('child'), $this->folderItem('remote') + ['remoteItem' => ['id' => 'shared']],
                ['id' => 'file', 'name' => 'a.txt', 'file' => [], 'parentReference' => ['driveId' => 'own-drive']],
            ]]),
        ]);
        $result = $this->client->folders($connection, 'folder');
        $this->assertSame('folder', $result['folder']['id']);
        $this->assertSame(['child'], array_column($result['items'], 'id'));
    }

    public function test_root_listing_accepts_graphs_root_without_a_parent_reference(): void
    {
        $connection = $this->connection();
        Http::fake([
            MicrosoftFileClient::GRAPH.'/drives/own-drive/root' => Http::response([
                'id' => 'actual-root-id', 'name' => 'OneDrive', 'folder' => ['childCount' => 1], 'root' => [],
            ]),
            MicrosoftFileClient::GRAPH.'/drives/own-drive/items/actual-root-id/children*' => Http::response([
                'value' => [$this->folderItem('child')],
            ]),
        ]);
        $result = $this->client->folders($connection);
        $this->assertSame('actual-root-id', $result['folder']['id']);
        $this->assertArrayHasKey('root', $result['folder']);
        $this->assertSame(['child'], array_column($result['items'], 'id'));
    }

    public function test_root_exception_rejects_foreign_drive_remote_shortcut_and_nonroot_response(): void
    {
        $connection = $this->connection();
        $root = ['id' => 'root-id', 'name' => 'OneDrive', 'folder' => [], 'root' => []];
        Http::fake([MicrosoftFileClient::GRAPH.'/drives/own-drive/root' => Http::sequence()
            ->push($root + ['parentReference' => ['driveId' => 'foreign-drive']])
            ->push($root + ['remoteItem' => ['id' => 'shared-root']])
            ->push(['id' => 'ordinary-folder', 'name' => 'Folder', 'folder' => []])]);
        for ($i = 0; $i < 3; $i++) {
            $this->assertRuntimeFailure(fn () => $this->client->folders($connection));
        }
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/children'));
    }

    public function test_regular_item_request_still_requires_an_explicit_matching_drive_reference(): void
    {
        $connection = $this->connection();
        Http::fake([MicrosoftFileClient::GRAPH.'/drives/own-drive/items/folder' => Http::response([
            'id' => 'folder', 'name' => 'Folder', 'folder' => [], 'root' => [],
        ])]);
        $this->assertRuntimeFailure(fn () => $this->client->folder($connection, 'folder'));
        $this->assertRuntimeFailure(fn () => $this->client->assertPrivate($connection, 'folder'));
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/permissions'));
    }

    public function test_pagination_never_sends_credentials_to_another_origin_or_drive(): void
    {
        $connection = $this->connection();
        $nextLinks = ['https://untrusted.example/children', MicrosoftFileClient::GRAPH.'/drives/other-drive/items/folder/children'];
        $pages = Http::sequence();
        foreach ($nextLinks as $next) {
            $pages->push(['value' => [], '@odata.nextLink' => $next]);
        }
        Http::fake([
            MicrosoftFileClient::GRAPH.'/drives/own-drive/items/folder' => Http::response($this->folderItem()),
            MicrosoftFileClient::GRAPH.'/drives/own-drive/items/folder/children*' => $pages,
        ]);
        foreach ($nextLinks as $next) {
            $this->assertRuntimeFailure(fn () => $this->client->folders($connection, 'folder'));
            Http::assertNotSent(fn ($request) => $request->url() === $next);
        }
    }

    public function test_pagination_preserves_graphs_opaque_query_and_returns_both_pages(): void
    {
        $connection = $this->connection();
        $next = MicrosoftFileClient::GRAPH.'/drives/own-drive/items/folder/children?$skiptoken=opaque%2Btoken%3D';
        Http::fake(function ($request) use ($next) {
            if ($request->url() === $next) {
                return Http::response(['value' => [$this->folderItem('second')]]);
            }
            if (str_contains($request->url(), '/children')) {
                return Http::response(['value' => [$this->folderItem('first')], '@odata.nextLink' => $next]);
            }

            return Http::response($this->folderItem());
        });
        $result = $this->client->folders($connection, 'folder');
        $this->assertSame(['first', 'second'], array_column($result['items'], 'id'));
        Http::assertSent(fn ($request) => $request->url() === $next);
    }

    public function test_listing_over_1000_items_is_an_explicit_error_not_a_partial_success(): void
    {
        $connection = $this->connection();
        Http::fake([
            MicrosoftFileClient::GRAPH.'/drives/own-drive/items/folder' => Http::response($this->folderItem()),
            MicrosoftFileClient::GRAPH.'/drives/own-drive/items/folder/children*' => Http::response(['value' => array_fill(0, 1001, $this->folderItem('child'))]),
        ]);
        $error = $this->assertRuntimeFailure(fn () => $this->client->folders($connection, 'folder'));
        $this->assertStringContainsString('1,000', $error->getMessage());
    }

    public function test_private_archive_rejects_shared_links_other_users_and_incomplete_permission_pages(): void
    {
        $connection = $this->connection();
        $permissions = [
            ['value' => [['link' => ['scope' => 'anonymous']]]],
            ['value' => [['invitation' => ['email' => 'other@example.test']]]],
            ['value' => [['grantedToV2' => ['user' => ['id' => 'other-user', 'email' => 'other@example.test']]]]],
            ['value' => [['grantedToV2' => ['application' => ['id' => 'unknown']]]]],
            ['value' => [], '@odata.nextLink' => 'https://graph.microsoft.com/more'],
        ];
        $responses = Http::sequence();
        foreach ($permissions as $payload) {
            $responses->push($payload);
        }
        Http::fake([
            MicrosoftFileClient::GRAPH.'/drives/own-drive/items/folder' => Http::response($this->folderItem()),
            MicrosoftFileClient::GRAPH.'/drives/own-drive/items/folder/permissions' => $responses,
        ]);
        foreach ($permissions as $payload) {
            $this->assertRuntimeFailure(fn () => $this->client->assertPrivate($connection, 'folder'));
        }
        Http::assertNotSent(fn ($request) => in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE']));
    }

    public function test_owner_only_permissions_preserve_existing_private_archive_rule(): void
    {
        $connection = $this->connection();
        Http::fake([
            MicrosoftFileClient::GRAPH.'/drives/own-drive/items/folder' => Http::response($this->folderItem()),
            MicrosoftFileClient::GRAPH.'/drives/own-drive/items/folder/permissions' => Http::response(['value' => [
                ['grantedToV2' => ['user' => ['id' => 'owner-id']], 'roles' => ['owner']],
            ]]),
        ]);
        $this->client->assertPrivate($connection, 'folder');
        $this->assertTrue(true);
    }

    public function test_unshared_personal_owner_permission_can_contain_a_navigation_url(): void
    {
        $connection = $this->connection();
        Http::fake([
            MicrosoftFileClient::GRAPH.'/drives/own-drive/items/folder' => Http::response($this->folderItem()),
            MicrosoftFileClient::GRAPH.'/drives/own-drive/items/folder/permissions' => Http::response(['value' => [
                $this->personalOwnerPermission(),
            ]]),
        ]);

        $this->client->assertPrivate($connection, 'folder');

        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public static function ambiguousOwnerLinks(): array
    {
        return [
            'shared item' => [[], ['shared' => ['scope' => 'users']]],
            'empty shared facet' => [[], ['shared' => []]],
            'read role' => [['roles' => ['read']], []],
            'extra role' => [['roles' => ['owner', 'write']], []],
            'missing role' => [['roles' => null], []],
            'anonymous scope' => [['link' => ['scope' => 'anonymous']], []],
            'users scope' => [['link' => ['scope' => 'users']], []],
            'edit type without scope' => [['link' => ['type' => 'edit']], []],
            'unknown link field' => [['link' => ['unknown' => true]], []],
            'null scope still unknown' => [['link' => ['scope' => null]], []],
            'empty link url' => [['link' => ['webUrl' => '']], []],
            'non Microsoft link' => [['link' => ['webUrl' => 'https://example.test/link']], []],
            'http link' => [['link' => ['webUrl' => 'http://1drv.ms/f/synthetic-owner-link']], []],
            'credential URL' => [['link' => ['webUrl' => 'https://user:pass@1drv.ms/f/synthetic-owner-link']], []],
            'fragment URL' => [['link' => ['webUrl' => 'https://1drv.ms/f/synthetic-owner-link#fragment']], []],
            'non standard port' => [['link' => ['webUrl' => 'https://1drv.ms:8443/f/synthetic-owner-link']], []],
            'invitation' => [['invitation' => ['email' => 'owner@example.test']], []],
            'different owner' => [['grantedTo' => ['user' => ['email' => 'other@example.test']]], []],
            'different v2 owner' => [['grantedToV2' => ['siteUser' => ['email' => 'other@example.test']]], []],
            'unknown identity' => [['grantedToV2' => ['siteUser' => ['email' => null]]], []],
            'additional group' => [['grantedToV2' => ['group' => ['id' => 'other-group']]], []],
            'additional application' => [['grantedToV2' => ['application' => ['id' => 'other-app']]], []],
            'other recipient in collection' => [['grantedToIdentitiesV2' => [['user' => ['email' => 'other@example.test']]]], []],
            'empty v2 cannot hide legacy recipient' => [['grantedToIdentitiesV2' => [], 'grantedToIdentities' => [['user' => ['email' => 'other@example.test']]]], []],
            'owner v2 cannot hide legacy recipient' => [['grantedToIdentitiesV2' => [['user' => ['email' => 'owner@example.test']]], 'grantedToIdentities' => [['user' => ['email' => 'other@example.test']]]], []],
            'owner legacy cannot hide v2 recipient' => [['grantedToIdentities' => [['user' => ['email' => 'owner@example.test']]], 'grantedToIdentitiesV2' => [['user' => ['email' => 'other@example.test']]]], []],
            'malformed legacy collection' => [['grantedToIdentitiesV2' => [], 'grantedToIdentities' => 'unknown'], []],
            'remote item' => [[], ['remoteItem' => ['id' => 'foreign']]],
            'foreign drive' => [[], ['parentReference' => ['driveId' => 'foreign-drive']]],
            'another permission' => [[], [], true],
            'incomplete permissions' => [[], [], false, true],
        ];
    }

    #[DataProvider('ambiguousOwnerLinks')]
    public function test_owner_navigation_url_never_exempts_shared_or_unknown_access(
        array $permissionChanges, array $itemChanges, bool $extraPermission = false, bool $nextPage = false
    ): void {
        $connection = $this->connection();
        $permissions = [array_replace_recursive($this->personalOwnerPermission(), $permissionChanges)];
        if ($extraPermission) {
            $permissions[] = ['roles' => ['read'], 'grantedTo' => ['user' => ['email' => 'other@example.test']]];
        }
        $payload = ['value' => $permissions];
        if ($nextPage) {
            $payload['@odata.nextLink'] = MicrosoftFileClient::GRAPH.'/more';
        }
        Http::fake([
            MicrosoftFileClient::GRAPH.'/drives/own-drive/items/folder' => Http::response(array_replace_recursive($this->folderItem(), $itemChanges)),
            MicrosoftFileClient::GRAPH.'/drives/own-drive/items/folder/permissions' => Http::response($payload),
        ]);

        $this->assertRuntimeFailure(fn () => $this->client->assertPrivate($connection, 'folder'));
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    private function personalOwnerPermission(): array
    {
        // Sanitized shape returned for a newly created folder: the OneDrive UI
        // independently showed one owner, no other people and no sharing links.
        return ['id' => 'synthetic-owner-permission', 'roles' => ['owner'], 'shareId' => 'synthetic-owner-navigation-id',
            'grantedToV2' => ['siteUser' => ['displayName' => 'Owner', 'email' => 'owner@example.test', 'id' => '1', 'loginName' => 'synthetic-login']],
            'grantedTo' => ['user' => ['displayName' => 'Owner', 'email' => 'owner@example.test', 'id' => '1']],
            'link' => ['webUrl' => 'https://1drv.ms/f/synthetic-owner-link']];
    }

    private function connection(array $changes = []): MicrosoftFileConnection
    {
        return MicrosoftFileConnection::create(array_merge([
            'user_id' => User::factory()->create(['account_status' => 'active'])->id,
            'provider_user_id' => 'owner-id', 'drive_id' => 'own-drive', 'client_id' => 'files-client',
            'email' => 'owner@example.test', 'display_name' => 'Owner', 'access_token' => 'old-access',
            'refresh_token' => 'old-refresh', 'token_expires_at' => now()->addHour(), 'status' => 'active',
            'granted_scopes' => MicrosoftFileClient::SCOPES,
        ], $changes));
    }

    private function folderItem(string $id = 'folder', string $drive = 'own-drive'): array
    {
        return ['id' => $id, 'name' => $id, 'folder' => [], 'parentReference' => ['driveId' => $drive]];
    }

    private function assertRuntimeFailure(callable $action): RuntimeException
    {
        try {
            $action();
        } catch (RuntimeException $error) {
            return $error;
        }
        $this->fail('Expected the file access boundary to reject the operation.');
    }
}
