<?php

namespace App\Jobs;

use App\Models\CommunicationMessageFile;
use App\Services\Communication\ChatAttachmentService;
use App\Services\Communication\ChatDriveArchive;
use App\Services\Documents\DocumentIntake;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** A durable attachment id survives the HTTP upload's temporary file and response. */
class ProcessChatAttachmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 180;

    public int $tries = 3;

    public array $backoff = [60, 180];

    public function __construct(public int $attachmentId)
    {
        $this->onConnection('document-analysis')->onQueue('chat-files');
    }

    public function handle(DocumentIntake $intake): void
    {
        $file = CommunicationMessageFile::with('message.room')->find($this->attachmentId);
        if (! $file || $file->message?->isRemoved() || ! ChatAttachmentService::shouldFileToHub($file->message?->room)) {
            return;
        }
        // Never let intake/AI race ahead of the verified OneDrive original.
        // Also protects jobs already queued before the upload-first release.
        if ($file->chat_drive_destination_id && ($file->cloud_archive['status'] ?? null) !== 'verified') {
            ArchiveChatAttachmentJob::dispatch($file->id)->afterCommit();

            return;
        }
        if ($file->intelligent_document_id) {
            if ($file->document?->ai_status === 'queued') {
                AnalyzeIntelligentDocumentJob::dispatchDocument($file->document);
            }
            ChatDriveArchive::queueWhenReady($file);

            return;
        }
        $temporary = tmpfile();
        $source = null;
        if (! $temporary) {
            throw new RuntimeException('Chat file is not readable.');
        }
        try {
            $source = Storage::disk($file->disk)->readStream($file->path);
            if (! $source) {
                throw new RuntimeException('Chat file is not readable.');
            }
            if (stream_copy_to_stream($source, $temporary) !== $file->file_size) {
                throw new RuntimeException('Chat file size mismatch.');
            }
            $upload = new UploadedFile(stream_get_meta_data($temporary)['uri'], $file->original_name, $file->mime_type, null, true);
            $room = $file->message->room;
            $result = $intake->ingest($upload, ['company_id' => $room->company_id, 'site_id' => $room->site_id],
                ['uploaded_by' => $file->message->sender_user_id, 'source' => 'chat', 'defer_analysis' => true]);
            if (! ($result['document'] ?? null) && in_array($file->extension, config('document-intelligence.allowed_extensions', []), true)) {
                throw new RuntimeException('Chat document intake failed.');
            }
            $file->update(['intelligent_document_id' => $result['document']?->id ?? null,
                'processing_status' => ($result['document'] ?? null) ? 'analyzing' : 'unsupported']);
            // Link first; then the classifier and completion hook see the attachment,
            // including an existing document reused from another intake channel.
            if ($file->document?->ai_status === 'queued') {
                AnalyzeIntelligentDocumentJob::dispatchDocument($file->document);
            }
            ChatDriveArchive::queueWhenReady($file);
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
            fclose($temporary);
        }
    }

    public function failed(\Throwable $error): void
    {
        CommunicationMessageFile::find($this->attachmentId)?->update(['processing_status' => 'failed']);
    }
}
