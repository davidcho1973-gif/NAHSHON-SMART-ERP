<?php

namespace App\Services\Communication;

use App\Jobs\ArchiveChatAttachmentJob;
use App\Models\ChatDriveDestination;
use App\Models\CommunicationMessageFile;
use App\Models\MailboxConnection;
use App\Models\Site;
use App\Services\Mail\MicrosoftMailboxClient;
use App\Support\AccessPolicy;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Company chat opt-in is separate from the strictly private email archive. */
class ChatDriveArchive
{
    public const GRAPH = 'https://graph.microsoft.com/v1.0';

    public function __construct(private readonly MicrosoftMailboxClient $graph) {}

    public static function queueWhenReady(CommunicationMessageFile $file): void
    {
        $document = $file->document;
        if ($document && in_array($document->ai_status, ['ready', 'review_required', 'failed'], true)) {
            $file->update(['processing_status' => $document->ai_status === 'failed' ? 'failed' : 'stored']);
        }
        if ($file->chat_drive_destination_id && ($file->cloud_archive['status'] ?? null) !== 'verified') {
            ArchiveChatAttachmentJob::dispatch($file->id)->afterCommit();
        }
    }

    public function assertConnection(MailboxConnection $connection): void
    {
        if ($connection->status === 'disconnected' || ! array_intersect(['Files.ReadWrite', 'Files.ReadWrite.All'], explode(' ', (string) $connection->granted_scopes))) {
            throw new RuntimeException('이메일 AI 화면에서 OneDrive 연결을 먼저 완료해 주세요.');
        }
    }

    public function item(MailboxConnection $connection, string $drive, string $id): array
    {
        $this->assertConnection($connection);

        return $this->graph->request($connection)->get($this->url($drive, $id))->throw()->json();
    }

    public function folders(MailboxConnection $connection, ?string $drive = null, ?string $parent = null, ?string $path = null): array
    {
        $this->assertConnection($connection);
        $folder = $drive && $parent ? $this->item($connection, $drive, $parent)
            : $this->graph->request($connection)->get(self::GRAPH.'/me/drive/root'.($path
                ? ':/'.implode('/', array_map('rawurlencode', explode('/', trim($path, '/')))) : ''))->throw()->json();
        if (isset($folder['remoteItem'])) {
            $remote = $folder['remoteItem'];
            $drive = $remote['parentReference']['driveId'] ?? null;
            if (! $drive || empty($remote['id'])) {
                throw new RuntimeException('공용 폴더 위치를 확인할 수 없습니다.');
            }
            $folder = $this->item($connection, $drive, $remote['id']);
        }
        if (! array_key_exists('folder', $folder)) {
            throw new RuntimeException('폴더를 선택해 주세요.');
        }
        $drive = $drive ?: ($folder['parentReference']['driveId'] ?? null);
        if (! $drive) {
            throw new RuntimeException('OneDrive 위치를 확인할 수 없습니다.');
        }
        $items = [];
        $url = $this->url($drive, $folder['id']).'/children?$select=id,name,folder,parentReference,webUrl,remoteItem&$top=200';
        do {
            // Pagination URLs come from Graph but may never send the token to another origin.
            if (! str_starts_with($url, self::GRAPH.'/')) {
                throw new RuntimeException('OneDrive 목록 주소를 확인할 수 없습니다.');
            }
            $page = $this->graph->request($connection)->get($url)->throw()->json();
            foreach ($page['value'] ?? [] as $item) {
                if (isset($item['remoteItem'])) {
                    // Graph may omit a library shortcut's remote name. Its identity must
                    // still come from the remote drive, never the user's local shortcut.
                    $remote = $item['remoteItem'];
                    if (empty($remote['id']) || empty($remote['parentReference']['driveId'])) {
                        continue;
                    }
                    $item = $remote + ['name' => $item['name'] ?? '공용 폴더'];
                }
                if (array_key_exists('folder', $item)) {
                    $items[] = $this->display($item, $drive);
                }
            }
            $url = $page['@odata.nextLink'] ?? null;
        } while ($url && count($items) < 1000);

        return ['current' => $this->display($folder, $drive), 'folders' => $items];
    }

    public function initialize(ChatDriveDestination $destination): void
    {
        $connection = $destination->connection;
        $this->assertConnection($connection);
        foreach (['회사공통', '현장자료'] as $name) {
            $this->folder($connection, $destination->drive_id, $destination->folder_id, $name);
        }
    }

    public function store(CommunicationMessageFile $file): void
    {
        $file->loadMissing(['message.room.site', 'document', 'driveDestination.connection.user']);
        $room = $file->message?->room;
        $destination = $file->driveDestination;
        if (($file->cloud_archive['status'] ?? null) === 'verified') {
            return;
        }
        if (! $destination || ! $destination->enabled || ! $room || $file->message->isRemoved()
            || ! ChatAttachmentService::shouldFileToHub($room) || (int) $room->company_id !== (int) $destination->company_id) {
            $file->update(['cloud_archive' => ['status' => 'paused']]);

            return;
        }
        $connection = $this->authorizedConnection($destination);
        // Archive raw bytes first: classification must never block durable storage.
        $bytes = Storage::disk($file->disk)->get($file->path);
        if (! is_string($bytes) || strlen($bytes) !== $file->file_size) {
            throw new RuntimeException('Chat archive source size mismatch.');
        }
        $sha = hash('sha256', $bytes);
        $archive = $file->cloud_archive ?? [];
        // Freeze the destination path before external I/O: retries cannot scatter copies
        // if a receipt is reclassified while the first upload is in flight.
        $segments = $archive['segments'] ?? $this->segments($file);
        $name = $archive['file_name'] ?? 'chat-'.$file->id.'-'.substr($sha, 0, 12).'-'.$this->segment($file->original_name);
        $file->update(['cloud_archive' => ['status' => 'saving', 'segments' => $segments, 'file_name' => $name, 'sha256' => $sha]]);
        $parent = $destination->folder_id;
        foreach ($segments as $segment) {
            $parent = $this->folder($connection, $destination->drive_id, $parent, $segment)['id'];
        }
        $path = $this->url($destination->drive_id, $parent).':/'.rawurlencode($name);
        $existing = $this->graph->request($connection)->get($path);
        if ($existing->successful()) {
            $item = $existing->json();
        } else {
            if ($existing->status() !== 404) {
                $existing->throw();
            }
            $uploaded = $this->graph->request($connection)->withBody($bytes, 'application/octet-stream')
                ->put($path.':/content?@microsoft.graph.conflictBehavior=fail', []);
            $item = $uploaded->status() === 409 ? $this->graph->request($connection)->get($path)->throw()->json() : $uploaded->throw()->json();
        }
        // Do not claim saved until the remote bytes have been checked.
        $download = $this->graph->request($connection)->get($this->url($destination->drive_id, $item['id']).'/content')->throw();
        if (! hash_equals($sha, hash('sha256', $download->body()))) {
            throw new RuntimeException('OneDrive archive checksum mismatch.');
        }
        $file->update(['cloud_archive' => ['status' => 'verified', 'segments' => $segments, 'file_name' => $name,
            'sha256' => $sha, 'item_id' => $item['id'], 'drive_id' => $destination->drive_id,
            'web_url' => $item['webUrl'] ?? null, 'path' => implode('/', [$destination->folder_name, ...$segments, $name]),
            'verified_at' => now()->toIso8601String()]]);
    }

    public function segments(CommunicationMessageFile $file): array
    {
        $room = $file->message->room;
        $document = $file->document;
        $review = $document && $document->ai_status !== 'ready';
        $category = match (true) {
            $review => '확인필요',
            in_array($document?->document_type, ['receipt', 'invoice'], true) => '영수증·청구서',
            $file->isImage() && ! in_array($document?->category, ['drawing_spec', 'contract'], true) => '사진',
            default => '문서',
        };
        $scope = $room->site_id ? $this->siteSegments($room->site) : ['회사공통'];
        $date = ! $review && $document?->document_date ? $document->document_date : $file->created_at;

        if ($file->message->payload['receipt_intake'] ?? false) {
            return ['영수증접수', ...$scope, $review ? '확인필요' : $category, $date->format('Y'), $date->format('m')];
        }

        return [...$scope, $category, $date->format('Y'), $date->format('m')];
    }

    public function initializeSite(ChatDriveDestination $destination, Site $site): void
    {
        if (! $destination->enabled || (int) $site->company_id !== (int) $destination->company_id) {
            return;
        }
        $connection = $this->authorizedConnection($destination);
        // The same paths are used by uploads, including the explicit receipt entry point.
        // Creating folders never changes SharePoint ACLs or uploads historical files.
        foreach ([$this->siteSegments($site), ['영수증접수', ...$this->siteSegments($site)]] as $segments) {
            $parent = $destination->folder_id;
            foreach ($segments as $segment) {
                $parent = $this->folder($connection, $destination->drive_id, $parent, $segment)['id'];
            }
        }
    }

    private function siteSegments(Site $site): array
    {
        return ['현장자료', $this->segment(($site->code ?: $site->id).'-'.($site->name ?: '현장'))];
    }

    private function authorizedConnection(ChatDriveDestination $destination): MailboxConnection
    {
        $connection = $destination->connection;
        if (! $connection || (int) $connection->company_id !== (int) $destination->company_id
            || $connection->user?->account_status !== 'active' || ! AccessPolicy::canManageSystem($connection->user)
            || ! $connection->user->canAccessCompany($destination->company_id)
            || ! AccessPolicy::canSeeCompany($connection->user, $destination->company_id)) {
            throw new RuntimeException('OneDrive 보관 담당자의 회사 권한을 확인해 주세요.');
        }
        $this->assertConnection($connection);

        return $connection;
    }

    private function folder(MailboxConnection $connection, string $drive, string $parent, string $name): array
    {
        $url = $this->url($drive, $parent);
        $found = $this->graph->request($connection)->get($url.':/'.rawurlencode($name));
        if ($found->successful()) {
            $item = $found->json();
            if (! array_key_exists('folder', $item)) {
                throw new RuntimeException('보관 경로에 같은 이름의 파일이 있습니다.');
            }

            return $item;
        }
        if ($found->status() !== 404) {
            $found->throw();
        }
        $created = $this->graph->request($connection)->post($url.'/children', [
            'name' => $name, 'folder' => (object) [], '@microsoft.graph.conflictBehavior' => 'fail',
        ]);
        if ($created->status() === 409) {
            $item = $this->graph->request($connection)->get($url.':/'.rawurlencode($name))->throw()->json();
            if (! array_key_exists('folder', $item)) {
                throw new RuntimeException('보관 경로가 폴더가 아닙니다.');
            }

            return $item;
        }

        return $created->throw()->json();
    }

    private function url(string $drive, string $item): string
    {
        return self::GRAPH.'/drives/'.rawurlencode($drive).'/items/'.rawurlencode($item);
    }

    private function display(array $item, string $drive): array
    {
        return ['id' => $item['id'], 'drive_id' => $item['parentReference']['driveId'] ?? $drive, 'name' => $item['name'],
            'is_root' => array_key_exists('root', $item), 'web_url' => $item['webUrl'] ?? null];
    }

    private function segment(string $name): string
    {
        return mb_substr(trim(preg_replace('/[\\x00-\\x1F"*:<>?\/\\\\|#%]/u', '_', $name), ' .'), 0, 120) ?: '자료';
    }
}
