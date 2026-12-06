<?php

namespace App\Services\Mail;

use App\Jobs\AnalyzeIntelligentDocumentJob;
use App\Models\EmailMessage;
use App\Models\EmailThread;
use App\Models\IntelligentDocument;
use App\Models\MailboxConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class EmailMessageIngestor
{
    /** @param array<string,mixed> $remote */
    public function ingest(MailboxConnection $connection, array $remote, string $rawMime, array $attachments = []): EmailMessage
    {
        $providerId = (string) ($remote['id'] ?? '');
        if ($providerId === '') {
            throw new \InvalidArgumentException('Microsoft 메시지 ID가 없습니다.');
        }
        $existing = EmailMessage::query()
            ->where('mailbox_connection_id', $connection->id)
            ->where('provider_message_id', $providerId)->first();
        if ($existing) {
            $original = $existing->document;
            if ($original && ! Storage::disk($original->disk)->exists($original->file_path)) {
                if (! hash_equals($original->sha256, hash('sha256', $rawMime))) {
                    throw new \RuntimeException('다시 받은 이메일이 기존 원본과 달라 자동 복원하지 않았습니다.');
                }
                if (! Storage::disk($original->disk)->put($original->file_path, $rawMime)) {
                    throw new \RuntimeException('이메일 원본을 복원하지 못했습니다.');
                }
            }
            // A previous run may have saved the body before attachment retrieval failed.
            foreach ($attachments as $attachment) {
                $this->ingestAttachment($connection, $existing->thread, $providerId, $attachment);
            }
            return $existing;
        }

        $threadId = (string) ($remote['conversationId'] ?? $providerId);
        $from = $this->address((array) data_get($remote, 'from.emailAddress', []));
        $recipients = collect(array_merge((array) ($remote['toRecipients'] ?? []), (array) ($remote['ccRecipients'] ?? [])))
            ->map(fn ($row) => $this->address((array) data_get($row, 'emailAddress', [])))->filter()->unique()->values()->all();
        $sentAt = $remote['sentDateTime'] ?? $remote['receivedDateTime'] ?? now()->toIso8601String();
        $direction = mb_strtolower($from) === mb_strtolower($connection->email) ? 'outgoing' : 'incoming';

        $thread = EmailThread::query()->firstOrCreate([
            'mailbox_connection_id' => $connection->id,
            'provider_thread_id' => $threadId,
        ], [
            'owner_user_id' => $connection->user_id,
            'company_id' => $connection->company_id,
            'subject' => $remote['subject'] ?? '(제목 없음)',
            'participants' => array_values(array_unique(array_filter([$from, ...$recipients]))),
            'first_message_at' => $sentAt,
            'last_message_at' => $sentAt,
            'visibility' => 'private',
        ]);
        if ($thread->visibility === 'private') $thread->forceFill([
            'subject' => $remote['subject'] ?? $thread->subject,
            'participants' => array_values(array_unique(array_filter([...(array) $thread->participants, $from, ...$recipients]))),
            'first_message_at' => min($thread->first_message_at?->toIso8601String() ?: $sentAt, $sentAt),
            'last_message_at' => max($thread->last_message_at?->toIso8601String() ?: $sentAt, $sentAt),
        ])->save();

        $disk = (string) config('document-intelligence.disk', 'local');
        $safeId = hash('sha256', $providerId);
        $path = "email-intake/{$connection->id}/{$safeId}.eml";
        // Disks return false on write failures by default. Do not persist intake
        // records or let mailbox sync advance its cursor without the original.
        if (! Storage::disk($disk)->put($path, $rawMime)) {
            throw new \RuntimeException('이메일 원본을 저장하지 못했습니다.');
        }
        $sha = hash('sha256', $rawMime);
        $document = IntelligentDocument::query()
            ->where('source', 'email')->where('external_id', $providerId)
            ->where('owner_user_id', $connection->user_id)->first();
        if (! $document) {
            // 대량 발송·자동 안내 메일은 원본·기록은 그대로 남기고 자동 분석만 건너뛴다.
            // 필요하면 이메일 AI 분석함의 [분석] 으로 언제든 요청할 수 있다(uploaded → queued).
            $automated = $this->automatedReason($rawMime, $from);
            try {
                $document = IntelligentDocument::query()->create([
                    'uuid' => (string) Str::uuid(), 'company_id' => $connection->company_id,
                    'uploaded_by' => $connection->user_id, 'owner_user_id' => $connection->user_id,
                    'source' => 'email', 'external_id' => $providerId, 'email_thread_id' => $thread->id,
                    'disk' => $disk, 'file_path' => $path,
                    'original_file_name' => $this->emailFileName((string) ($remote['subject'] ?? 'email')),
                    'stored_file_name' => $safeId.'.eml', 'mime_type' => 'message/rfc822', 'extension' => 'eml',
                    'file_size' => strlen($rawMime), 'sha256' => $sha,
                    'title' => $remote['subject'] ?? '(제목 없음)', 'category' => 'correspondence',
                    'document_type' => 'email_correspondence', 'direction' => $direction,
                    'sender' => $from, 'recipients' => $recipients, 'access_level' => 'private',
                    'confidentiality' => 'internal', 'received_at' => $remote['receivedDateTime'] ?? $sentAt,
                    'document_date' => substr($sentAt, 0, 10),
                    'ai_status' => $automated ? 'uploaded' : 'queued',
                    'ai_payload' => $automated ? ['auto_analysis_skipped' => $automated] : null,
                ]);
                if (! $automated) {
                    AnalyzeIntelligentDocumentJob::dispatchDocument($document);
                }
            } catch (UniqueConstraintViolationException) {
                $document = IntelligentDocument::query()->where('sha256', $sha)
                    ->where('owner_user_id', $connection->user_id)->where('access_level', 'private')->first();
            }
        }

        $message = EmailMessage::query()->create([
            'mailbox_connection_id' => $connection->id, 'email_thread_id' => $thread->id,
            'intelligent_document_id' => $document?->id, 'provider_message_id' => $providerId,
            'internet_message_id' => $remote['internetMessageId'] ?? null, 'direction' => $direction,
            'sender' => $from, 'recipients' => $recipients, 'sent_at' => $sentAt,
            'received_at' => $remote['receivedDateTime'] ?? $sentAt,
            'body_preview' => Str::limit(strip_tags((string) ($remote['bodyPreview'] ?? '')), 1000, ''),
            'raw_disk' => $disk, 'raw_path' => $path, 'raw_sha256' => $sha,
            'has_attachments' => (bool) ($remote['hasAttachments'] ?? false),
        ]);

        foreach ($attachments as $attachment) {
            $this->ingestAttachment($connection, $thread, $providerId, $attachment);
        }

        return $message;
    }

    /** @param array<string,mixed> $attachment */
    private function ingestAttachment(MailboxConnection $connection, EmailThread $thread, string $messageId, array $attachment): void
    {
        $bytes = $attachment['bytes'] ?? null;
        if (! is_string($bytes) || $bytes === '' || ($attachment['isInline'] ?? false)) {
            return;
        }
        $name = basename((string) ($attachment['name'] ?? 'attachment.bin'));
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (! in_array($extension, (array) config('document-intelligence.allowed_extensions', []), true)) {
            return;
        }
        $externalId = $messageId.':'.(string) ($attachment['id'] ?? hash('sha256', $name));
        $existing = IntelligentDocument::query()->where('source', 'email_attachment')->where('external_id', $externalId)
            ->where('owner_user_id', $connection->user_id)->first();
        if ($existing) {
            if (! Storage::disk($existing->disk)->exists($existing->file_path)) {
                if (! hash_equals($existing->sha256, hash('sha256', $bytes))) {
                    throw new \RuntimeException('첨부의 기존 원본과 재수집 내용이 다릅니다.');
                }
                if (! Storage::disk($existing->disk)->put($existing->file_path, $bytes)) {
                    throw new \RuntimeException('첨부 원본을 복원하지 못했습니다.');
                }
            }
            return;
        }
        $sha = hash('sha256', $bytes);
        if (IntelligentDocument::query()->where('sha256', $sha)->where('owner_user_id', $connection->user_id)
            ->where('access_level', 'private')->exists()) {
            return;
        }
        $disk = (string) config('document-intelligence.disk', 'local');
        $path = 'email-intake/'.$connection->id.'/attachments/'.Str::uuid().'-'.Str::slug(pathinfo($name, PATHINFO_FILENAME)).'.'.$extension;
        if (! Storage::disk($disk)->put($path, $bytes)) {
            throw new \RuntimeException('첨부 원본을 저장하지 못했습니다.');
        }
        $doc = IntelligentDocument::query()->create([
            'uuid' => (string) Str::uuid(), 'company_id' => $connection->company_id,
            'uploaded_by' => $connection->user_id, 'owner_user_id' => $connection->user_id,
            'source' => 'email_attachment', 'external_id' => $externalId, 'email_thread_id' => $thread->id,
            'disk' => $disk, 'file_path' => $path, 'original_file_name' => $name,
            'stored_file_name' => basename($path), 'mime_type' => $attachment['contentType'] ?? 'application/octet-stream',
            'extension' => $extension, 'file_size' => strlen($bytes), 'sha256' => $sha,
            'title' => pathinfo($name, PATHINFO_FILENAME), 'access_level' => 'private',
            'confidentiality' => 'internal', 'received_at' => now(), 'ai_status' => 'queued',
        ]);
        AnalyzeIntelligentDocumentJob::dispatchDocument($doc);
    }

    /**
     * 사람이 쓴 업무 메일이 아니라 대량 발송·자동 생성 메일인가. 맞으면 이유를 돌려준다.
     *
     * 원인(2026-12-06 운영 점검): 연결된 메일함의 모든 수신 메일을 업무 문서로 보고
     * 최신 GPT 자동 분석에 올려서, 뉴스레터·계정 안내·Slack 가입 확인 같은 메일이
     * 비용을 쓰며 분석되고 실패 알림까지 남겼다. 판정은 표준 헤더로만 한다 —
     * 제목·발신자 문구로 추측하면 업무 메일을 놓친다.
     *  · Precedence: bulk/list/junk          (RFC 2076, 대량 발송)
     *  · List-Unsubscribe / List-Id          (RFC 2369/2919, 메일링 리스트·뉴스레터)
     *  · Auto-Submitted: no 이외             (RFC 3834, 시스템 자동 생성)
     * 공사 플랫폼처럼 업무인 발신 도메인은 설정으로 계속 분석한다.
     */
    private function automatedReason(string $rawMime, string $from): ?string
    {
        $domain = mb_strtolower((string) Str::after($from, '@'));
        foreach ((array) config('document-intelligence.mail_always_analyze_domains', []) as $allowed) {
            $allowed = mb_strtolower(ltrim(trim((string) $allowed), '@.'));
            if ($allowed !== '' && ($domain === $allowed || str_ends_with($domain, '.'.$allowed))) {
                return null;
            }
        }

        $head = preg_split("/\r?\n\r?\n/", $rawMime, 2)[0] ?? '';
        // 접힌 헤더(다음 줄이 공백으로 시작)를 한 줄로 편다.
        $head = preg_replace("/\r?\n[ \t]+/", ' ', $head) ?? $head;

        return match (true) {
            (bool) preg_match('/^precedence:\s*(bulk|list|junk)\b/im', $head) => 'bulk_precedence',
            (bool) preg_match('/^(list-unsubscribe|list-id):/im', $head) => 'mailing_list',
            (bool) preg_match('/^auto-submitted:\s*(?!no\b)\S+/im', $head) => 'auto_submitted',
            default => null,
        };
    }

    private function address(array $row): string
    {
        return trim((string) ($row['address'] ?? ''));
    }

    private function emailFileName(string $subject): string
    {
        return (Str::slug(Str::limit($subject, 100, '')) ?: 'email').'.eml';
    }
}
