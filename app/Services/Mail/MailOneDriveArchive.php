<?php

namespace App\Services\Mail;

use App\Models\IntelligentDocument;
use App\Models\MailboxConnection;
use App\Services\Storage\OneDriveVerifiedStorage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Original bytes stay private in OneDrive; ERP access is granted separately. */
class MailOneDriveArchive
{
    private const GRAPH = 'https://graph.microsoft.com/v1.0';

    public function __construct(private readonly MicrosoftMailboxClient $graph, private readonly OneDriveVerifiedStorage $storage) {}

    public function store(IntelligentDocument $document): array
    {
        return Cache::lock('mail-archive:'.$document->id, 180)->block(1, function () use ($document): array {
            $document->refresh();
            $connection = $document->emailThread?->connection;
            if (! $connection || $connection->status === 'disconnected'
                || ! in_array('Files.ReadWrite', explode(' ', (string) $connection->granted_scopes), true)) {
                throw new RuntimeException('OneDrive 연결에서 파일 읽기·쓰기 권한을 먼저 승인해 주세요.');
            }
            $bytes = Storage::disk($document->disk)->get($document->file_path);
            if (! is_string($bytes) || ! hash_equals($document->sha256, hash('sha256', $bytes))) {
                throw new RuntimeException('ERP 원본의 무결성을 확인하지 못했습니다.');
            }
            if (strlen($bytes) > 100 * 1024 * 1024) {
                throw new RuntimeException('이메일 시험 보관은 파일당 100MB까지 지원합니다. 원본은 ERP에 보존됩니다.');
            }

            // Never put unapproved originals into the staff dropbox: folder names do not enforce privacy.
            $root = $this->graph->request($connection)->get(self::GRAPH.'/me/drive/root')->throw()->json();
            $this->assertPrivate($connection, $root['id']);
            $folder = $root;
            $segments = ['나손 ERP 개인보관', $this->segment($document->project?->project_code ?: '미분류'),
                $this->segment($document->category ?: 'general'), '메일-'.$document->email_thread_id];
            foreach ($segments as $segment) {
                $folder = $this->folder($connection, $folder['id'], $segment);
                $this->assertPrivate($connection, $folder['id']);
            }
            $name = $document->uuid.'-'.$this->segment($document->original_file_name ?: 'original.bin');
            $item = $this->storage->store(fn () => $this->graph->request($connection),
                self::GRAPH.'/me/drive/items', $folder['id'], $name, $bytes, $document->sha256,
                fn (array $item) => $this->assertPrivate($connection, $item['id']));
            $archive = ['status' => 'verified', 'item_id' => $item['id'],
                'drive_id' => $item['parentReference']['driveId'] ?? null,
                'web_url' => $item['webUrl'] ?? null, 'path' => implode('/', [...$segments, $name]),
                'sha256' => $document->sha256, 'bytes' => strlen($bytes), 'verified_at' => now()->toIso8601String(),
                'visibility' => 'owner_only'];
            $document->update(['mail_archive' => $archive]);
            return $archive;
        });
    }

    private function folder(MailboxConnection $connection, string $parent, string $name): array
    {
        $url = self::GRAPH.'/me/drive/items/'.rawurlencode($parent);
        $found = $this->graph->request($connection)->get($url.':/'.rawurlencode($name));
        if ($found->successful()) {
            $item = $found->json();
            if (! array_key_exists('folder', $item)) throw new RuntimeException('보관 경로가 폴더가 아닙니다.');
            return $item;
        }
        if ($found->status() !== 404) $found->throw();
        $created = $this->graph->request($connection)->post($url.'/children', [
            'name' => $name, 'folder' => (object) [], '@microsoft.graph.conflictBehavior' => 'fail',
        ]);
        if ($created->status() === 409) return $this->folder($connection, $parent, $name);
        return $created->throw()->json();
    }

    private function assertPrivate(MailboxConnection $connection, string $id): void
    {
        $payload = $this->graph->request($connection)
            ->get(self::GRAPH.'/me/drive/items/'.rawurlencode($id).'/permissions')->throw()->json();
        if (! array_key_exists('value', $payload) || ! empty($payload['@odata.nextLink'])) {
            throw new RuntimeException('OneDrive 폴더의 비공개 권한을 확인하지 못했습니다.');
        }
        foreach ($payload['value'] as $permission) {
            $identities = $permission['grantedToIdentitiesV2'] ?? $permission['grantedToIdentities'] ?? [];
            if (isset($permission['grantedToV2'])) $identities[] = $permission['grantedToV2'];
            elseif (isset($permission['grantedTo'])) $identities[] = $permission['grantedTo'];
            if (isset($permission['link']) || isset($permission['invitation']) || $identities === []) {
                throw new RuntimeException('OneDrive 보관 위치에 공유 권한이 있거나 소유자를 확인할 수 없습니다.');
            }
            foreach ($identities as $identity) {
                $email = mb_strtolower((string) ($identity['user']['email'] ?? $identity['siteUser']['email'] ?? ''));
                $userId = (string) ($identity['user']['id'] ?? '');
                if (($email === '' || $email !== mb_strtolower($connection->email))
                    && ($userId === '' || $userId !== $connection->provider_user_id)) {
                    throw new RuntimeException('다른 사용자도 접근할 수 있는 OneDrive 위치에는 개인 원문을 저장하지 않습니다.');
                }
            }
        }
    }

    private function segment(string $text): string
    {
        return mb_substr(trim(preg_replace('/[\\x00-\\x1F"*:<>?\/\\\\|#%]/u', '_', $text), ' .'), 0, 150) ?: '자료';
    }
}
