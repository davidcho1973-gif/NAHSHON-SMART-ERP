<?php

namespace Tests\Feature;

use App\Models\MicrosoftFileConnection;
use App\Models\SlackOriginalArchive;
use App\Models\SlackOriginalArchiveItem;
use App\Models\User;
use App\Services\Slack\SlackArchiveHistory;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SlackArchiveHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private MicrosoftFileConnection $connection;

    private SlackArchiveHistory $history;

    private int $archiveSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Queue::fake();
        Http::preventStrayRequests();
        $this->owner = User::factory()->create(['account_status' => 'active']);
        $this->connection = $this->connectionFor($this->owner);
        $this->history = app(SlackArchiveHistory::class);
    }

    protected function tearDown(): void
    {
        Http::assertNothingSent();
        Bus::assertNothingDispatched();
        Queue::assertNothingPushed();
        parent::tearDown();
    }

    public function test_history_returns_only_safe_explicit_fields_and_saved_verification_times(): void
    {
        $archive = $this->archive(['last_archived_at' => '2026-12-05T15:10:00+00:00']);
        $this->item($archive, ['verified_at' => '2026-12-05T15:09:00+00:00', 'file_size' => 0]);
        $this->item($archive, ['kind' => 'thread', 'original_name' => 'thread-snapshot.json']);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $result = $this->history->forOwner($this->owner);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(['total_archives', 'archive_limit', 'item_limit', 'has_more_archives', 'archives'], array_keys($result));
        $this->assertSame(1, $result['total_archives']);
        $this->assertFalse($result['has_more_archives']);
        $receipt = $result['archives'][0];
        $this->assertSame(['status', 'source_complete', 'folder_name', 'created_at', 'last_archived_at', 'counts',
            'items_truncated', 'items_omitted_count', 'items'], array_keys($receipt));
        $this->assertSame(['total' => 2, 'verified' => 2, 'file' => 1, 'thread' => 1], $receipt['counts']);
        $this->assertTrue($receipt['source_complete']);
        $this->assertSame('Pinned original folder', $receipt['folder_name']);
        $this->assertSame('2026-12-05T15:10:00+00:00', CarbonImmutable::parse($receipt['last_archived_at'])->utc()->toIso8601String());
        $this->assertSame('2026-12-05T15:09:00+00:00', CarbonImmutable::parse($receipt['items'][1]['verified_at'])->utc()->toIso8601String());
        $this->assertSame(0, $receipt['items'][1]['size']);
        foreach ($receipt['items'] as $item) {
            $this->assertSame(['original_name', 'kind', 'size', 'status', 'verified_at', 'web_url'], array_keys($item));
        }
        $serialized = json_encode($result, JSON_THROW_ON_ERROR);
        foreach (['private-source', 'hidden-provider', 'hidden-drive', 'hidden-channel', 'hidden-owner-email',
            'hidden-access-token', 'hidden-refresh-token', 'hidden-remote', 'hidden-path', 'hidden-error', 'hidden-sha'] as $secret) {
            $this->assertStringNotContainsString($secret, $serialized);
        }
        $this->assertCount(4, $queries);
        foreach ($queries as $query) {
            $this->assertStringStartsWith('select ', strtolower($query['query']));
            $this->assertStringNotContainsString('source_metadata', $query['query']);
            $this->assertStringNotContainsString('access_token', $query['query']);
            $this->assertStringNotContainsString('file_path', $query['query']);
        }
    }

    public function test_other_owners_and_inconsistent_destination_receipts_are_hidden(): void
    {
        $mine = $this->archive();
        $this->item($mine, ['original_name' => 'visible.txt']);
        $other = User::factory()->create(['account_status' => 'active', 'access_role' => 'super_admin']);
        $otherConnection = $this->connectionFor($other);
        $theirArchive = $this->archive(['owner_user_id' => $other->id], $otherConnection);
        $this->item($theirArchive, ['original_name' => 'other-user-secret.txt']);
        $wrongOwner = $this->archive([], $otherConnection);
        $this->item($wrongOwner, ['original_name' => 'mismatched-owner-secret.txt']);
        $wrongProvider = $this->archive(['provider_user_id' => 'wrong-provider']);
        $this->item($wrongProvider, ['original_name' => 'mismatched-provider-secret.txt']);
        $wrongDrive = $this->archive(['drive_id' => 'wrong-drive']);
        $this->item($wrongDrive, ['original_name' => 'mismatched-drive-secret.txt']);

        $mine = $this->history->forOwner($this->owner);
        $theirs = $this->history->forOwner($other);

        $this->assertSame(1, $mine['total_archives']);
        $this->assertSame('visible.txt', $mine['archives'][0]['items'][0]['original_name']);
        $this->assertSame(1, $theirs['total_archives']);
        $this->assertSame('other-user-secret.txt', $theirs['archives'][0]['items'][0]['original_name']);
    }

    public function test_disconnected_connection_and_disabled_intake_preserve_owned_historical_evidence(): void
    {
        $archive = $this->archive();
        $this->item($archive);
        $this->connection->update(['status' => 'disconnected', 'access_token' => null, 'refresh_token' => null,
            'selected_folder_id' => 'new-folder', 'selected_folder_name' => 'New selection']);
        config(['slack-intake.enabled' => false, 'slack-intake.owner_user_id' => 999999,
            'slack-intake.user_token' => '', 'services.microsoft_files.client_id' => '']);

        $result = $this->history->forOwner($this->owner);

        $this->assertSame(1, $result['total_archives']);
        $this->assertSame('Pinned original folder', $result['archives'][0]['folder_name']);
        $this->assertSame('https://onedrive.live.com/?id=synthetic-proof', $result['archives'][0]['items'][0]['web_url']);
    }

    public function test_stale_active_user_cannot_read_after_account_deactivation(): void
    {
        $this->archive();
        User::whereKey($this->owner->id)->update(['account_status' => 'suspended']);
        $this->assertSame('active', $this->owner->account_status);

        $this->assertForbidden($this->owner);
    }

    public function test_unsaved_user_cannot_read_history(): void
    {
        $this->assertForbidden(new User(['account_status' => 'active']));
    }

    public function test_history_without_records_has_explicit_empty_counts_and_limits(): void
    {
        $this->assertSame(['total_archives' => 0, 'archive_limit' => 20, 'item_limit' => 20,
            'has_more_archives' => false, 'archives' => []], $this->history->forOwner($this->owner));
    }

    public function test_page_shows_only_signed_in_owners_history_without_provider_work(): void
    {
        $mine = $this->archive();
        $this->item($mine, ['original_name' => 'my-visible-original.txt']);
        $other = User::factory()->create(['account_status' => 'active', 'access_role' => 'super_admin']);
        $otherConnection = $this->connectionFor($other);
        $theirArchive = $this->archive(['owner_user_id' => $other->id], $otherConnection);
        $this->item($theirArchive, ['original_name' => 'other-private-original.txt']);
        $inconsistent = $this->archive([], $otherConnection);
        $this->item($inconsistent, ['original_name' => 'inconsistent-private-original.txt']);
        $this->connection->update(['status' => 'disconnected', 'access_token' => null, 'refresh_token' => null]);

        $this->actingAs($this->owner)->get(route('personal-drive.index'))->assertOk()
            ->assertViewHas('slackHistory', fn (array $history): bool => $history['total_archives'] === 1)
            ->assertSee('my-visible-original.txt')->assertDontSee('other-private-original.txt')
            ->assertDontSee('inconsistent-private-original.txt')->assertDontSee('private-source')
            ->assertDontSee('hidden-access-token')->assertDontSee('hidden-error');
        $this->actingAs($other)->get(route('personal-drive.index'))->assertOk()
            ->assertSee('other-private-original.txt')->assertDontSee('my-visible-original.txt')
            ->assertDontSee('inconsistent-private-original.txt');
    }

    public function test_inactive_account_cannot_view_archive_history_page(): void
    {
        $this->item($this->archive(), ['original_name' => 'inactive-private-original.txt']);
        $this->owner->update(['account_status' => 'suspended']);

        $this->actingAs($this->owner)->getJson(route('personal-drive.index'))
            ->assertForbidden()->assertDontSee('inactive-private-original.txt');
    }

    public function test_page_escapes_source_names_and_secures_verified_external_links(): void
    {
        $unsafeName = '<img src=x onerror=alert("file")>.txt';
        $unsafeFolder = '<script>alert("folder")</script>';
        $archive = $this->archive(['folder_name' => $unsafeFolder]);
        $this->item($archive, ['original_name' => $unsafeName, 'web_url' => 'https://1drv.ms/f/synthetic-safe']);
        $this->item($archive, ['original_name' => 'unsafe-link.txt', 'web_url' => 'javascript:alert("link")']);
        $this->item($archive, ['original_name' => 'unverified.txt', 'status' => 'local',
            'verified_at' => null, 'web_url' => 'https://1drv.ms/f/unverified']);

        $response = $this->actingAs($this->owner)->get(route('personal-drive.index'))->assertOk()
            ->assertSee($unsafeName)->assertSee($unsafeFolder)
            ->assertDontSee($unsafeName, false)->assertDontSee($unsafeFolder, false)
            ->assertDontSee('javascript:alert("link")', false)->assertDontSee('https://1drv.ms/f/unverified', false);
        $document = new \DOMDocument;
        $previousErrors = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($response->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }
        $links = (new \DOMXPath($document))->query('//a[@href="https://1drv.ms/f/synthetic-safe"]');
        $this->assertSame(1, $links->length);
        $link = $links->item(0);
        $this->assertSame('_blank', $link->getAttribute('target'));
        $rel = preg_split('/\s+/', $link->getAttribute('rel'));
        $this->assertContains('noopener', $rel);
        $this->assertContains('noreferrer', $rel);
        $this->assertSame('OneDrive에서 열기', trim($link->textContent));
    }

    public function test_archive_and_per_parent_item_limits_keep_full_counts_without_n_plus_one_queries(): void
    {
        for ($archiveIndex = 1; $archiveIndex <= 22; $archiveIndex++) {
            $archive = $this->archive(['folder_name' => 'Folder '.$archiveIndex]);
            for ($itemIndex = 1; $itemIndex <= 21; $itemIndex++) {
                $this->item($archive, ['original_name' => $archiveIndex.'-'.$itemIndex.'.txt',
                    'status' => $itemIndex === 1 ? 'failed' : 'verified',
                    'verified_at' => $itemIndex === 1 ? null : now(), 'kind' => $itemIndex === 21 ? 'thread' : 'file']);
            }
        }
        DB::enableQueryLog();
        DB::flushQueryLog();

        $result = $this->history->forOwner($this->owner);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertSame(22, $result['total_archives']);
        $this->assertTrue($result['has_more_archives']);
        $this->assertCount(20, $result['archives']);
        $this->assertCount(4, $queries);
        foreach ($result['archives'] as $index => $archive) {
            $sourceIndex = 22 - $index;
            $this->assertSame('Folder '.$sourceIndex, $archive['folder_name']);
            $this->assertSame(['total' => 21, 'verified' => 20, 'file' => 20, 'thread' => 1], $archive['counts']);
            $this->assertFalse($archive['source_complete']);
            $this->assertTrue($archive['items_truncated']);
            $this->assertSame(1, $archive['items_omitted_count']);
            $this->assertCount(20, $archive['items']);
            $this->assertSame($sourceIndex.'-21.txt', $archive['items'][0]['original_name']);
            $this->assertSame($sourceIndex.'-2.txt', $archive['items'][19]['original_name']);
        }
    }

    public static function archiveStates(): array
    {
        return [
            'complete source' => ['verified', 'verified', true, true],
            'stored retry only' => ['stored_verified', 'verified', true, false],
            'partial' => ['partial', 'verified', true, false],
            'failed' => ['failed', 'verified', true, false],
            'collecting' => ['collecting', 'verified', true, false],
            'saving' => ['saving', 'verified', true, false],
            'inconsistent item status' => ['verified', 'failed', true, false],
            'missing verification evidence' => ['verified', 'verified', false, false],
        ];
    }

    #[DataProvider('archiveStates')]
    public function test_source_completeness_preserves_receipt_state_and_requires_all_item_proofs(
        string $archiveStatus, string $itemStatus, bool $hasVerifiedAt, bool $complete
    ): void {
        $archive = $this->archive(['status' => $archiveStatus]);
        $this->item($archive, ['status' => $itemStatus, 'verified_at' => $hasVerifiedAt ? now() : null]);

        $result = $this->history->forOwner($this->owner)['archives'][0];

        $this->assertSame($archiveStatus, $result['status']);
        $this->assertSame($complete, $result['source_complete']);
        $hasProof = $itemStatus === 'verified' && $hasVerifiedAt;
        $this->assertSame($hasProof ? 1 : 0, $result['counts']['verified']);
        $this->assertSame($hasProof ? 'https://onedrive.live.com/?id=synthetic-proof' : null, $result['items'][0]['web_url']);
    }

    public function test_verified_parent_without_items_cannot_claim_complete_source(): void
    {
        $this->archive();

        $result = $this->history->forOwner($this->owner)['archives'][0];

        $this->assertFalse($result['source_complete']);
        $this->assertSame(['total' => 0, 'verified' => 0, 'file' => 0, 'thread' => 0], $result['counts']);
        $this->assertSame([], $result['items']);
    }

    public function test_cancelled_or_failed_unstarted_intake_is_not_shown_as_waiting(): void
    {
        foreach (['cancelled', 'failed'] as $state) {
            $archive = $this->archive(['status' => 'queued', 'intake_state' => $state]);
            $result = $this->history->forOwner($this->owner)['archives'][0];
            $this->assertSame($state, $result['status']);
            $this->assertFalse($result['source_complete']);
            $archive->delete();
        }
        $archive = $this->archive(['status' => 'verified', 'intake_state' => 'cancelled']);
        $this->item($archive, ['status' => 'verified', 'verified_at' => now()]);
        $this->assertTrue($this->history->forOwner($this->owner)['archives'][0]['source_complete']);
    }

    public static function storedEvidenceStates(): array
    {
        return [
            'stored without items' => ['stored_verified', [], '보관 기록 확인 필요', false],
            'stored without verification time' => ['stored_verified', [['status' => 'verified', 'verified_at' => null]], '보관 기록 확인 필요', false],
            'stored with failed item' => ['stored_verified', [['status' => 'failed', 'verified_at' => '2026-12-05T15:00:00+00:00']], '보관 기록 확인 필요', false],
            'stored with incomplete set' => ['stored_verified', [['status' => 'verified'], ['status' => 'local', 'verified_at' => null]], '보관 기록 확인 필요', false],
            'stored with complete evidence' => ['stored_verified', [['status' => 'verified']], '접수된 원본 확인 완료', true],
            'partial without items' => ['partial', [], '보관 기록 확인 필요', false],
            'partial without verified item' => ['partial', [['status' => 'verified', 'verified_at' => null]], '보관 기록 확인 필요', false],
            'partial with some verified evidence' => ['partial', [['status' => 'verified'], ['status' => 'local', 'verified_at' => null]], '일부 원본 보관 완료', false],
        ];
    }

    #[DataProvider('storedEvidenceStates')]
    public function test_page_does_not_claim_stored_or_partial_completion_without_item_evidence(
        string $status, array $items, string $label, bool $storedComplete
    ): void {
        $archive = $this->archive(['status' => $status]);
        foreach ($items as $item) {
            $this->item($archive, $item);
        }

        $response = $this->actingAs($this->owner)->get(route('personal-drive.index'))->assertOk();

        $response->assertSee($label);
        $this->assertFalse($response->viewData('slackHistory')['archives'][0]['source_complete']);
        if ($storedComplete) {
            $response->assertSee('접수된 원본의 저장본을 확인했습니다. Slack 대화 전체를 수집했는지는 별도 확인이 필요합니다.');
        } else {
            $response->assertDontSee('접수된 원본 확인 완료')
                ->assertDontSee('접수된 원본의 저장본을 확인했습니다.');
        }
        if ($label !== '일부 원본 보관 완료') {
            $response->assertDontSee('일부 원본 보관 완료');
        }
    }

    public static function oneDriveUrls(): array
    {
        return [
            'live' => ['https://onedrive.live.com/?id=synthetic&cid=synthetic', true],
            'short' => ['https://1drv.ms/f/synthetic', true],
            'explicit TLS port' => ['https://onedrive.live.com:443/?id=synthetic', true],
            'encoded space in path' => ['https://onedrive.live.com/a%20b', true],
            'missing' => [null, false],
            'empty' => ['', false],
            'http' => ['http://onedrive.live.com/item', false],
            'javascript' => ['javascript:alert(1)', false],
            'data' => ['data:text/html,example', false],
            'relative' => ['/original', false],
            'scheme relative' => ['//onedrive.live.com/item', false],
            'external host' => ['https://example.test/item', false],
            'suffix host' => ['https://onedrive.live.com.example.test/item', false],
            'prefix host' => ['https://example.onedrive.live.com/item', false],
            'trailing dot' => ['https://onedrive.live.com./item', false],
            'userinfo' => ['https://owner@onedrive.live.com/item', false],
            'userinfo password' => ['https://owner:secret@1drv.ms/item', false],
            'userinfo external target' => ['https://onedrive.live.com@example.test/item', false],
            'empty userinfo' => ['https://@onedrive.live.com/item', false],
            'fragment' => ['https://onedrive.live.com/item#section', false],
            'empty fragment' => ['https://1drv.ms/item#', false],
            'different port' => ['https://1drv.ms:8443/item', false],
            'newline' => ["https://onedrive.live.com/a\nb", false],
            'tab in host' => ["https://onedrive.live.com\t/item", false],
            'delete control' => ["https://onedrive.live.com/a\x7fb", false],
            'encoded newline' => ['https://onedrive.live.com/a%0Ab', false],
            'encoded null' => ['https://onedrive.live.com/a%00b', false],
            'backslash' => ['https://onedrive.live.com/\\example.test', false],
            'encoded backslash' => ['https://onedrive.live.com/%5cexample.test', false],
        ];
    }

    #[DataProvider('oneDriveUrls')]
    public function test_only_safe_verified_onedrive_links_are_exposed(?string $url, bool $safe): void
    {
        $this->item($this->archive(), ['web_url' => $url]);

        $result = $this->history->forOwner($this->owner);

        $this->assertSame($safe ? $url : null, $result['archives'][0]['items'][0]['web_url']);
    }

    private function assertForbidden(User $user): void
    {
        try {
            $this->history->forOwner($user);
            $this->fail('Inactive or unsaved actors must not read archive receipts.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    private function connectionFor(User $owner): MicrosoftFileConnection
    {
        $id = Str::uuid()->toString();

        return MicrosoftFileConnection::create([
            'user_id' => $owner->id, 'provider_user_id' => 'hidden-provider-'.$id, 'drive_id' => 'hidden-drive-'.$id,
            'email' => 'hidden-owner-email@example.test', 'client_id' => 'synthetic-files-client',
            'access_token' => 'hidden-access-token', 'refresh_token' => 'hidden-refresh-token', 'status' => 'active',
            'granted_scopes' => 'Files.ReadWrite', 'selected_folder_id' => 'selected-folder',
            'selected_folder_name' => 'Current folder',
        ]);
    }

    private function archive(array $attributes = [], ?MicrosoftFileConnection $connection = null): SlackOriginalArchive
    {
        $connection ??= $this->connection;

        return SlackOriginalArchive::create(array_merge([
            'uuid' => Str::uuid()->toString(), 'owner_user_id' => $this->owner->id, 'team_id' => 'hidden-team',
            'slack_user_id' => 'hidden-slack-user', 'peer_user_id' => 'hidden-peer', 'channel_id' => 'hidden-channel',
            'anchor_ts' => '1796500000.'.str_pad((string) ++$this->archiveSequence, 6, '0', STR_PAD_LEFT),
            'microsoft_file_connection_id' => $connection->id, 'provider_user_id' => $connection->provider_user_id,
            'drive_id' => $connection->drive_id, 'folder_id' => 'hidden-folder', 'folder_name' => 'Pinned original folder',
            'status' => 'verified', 'last_archived_at' => now(), 'error' => 'hidden-error',
        ], $attributes));
    }

    private function item(SlackOriginalArchive $archive, array $attributes = []): SlackOriginalArchiveItem
    {
        $id = Str::uuid()->toString();

        return $archive->items()->create(array_merge([
            'uuid' => $id, 'kind' => 'file', 'external_id' => 'hidden-external-'.$id,
            'sha256' => str_pad('hidden-sha', 64, '0'), 'original_name' => 'original.txt', 'mime_type' => 'text/plain',
            'file_size' => 42, 'disk' => 'hidden-disk', 'file_path' => 'hidden-path/'.$id,
            'stored_file_name' => 'hidden-stored-name', 'source_metadata' => ['text' => 'private-source'],
            'status' => 'verified', 'remote_item_id' => 'hidden-remote',
            'web_url' => 'https://onedrive.live.com/?id=synthetic-proof', 'verified_at' => now(), 'error' => 'hidden-error',
        ], $attributes));
    }
}
