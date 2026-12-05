<?php

namespace App\Jobs;

use App\Services\Storage\PersonalOneDriveArchive;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

class ArchivePersonalDocumentJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $documentId, public readonly string $requestId)
    {
        $this->onConnection('document-analysis');
        $this->onQueue('chat-files');
    }

    public function handle(PersonalOneDriveArchive $archive): void
    {
        try {
            $archive->store($this->documentId, $this->requestId);
        } catch (Throwable $e) {
            $archive->markFailed($this->documentId, $this->requestId);
            // Provider responses can contain private account information; expose only the failure class.
            throw new RuntimeException('Personal OneDrive archive failed ('.$e::class.').');
        }
    }

    public function failed(?Throwable $e): void
    {
        app(PersonalOneDriveArchive::class)->markFailed($this->documentId, $this->requestId);
    }
}
