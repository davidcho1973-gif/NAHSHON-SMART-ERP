<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeIntelligentDocumentJob;
use App\Jobs\ArchivePersonalDocumentJob;
use App\Jobs\SyncMailboxJob;
use App\Models\ChatDriveDestination;
use App\Models\Company;
use App\Models\EmailThread;
use App\Models\IntelligentDocument;
use App\Models\MailboxConnection;
use App\Models\MicrosoftFileConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PersonalDriveAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private MailboxConnection $mailbox;

    private ChatDriveDestination $shared;

    private array $mailboxBefore;

    private array $sharedBefore;

    private array $oauthReplies = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        Bus::fake();
        Storage::fake('local');
        config(['app.url' => 'https://erp.example.test', 'document-intelligence.disk' => 'local',
            'services.microsoft_files.client_id' => 'file-client', 'services.microsoft_files.client_secret' => 'synthetic-client-secret']);
        $this->owner = User::factory()->create(['account_status' => 'active', 'access_role' => 'super_admin', 'access_scope' => 'all_sites']);
        $company = Company::create(['code' => 'PERSONALDRIVE', 'name' => 'Synthetic company', 'status' => 'active']);
        $this->mailbox = MailboxConnection::create(['user_id' => $this->owner->id, 'company_id' => $company->id,
            'provider' => 'microsoft', 'provider_user_id' => 'mail-identity', 'email' => 'mail@example.test',
            'access_token' => 'mail-access', 'refresh_token' => 'mail-refresh', 'status' => 'active',
            'selected_folders' => ['folder-A'], 'sync_cursor' => ['folder-A' => 'keep-cursor'], 'granted_scopes' => 'Mail.Read']);
        $this->shared = ChatDriveDestination::create(['company_id' => $company->id, 'mailbox_connection_id' => $this->mailbox->id,
            'created_by' => $this->owner->id, 'drive_id' => 'company-drive', 'folder_id' => 'company-folder',
            'folder_name' => 'Company folder', 'enabled' => true]);
        $this->mailboxBefore = $this->mailbox->fresh()->getAttributes();
        $this->sharedBefore = $this->shared->fresh()->getAttributes();
        Bus::fake(); // Discard setup observers; all tested actions must leave mail/AI queues alone.
    }

    private function connection(?User $user = null, array $attributes = []): MicrosoftFileConnection
    {
        return MicrosoftFileConnection::create($attributes + [
            'user_id' => ($user ?? $this->owner)->id, 'provider_user_id' => 'file-identity', 'drive_id' => 'personal-drive',
            'email' => 'files@example.test', 'display_name' => 'Synthetic storage owner', 'client_id' => 'file-client',
            'access_token' => 'old-file-access', 'refresh_token' => 'old-file-refresh', 'token_expires_at' => now()->addHour(),
            'status' => 'active', 'granted_scopes' => 'User.Read Files.ReadWrite',
            'selected_folder_id' => 'keep-folder', 'selected_folder_name' => 'Keep folder',
        ]);
    }

    private function document(array $attributes = []): IntelligentDocument
    {
        $thread = EmailThread::create(['mailbox_connection_id' => $this->mailbox->id, 'owner_user_id' => $this->owner->id,
            'company_id' => $this->mailbox->company_id, 'provider_thread_id' => (string) Str::uuid(), 'visibility' => 'private']);
        $id = (string) Str::uuid();
        $bytes = 'Synthetic private email original '.$id;
        $document = IntelligentDocument::create($attributes + [
            'uuid' => $id, 'company_id' => $this->mailbox->company_id, 'owner_user_id' => $this->owner->id,
            'source' => 'email', 'email_thread_id' => $thread->id, 'access_level' => 'private',
            'disk' => 'local', 'file_path' => 'private/'.$id.'.eml', 'original_file_name' => $id.'.eml',
            'stored_file_name' => $id.'.eml', 'mime_type' => 'message/rfc822', 'file_size' => strlen($bytes),
            'sha256' => hash('sha256', $bytes), 'ai_status' => 'queued',
        ]);
        Storage::disk('local')->put($document->file_path, $bytes);

        return $document;
    }

    private function begin(?MicrosoftFileConnection $connection = null): string
    {
        $response = $this->actingAs($this->owner)->post(route('personal-drive.connect'), $connection ? ['connection_id' => $connection->id] : []);
        $response->assertRedirect();
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query['state'];
    }

    private function oauthCallback(string $state, array $parameters = [])
    {
        return $this->get(route('personal-drive.callback', $parameters + ['state' => $state, 'code' => 'synthetic-code']));
    }

    private function oauth(array $token = [], array $profile = [], array $drive = []): void
    {
        $this->oauthReplies = [$token, $profile, $drive];
        Http::fake(function ($request) {
            [$token, $profile, $drive] = $this->oauthReplies;
            $tokenResponse = $token + ['access_token' => 'new-file-access', 'refresh_token' => 'new-file-refresh', 'expires_in' => 3600, 'scope' => 'User.Read Files.ReadWrite'];
            if (array_key_exists('refresh_token', $token) && $token['refresh_token'] === null) {
                unset($tokenResponse['refresh_token']);
            }

            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/consumers/oauth2/v2.0/token' => Http::response($tokenResponse),
                '/v1.0/me' => Http::response($profile + ['id' => 'file-identity', 'mail' => 'files@example.test', 'displayName' => 'Synthetic storage owner']),
                '/v1.0/me/drive' => Http::response($drive + ['id' => 'personal-drive', 'driveType' => 'personal']),
                default => Http::response(['error' => 'unexpected-test-request'], 500),
            };
        });
    }

    private function assertMailAndSharedStorageUnchanged(): void
    {
        $this->assertSame($this->mailboxBefore, $this->mailbox->fresh()->getAttributes());
        $this->assertSame($this->sharedBefore, $this->shared->fresh()->getAttributes());
        Bus::assertNotDispatched(SyncMailboxJob::class);
        Bus::assertNotDispatched(AnalyzeIntelligentDocumentJob::class);
    }

    public function test_connect_uses_single_use_actor_bound_state_and_pkce_without_mail_side_effects(): void
    {
        $state = $this->begin();
        $pending = session('microsoft_file_oauth');
        $this->assertSame(64, strlen($state));
        $this->assertSame(hash('sha256', $state), $pending['state_hash']);
        $this->assertSame($this->owner->id, $pending['user_id']);
        $this->assertSame(64, strlen($pending['verifier']));
        $this->assertNotSame($state, $pending['verifier']);
        $this->assertNull($pending['connection_id']);
        $this->assertLessThanOrEqual(1, abs(now()->timestamp - $pending['issued_at']));
        $this->assertMailAndSharedStorageUnchanged();
        Http::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public function test_callback_stores_separate_encrypted_credentials_and_cannot_be_replayed(): void
    {
        $this->oauth();
        $state = $this->begin();
        $verifier = session('microsoft_file_oauth.verifier');
        $this->oauthCallback($state)->assertRedirect(route('personal-drive.index'))->assertSessionHas('personal_drive_notice')->assertSessionMissing('microsoft_file_oauth');
        $connection = MicrosoftFileConnection::sole();
        $this->assertSame($this->owner->id, $connection->user_id);
        $this->assertSame('file-identity', $connection->provider_user_id);
        $this->assertSame('personal-drive', $connection->drive_id);
        $this->assertSame('new-file-access', $connection->access_token);
        $this->assertNotSame('new-file-access', DB::table('microsoft_file_connections')->value('access_token'));
        $this->assertNotSame('new-file-refresh', DB::table('microsoft_file_connections')->value('refresh_token'));
        $this->assertArrayNotHasKey('access_token', $connection->toArray());
        $this->assertArrayNotHasKey('refresh_token', $connection->toArray());
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/token') && $request['code_verifier'] === $verifier);
        $this->oauthCallback($state)->assertStatus(419);
        Http::assertSentCount(3);
        $this->assertMailAndSharedStorageUnchanged();
        Bus::assertNothingDispatched();
    }

    public static function invalidStates(): array
    {
        return ['expired' => [600, false], 'future' => [-1, false], 'wrong-state' => [0, true]];
    }

    #[DataProvider('invalidStates')]
    public function test_invalid_state_is_consumed_without_exchanging_code(int $age, bool $tamper): void
    {
        $state = $this->begin();
        $pending = session('microsoft_file_oauth');
        $pending['issued_at'] = now()->timestamp - $age;
        $this->withSession(['microsoft_file_oauth' => $pending]);
        $this->oauthCallback($tamper ? 'wrong-state' : $state)->assertStatus(419)->assertSessionMissing('microsoft_file_oauth');
        Http::assertNothingSent();
        $this->assertDatabaseCount('microsoft_file_connections', 0);
    }

    public function test_switching_erp_users_or_deactivating_the_actor_invalidates_the_callback(): void
    {
        $state = $this->begin();
        $other = User::factory()->create(['account_status' => 'active', 'access_role' => 'super_admin']);
        $this->actingAs($other);
        $this->oauthCallback($state)->assertStatus(419)->assertSessionMissing('microsoft_file_oauth');
        $state = $this->begin();
        $this->owner->update(['account_status' => 'inactive']);
        $this->oauthCallback($state)->assertForbidden()->assertSessionMissing('microsoft_file_oauth');
        $this->post(route('personal-drive.connect'))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_provider_denial_uses_a_safe_message_and_consumes_the_request(): void
    {
        $state = $this->begin();
        $response = $this->oauthCallback($state, ['error' => 'access_denied', 'error_description' => 'PRIVATE_PROVIDER_DETAIL']);
        $response->assertRedirect(route('personal-drive.index'))->assertSessionHas('personal_drive_error')->assertSessionMissing('microsoft_file_oauth');
        $this->assertStringNotContainsString('PRIVATE_PROVIDER_DETAIL', session('personal_drive_error'));
        $this->oauthCallback($state)->assertStatus(419);
        Http::assertNothingSent();
    }

    public static function invalidConsent(): array
    {
        return [
            'narrow-scope' => [['scope' => 'User.Read Files.Read'], [], []],
            'business-drive' => [[], [], ['driveType' => 'business']],
            'missing-drive-id' => [[], [], ['id' => '']],
            'missing-provider-id' => [[], ['id' => ''], []],
        ];
    }

    #[DataProvider('invalidConsent')]
    public function test_incomplete_identity_or_consent_is_not_saved(array $token, array $profile, array $drive): void
    {
        $this->oauth($token, $profile, $drive);
        $this->oauthCallback($this->begin())->assertRedirect(route('personal-drive.index'))->assertSessionHas('personal_drive_error');
        $this->assertDatabaseCount('microsoft_file_connections', 0);
        $this->assertMailAndSharedStorageUnchanged();
    }

    public static function changedIdentity(): array
    {
        return ['account' => [['id' => 'different-account'], []], 'drive' => [[], ['id' => 'different-drive']]];
    }

    #[DataProvider('changedIdentity')]
    public function test_reauthentication_cannot_replace_the_pinned_account_or_drive(array $profile, array $drive): void
    {
        $connection = $this->connection();
        $before = $connection->fresh()->getAttributes();
        $this->oauth([], $profile, $drive);
        $this->oauthCallback($this->begin($connection))->assertSessionHas('personal_drive_error');
        $this->assertSame($before, $connection->fresh()->getAttributes());
        $this->assertDatabaseCount('microsoft_file_connections', 1);
        $this->assertMailAndSharedStorageUnchanged();
    }

    public function test_reconnect_preserves_folder_and_new_accounts_do_not_overwrite_an_existing_connection(): void
    {
        $connection = $this->connection();
        $this->oauth();
        $this->oauthCallback($this->begin($connection))->assertSessionHas('personal_drive_notice');
        $this->assertSame('keep-folder', $connection->fresh()->selected_folder_id);
        $this->assertSame('new-file-access', $connection->fresh()->access_token);
        $this->assertDatabaseCount('microsoft_file_connections', 1);
        $this->oauthCallback($this->begin())->assertSessionHas('personal_drive_notice');
        $this->assertDatabaseCount('microsoft_file_connections', 1);
        $this->oauth([], ['id' => 'second-account'], ['id' => 'second-drive']);
        $this->oauthCallback($this->begin())->assertSessionHas('personal_drive_notice');
        $this->assertDatabaseCount('microsoft_file_connections', 2);
        $this->assertSame('personal-drive', $connection->fresh()->drive_id);
        $this->assertMailAndSharedStorageUnchanged();
    }

    public static function priorOAuthClients(): array
    {
        return ['same-app' => ['file-client', 'old-file-refresh'], 'different-app' => ['previous-file-client', null]];
    }

    #[DataProvider('priorOAuthClients')]
    public function test_missing_refresh_token_is_preserved_only_for_the_same_oauth_app(string $priorClientId, ?string $expectedRefreshToken): void
    {
        $connection = $this->connection(attributes: ['client_id' => $priorClientId]);
        $this->oauth(['refresh_token' => null]); // Simulate an OAuth response that omits refresh_token.
        $this->oauthCallback($this->begin($connection))->assertRedirect(route('personal-drive.index'))
            ->assertSessionHas('personal_drive_notice')->assertSessionMissing('personal_drive_error');
        $connection->refresh();
        $this->assertSame('file-client', $connection->client_id);
        $this->assertSame('new-file-access', $connection->access_token);
        $this->assertSame($expectedRefreshToken, $connection->refresh_token);
        $this->assertSame('keep-folder', $connection->selected_folder_id);
        $this->assertMailAndSharedStorageUnchanged();
        Bus::assertNothingDispatched();
    }

    public function test_an_account_owned_by_another_erp_user_cannot_be_claimed_even_by_an_admin(): void
    {
        $other = User::factory()->create(['account_status' => 'active']);
        $connection = $this->connection($other);
        $before = $connection->fresh()->getAttributes();
        $this->oauth();
        $this->oauthCallback($this->begin())->assertSessionHas('personal_drive_error');
        $this->assertSame($before, $connection->fresh()->getAttributes());
        $this->assertSame(0, MicrosoftFileConnection::where('user_id', $this->owner->id)->count());
        $this->assertMailAndSharedStorageUnchanged();
    }

    public function test_foreign_connection_endpoints_do_not_contact_graph_or_change_storage(): void
    {
        $connection = $this->connection(User::factory()->create(['account_status' => 'active']));
        $document = $this->document();
        $before = $connection->fresh()->getAttributes();
        $this->actingAs($this->owner)->getJson(route('personal-drive.folders', $connection))->assertNotFound();
        $this->postJson(route('personal-drive.folder', $connection), ['folder_id' => 'selected'])->assertNotFound();
        $this->deleteJson(route('personal-drive.disconnect', $connection))->assertNotFound();
        $this->post(route('personal-drive.connect'), ['connection_id' => $connection->id])->assertNotFound();
        $this->postJson(route('personal-drive.archive', $document), ['connection_id' => $connection->id])->assertNotFound();
        $this->assertSame($before, $connection->fresh()->getAttributes());
        Http::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public function test_inactive_owners_cannot_read_or_mutate_any_personal_drive_endpoint(): void
    {
        $connection = $this->connection();
        $document = $this->document();
        $this->owner->update(['account_status' => 'inactive']);
        $this->actingAs($this->owner)->get(route('personal-drive.index'))->assertForbidden();
        $this->getJson(route('personal-drive.folders', $connection))->assertForbidden();
        $this->postJson(route('personal-drive.folder', $connection), ['folder_id' => 'chosen-folder'])->assertForbidden();
        $this->deleteJson(route('personal-drive.disconnect', $connection))->assertForbidden();
        $this->post(route('personal-drive.connect'))->assertForbidden();
        $this->postJson(route('personal-drive.archive', $document), ['connection_id' => $connection->id])->assertForbidden();
        $this->getJson(route('personal-drive.archive-status', $document))->assertForbidden();
        $this->assertSame('active', $connection->fresh()->status);
        Http::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    private function folderGraph(array $item = [], array $permissions = []): void
    {
        Http::fake(function ($request) use ($item, $permissions) {
            if (str_ends_with($request->url(), '/permissions')) {
                return Http::response(['value' => $permissions]);
            }

            return Http::response($item + ['id' => 'chosen-folder', 'name' => 'Private archive', 'folder' => [],
                'webUrl' => 'https://onedrive.live.com/?id=chosen-folder', 'parentReference' => ['driveId' => 'personal-drive']]);
        });
    }

    public function test_selecting_a_private_subfolder_does_not_change_mail_or_shared_storage(): void
    {
        $connection = $this->connection();
        $this->folderGraph([], [['roles' => ['owner'], 'grantedToV2' => ['user' => ['id' => 'file-identity']]]]);
        $this->actingAs($this->owner)->postJson(route('personal-drive.folder', $connection), ['folder_id' => 'chosen-folder'])
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('folder', 'Private archive');
        $this->assertSame('chosen-folder', $connection->fresh()->selected_folder_id);
        $this->assertMailAndSharedStorageUnchanged();
        Bus::assertNothingDispatched();
    }

    public static function unsafeFolders(): array
    {
        return [
            'root' => [['root' => []], []],
            'remote' => [['remoteItem' => ['id' => 'remote']], []],
            'foreign-drive' => [['parentReference' => ['driveId' => 'foreign-drive']], []],
            'sharing-link' => [[], [['link' => ['scope' => 'anonymous']]]],
            'another-person' => [[], [['grantedToV2' => ['user' => ['id' => 'another-person']]]]],
        ];
    }

    #[DataProvider('unsafeFolders')]
    public function test_root_remote_foreign_or_shared_folders_do_not_replace_the_selection(array $item, array $permissions): void
    {
        $connection = $this->connection();
        $this->folderGraph($item, $permissions);
        $this->actingAs($this->owner)->postJson(route('personal-drive.folder', $connection), ['folder_id' => 'chosen-folder'])->assertStatus(422);
        $this->assertSame('keep-folder', $connection->fresh()->selected_folder_id);
        $this->assertMailAndSharedStorageUnchanged();
    }

    public function test_disconnect_revokes_only_file_credentials_and_preserves_originals_and_receipts(): void
    {
        $connection = $this->connection();
        $document = $this->document(['mail_archive' => ['status' => 'verified', 'item_id' => 'existing-original'],
            'personal_archive' => ['status' => 'verified', 'connection_id' => $connection->id, 'item_id' => 'personal-original']]);
        $before = $document->fresh()->getAttributes();
        $this->actingAs($this->owner)->deleteJson(route('personal-drive.disconnect', $connection))->assertOk();
        $connection->refresh();
        $this->assertSame('disconnected', $connection->status);
        $this->assertNull($connection->access_token);
        $this->assertNull($connection->refresh_token);
        $this->assertNull($connection->token_expires_at);
        $this->assertSame('keep-folder', $connection->selected_folder_id);
        $this->assertSame($before, $document->fresh()->getAttributes());
        Storage::disk('local')->assertExists($document->file_path);
        $this->assertMailAndSharedStorageUnchanged();
        Http::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public function test_archive_request_is_idempotent_and_its_receipt_is_owner_only_without_starting_analysis(): void
    {
        $connection = $this->connection();
        $document = $this->document();
        $url = route('personal-drive.archive', $document);
        $this->actingAs($this->owner)->postJson($url, ['connection_id' => $connection->id])
            ->assertStatus(202)->assertJsonPath('archive.status', 'queued');
        $this->postJson($url, ['connection_id' => $connection->id])->assertStatus(202);
        Bus::assertDispatchedTimes(ArchivePersonalDocumentJob::class, 1);
        $this->getJson(route('personal-drive.archive-status', $document))->assertOk()
            ->assertJsonPath('archive.connection_id', $connection->id)->assertJsonPath('archive.folder_name', 'Keep folder')
            ->assertJsonMissingPath('archive.provider_user_id')->assertJsonMissingPath('archive.drive_id')
            ->assertJsonMissingPath('archive.folder_id')->assertJsonMissingPath('archive.request_id');
        $document->refresh();
        $document->update(['personal_archive' => array_merge($document->personal_archive, ['status' => 'verified',
            'verified_at' => now()->toIso8601String(), 'item_id' => 'existing-item'])]);
        $this->postJson($url, ['connection_id' => $connection->id])->assertOk()->assertJsonPath('archive.status', 'verified');
        Bus::assertDispatchedTimes(ArchivePersonalDocumentJob::class, 1);
        $this->assertSame('queued', $document->fresh()->ai_status);
        $other = User::factory()->create(['account_status' => 'active', 'access_role' => 'super_admin']);
        $this->actingAs($other)->getJson(route('personal-drive.archive-status', $document))->assertNotFound();
        $this->assertMailAndSharedStorageUnchanged();
        Http::assertNothingSent();
    }

    public function test_only_owned_private_email_documents_are_listed_or_available_for_archiving(): void
    {
        $connection = $this->connection();
        $own = $this->document();
        $other = User::factory()->create(['account_status' => 'active']);
        $rejected = [
            $this->document(['owner_user_id' => $other->id]),
            $this->document(['access_level' => 'company']),
            $this->document(['source' => 'chat']),
            $this->document(['email_thread_id' => null]),
        ];
        $this->actingAs($this->owner)->get(route('personal-drive.index'))->assertOk()
            ->assertViewHas('documents', fn ($documents) => $documents->modelKeys() === [$own->id])
            ->assertViewHas('connections', fn ($connections) => $connections->modelKeys() === [$connection->id]);
        foreach ($rejected as $document) {
            $this->postJson(route('personal-drive.archive', $document), ['connection_id' => $connection->id])->assertNotFound();
            $this->getJson(route('personal-drive.archive-status', $document))->assertNotFound();
        }
        Http::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public function test_index_queries_only_display_fields_without_loading_full_text_or_tokens(): void
    {
        $connection = $this->connection();
        $document = $this->document([
            'extracted_text' => str_repeat('PRIVATE_RAW_TEXT ', 8192),
            'search_text' => str_repeat('PRIVATE_SEARCH_TEXT ', 8192),
            'ai_payload' => ['raw' => str_repeat('PRIVATE_AI_PAYLOAD ', 8192)],
            'personal_archive' => ['status' => 'verified', 'connection_id' => $connection->id, 'folder_name' => 'Keep folder'],
        ]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->actingAs($this->owner)->get(route('personal-drive.index'))->assertOk()
                ->assertSee($document->original_file_name)->assertSee('files@example.test');
            $queries = collect(DB::getQueryLog())->pluck('query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        // Check the executed SELECTs, not merely hidden serialization fields: the memory
        // cost has already occurred if Eloquent loaded raw text or encrypted credentials.
        foreach (['intelligent_documents', 'microsoft_file_connections'] as $table) {
            // A scoped archive count may reference connections in EXISTS without
            // loading connection rows. Inspect these direct model reads, not that aggregate.
            $reads = $queries->filter(fn (string $sql): bool => str_starts_with(strtolower($sql), 'select ')
                && str_starts_with(explode(' from ', strtolower($sql), 2)[1] ?? '', '"'.$table.'"'));
            $this->assertNotEmpty($reads, 'The real route must query '.$table.'.');
            foreach ($reads as $sql) {
                $projection = explode(' from ', strtolower($sql), 2)[0];
                $this->assertStringNotContainsString('*', $projection, $table.' must use a bounded projection.');
                $this->assertDoesNotMatchRegularExpression('/extracted_text|search_text|ai_payload|access_token|refresh_token/', $projection);
            }
        }
        $listedDocument = $response->viewData('documents')->sole();
        $listedConnection = $response->viewData('connections')->sole();
        foreach (['extracted_text', 'search_text', 'ai_payload'] as $field) {
            $this->assertArrayNotHasKey($field, $listedDocument->getAttributes());
        }
        foreach (['access_token', 'refresh_token'] as $field) {
            $this->assertArrayNotHasKey($field, $listedConnection->getAttributes());
        }
        $this->assertSame('verified', $listedDocument->personal_archive['status']);
        Http::assertNothingSent();
        Bus::assertNothingDispatched();
    }
}
