<?php

namespace Tests\Feature;

use App\Models\CommunicationMessage;
use App\Models\IntelligentDocument;
use App\Models\MicrosoftFileConnection;
use App\Models\SlackOriginalArchive;
use App\Models\SlackOriginalArchiveItem;
use App\Models\User;
use App\Services\Slack\SlackOriginalClient;
use App\Services\Slack\SlackThreadArchive;
use App\Services\Storage\MicrosoftFileClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RuntimeException;
use Tests\TestCase;

class SlackThreadArchiveTest extends TestCase
{
    use RefreshDatabase;

    private const ANCHOR = '1796500000.000001';

    private User $owner;

    private MicrosoftFileConnection $connection;

    private SlackOriginalClient $slack;

    private array $messages = [];

    private array $files = [];

    private array $fileReads = [];

    private array $remote = [];

    private array $graphOptions = [];

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->owner = User::factory()->create(['access_role' => 'super_admin', 'account_status' => 'active']);
        config([
            'services.microsoft_files.client_id' => 'files-client', 'services.microsoft_files.client_secret' => 'files-secret',
            'document-intelligence.disk' => 'local', 'filesystems.disks.local.visibility' => 'private',
            'slack-intake.enabled' => true, 'slack-intake.owner_user_id' => $this->owner->id,
            'slack-intake.team_id' => 'TTEST', 'slack-intake.user_id' => 'UOWNER',
            'slack-intake.peer_user_id' => 'UPEER', 'slack-intake.channel_id' => 'DTEST',
        ]);
        $this->connection = $this->newConnection();
        $this->messages = [['type' => 'message', 'ts' => self::ANCHOR, 'user' => 'UPEER', 'text' => 'Synthetic source message.', 'files' => []]];
        $this->slack = Mockery::mock(SlackOriginalClient::class);
        $this->slack->shouldReceive('thread')->byDefault()->with('DTEST', self::ANCHOR)->andReturnUsing(fn () => $this->messages);
        $this->slack->shouldReceive('file')->byDefault()->andReturnUsing(function (array $reference): array {
            $this->fileReads[] = $reference['id'];
            $file = $this->files[$reference['id']] ?? new RuntimeException('Missing private file: provider-secret');
            if ($file instanceof RuntimeException) {
                throw $file;
            }

            return $file;
        });
        $this->app->instance(SlackOriginalClient::class, $this->slack);
        $this->fakeGraph();
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            // Release fixture originals, remote copies and fake callbacks after
            // all framework assertions have finished.
            $this->messages = [];
            $this->files = [];
            $this->fileReads = [];
            $this->remote = [];
            $this->graphOptions = [];
            unset($this->owner, $this->connection, $this->slack);
        }
    }

    public function test_exact_dwg_zip_and_empty_bytes_are_private_and_verified_without_creating_business_records(): void
    {
        $disk = Mockery::mock(Storage::disk('local'))->makePartial();
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $expected = ['FDWG' => "AC1032\0\xff\r\nDWG original", 'FZIP' => "PK\x03\x04\0\x01\xff\r\nZIP original", 'FEMPTY' => ''];
        $this->attach('FDWG', '배관 원본.dwg', $expected['FDWG'], 'application/acad');
        $this->attach('FZIP', '도면 묶음.zip', $expected['FZIP'], 'application/zip');
        $this->attach('FEMPTY', 'empty.txt', '', 'text/plain');
        $result = $this->runArchive();
        $this->assertSame('verified', $result['status']);
        $this->assertSame(4, $result['items']);
        $this->assertSame(3, $result['files']);
        $this->assertDatabaseCount('slack_original_archives', 1);
        $this->assertDatabaseCount('slack_original_archive_items', 4);
        foreach (SlackOriginalArchiveItem::where('kind', 'file')->get() as $item) {
            $bytes = $expected[$item->external_id];
            $this->assertSame($bytes, Storage::disk($item->disk)->get($item->file_path));
            // Windows chmod/stat cannot represent the Unix private mode used by Storage::fake.
            $disk->shouldHaveReceived('put')->with($item->file_path, $bytes, ['visibility' => 'private'])->once();
            $this->assertStringStartsWith('slack-originals/'.$this->owner->id.'/', $item->file_path);
            $this->assertSame(strlen($bytes), $item->file_size);
            $this->assertSame(hash('sha256', $bytes), $item->sha256);
            $this->assertSame('verified', $item->status);
            $this->assertNotNull($item->verified_at);
            $remote = collect($this->remote)->firstWhere('id', $item->remote_item_id);
            $this->assertSame($bytes, $remote['bytes']);
            $this->assertStringEndsWith($item->original_name, $item->stored_file_name);
        }
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request->body() === $expected['FDWG']);
        Http::assertNotSent(fn ($request) => $request->method() === 'PUT' && ! str_contains($request->url(), 'conflictBehavior=fail'));
        $this->assertNoBusinessWrites();
    }

    public function test_snapshot_keeps_text_revisions_and_safe_file_fields_but_omits_private_urls_and_provider_payloads(): void
    {
        $this->attach('FFILE', '원본.pdf', 'pdf bytes', 'application/pdf');
        $this->messages[0] += ['url_private' => 'provider-secret', 'blocks' => [['token' => 'provider-secret']],
            'edited' => ['user' => 'UPEER', 'ts' => '1796500001.000001', 'url' => 'provider-secret']];
        $this->messages[0]['text'] = 'User supplied link https://example.test/drawing stays in the original.';
        $this->messages[0]['files'][0] += ['url_private' => 'https://files.slack.com/files-pri/provider-secret',
            'url_private_download' => 'provider-secret', 'thumb_360' => 'provider-secret', 'shares' => ['provider-secret']];
        $reply = ['type' => 'message', 'ts' => '1796500002.000001', 'thread_ts' => self::ANCHOR, 'user' => 'UOWNER', 'text' => 'Received.'];
        $this->messages = [$reply, $this->messages[0]];
        $this->runArchive();
        $snapshot = $this->snapshot();
        $this->assertSame([self::ANCHOR, $reply['ts']], array_column($snapshot['messages'], 'ts'));
        $this->assertSame($this->messages[1]['text'], $snapshot['messages'][0]['text']);
        $this->assertSame(['user' => 'UPEER', 'ts' => '1796500001.000001'], $snapshot['messages'][0]['edited']);
        $this->assertSame('원본.pdf', $snapshot['messages'][0]['files'][0]['name']);
        $this->assertStringNotContainsString('provider-secret', json_encode($snapshot));
        $this->assertStringNotContainsString('url_private', json_encode($snapshot));
        $file = SlackOriginalArchiveItem::where('kind', 'file')->firstOrFail();
        $this->assertArrayNotHasKey('url_private', $file->source_metadata);
        $this->assertArrayNotHasKey('web_url', $file->toArray());
        $this->assertArrayNotHasKey('file_path', $file->toArray());
        $receipt = SlackOriginalArchive::with('items')->firstOrFail()->toArray();
        foreach (['drive_id', 'folder_id', 'channel_id', 'anchor_ts', 'items'] as $private) {
            $this->assertArrayNotHasKey($private, $receipt);
        }
        $this->assertNoBusinessWrites();
    }

    public function test_duplicate_file_references_and_retries_reuse_originals_without_remote_overwrite(): void
    {
        $this->attach('FDUP', 'same.zip', "PK\0same");
        $this->messages[] = ['type' => 'message', 'ts' => '1796500001.000001', 'thread_ts' => self::ANCHOR,
            'text' => 'Repeated reference', 'files' => [$this->messages[0]['files'][0]]];
        $this->runArchive();
        $paths = SlackOriginalArchiveItem::orderBy('id')->pluck('file_path')->all();
        $putCount = $this->putCount();
        $before = $this->remote;
        $second = $this->runArchive();
        $this->assertSame(1, $second['files']);
        $this->assertSame(['FDUP', 'FDUP'], $this->fileReads);
        $this->assertSame($paths, SlackOriginalArchiveItem::orderBy('id')->pluck('file_path')->all());
        $this->assertSame($putCount, $this->putCount());
        $this->assertSame($before, $this->remote);
        $this->assertDatabaseCount('slack_original_archives', 1);
        $this->assertDatabaseCount('slack_original_archive_items', 2);
    }

    public function test_rich_blocks_and_legacy_attachments_preserve_business_text_and_reference_archived_private_media(): void
    {
        $this->attach('FDWG', 'diagram.dwg', 'drawing bytes');
        $this->messages[0]['blocks'] = [
            ['type' => 'rich_text', 'elements' => [['type' => 'rich_text_section', 'elements' => [
                ['type' => 'text', 'text' => '현장 배관 작업 완료', 'style' => ['bold' => true]],
                ['type' => 'link', 'text' => '시방서', 'url' => 'https://example.test/specification'],
            ]]]],
            ['type' => 'image', 'alt_text' => '확인 사진', 'image_url' => 'https://files.slack.com/files-pri/TTEST-FDWG/diagram?token=private-secret'],
        ];
        $this->messages[0]['attachments'] = [['pretext' => '작업 메모', 'fallback' => '최초 원문', 'text' => '수정 이력',
            'fields' => [['title' => '현장', 'value' => '703K', 'short' => true]], 'title_link' => 'https://example.test/site']];
        $this->runArchive();
        $snapshot = $this->snapshot();
        $this->assertFalse($snapshot['unsupported_content']);
        $message = $snapshot['messages'][0];
        $this->assertSame($this->messages[0]['blocks'][0], $message['blocks'][0]);
        $this->assertEquals($this->messages[0]['attachments'], $message['attachments']);
        $this->assertSame('FDWG', $message['blocks'][1]['image_url_slack_file_id']);
        $this->assertSame('확인 사진', $message['blocks'][1]['alt_text']);
        $this->assertArrayNotHasKey('image_url', $message['blocks'][1]);
        $this->assertStringNotContainsString('private-secret', json_encode($snapshot));
    }

    public function test_table_rows_cell_types_and_column_settings_are_preserved_as_original_business_content(): void
    {
        $table = ['type' => 'table', 'block_id' => 'daily-progress', 'rows' => [
            [['type' => 'raw_text', 'text' => '공종'], ['type' => 'raw_text', 'text' => '수량']],
            [['type' => 'raw_text', 'text' => '급수 배관'], ['type' => 'raw_number', 'value' => 12.5]],
        ], 'column_settings' => [['align' => 'left', 'is_wrapped' => true], ['align' => 'right', 'is_wrapped' => false]]];
        $this->messages[0]['blocks'] = [$table];
        $this->runArchive();
        $snapshot = $this->snapshot();
        $this->assertFalse($snapshot['unsupported_content']);
        $this->assertSame($table, $snapshot['messages'][0]['blocks'][0]);
        $this->assertSame(12.5, $snapshot['messages'][0]['blocks'][0]['rows'][1][1]['value']);
    }

    public static function unsupportedStructuredContent(): array
    {
        return ['unknown block type' => [['type' => 'future_matrix', 'text' => 'Known fallback'], 'unsupported_content'],
            'unknown content field' => [['type' => 'section', 'text' => 'Known fallback', 'future_payload' => ['text' => 'Unrecognized payload']], 'unsupported_content'],
            'external image bytes unavailable' => [['type' => 'image', 'image_url' => 'https://example.test/source.jpg', 'alt_text' => 'External image'], 'unsupported_external_media']];
    }

    #[DataProvider('unsupportedStructuredContent')]
    public function test_unknown_or_unreceived_structured_content_is_not_silently_reported_complete(array $block, string $marker): void
    {
        $this->messages[0]['blocks'] = [$block];
        $this->expectFailure();
        $snapshot = $this->snapshot();
        $this->assertTrue($snapshot['unsupported_content']);
        $this->assertTrue($snapshot['messages'][0]['blocks'][0][$marker]);
        $this->assertSame($block['type'], $snapshot['messages'][0]['blocks'][0]['type']);
        if (isset($block['text'])) {
            $this->assertSame($block['text'], $snapshot['messages'][0]['blocks'][0]['text']);
        }
        $this->assertDatabaseCount('slack_original_archive_items', 1);
        $this->assertSame('local', SlackOriginalArchiveItem::firstOrFail()->status);
        Http::assertNothingSent();
    }

    public static function unsupportedPrivateMedia(): array
    {
        return ['embedded download URL' => [['type' => 'image', 'image_url' => 'https://files.slack.com/files-pri/TTEST-FHIDDEN/photo?token=private-secret', 'alt_text' => 'Unlisted original']],
            'unlisted Slack file ID' => [['type' => 'image', 'slack_file' => ['id' => 'FHIDDEN'], 'alt_text' => 'Unlisted original']]];
    }

    #[DataProvider('unsupportedPrivateMedia')]
    public function test_unreferenced_private_media_keeps_a_failed_snapshot_instead_of_claiming_complete_backup(array $block): void
    {
        $this->messages[0]['blocks'] = [$block];
        $this->expectFailure();
        $snapshot = $this->snapshot();
        $this->assertTrue($snapshot['unsupported_content']);
        $this->assertTrue($snapshot['messages'][0]['blocks'][0]['unsupported_private_media']);
        $this->assertSame('Unlisted original', $snapshot['messages'][0]['blocks'][0]['alt_text']);
        $this->assertStringNotContainsString('private-secret', json_encode($snapshot));
        $this->assertDatabaseCount('slack_original_archive_items', 1);
        $this->assertSame([], $this->fileReads);
        Http::assertNothingSent();
    }

    public function test_missing_local_originals_are_restored_from_identical_fresh_bytes_without_new_versions_or_uploads(): void
    {
        $this->attach('FRESTORE', 'source.zip', "PK\0restorable bytes");
        $this->runArchive();
        $items = SlackOriginalArchiveItem::orderBy('id')->get();
        $bytes = [];
        foreach ($items as $item) {
            $bytes[$item->id] = Storage::disk($item->disk)->get($item->file_path);
            Storage::disk($item->disk)->delete($item->file_path);
        }
        $writes = $this->putCount();
        $this->runArchive();
        $this->assertDatabaseCount('slack_original_archive_items', 2);
        foreach ($items as $item) {
            $this->assertSame($bytes[$item->id], Storage::disk($item->disk)->get($item->file_path));
            $this->assertSame($item->sha256, hash('sha256', $bytes[$item->id]));
        }
        $this->assertSame($writes, $this->putCount());
    }

    public function test_changed_fresh_bytes_never_fill_a_missing_path_with_a_different_original_version(): void
    {
        $this->attach('FVERSION', 'source.dwg', 'old original');
        $this->runArchive();
        $old = SlackOriginalArchiveItem::where('kind', 'file')->firstOrFail();
        Storage::disk($old->disk)->delete($old->file_path);
        $this->files['FVERSION']['bytes'] = 'new original';
        $this->runArchive();
        $this->assertFalse(Storage::disk($old->disk)->exists($old->file_path));
        $this->assertSame(hash('sha256', 'old original'), $old->fresh()->sha256);
        $new = SlackOriginalArchiveItem::where('kind', 'file')->whereKeyNot($old->id)->firstOrFail();
        $this->assertNotSame($old->file_path, $new->file_path);
        $this->assertSame('new original', Storage::disk($new->disk)->get($new->file_path));
        $this->assertDatabaseCount('slack_original_archive_items', 3);
    }

    public function test_edited_bytes_create_new_versions_without_changing_prior_originals(): void
    {
        $this->attach('FEDIT', 'drawing.dwg', 'first bytes');
        $this->runArchive();
        $old = SlackOriginalArchiveItem::where('kind', 'file')->firstOrFail();
        $before = $this->remote;
        $this->files['FEDIT']['bytes'] = 'second bytes';
        $this->messages[0]['text'] = 'Revised drawing';
        $this->runArchive();
        $this->assertDatabaseCount('slack_original_archive_items', 4);
        $this->assertSame('first bytes', Storage::disk($old->disk)->get($old->file_path));
        $this->assertSame($old->getAttributes(), $old->fresh()->getAttributes());
        foreach ($before as $path => $remote) {
            $this->assertSame($remote, $this->remote[$path]);
        }
        $this->assertSame(2, SlackOriginalArchiveItem::where('kind', 'file')->where('external_id', 'FEDIT')->count());
    }

    public function test_partial_failure_retains_verified_items_and_retries_the_original_folder_after_default_changes(): void
    {
        $this->attach('FRETRY', 'drawing.dwg', 'original bytes');
        $this->graphOptions['corrupt_file'] = 'drawing.dwg';
        $this->expectFailure();
        $this->assertSame('verified', SlackOriginalArchiveItem::where('kind', 'thread')->firstOrFail()->status);
        $this->assertSame('failed', SlackOriginalArchiveItem::where('kind', 'file')->firstOrFail()->status);
        $paths = SlackOriginalArchiveItem::orderBy('id')->pluck('file_path')->all();
        $writes = $this->putCount();
        $this->connection->update(['selected_folder_id' => 'folder-b', 'selected_folder_name' => 'New default']);
        $this->graphOptions = [];
        $this->runArchive();
        $receipt = SlackOriginalArchive::firstOrFail();
        $this->assertSame('folder-a', $receipt->folder_id);
        $this->assertSame('Original folder', $receipt->folder_name);
        $this->assertSame('verified', $receipt->status);
        $this->assertSame($paths, SlackOriginalArchiveItem::orderBy('id')->pluck('file_path')->all());
        $this->assertSame($writes, $this->putCount());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'folder-b'));
    }

    public function test_another_personal_account_cannot_redirect_an_existing_receipt(): void
    {
        $this->runArchive();
        $other = $this->newConnection('other');
        $before = SlackOriginalArchive::firstOrFail()->getAttributes();
        $requests = Http::recorded()->count();
        $this->slack->shouldReceive('thread')->never();
        $this->expectFailure(connection: $other, persistedFailure: false);
        $this->assertSame($before, SlackOriginalArchive::firstOrFail()->getAttributes());
        $this->assertSame($requests, Http::recorded()->count());
    }

    public function test_owner_and_connection_ownership_are_checked_before_source_or_provider_access(): void
    {
        $other = User::factory()->create(['access_role' => 'super_admin', 'account_status' => 'active']);
        $this->slack->shouldReceive('thread')->never();
        $this->expectFailure(actor: $other, persistedFailure: false);
        $foreign = $this->newConnection('foreign', $other);
        $this->expectFailure(connection: $foreign, persistedFailure: false);
        $this->assertDatabaseCount('slack_original_archives', 0);
        Http::assertNothingSent();
    }

    public function test_changed_slack_peer_cannot_reuse_an_existing_source_receipt(): void
    {
        $this->runArchive();
        config(['slack-intake.peer_user_id' => 'UOTHER']);
        $this->slack->shouldReceive('thread')->never();
        $requests = Http::recorded()->count();
        $this->expectFailure(persistedFailure: false);
        $this->assertSame('UPEER', SlackOriginalArchive::firstOrFail()->peer_user_id);
        $this->assertSame($requests, Http::recorded()->count());
    }

    public static function unavailableFiles(): array
    {
        return ['missing' => ['missing'], 'external' => ['external'], 'malformed reference' => ['malformed'], 'mismatched response' => ['wrong-id']];
    }

    #[DataProvider('unavailableFiles')]
    public function test_missing_or_unsupported_files_keep_the_snapshot_and_never_write_to_onedrive(string $kind): void
    {
        $this->attach('FGOOD', 'kept.dwg', 'kept locally');
        $this->messages[0]['files'][] = $kind === 'malformed' ? ['name' => 'missing id']
            : ['id' => 'FBAD', 'name' => 'unavailable', 'is_external' => $kind === 'external'];
        if ($kind === 'wrong-id') {
            $this->files['FBAD'] = ['id' => 'FSUBSTITUTED', 'name' => 'other', 'bytes' => 'other bytes'];
        }
        $this->expectFailure();
        $this->assertSame(2, count($this->snapshot()['messages'][0]['files']));
        $this->assertSame('local', SlackOriginalArchiveItem::where('kind', 'thread')->firstOrFail()->status);
        Http::assertNothingSent();
        $this->assertNoBusinessWrites();
    }

    public function test_twenty_one_distinct_attachments_fail_before_any_download_or_remote_write(): void
    {
        for ($i = 0; $i < 21; $i++) {
            $this->attach('F'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), 'file-'.$i.'.bin', 'x');
        }
        $this->expectFailure();
        $this->assertCount(21, $this->snapshot()['messages'][0]['files']);
        $this->assertSame([], $this->fileReads);
        $this->assertDatabaseCount('slack_original_archive_items', 1);
        Http::assertNothingSent();
    }

    // Like DocumentEvidenceAnalysisTest, real byte-limit tests need an independent
    // memory budget instead of the headroom left by preceding full-suite tests.
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_an_attachment_over_fifty_megabytes_is_not_recorded_as_a_stored_original(): void
    {
        $this->attach('FBIG', 'large.zip', str_repeat('x', SlackThreadArchive::MAX_FILE_BYTES + 1));
        $this->expectFailure();
        $this->assertDatabaseCount('slack_original_archive_items', 1);
        $this->assertCount(1, $this->snapshot()['messages'][0]['files']);
        Http::assertNothingSent();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_aggregate_limit_includes_snapshot_and_rejects_two_fifty_megabyte_files_before_remote_writes(): void
    {
        $bytes = str_repeat('x', SlackThreadArchive::MAX_FILE_BYTES);
        $this->attach('FBIG1', 'first.zip', $bytes);
        $this->attach('FBIG2', 'second.zip', $bytes);
        $this->expectFailure();
        $this->assertSame(['FBIG1', 'FBIG2'], $this->fileReads);
        $this->assertSame(SlackThreadArchive::MAX_FILE_BYTES, SlackOriginalArchiveItem::where('kind', 'file')->firstOrFail()->file_size);
        $this->assertDatabaseCount('slack_original_archive_items', 2);
        Http::assertNothingSent();
    }

    public function test_more_than_one_hundred_messages_is_not_reported_as_a_complete_archive(): void
    {
        $this->messages = array_fill(0, 101, $this->messages[0]);
        $this->expectFailure();
        $this->assertDatabaseCount('slack_original_archive_items', 0);
        Http::assertNothingSent();
    }

    public function test_failed_local_put_creates_no_false_original_receipt_or_remote_copy(): void
    {
        $disk = Mockery::mock(Storage::disk('local'))->makePartial();
        $disk->shouldReceive('put')->once()->andReturn(false);
        $disk->shouldNotReceive('get');
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $this->expectFailure();
        $this->assertDatabaseCount('slack_original_archive_items', 0);
        Http::assertNothingSent();
    }

    public function test_corruption_during_local_write_readback_creates_no_verified_original_receipt(): void
    {
        $real = Storage::disk('local');
        $disk = Mockery::mock($real)->makePartial();
        $disk->shouldReceive('get')->once()->andReturn('corrupted stored bytes');
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $this->expectFailure();
        $this->assertNotEmpty($real->allFiles());
        $this->assertDatabaseCount('slack_original_archive_items', 0);
        Http::assertNothingSent();
    }

    public function test_corrupted_saved_original_is_not_silently_replaced_on_retry(): void
    {
        $this->runArchive();
        $original = SlackOriginalArchiveItem::firstOrFail();
        Storage::disk($original->disk)->put($original->file_path, 'changed bytes');
        $requests = Http::recorded()->count();
        $this->expectFailure();
        $this->assertSame('changed bytes', Storage::disk($original->disk)->get($original->file_path));
        $this->assertSame($requests, Http::recorded()->count());
        $this->assertDatabaseCount('slack_original_archive_items', 1);
    }

    public static function unsafeFolders(): array
    {
        return ['shared' => ['shared_folder'], 'root' => ['root_folder'], 'foreign drive' => ['foreign_folder'], 'remote shortcut' => ['remote_folder']];
    }

    #[DataProvider('unsafeFolders')]
    public function test_unsafe_destination_keeps_private_local_sources_without_remote_writes(string $option): void
    {
        $this->graphOptions[$option] = true;
        $this->expectFailure();
        $this->assertDatabaseCount('slack_original_archive_items', 1);
        $this->assertSame('local', SlackOriginalArchiveItem::firstOrFail()->status);
        $this->assertSame(0, $this->putCount());
    }

    public function test_remote_hash_corruption_fails_without_overwriting_an_existing_remote_original(): void
    {
        $this->runArchive();
        $before = $this->remote;
        $writes = $this->putCount();
        $this->graphOptions['corrupt_all'] = true;
        $this->expectFailure();
        $this->assertSame($before, $this->remote);
        $this->assertSame($writes, $this->putCount());
        $this->assertSame('failed', SlackOriginalArchiveItem::firstOrFail()->status);
    }

    public function test_existing_remote_item_sharing_is_rechecked_before_content_download(): void
    {
        $this->runArchive();
        $contentReads = Http::recorded(fn ($request) => str_ends_with($request->url(), '/content'))->count();
        $writes = $this->putCount();
        $this->graphOptions['shared_file'] = true;
        $this->expectFailure();
        $this->assertSame($contentReads, Http::recorded(fn ($request) => str_ends_with($request->url(), '/content'))->count());
        $this->assertSame($writes, $this->putCount());
    }

    public static function revokedAccess(): array
    {
        return ['disconnected' => ['connection', ['status' => 'disconnected']],
            'inactive owner' => ['owner', ['account_status' => 'suspended']],
            'files scope revoked' => ['connection', ['granted_scopes' => 'User.Read']],
            'OAuth app changed' => ['connection', ['client_id' => 'other-client']]];
    }

    #[DataProvider('revokedAccess')]
    public function test_revoked_access_prevents_remote_copy(string $model, array $changes): void
    {
        $this->$model->update($changes);
        $this->expectFailure(persistedFailure: false);
        Http::assertNothingSent();
        $this->assertSame(0, $this->putCount());
        $this->assertNoBusinessWrites();
    }

    public function test_revocation_while_fetching_files_is_observed_before_onedrive_access(): void
    {
        $this->attach('FREVOKE', 'source.bin', 'bytes');
        $this->slack->shouldReceive('file')->once()->andReturnUsing(function () {
            $this->connection->update(['status' => 'disconnected', 'access_token' => null, 'refresh_token' => null]);

            return $this->files['FREVOKE'];
        });
        $this->expectFailure();
        Http::assertNothingSent();
        $this->assertDatabaseCount('slack_original_archive_items', 1);
    }

    public function test_public_local_storage_is_not_used_for_private_slack_originals(): void
    {
        config(['filesystems.disks.local.visibility' => 'public']);
        $this->expectFailure();
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('slack_original_archive_items', 0);
        Http::assertNothingSent();
    }

    public function test_a_fresh_source_version_also_copies_the_previous_failed_version_before_claiming_complete(): void
    {
        $this->attach('FREVISION', 'revision.dwg', 'older drawing bytes');
        $this->graphOptions['fail_put_file'] = 'revision.dwg';
        $this->expectFailure();
        $old = SlackOriginalArchiveItem::where('kind', 'file')->firstOrFail();
        $this->assertSame('failed', $old->status);
        $this->assertCount(1, $this->remote);
        $this->files['FREVISION']['bytes'] = 'newer drawing bytes';
        $this->messages[0]['text'] = 'New source revision';
        $this->graphOptions = [];
        $result = $this->runArchive();
        $this->assertSame('verified', $result['status']);
        $this->assertTrue($result['source_refreshed']);
        $this->assertTrue($result['source_complete']);
        $this->assertSame('verified', $old->fresh()->status);
        $this->assertSame('older drawing bytes', $this->remote[$old->stored_file_name]['bytes']);
        $new = SlackOriginalArchiveItem::where('kind', 'file')->whereKeyNot($old->id)->firstOrFail();
        $this->assertSame('newer drawing bytes', $this->remote[$new->stored_file_name]['bytes']);
        $this->assertDatabaseCount('slack_original_archive_items', 4);
        $this->assertSame(0, SlackOriginalArchiveItem::where('status', '!=', 'verified')->count());
        $this->assertNoBusinessWrites();
    }

    public function test_stored_retry_recovers_after_upstream_deletion_without_slack_and_keeps_the_original_folder(): void
    {
        $this->attach('FSAVED', 'saved.dwg', "AC1032\0saved original");
        $this->graphOptions['shared_folder'] = true;
        $this->expectFailure();
        $before = SlackOriginalArchiveItem::orderBy('id')->get(['id', 'file_path', 'stored_file_name', 'sha256'])->toArray();
        $this->messages = [];
        $this->files = [];
        config(['slack-intake.user_token' => null]);
        $this->slack->shouldNotReceive('configured');
        $this->slack->shouldNotReceive('thread');
        $this->slack->shouldNotReceive('file');
        $this->connection->update(['selected_folder_id' => 'folder-b', 'selected_folder_name' => 'New default']);
        $this->graphOptions = [];
        $result = $this->runStoredRetry();
        $this->assertSame('stored_verified', $result['status']);
        $this->assertFalse($result['source_refreshed']);
        $this->assertFalse($result['source_complete']);
        $this->assertSame(0, $result['remaining']);
        $this->assertSame($before, SlackOriginalArchiveItem::orderBy('id')->get(['id', 'file_path', 'stored_file_name', 'sha256'])->toArray());
        $this->assertSame('folder-a', SlackOriginalArchive::firstOrFail()->folder_id);
        $this->assertSame(0, SlackOriginalArchiveItem::where('status', '!=', 'verified')->count());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'folder-b') || str_contains($request->url(), 'slack.com'));
        $this->assertNoBusinessWrites();
    }

    public function test_stored_retry_requires_existing_originals_and_never_creates_or_discovers_a_new_anchor(): void
    {
        $this->slack->shouldNotReceive('thread');
        $this->slack->shouldNotReceive('file');
        $this->expectStoredFailure();
        $this->assertDatabaseCount('slack_original_archives', 0);
        $this->assertDatabaseCount('slack_original_archive_items', 0);
        Http::assertNothingSent();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public static function storedDamage(): array
    {
        return ['missing file' => [true], 'changed file bytes' => [false]];
    }

    #[DataProvider('storedDamage')]
    public function test_stored_retry_does_not_restore_missing_or_corrupted_bytes_and_stops_before_remote_io(bool $missing): void
    {
        $this->attach('FDAMAGED', 'source.zip', 'saved bytes');
        $this->graphOptions['shared_folder'] = true;
        $this->expectFailure();
        $file = SlackOriginalArchiveItem::where('kind', 'file')->firstOrFail();
        if ($missing) {
            Storage::disk($file->disk)->delete($file->file_path);
        } else {
            Storage::disk($file->disk)->put($file->file_path, 'tampered bytes');
        }
        $this->graphOptions = [];
        $requests = Http::recorded()->count();
        $this->slack->shouldNotReceive('thread');
        $this->slack->shouldNotReceive('file');
        $this->expectStoredFailure();
        $this->assertSame($requests, Http::recorded()->count());
        if ($missing) {
            $this->assertFalse(Storage::disk($file->disk)->exists($file->file_path));
        } else {
            $this->assertSame('tampered bytes', Storage::disk($file->disk)->get($file->file_path));
        }
        $this->assertDatabaseCount('slack_original_archive_items', 2);
        $this->assertNoBusinessWrites();
    }

    public function test_stored_retry_does_not_overwrite_a_conflicting_remote_original(): void
    {
        $this->graphOptions['corrupt_all'] = true;
        $this->expectFailure();
        $name = array_key_first($this->remote);
        $this->remote[$name]['bytes'] = 'different remote original';
        $this->graphOptions = [];
        $writes = $this->putCount();
        $this->slack->shouldNotReceive('thread');
        $this->slack->shouldNotReceive('file');
        $this->expectStoredFailure();
        $this->assertSame('different remote original', $this->remote[$name]['bytes']);
        $this->assertSame($writes, $this->putCount());
        $this->assertSame('failed', SlackOriginalArchiveItem::firstOrFail()->status);
    }

    public function test_stored_retry_revalidates_owner_account_and_fixed_source_identity(): void
    {
        $this->graphOptions['shared_folder'] = true;
        $this->expectFailure();
        $this->graphOptions = [];
        $requests = Http::recorded()->count();
        $this->slack->shouldNotReceive('thread');
        $this->slack->shouldNotReceive('file');
        $this->expectStoredFailure(connection: $this->newConnection('other'));
        $other = User::factory()->create(['account_status' => 'active', 'access_role' => 'super_admin']);
        $this->expectStoredFailure(actor: $other);
        config(['slack-intake.peer_user_id' => 'UNEWPEER']);
        $this->expectStoredFailure();
        config(['slack-intake.peer_user_id' => 'UPEER', 'slack-intake.enabled' => false]);
        $this->expectStoredFailure();
        $this->assertSame($requests, Http::recorded()->count());
        $this->assertDatabaseCount('slack_original_archives', 1);
        $this->assertDatabaseCount('slack_original_archive_items', 1);
    }

    public function test_stored_retry_copies_at_most_twenty_one_items_and_reports_remaining_work_explicitly(): void
    {
        $this->graphOptions['shared_folder'] = true;
        $this->expectFailure();
        $archive = SlackOriginalArchive::firstOrFail();
        for ($i = 0; $i < 21; $i++) {
            $this->seedStoredItem($archive, 'FBOUND'.$i, 'original-'.$i);
        }
        $this->graphOptions = [];
        $this->slack->shouldNotReceive('thread');
        $this->slack->shouldNotReceive('file');
        $result = $this->runStoredRetry();
        $this->assertSame('partial', $result['status']);
        $this->assertFalse($result['source_complete']);
        $this->assertFalse($result['source_refreshed']);
        $this->assertSame(21, $result['items']);
        $this->assertSame(1, $result['remaining']);
        $this->assertSame(21, $this->putCount());
        $this->assertSame(21, SlackOriginalArchiveItem::where('status', 'verified')->count());
        $second = $this->runStoredRetry();
        $this->assertSame('stored_verified', $second['status']);
        $this->assertSame(0, $second['remaining']);
        $this->assertSame(22, $this->putCount());
        $this->assertSame(0, SlackOriginalArchiveItem::where('status', '!=', 'verified')->count());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_stored_retry_limits_total_bytes_and_leaves_the_next_original_pending(): void
    {
        $this->graphOptions['shared_folder'] = true;
        $this->expectFailure();
        $archive = SlackOriginalArchive::firstOrFail();
        $bytes = str_repeat('x', SlackThreadArchive::MAX_FILE_BYTES);
        $this->seedStoredItem($archive, 'FBIGONE', $bytes);
        $last = $this->seedStoredItem($archive, 'FBIGTWO', $bytes);
        unset($bytes);
        $this->graphOptions = [];
        $this->slack->shouldNotReceive('thread');
        $this->slack->shouldNotReceive('file');
        $result = $this->runStoredRetry();
        $this->assertSame('partial', $result['status']);
        $this->assertLessThanOrEqual(SlackThreadArchive::MAX_TOTAL_BYTES, $result['bytes']);
        $this->assertGreaterThan(SlackThreadArchive::MAX_FILE_BYTES, $result['bytes']);
        $this->assertSame(1, $result['remaining']);
        $this->assertSame('local', $last->fresh()->status);
        $this->assertArrayNotHasKey($last->stored_file_name, $this->remote);
        $this->assertFalse($result['source_complete']);
    }

    public function test_stored_retry_of_already_verified_bytes_does_not_claim_a_fresh_slack_read(): void
    {
        $this->runArchive();
        $this->slack->shouldNotReceive('thread');
        $this->slack->shouldNotReceive('file');
        $requests = Http::recorded()->count();
        $result = $this->runStoredRetry();
        $this->assertSame('stored_verified', $result['status']);
        $this->assertSame(0, $result['items']);
        $this->assertSame(0, $result['remaining']);
        $this->assertFalse($result['source_complete']);
        $this->assertFalse($result['source_refreshed']);
        $this->assertSame($requests, Http::recorded()->count());
    }

    private function seedStoredItem(SlackOriginalArchive $archive, string $id, string $bytes): SlackOriginalArchiveItem
    {
        $uuid = (string) Str::uuid();
        $path = 'slack-originals/'.$archive->owner_user_id.'/'.$archive->uuid.'/'.$uuid;
        Storage::disk('local')->put($path, $bytes, ['visibility' => 'private']);

        return $archive->items()->create(['uuid' => $uuid, 'kind' => 'file', 'external_id' => $id, 'sha256' => hash('sha256', $bytes),
            'original_name' => $id.'.bin', 'mime_type' => 'application/octet-stream', 'file_size' => strlen($bytes),
            'disk' => 'local', 'file_path' => $path, 'stored_file_name' => $uuid.'-'.$id.'.bin', 'source_metadata' => [], 'status' => 'local']);
    }

    private function runStoredRetry(?MicrosoftFileConnection $connection = null, ?User $actor = null): array
    {
        return app(SlackThreadArchive::class)->retryStored(self::ANCHOR, $connection ?? $this->connection, $actor ?? $this->owner);
    }

    private function expectStoredFailure(?MicrosoftFileConnection $connection = null, ?User $actor = null): void
    {
        try {
            $this->runStoredRetry($connection, $actor);
            $this->fail('An unsafe stored original must not be reported as copied.');
        } catch (RuntimeException $error) {
            $this->assertNull($error->getPrevious());
            $this->assertStringNotContainsString('provider-secret', $error->getMessage());
        }
    }

    private function newConnection(string $suffix = 'personal', ?User $owner = null): MicrosoftFileConnection
    {
        return MicrosoftFileConnection::create([
            'user_id' => ($owner ?? $this->owner)->id, 'provider_user_id' => $suffix.'-owner', 'drive_id' => $suffix.'-drive',
            'client_id' => 'files-client', 'email' => $suffix.'@example.test', 'access_token' => 'personal-token',
            'refresh_token' => 'personal-refresh', 'token_expires_at' => now()->addHour(), 'status' => 'active',
            'granted_scopes' => MicrosoftFileClient::SCOPES, 'selected_folder_id' => 'folder-a', 'selected_folder_name' => 'Original folder',
        ]);
    }

    private function attach(string $id, string $name, string $bytes, string $mime = 'application/octet-stream'): void
    {
        $this->messages[0]['files'][] = ['id' => $id, 'name' => $name, 'mimetype' => $mime, 'size' => strlen($bytes), 'mode' => 'hosted'];
        $this->files[$id] = ['id' => $id, 'name' => $name, 'mime_type' => $mime, 'bytes' => $bytes];
    }

    private function runArchive(?MicrosoftFileConnection $connection = null, ?User $actor = null): array
    {
        return app(SlackThreadArchive::class)->archive(self::ANCHOR, $connection ?? $this->connection, $actor ?? $this->owner);
    }

    private function expectFailure(?MicrosoftFileConnection $connection = null, ?User $actor = null, bool $persistedFailure = true): void
    {
        try {
            $this->runArchive($connection, $actor);
            $this->fail('Unsafe or incomplete originals must not be reported as archived.');
        } catch (RuntimeException $error) {
            $this->assertNull($error->getPrevious());
            $this->assertStringNotContainsString('provider-secret', $error->getMessage());
            $this->assertStringNotContainsString('https://', $error->getMessage());
        }
        if ($persistedFailure) {
            $this->assertSame('failed', SlackOriginalArchive::firstOrFail()->status);
        }
        $this->assertNoBusinessWrites();
    }

    private function snapshot(): array
    {
        $item = SlackOriginalArchiveItem::where('kind', 'thread')->latest('id')->firstOrFail();

        return json_decode(Storage::disk($item->disk)->get($item->file_path), true, flags: JSON_THROW_ON_ERROR);
    }

    private function putCount(): int
    {
        return Http::recorded(fn ($request) => $request->method() === 'PUT')->count();
    }

    private function assertNoBusinessWrites(): void
    {
        Bus::assertNothingDispatched();
        Queue::assertNothingPushed();
        $this->assertSame(0, IntelligentDocument::count());
        $this->assertSame(0, CommunicationMessage::count());
    }

    private function fakeGraph(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();
            $base = MicrosoftFileClient::GRAPH.'/drives/personal-drive/items/';
            if (! str_starts_with($url, $base)) {
                throw new RuntimeException('Unexpected Graph destination.');
            }
            $relative = substr($url, strlen($base));
            if (str_ends_with($relative, '/permissions')) {
                $folder = $relative === 'folder-a/permissions';
                $shared = $this->graphOptions[$folder ? 'shared_folder' : 'shared_file'] ?? false;

                return Http::response(['value' => $shared ? [['link' => ['scope' => 'anonymous']]]
                    : [['grantedToV2' => ['user' => ['id' => 'personal-owner']], 'roles' => ['owner']]]]);
            }
            if ($relative === 'folder-a') {
                return Http::response(['id' => 'folder-a', 'name' => 'Original folder', 'folder' => [],
                    'parentReference' => ['driveId' => empty($this->graphOptions['foreign_folder']) ? 'personal-drive' : 'other-drive']]
                    + (empty($this->graphOptions['root_folder']) ? [] : ['root' => []])
                    + (empty($this->graphOptions['remote_folder']) ? [] : ['remoteItem' => ['id' => 'shortcut']]));
            }
            if (str_starts_with($relative, 'folder-a:/')) {
                $name = rawurldecode(explode(':/content', substr($relative, strlen('folder-a:/')))[0]);
                if ($request->method() === 'PUT') {
                    if (isset($this->graphOptions['fail_put_file']) && str_ends_with($name, $this->graphOptions['fail_put_file'])) {
                        return Http::response(['error' => 'provider-secret'], 503);
                    }
                    if (isset($this->remote[$name])) {
                        return Http::response([], 409);
                    }
                    $this->remote[$name] = ['id' => 'remote-'.(count($this->remote) + 1), 'name' => $name, 'bytes' => $request->body()];

                    return Http::response($this->remoteItem($this->remote[$name]), 201);
                }

                return isset($this->remote[$name]) ? Http::response($this->remoteItem($this->remote[$name])) : Http::response([], 404);
            }
            $id = explode('/', $relative)[0];
            $remote = collect($this->remote)->firstWhere('id', $id);
            if ($remote) {
                if (str_ends_with($relative, '/content')) {
                    $corrupt = ! empty($this->graphOptions['corrupt_all']) || (isset($this->graphOptions['corrupt_file'])
                        && str_ends_with($remote['name'], $this->graphOptions['corrupt_file']));

                    return Http::response($corrupt ? 'corrupt download' : $remote['bytes']);
                }

                return Http::response($this->remoteItem($remote));
            }
            throw new RuntimeException('Unexpected Graph request.');
        });
    }

    private function remoteItem(array $remote): array
    {
        return ['id' => $remote['id'], 'name' => $remote['name'], 'file' => [], 'size' => strlen($remote['bytes']),
            'parentReference' => ['driveId' => 'personal-drive'], 'webUrl' => 'https://onedrive.live.com/?id='.$remote['id']];
    }
}
