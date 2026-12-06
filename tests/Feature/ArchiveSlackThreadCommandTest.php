<?php

namespace Tests\Feature;

use App\Models\CommunicationMessage;
use App\Models\IntelligentDocument;
use App\Models\MicrosoftFileConnection;
use App\Models\SlackOriginalArchive;
use App\Models\User;
use App\Services\Slack\SlackOriginalClient;
use App\Services\Slack\SlackThreadArchive;
use App\Services\Storage\MicrosoftFileClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Tests\TestCase;

class ArchiveSlackThreadCommandTest extends TestCase
{
    use RefreshDatabase;

    private const ANCHOR = '1796500000.000001';

    private MicrosoftFileConnection $connection;

    private SlackOriginalClient $slack;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        $owner = User::factory()->create(['access_role' => 'super_admin', 'account_status' => 'active']);
        config([
            'services.microsoft_files.client_id' => 'files-client', 'services.microsoft_files.client_secret' => 'files-secret',
            'document-intelligence.disk' => 'local', 'filesystems.disks.local.visibility' => 'private',
            'slack-intake.enabled' => true, 'slack-intake.owner_user_id' => $owner->id,
            'slack-intake.team_id' => 'TTEST', 'slack-intake.user_id' => 'UOWNER',
            'slack-intake.peer_user_id' => 'UPEER', 'slack-intake.channel_id' => 'DTEST',
            'slack-intake.user_token' => 'xoxp-synthetic-user-token',
        ]);
        $this->connection = MicrosoftFileConnection::create([
            'user_id' => $owner->id, 'provider_user_id' => 'personal-owner', 'drive_id' => 'personal-drive',
            'client_id' => 'files-client', 'email' => 'personal@example.test', 'access_token' => 'personal-token',
            'refresh_token' => 'personal-refresh', 'token_expires_at' => now()->addHour(), 'status' => 'active',
            'granted_scopes' => MicrosoftFileClient::SCOPES, 'selected_folder_id' => 'folder-a', 'selected_folder_name' => 'Original folder',
        ]);
        $this->slack = Mockery::mock(SlackOriginalClient::class)->makePartial();
        $this->app->instance(SlackOriginalClient::class, $this->slack);
    }

    public function test_default_command_checks_only_local_settings_without_reading_sources_or_writing_anything(): void
    {
        $this->slack->shouldNotReceive('thread');
        $this->slack->shouldNotReceive('file');
        $this->mock(SlackThreadArchive::class)->shouldNotReceive('archive');
        $this->assertSame(0, $this->runCommand());
        $output = Artisan::output();
        $this->assertStringContainsString('로컬 설정 확인 완료', $output);
        $this->assertStringContainsString('원문 조회·파일 보관은 실행하지 않았습니다', $output);
        Http::assertNothingSent();
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('slack_original_archives', 0);
        $this->assertDatabaseCount('slack_original_archive_items', 0);
        $this->assertNoBusinessWrites();
    }

    public static function missingSettings(): array
    {
        return ['disabled' => ['slack-intake.enabled', false], 'token missing' => ['slack-intake.user_token', null],
            'workspace missing' => ['slack-intake.team_id', null], 'peer missing' => ['slack-intake.peer_user_id', null],
            'channel missing' => ['slack-intake.channel_id', null], 'owner missing' => ['slack-intake.owner_user_id', 0],
            'file app missing' => ['services.microsoft_files.client_id', null],
            'file secret missing' => ['services.microsoft_files.client_secret', null]];
    }

    #[DataProvider('missingSettings')]
    public function test_disabled_or_missing_settings_fail_without_attempting_provider_access(string $key, mixed $value): void
    {
        config([$key => $value]);
        $this->slack->shouldNotReceive('thread');
        $this->slack->shouldNotReceive('file');
        $this->assertSame(1, $this->runCommand(['--store' => true]));
        $this->assertStringContainsString('설정이 필요합니다', Artisan::output());
        Http::assertNothingSent();
        $this->assertDatabaseCount('slack_original_archives', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public static function invalidArguments(): array
    {
        return ['timestamp absent digits' => [['message_ts' => 'today']],
            'timestamp precision changed' => [['message_ts' => '1796500000.1']],
            'timestamp scientific notation' => [['message_ts' => '1.7965e9']],
            'timestamp suffix' => [['message_ts' => "1796500000.000001\n"]],
            'connection missing' => [['--connection' => null]],
            'connection zero' => [['--connection' => '0']],
            'connection mixed' => [['--connection' => '1 OR 1=1']]];
    }

    #[DataProvider('invalidArguments')]
    public function test_invalid_source_or_connection_arguments_are_rejected_before_any_access(array $overrides): void
    {
        $this->slack->shouldNotReceive('thread');
        $this->assertSame(1, $this->runCommand($overrides + ['--store' => true]));
        Http::assertNothingSent();
        $this->assertDatabaseCount('slack_original_archives', 0);
    }

    public static function unavailableConnections(): array
    {
        return ['disconnected' => [['status' => 'disconnected']], 'folder not selected' => [['selected_folder_id' => null]]];
    }

    #[DataProvider('unavailableConnections')]
    public function test_unavailable_personal_connection_is_not_used(array $changes): void
    {
        $this->connection->update($changes);
        $this->slack->shouldNotReceive('thread');
        $this->assertSame(1, $this->runCommand(['--store' => true]));
        Http::assertNothingSent();
        $this->assertDatabaseCount('slack_original_archives', 0);
    }

    public function test_another_owners_connection_is_not_accepted_even_for_local_preflight(): void
    {
        $other = User::factory()->create(['account_status' => 'active']);
        config(['slack-intake.owner_user_id' => $other->id]);
        $this->slack->shouldNotReceive('thread');
        $this->assertSame(1, $this->runCommand());
        Http::assertNothingSent();
        $this->assertDatabaseCount('slack_original_archives', 0);
    }

    public function test_store_preserves_only_the_exact_root_in_the_configured_private_scope(): void
    {
        $this->slack->shouldReceive('thread')->once()->with('DTEST', self::ANCHOR)->andReturn([
            ['type' => 'message', 'ts' => self::ANCHOR, 'user' => 'UPEER', 'text' => 'Private synthetic original.'],
        ]);
        $this->slack->shouldNotReceive('file');
        $stored = null;
        Http::fake(function ($request) use (&$stored) {
            $base = MicrosoftFileClient::GRAPH.'/drives/personal-drive/items/';
            $url = $request->url();
            if (! str_starts_with($url, $base)) {
                throw new RuntimeException('Unexpected Graph destination.');
            }
            $relative = substr($url, strlen($base));
            $remote = ['id' => 'remote-thread', 'name' => 'snapshot.json', 'file' => [],
                'parentReference' => ['driveId' => 'personal-drive'], 'webUrl' => 'https://onedrive.live.com/?id=remote-thread'];
            if (str_ends_with($relative, '/permissions')) {
                return Http::response(['value' => [
                    ['grantedToV2' => ['user' => ['id' => 'personal-owner']], 'roles' => ['owner']],
                ]]);
            }
            if ($relative === 'folder-a') {
                return Http::response(['id' => 'folder-a', 'name' => 'Original folder', 'folder' => [],
                    'parentReference' => ['driveId' => 'personal-drive']]);
            }
            if ($request->method() === 'PUT') {
                $stored = $request->body();

                return Http::response($remote, 201);
            }
            if (str_starts_with($relative, 'folder-a:/')) {
                return Http::response([], 404);
            }
            if ($relative === 'remote-thread/content') {
                return Http::response($stored);
            }
            if ($relative === 'remote-thread') {
                return Http::response($remote);
            }
            throw new RuntimeException('Unexpected Graph request.');
        });
        $this->assertSame(0, $this->runCommand(['--store' => true]));
        $output = Artisan::output();
        $summary = json_decode(trim($output), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('verified', $summary['status']);
        $this->assertSame(1, $summary['items']);
        $this->assertSame(0, $summary['files']);
        $receipt = SlackOriginalArchive::firstOrFail();
        $this->assertSame(self::ANCHOR, $receipt->anchor_ts);
        $this->assertSame('DTEST', $receipt->channel_id);
        $this->assertSame('TTEST', $receipt->team_id);
        $this->assertSame('UPEER', $receipt->peer_user_id);
        $this->assertSame($this->connection->user_id, $receipt->owner_user_id);
        $this->assertSame($this->connection->id, $receipt->microsoft_file_connection_id);
        $this->assertSame(self::ANCHOR, json_decode($stored, true, flags: JSON_THROW_ON_ERROR)['anchor_ts']);
        $this->assertStringNotContainsString('Private synthetic', $output);
        $this->assertStringNotContainsString('https://', $output);
        $this->assertSame(1, Http::recorded(fn ($request) => $request->method() === 'PUT')->count());
        $this->assertNoBusinessWrites();
    }

    public function test_command_cannot_override_the_configured_conversation_with_an_arbitrary_scope_option(): void
    {
        $this->slack->shouldNotReceive('thread');
        try {
            $this->runCommand(['--store' => true, '--channel' => 'DOTHER']);
            $this->fail('The command must not accept arbitrary conversation scope.');
        } catch (InvalidOptionException) {
            $this->assertDatabaseCount('slack_original_archives', 0);
            Http::assertNothingSent();
        }
    }

    public function test_store_integrates_real_slack_client_private_download_and_graph_byte_verification(): void
    {
        $this->app->instance(SlackOriginalClient::class, new SlackOriginalClient);
        $fileBytes = "AC1032\0\xff\r\nExact drawing original";
        $reference = ['id' => 'FDRAWING', 'name' => '원본.dwg', 'mimetype' => 'application/acad',
            'mode' => 'hosted', 'size' => strlen($fileBytes), 'url_private_download' => 'https://files.slack.com/files-pri/TTEST-FDRAWING/source.dwg?download=1'];
        $remote = [];
        Http::fake(function ($request) use ($fileBytes, $reference, &$remote) {
            $url = $request->url();
            if (str_starts_with($url, 'https://slack.com/api/auth.test')) {
                return Http::response(['ok' => true, 'team_id' => 'TTEST', 'user_id' => 'UOWNER']);
            }
            if (str_starts_with($url, 'https://slack.com/api/conversations.info')) {
                return Http::response(['ok' => true,
                    'channel' => ['id' => 'DTEST', 'is_im' => true, 'user' => 'UPEER', 'num_members' => 2]]);
            }
            if (str_starts_with($url, 'https://slack.com/api/conversations.replies')) {
                return Http::response(['ok' => true, 'messages' => [
                    ['type' => 'message', 'ts' => self::ANCHOR, 'user' => 'UPEER', 'text' => 'Drawing original.', 'files' => [$reference]],
                ]]);
            }
            if (str_starts_with($url, 'https://slack.com/api/files.info')) {
                return Http::response(['ok' => true, 'file' => $reference]);
            }
            if ($url === $reference['url_private_download']) {
                return Http::response($fileBytes, 200, ['Content-Length' => (string) strlen($fileBytes)]);
            }
            $base = MicrosoftFileClient::GRAPH.'/drives/personal-drive/items/';
            if (! str_starts_with($url, $base)) {
                throw new RuntimeException('Unexpected destination.');
            }
            $relative = substr($url, strlen($base));
            if (str_ends_with($relative, '/permissions')) {
                return Http::response(['value' => [
                    ['grantedToV2' => ['user' => ['id' => 'personal-owner']], 'roles' => ['owner']],
                ]]);
            }
            if ($relative === 'folder-a') {
                return Http::response(['id' => 'folder-a', 'name' => 'Original folder', 'folder' => [],
                    'parentReference' => ['driveId' => 'personal-drive']]);
            }
            if ($request->method() === 'PUT') {
                $id = 'remote-'.(count($remote) + 1);
                $remote[$id] = $request->body();

                return Http::response(['id' => $id, 'file' => [], 'parentReference' => ['driveId' => 'personal-drive']], 201);
            }
            if (str_starts_with($relative, 'folder-a:/')) {
                return Http::response([], 404);
            }
            $id = explode('/', $relative)[0];
            if (array_key_exists($id, $remote)) {
                if (str_ends_with($relative, '/content')) {
                    return Http::response($remote[$id]);
                }

                return Http::response(['id' => $id, 'file' => [], 'parentReference' => ['driveId' => 'personal-drive']]);
            }
            throw new RuntimeException('Unexpected Graph request.');
        });
        $this->assertSame(0, $this->runCommand(['--store' => true]));
        $output = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('verified', $output['status']);
        $this->assertSame(2, $output['verified']);
        $this->assertSame(1, $output['files']);
        $receipt = SlackOriginalArchive::with('items')->firstOrFail();
        $file = $receipt->items->firstWhere('kind', 'file');
        $this->assertSame($fileBytes, Storage::disk($file->disk)->get($file->file_path));
        $this->assertSame($fileBytes, $remote[$file->remote_item_id]);
        $this->assertSame(hash('sha256', $fileBytes), $file->sha256);
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://slack.com/api/conversations.replies')
            && $request['channel'] === 'DTEST' && $request['ts'] === self::ANCHOR);
        Http::assertSent(fn ($request) => $request->url() === $reference['url_private_download']
            && $request->hasHeader('Authorization', 'Bearer xoxp-synthetic-user-token'));
        Http::assertSent(fn ($request) => $request->url() === 'https://slack.com/api/auth.test' && $request->method() === 'POST');
        Http::assertNotSent(fn ($request) => str_starts_with($request->url(), 'https://slack.com/')
            && $request->url() !== 'https://slack.com/api/auth.test' && $request->method() !== 'GET');
        $this->assertNoBusinessWrites();
    }

    public function test_provider_exceptions_never_print_source_text_credentials_or_signed_urls(): void
    {
        $this->slack->shouldReceive('thread')->once()->with('DTEST', self::ANCHOR)
            ->andThrow(new RuntimeException('provider-secret private-message https://files.slack.com/files-pri/signed?token=secret'));
        $this->assertSame(1, $this->runCommand(['--store' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('Slack 원본 보관이 완료되지 않았습니다', $output);
        foreach (['provider-secret', 'private-message', 'https://', 'token=secret', 'xoxp-'] as $private) {
            $this->assertStringNotContainsString($private, $output);
        }
        $this->assertSame('failed', SlackOriginalArchive::firstOrFail()->status);
        $this->assertStringNotContainsString('provider-secret', SlackOriginalArchive::firstOrFail()->error);
        Http::assertNothingSent();
        $this->assertNoBusinessWrites();
    }

    public function test_retry_stored_without_store_only_checks_local_receipt_and_never_dispatches_a_copy(): void
    {
        [$receipt, $item] = $this->seedStoredReceipt();
        config(['slack-intake.user_token' => null]);
        $this->connection->update(['selected_folder_id' => null]);
        $this->slack->shouldNotReceive('configured');
        $this->slack->shouldNotReceive('thread');
        $this->slack->shouldNotReceive('file');
        $service = $this->mock(SlackThreadArchive::class);
        $service->shouldNotReceive('archive');
        $service->shouldNotReceive('retryStored');
        $before = $item->fresh()->getAttributes();
        $this->assertSame(0, $this->runCommand(['--retry-stored' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('파일 보관은 실행하지 않았습니다', $output);
        $this->assertStringContainsString('Slack은 조회하지 않습니다', $output);
        $this->assertSame($before, $item->fresh()->getAttributes());
        $this->assertSame('failed', $receipt->fresh()->status);
        Http::assertNothingSent();
        $this->assertNoBusinessWrites();
    }

    public static function unavailableSlackTokens(): array
    {
        return ['missing token' => [null], 'expired token' => ['xoxp-expired-synthetic-token']];
    }

    #[DataProvider('unavailableSlackTokens')]
    public function test_explicit_stored_retry_copies_pinned_bytes_without_a_usable_slack_token_or_default_folder(?string $token): void
    {
        $bytes = "AC1032\0previously received drawing";
        [$receipt, $item] = $this->seedStoredReceipt($bytes);
        config(['slack-intake.user_token' => $token]);
        $this->connection->update(['selected_folder_id' => null, 'selected_folder_name' => null]);
        $this->slack->shouldNotReceive('configured');
        $this->slack->shouldNotReceive('thread');
        $this->slack->shouldNotReceive('file');
        $this->fakeStoredGraph();
        $this->assertSame(0, $this->runCommand(['--retry-stored' => true, '--store' => true]));
        $summary = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('stored_verified', $summary['status']);
        $this->assertFalse($summary['source_refreshed']);
        $this->assertFalse($summary['source_complete']);
        $this->assertSame(0, $summary['remaining']);
        $this->assertSame('verified', $item->fresh()->status);
        $this->assertSame('folder-a', $receipt->fresh()->folder_id);
        $this->assertSame($bytes, Storage::disk($item->disk)->get($item->file_path));
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request->body() === $bytes
            && str_contains($request->url(), '/folder-a:/') && str_contains($request->url(), 'conflictBehavior=fail'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'slack.com'));
        $this->assertNoBusinessWrites();
    }

    public function test_stored_retry_cannot_create_a_receipt_for_an_unreceived_anchor(): void
    {
        config(['slack-intake.user_token' => null]);
        $this->slack->shouldNotReceive('configured');
        $this->slack->shouldNotReceive('thread');
        $this->slack->shouldNotReceive('file');
        $this->assertSame(1, $this->runCommand(['--retry-stored' => true, '--store' => true]));
        $this->assertDatabaseCount('slack_original_archives', 0);
        $this->assertDatabaseCount('slack_original_archive_items', 0);
        Http::assertNothingSent();
    }

    public static function invalidStoredScope(): array
    {
        return ['disabled intake' => ['slack-intake.enabled', false], 'missing workspace' => ['slack-intake.team_id', null],
            'changed workspace' => ['slack-intake.team_id', 'TOTHER'], 'missing channel' => ['slack-intake.channel_id', null],
            'changed user' => ['slack-intake.user_id', 'UOTHER'], 'changed peer' => ['slack-intake.peer_user_id', 'UNEWPEER']];
    }

    #[DataProvider('invalidStoredScope')]
    public function test_stored_retry_still_requires_enabled_and_matching_fixed_scope_even_in_preflight(string $key, mixed $value): void
    {
        $this->seedStoredReceipt();
        config(['slack-intake.user_token' => null, $key => $value]);
        $this->slack->shouldNotReceive('configured');
        $this->slack->shouldNotReceive('thread');
        $this->slack->shouldNotReceive('file');
        $this->assertSame(1, $this->runCommand(['--retry-stored' => true]));
        $this->assertSame(1, $this->runCommand(['--retry-stored' => true, '--store' => true]));
        $this->assertDatabaseCount('slack_original_archives', 1);
        $this->assertDatabaseCount('slack_original_archive_items', 1);
        Http::assertNothingSent();
    }

    public function test_partial_stored_copy_returns_failure_exit_code_and_explicit_remaining_work(): void
    {
        [$receipt] = $this->seedStoredReceipt();
        config(['slack-intake.user_token' => null]);
        $this->slack->shouldNotReceive('configured');
        $this->slack->shouldNotReceive('thread');
        $service = $this->mock(SlackThreadArchive::class);
        $service->shouldNotReceive('archive');
        $service->shouldReceive('retryStored')->once()->withArgs(fn ($anchor, $connection, $actor) => $anchor === self::ANCHOR
            && $connection->id === $this->connection->id && $actor->id === $receipt->owner_user_id)
            ->andReturn(['status' => 'partial', 'remaining' => 1, 'source_refreshed' => false, 'source_complete' => false]);
        $this->assertSame(1, $this->runCommand(['--retry-stored' => true, '--store' => true]));
        $summary = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('partial', $summary['status']);
        $this->assertSame(1, $summary['remaining']);
        $this->assertFalse($summary['source_complete']);
        Http::assertNothingSent();
    }

    public function test_receipt_without_any_received_originals_cannot_be_reported_as_stored_verified(): void
    {
        $this->seedStoredReceipt(withItem: false);
        config(['slack-intake.user_token' => null]);
        $this->slack->shouldNotReceive('configured');
        $this->slack->shouldNotReceive('thread');
        $this->assertSame(1, $this->runCommand(['--retry-stored' => true, '--store' => true]));
        $this->assertSame('failed', SlackOriginalArchive::firstOrFail()->status);
        Http::assertNothingSent();
        $this->assertNoBusinessWrites();
    }

    private function seedStoredReceipt(string $bytes = 'previously received original', bool $withItem = true): array
    {
        $receipt = SlackOriginalArchive::create([
            'uuid' => (string) Str::uuid(), 'owner_user_id' => $this->connection->user_id,
            'team_id' => 'TTEST', 'slack_user_id' => 'UOWNER', 'peer_user_id' => 'UPEER', 'channel_id' => 'DTEST', 'anchor_ts' => self::ANCHOR,
            'microsoft_file_connection_id' => $this->connection->id, 'provider_user_id' => $this->connection->provider_user_id,
            'drive_id' => $this->connection->drive_id, 'folder_id' => 'folder-a', 'folder_name' => 'Original folder', 'status' => 'failed',
        ]);
        if (! $withItem) {
            return [$receipt, null];
        }
        $uuid = (string) Str::uuid();
        $path = 'slack-originals/'.$receipt->owner_user_id.'/'.$receipt->uuid.'/'.$uuid;
        Storage::disk('local')->put($path, $bytes, ['visibility' => 'private']);
        $item = $receipt->items()->create(['uuid' => $uuid, 'kind' => 'file', 'external_id' => 'FSAVED', 'sha256' => hash('sha256', $bytes),
            'original_name' => 'saved.dwg', 'mime_type' => 'application/acad', 'file_size' => strlen($bytes), 'disk' => 'local',
            'file_path' => $path, 'stored_file_name' => $uuid.'-saved.dwg', 'source_metadata' => [], 'status' => 'local']);

        return [$receipt, $item];
    }

    private function fakeStoredGraph(): void
    {
        $stored = null;
        Http::fake(function ($request) use (&$stored) {
            $base = MicrosoftFileClient::GRAPH.'/drives/personal-drive/items/';
            $url = $request->url();
            if (! str_starts_with($url, $base)) {
                throw new RuntimeException('Unexpected Graph destination.');
            }
            $relative = substr($url, strlen($base));
            $remote = ['id' => 'remote-original', 'file' => [], 'parentReference' => ['driveId' => 'personal-drive']];
            if (str_ends_with($relative, '/permissions')) {
                return Http::response(['value' => [
                    ['grantedToV2' => ['user' => ['id' => 'personal-owner']], 'roles' => ['owner']],
                ]]);
            }
            if ($relative === 'folder-a') {
                return Http::response(['id' => 'folder-a', 'name' => 'Original folder', 'folder' => [],
                    'parentReference' => ['driveId' => 'personal-drive']]);
            }
            if ($request->method() === 'PUT') {
                $stored = $request->body();

                return Http::response($remote, 201);
            }
            if (str_starts_with($relative, 'folder-a:/')) {
                return $stored === null ? Http::response([], 404) : Http::response($remote);
            }
            if ($relative === 'remote-original/content') {
                return Http::response($stored);
            }
            if ($relative === 'remote-original') {
                return Http::response($remote);
            }
            throw new RuntimeException('Unexpected Graph request.');
        });
    }

    private function runCommand(array $overrides = []): int
    {
        return Artisan::call('slack:archive-thread', $overrides + ['message_ts' => self::ANCHOR, '--connection' => (string) $this->connection->id]);
    }

    private function assertNoBusinessWrites(): void
    {
        Bus::assertNothingDispatched();
        Queue::assertNothingPushed();
        $this->assertSame(0, IntelligentDocument::count());
        $this->assertSame(0, CommunicationMessage::count());
    }
}
