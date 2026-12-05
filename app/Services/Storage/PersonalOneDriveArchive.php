<?php

namespace App\Services\Storage;

use App\Jobs\ArchivePersonalDocumentJob;
use App\Models\IntelligentDocument;
use App\Models\MicrosoftFileConnection;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Explicit original-file copies only; this path never starts document analysis. */
class PersonalOneDriveArchive
{
    public function __construct(private readonly MicrosoftFileClient $graph, private readonly OneDriveVerifiedStorage $storage) {}

    public function enqueue(IntelligentDocument $document, MicrosoftFileConnection $connection, User $actor): array
    {
        $this->authorize($document, $actor);
        abort_unless((int) $connection->user_id === (int) $actor->id && $connection->status === 'active', 403);
        abort_unless($this->graph->configured(), 422, '개인 OneDrive 연결 설정이 필요합니다.');
        $requestId = null;
        try {
            return DB::transaction(function () use ($document, $connection, $actor, &$requestId): array {
                $document = IntelligentDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
                $this->authorize($document, $actor);
                $archive = $document->personal_archive ?? [];
                if ($archive !== []) {
                    abort_unless((int) ($archive['connection_id'] ?? 0) === (int) $connection->id, 409,
                        '이 원본은 처음 지정한 개인 보관 연결에서만 재시도할 수 있습니다.');
                    if (in_array($archive['status'] ?? null, ['queued', 'saving', 'verified'], true)) {
                        return $this->publicStatus($document);
                    }
                } else {
                    abort_unless(filled($connection->selected_folder_id), 422, '개인 OneDrive 보관 폴더를 먼저 선택해 주세요.');
                    abort_unless(preg_match('/^[a-f0-9]{64}$/D', (string) $document->sha256)
                        && (int) $document->file_size <= 50 * 1024 * 1024, 422, '원본의 해시와 파일 크기를 확인해 주세요. 개인 보관은 파일당 50MB까지 지원합니다.');
                    $name = mb_substr(trim(preg_replace('/[\x00-\x1F"*:<>?\/\\\\|#%]/u', '_', (string) $document->original_file_name), ' .'), 0, 120) ?: 'original.bin';
                    $archive = [
                        'connection_id' => $connection->id, 'provider_user_id' => $connection->provider_user_id,
                        'drive_id' => $connection->drive_id, 'folder_id' => $connection->selected_folder_id,
                        'folder_name' => $connection->selected_folder_name, 'requested_by' => $actor->id,
                        'file_name' => ($document->uuid ?: 'document-'.$document->id).'-'.$name,
                        'sha256' => $document->sha256, 'bytes' => (int) $document->file_size,
                    ];
                }
                // Persist the exact identity and destination before dispatch or any external I/O.
                $requestId = (string) Str::uuid();
                $archive = array_merge($archive, ['status' => 'queued', 'request_id' => $requestId,
                    'requested_at' => now()->toIso8601String(), 'error' => null]);
                $document->update(['personal_archive' => $archive]);
                ArchivePersonalDocumentJob::dispatch($document->id, $requestId)->afterCommit();

                return $this->publicStatus($document);
            });
        } catch (Throwable $e) {
            if ($requestId) {
                $this->markFailed($document->id, $requestId);
            }
            throw $e;
        }
    }

    public function store(int $documentId, string $requestId): void
    {
        Cache::lock('personal-onedrive-archive:'.$documentId, 660)->block(3, function () use ($documentId, $requestId): void {
            $document = IntelligentDocument::find($documentId);
            $archive = $document?->personal_archive ?? [];
            if (! $document || ($archive['request_id'] ?? null) !== $requestId
                || ! in_array($archive['status'] ?? null, ['queued', 'saving'], true)) {
                return;
            }
            $actor = User::find($archive['requested_by'] ?? null);
            if (! $actor) {
                throw new RuntimeException('보관 요청자를 확인하지 못했습니다.');
            }
            $this->authorize($document, $actor);
            $connection = MicrosoftFileConnection::find($archive['connection_id'] ?? null);
            if (! $connection || $connection->status !== 'active' || (int) $connection->user_id !== (int) $actor->id
                || $connection->provider_user_id !== ($archive['provider_user_id'] ?? null)
                || $connection->drive_id !== ($archive['drive_id'] ?? null)) {
                throw new RuntimeException('처음 지정한 개인 OneDrive 연결을 확인해 주세요.');
            }
            $bytes = Storage::disk($document->disk)->get($document->file_path);
            if (! is_string($bytes) || strlen($bytes) !== ($archive['bytes'] ?? null)
                || strlen($bytes) > 50 * 1024 * 1024 || ! hash_equals((string) ($archive['sha256'] ?? ''), hash('sha256', $bytes))
                || ! hash_equals((string) $archive['sha256'], (string) $document->sha256)) {
                throw new RuntimeException('개인 보관을 요청한 원본의 무결성을 확인하지 못했습니다.');
            }
            $folder = $this->graph->folder($connection, $archive['folder_id']);
            if (isset($folder['root']) || isset($folder['remoteItem'])) {
                throw new RuntimeException('선택한 개인 보관 폴더를 확인해 주세요.');
            }
            $this->graph->assertPrivate($connection, $archive['folder_id']);
            $archive['status'] = 'saving';
            $document->update(['personal_archive' => $archive]);
            $item = $this->storage->store(fn () => $this->graph->request($connection),
                OneDriveVerifiedStorage::GRAPH.'/drives/'.rawurlencode($archive['drive_id']).'/items',
                $archive['folder_id'], $archive['file_name'], $bytes, $archive['sha256'],
                fn (array $item) => $this->graph->assertPrivate($connection, $item['id']));
            // A default folder change or a different account must never redirect this receipt.
            $document->refresh();
            if (($document->personal_archive['request_id'] ?? null) !== $requestId) {
                return;
            }
            $archive = array_merge($archive, ['status' => 'verified', 'item_id' => $item['id'],
                'web_url' => $this->safeWebUrl($item['webUrl'] ?? null),
                'verified_at' => now()->toIso8601String(), 'error' => null]);
            $document->update(['personal_archive' => $archive]);
        });
    }

    public function markFailed(int $documentId, string $requestId): void
    {
        DB::transaction(function () use ($documentId, $requestId): void {
            $document = IntelligentDocument::whereKey($documentId)->lockForUpdate()->first();
            $archive = $document?->personal_archive ?? [];
            if (! $document || ($archive['request_id'] ?? null) !== $requestId || ($archive['status'] ?? null) === 'verified') {
                return;
            }
            $document->update(['personal_archive' => array_merge($archive, ['status' => 'failed',
                'error' => '개인 OneDrive 보관을 완료하지 못했습니다. 연결·폴더 권한과 원본을 확인한 뒤 다시 시도해 주세요.'])]);
        });
    }

    public function publicStatus(IntelligentDocument $document): array
    {
        $archive = $document->personal_archive ?? [];

        return array_intersect_key($archive, array_flip(['status', 'connection_id', 'folder_name', 'file_name',
            'bytes', 'sha256', 'requested_at', 'verified_at', 'web_url', 'error']));
    }

    private function authorize(IntelligentDocument $document, User $actor): void
    {
        abort_unless($actor->account_status === 'active' && (int) $document->owner_user_id === (int) $actor->id
            && $document->access_level === 'private' && in_array($document->source, ['email', 'email_attachment'], true)
            && $document->email_thread_id && (int) $document->emailThread?->owner_user_id === (int) $actor->id, 403);
    }

    private function safeWebUrl(mixed $url): ?string
    {
        if (! is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || ! in_array(strtolower((string) parse_url($url, PHP_URL_HOST)), ['onedrive.live.com', '1drv.ms'], true)) {
            return null;
        }

        return $url;
    }
}
