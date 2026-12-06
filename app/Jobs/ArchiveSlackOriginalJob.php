<?php

namespace App\Jobs;

use App\Services\Slack\SlackArchiveBusy;
use App\Services\Slack\SlackThreadArchive;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

class ArchiveSlackOriginalJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public bool $failOnTimeout = false;

    public readonly int $deadlineAt;

    private const FAILURE = 'Slack 원본 보관 작업을 완료하지 못했습니다. 받은 원본과 기존 보관 기록은 유지됩니다.';

    public function __construct(public readonly int $archiveId, public readonly string $requestId)
    {
        $this->deadlineAt = now()->addHours(3)->timestamp;
        $this->onConnection('document-analysis')->onQueue('chat-files')->beforeCommit();
    }

    public function handle(SlackThreadArchive $archive): void
    {
        // Laravel retryUntil takes precedence over tries. Check the frozen
        // deadline here so the worker still enforces its three-attempt limit.
        if (now()->timestamp >= $this->deadlineAt || $this->attempts() > $this->tries) {
            $archive->markQueuedFailed($this->archiveId, $this->requestId);
            $this->fail(new RuntimeException(self::FAILURE));

            return;
        }
        try {
            $archive->archiveQueued($this->archiveId, $this->requestId);
        } catch (SlackArchiveBusy) {
            if ($this->attempts() >= $this->tries || now()->timestamp + 3610 >= $this->deadlineAt) {
                $archive->markQueuedFailed($this->archiveId, $this->requestId);
                $this->fail(new RuntimeException(self::FAILURE));
            } else {
                // A manual caller may own the same key for 3600 seconds.
                $this->release(3610);
            }
        } catch (Throwable) {
            // Never serialize a provider exception or previous exception into failed_jobs.
            throw new RuntimeException(self::FAILURE);
        }
    }

    public function failed(?Throwable $error): void
    {
        app(SlackThreadArchive::class)->markQueuedFailed($this->archiveId, $this->requestId);
    }
}
