<?php

namespace App\Jobs;

use App\Models\CommunicationMessageFile;
use App\Services\Communication\ChatDriveArchive;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ArchiveChatAttachmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(public int $attachmentId)
    {
        $this->onConnection('document-analysis')->onQueue('chat-files');
    }

    public function handle(ChatDriveArchive $archive): void
    {
        if ($file = CommunicationMessageFile::find($this->attachmentId)) {
            $archive->store($file);
            $file->refresh();
            if (($file->cloud_archive['status'] ?? null) === 'verified'
                && (! $file->intelligent_document_id || $file->document?->ai_status === 'queued')) {
                ProcessChatAttachmentJob::dispatch($file->id)->afterCommit();
            }
        }
    }

    public function failed(\Throwable $error): void
    {
        // Provider exceptions may contain signed URLs. Show a safe, actionable status only.
        if ($file = CommunicationMessageFile::find($this->attachmentId)) {
            $file->update(['cloud_archive' => array_merge($file->cloud_archive ?? [], ['status' => 'failed',
                'message' => 'OneDrive 저장을 완료하지 못했습니다. 연결 확인 후 다시 시도해 주세요.'])]);
        }
    }
}
