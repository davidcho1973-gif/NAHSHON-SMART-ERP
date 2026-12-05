<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeIntelligentDocumentJob;
use App\Models\Company;
use App\Models\EmailMessage;
use App\Models\IntelligentDocument;
use App\Models\MailboxConnection;
use App\Models\User;
use App\Services\Mail\MailboxSyncService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToWriteFile;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class MailOriginalDurabilityTest extends TestCase
{
    use RefreshDatabase;

    private const DISK = 'mail-original-durability';

    private const GRAPH = 'https://graph.microsoft.com/v1.0';

    private const BEFORE = self::GRAPH.'/me/mailFolders/inbox/messages/delta?$deltatoken=before';

    private const AFTER = self::GRAPH.'/me/mailFolders/inbox/messages/delta?$deltatoken=after';

    private const MIME = "Subject: Synthetic durability fixture\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nOriginal message body.";

    private const ATTACHMENT = 'Original synthetic attachment bytes.';

    private MailboxConnection $connection;

    private MailboxSyncService $sync;

    private FilesystemAdapter $backingDisk;

    private ?string $failureTarget = null;

    private string $failureMode = 'false';

    private int $failedWrites = 0;

    private int $totalWrites = 0;

    private string $remoteMime = self::MIME;

    private string $remoteAttachment = self::ATTACHMENT;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Http::preventStrayRequests();
        config(['app.locale' => 'ko', 'document-intelligence.disk' => self::DISK,
            'document-intelligence.allowed_extensions' => ['txt'], 'documents.disk' => self::DISK,
            'filesystems.disks.'.self::DISK.'.throw' => false]);
        $this->backingDisk = Storage::fake(self::DISK);
        // Delegate real reads/writes to the fake disk; only the selected put call fails.
        $disk = Mockery::mock($this->backingDisk);
        $disk->shouldReceive('put')->andReturnUsing(function ($path, $contents, $options = []): bool {
            $this->totalWrites++;
            $target = str_contains($path, '/attachments/') ? 'attachment' : 'mime';
            if ($this->failureTarget === $target) {
                $this->failedWrites++;
                if ($this->failureMode === 'throw') {
                    throw UnableToWriteFile::atLocation($path, 'Synthetic storage write failure.');
                }

                return false;
            }

            return $this->backingDisk->put($path, $contents, $options);
        });
        Storage::set(self::DISK, $disk);

        $owner = User::factory()->create(['account_status' => 'active']);
        $company = Company::create(['code' => 'MAIL-DURABLE', 'name' => 'Durability fixture', 'status' => 'active']);
        $this->connection = MailboxConnection::create([
            'user_id' => $owner->id, 'company_id' => $company->id, 'provider' => 'microsoft',
            'provider_user_id' => 'durability-owner', 'email' => 'owner@example.test',
            'access_token' => 'synthetic-access', 'refresh_token' => 'synthetic-refresh',
            'token_expires_at' => now()->addHour(), 'status' => 'active', 'granted_scopes' => 'Mail.Read',
            'selected_folders' => ['inbox'], 'sync_cursor' => ['inbox' => self::BEFORE],
            'last_synced_at' => now()->subDay()->startOfSecond(),
        ]);
        Http::fake(function ($request) {
            if (in_array($request->url(), [self::BEFORE, self::AFTER], true)) {
                // Graph may replay an already received item; the ingestion must remain idempotent.
                return Http::response(['value' => [[
                    'id' => 'message-one', 'conversationId' => 'thread-one', 'subject' => 'Synthetic fixture',
                    'hasAttachments' => true, 'receivedDateTime' => '2026-12-04T12:00:00Z',
                    'from' => ['emailAddress' => ['address' => 'sender@example.test']],
                ]], '@odata.deltaLink' => self::AFTER]);
            }
            if ($request->url() === self::GRAPH.'/me/messages/message-one/$value') {
                return Http::response($this->remoteMime);
            }
            if ($request->url() === self::GRAPH.'/me/messages/message-one/attachments') {
                return Http::response(['value' => [[
                    'id' => 'attachment-one', 'name' => 'source.txt', 'contentType' => 'text/plain',
                    'isInline' => false, 'contentBytes' => base64_encode($this->remoteAttachment),
                ]]]);
            }
            throw new RuntimeException('Unexpected external request in durability test.');
        });
        $this->sync = app(MailboxSyncService::class);
    }

    public static function storageFailures(): array
    {
        return [
            'MIME put returns false' => ['mime', 'false'],
            'MIME put throws' => ['mime', 'throw'],
            'attachment put returns false' => ['attachment', 'false'],
            'attachment put throws' => ['attachment', 'throw'],
        ];
    }

    #[DataProvider('storageFailures')]
    public function test_initial_write_failure_does_not_publish_missing_originals_or_advance_the_cursor(string $target, string $mode): void
    {
        $lastSynced = $this->connection->fresh()->last_synced_at->timestamp;
        $this->failureTarget = $target;
        $this->failureMode = $mode;
        $error = $this->attemptSync();
        $fresh = $this->connection->fresh();
        $bodySaved = $target === 'attachment' ? 1 : 0;
        $this->assertSame([
            'raised_failure' => true, 'failed_writes' => 1, 'messages' => $bodySaved,
            'body_documents' => $bodySaved, 'attachment_documents' => 0, 'analysis_jobs' => $bodySaved,
            'cursor' => ['inbox' => self::BEFORE], 'status' => 'error',
            'error_recorded' => true, 'last_success_unchanged' => true,
        ], [
            'raised_failure' => $error !== null, 'failed_writes' => $this->failedWrites,
            'messages' => EmailMessage::count(),
            'body_documents' => IntelligentDocument::where('source', 'email')->count(),
            'attachment_documents' => IntelligentDocument::where('source', 'email_attachment')->count(),
            'analysis_jobs' => Bus::dispatched(AnalyzeIntelligentDocumentJob::class)->count(),
            'cursor' => $fresh->sync_cursor, 'status' => $fresh->status,
            'error_recorded' => $fresh->last_error_at !== null && filled($fresh->last_error),
            'last_success_unchanged' => $fresh->last_synced_at?->timestamp === $lastSynced,
        ]);
        $messageId = $bodySaved ? EmailMessage::sole()->id : null;
        $bodyId = $bodySaved ? IntelligentDocument::where('source', 'email')->sole()->id : null;
        if ($bodySaved) {
            $this->assertDocumentBytes(IntelligentDocument::findOrFail($bodyId), self::MIME);
            $this->assertCount(1, $this->backingDisk->allFiles());
        } else {
            $this->assertSame([], $this->backingDisk->allFiles());
        }

        $this->failureTarget = null;
        $result = $this->sync->sync($fresh);
        $this->assertSame(['messages' => 1, 'folders' => 1, 'more' => false], $result);
        $this->assertCompleteOriginalsAndSingleAnalysis();
        if ($bodySaved) {
            $this->assertSame($messageId, EmailMessage::sole()->id);
            $this->assertSame($bodyId, IntelligentDocument::where('source', 'email')->sole()->id);
        }
        // A replay after success must neither create copies nor dispatch analysis again.
        $this->sync->sync($this->connection->fresh());
        $this->assertCompleteOriginalsAndSingleAnalysis();
    }

    #[DataProvider('storageFailures')]
    public function test_existing_original_restore_write_failures_keep_the_existing_records_and_stop_the_cursor(string $target, string $mode): void
    {
        $this->sync->sync($this->connection->fresh());
        $document = IntelligentDocument::where('source', $target === 'mime' ? 'email' : 'email_attachment')->sole();
        $sourcePath = $document->file_path;
        $this->backingDisk->delete($sourcePath);
        $this->connection->fresh()->update(['sync_cursor' => ['inbox' => self::BEFORE]]);
        $this->failureTarget = $target;
        $this->failureMode = $mode;

        $this->assertNotNull($this->attemptSync());
        $this->assertSame(1, $this->failedWrites);
        $this->assertSame(['inbox' => self::BEFORE], $this->connection->fresh()->sync_cursor);
        $this->assertSame('error', $this->connection->fresh()->status);
        $this->assertDatabaseCount('email_messages', 1);
        $this->assertDatabaseCount('intelligent_documents', 2);
        Bus::assertDispatchedTimes(AnalyzeIntelligentDocumentJob::class, 2);
        $this->assertFalse($this->backingDisk->exists($sourcePath));

        $this->failureTarget = null;
        $this->sync->sync($this->connection->fresh());
        $this->assertSame($sourcePath, $document->fresh()->file_path);
        $this->assertCompleteOriginalsAndSingleAnalysis();
    }

    public static function originalKinds(): array
    {
        return ['MIME' => ['mime'], 'attachment' => ['attachment']];
    }

    #[DataProvider('originalKinds')]
    public function test_restore_rejects_changed_provider_bytes_before_any_replacement_write(string $target): void
    {
        $this->sync->sync($this->connection->fresh());
        $document = IntelligentDocument::where('source', $target === 'mime' ? 'email' : 'email_attachment')->sole();
        $originalHash = $document->sha256;
        $this->backingDisk->delete($document->file_path);
        $this->connection->fresh()->update(['sync_cursor' => ['inbox' => self::BEFORE]]);
        if ($target === 'mime') {
            $this->remoteMime = 'Changed provider message';
        } else {
            $this->remoteAttachment = 'Changed provider attachment';
        }
        $writesBefore = $this->totalWrites;

        $this->assertNotNull($this->attemptSync());
        $this->assertSame($writesBefore, $this->totalWrites);
        $this->assertSame($originalHash, $document->fresh()->sha256);
        $this->assertFalse($this->backingDisk->exists($document->file_path));
        $this->assertSame(['inbox' => self::BEFORE], $this->connection->fresh()->sync_cursor);
        $this->assertSame('error', $this->connection->fresh()->status);
        $this->assertDatabaseCount('email_messages', 1);
        $this->assertDatabaseCount('intelligent_documents', 2);
        Bus::assertDispatchedTimes(AnalyzeIntelligentDocumentJob::class, 2);
    }

    private function attemptSync(): ?Throwable
    {
        try {
            $this->sync->sync($this->connection->fresh());
        } catch (Throwable $error) {
            return $error;
        }

        return null;
    }

    private function assertCompleteOriginalsAndSingleAnalysis(): void
    {
        $fresh = $this->connection->fresh();
        $this->assertSame(['inbox' => self::AFTER], $fresh->sync_cursor);
        $this->assertSame('active', $fresh->status);
        $this->assertNull($fresh->last_error);
        $this->assertNull($fresh->last_error_at);
        $this->assertDatabaseCount('email_messages', 1);
        $this->assertDatabaseCount('intelligent_documents', 2);
        $message = EmailMessage::sole();
        $body = IntelligentDocument::where('source', 'email')->sole();
        $attachment = IntelligentDocument::where('source', 'email_attachment')->sole();
        $this->assertSame('message-one', $message->provider_message_id);
        $this->assertSame($body->id, $message->intelligent_document_id);
        $this->assertSame($body->file_path, $message->raw_path);
        $this->assertSame(hash('sha256', self::MIME), $message->raw_sha256);
        $this->assertSame('message-one:attachment-one', $attachment->external_id);
        $this->assertDocumentBytes($body, self::MIME);
        $this->assertDocumentBytes($attachment, self::ATTACHMENT);
        $this->assertCount(2, $this->backingDisk->allFiles());
        Bus::assertDispatchedTimes(AnalyzeIntelligentDocumentJob::class, 2);
        foreach ([$body, $attachment] as $document) {
            $this->assertSame(1, Bus::dispatched(AnalyzeIntelligentDocumentJob::class,
                fn ($job) => $job->documentId === $document->id && $job->queue === 'mail-intake' && $job->afterCommit)->count());
        }
    }

    private function assertDocumentBytes(IntelligentDocument $document, string $bytes): void
    {
        $this->assertSame(self::DISK, $document->disk);
        $this->assertSame($bytes, $this->backingDisk->get($document->file_path));
        $this->assertSame(strlen($bytes), $document->file_size);
        $this->assertSame(hash('sha256', $bytes), $document->sha256);
        $this->assertSame('private', $document->access_level);
    }
}
