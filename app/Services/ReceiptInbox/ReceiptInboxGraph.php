<?php

namespace App\Services\ReceiptInbox;

use App\Models\ReceiptInbox;
use App\Services\Mail\MicrosoftMailboxClient;
use App\Services\ReceiptInbox\ReceiptInboxException as RuntimeException;
use Illuminate\Support\Facades\Http;

class ReceiptInboxGraph
{
    public function __construct(private MicrosoftMailboxClient $graph) {}

    public function url(ReceiptInbox $inbox, ?string $item = null): string
    {
        return 'https://graph.microsoft.com/v1.0/drives/'.rawurlencode($inbox->destination->drive_id).'/items/'.rawurlencode($item ?? $inbox->folder_id);
    }

    public function item(ReceiptInbox $inbox, string $id): array
    {
        return $this->graph->request($inbox->destination->connection)->withoutRedirecting()->get($this->url($inbox, $id))->throw()->json();
    }

    public function page(ReceiptInbox $inbox, string $url): array
    {
        // Persisted cursors are opaque but never authorization to send a bearer token off Graph or outside this folder.
        $expected = $this->url($inbox).'/delta';
        if (! $this->sameGraphPath($url, $expected)) {
            throw new RuntimeException('접수 폴더 커서 범위가 올바르지 않습니다.');
        }

        return $this->graph->request($inbox->destination->connection)->withoutRedirecting()->get($url)->throw()->json();
    }

    public function inside(ReceiptInbox $inbox, array $item, string $ancestor, bool $recursive): bool
    {
        if (($item['parentReference']['driveId'] ?? $inbox->destination->drive_id) !== $inbox->destination->drive_id) {
            return false;
        }
        $parent = $item['parentReference']['id'] ?? null;
        $seen = [];
        for ($depth = 0; $depth < 32 && $parent; $depth++) {
            if ($parent === $ancestor) {
                return true;
            }
            if (! $recursive || isset($seen[$parent])) {
                return false;
            }
            $seen[$parent] = true;
            $node = $this->item($inbox, $parent);
            if (isset($node['remoteItem'])) {
                return false;
            }
            $parent = $node['parentReference']['id'] ?? null;
        }

        return false;
    }

    public function children(ReceiptInbox $inbox, string $folder, ?string $cursor = null): array
    {
        $url = $this->url($inbox, $folder).'/children';
        if ($cursor && ! $this->sameGraphPath($cursor, $url)) {
            throw new RuntimeException('폴더 목록 커서 범위가 다릅니다.');
        }

        return $this->graph->request($inbox->destination->connection)->withoutRedirecting()->get($cursor ?: $url.'?$top=100&$select=id,name,folder,parentReference,webUrl')->throw()->json();
    }

    private function sameGraphPath(string $url, string $expected): bool
    {
        $parts = parse_url($url);
        if (! $parts || ($parts['scheme'] ?? null) !== 'https' || strtolower($parts['host'] ?? '') !== 'graph.microsoft.com'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])) {
            return false;
        }
        $segments = explode('/', $parts['path'] ?? '');
        foreach ($segments as &$segment) {
            $segment = rawurldecode($segment);
            if (str_contains($segment, '/') || str_contains($segment, '\\') || in_array($segment, ['.', '..'], true)
                || preg_match('/[\x00-\x20]/', $segment)) {
                return false;
            }
        }
        unset($segment);

        return $segments === array_map('rawurldecode', explode('/', parse_url($expected, PHP_URL_PATH)));
    }

    public function bytes(ReceiptInbox $inbox, array $item): string
    {
        $response = $this->graph->request($inbox->destination->connection)->withoutRedirecting()
            ->withHeaders(['If-Match' => $item['eTag']])->get($this->url($inbox, $item['id']).'/content');
        if ($response->redirect()) {
            $url = $response->header('Location');
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if (parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PORT) !== null
             || ! collect(['.sharepoint.com', '.sharepoint-df.com', '.1drv.com', '.storage.live.com'])->contains(fn ($suffix) => str_ends_with($host, $suffix))) {
                throw new RuntimeException('허용되지 않은 OneDrive 다운로드 주소입니다.');
            }
            // The signed download URL must never receive the OAuth bearer token. Redirects stay disabled.
            $response = Http::timeout(90)->withoutRedirecting()->get($url);
        }
        $response->throw();
        if (! $response->successful()) {
            throw new RuntimeException('OneDrive 원본 다운로드를 완료하지 못했습니다.');
        }
        $bytes = $response->body();
        if (strlen($bytes) !== (int) $item['size'] || strlen($bytes) > 20 * 1024 * 1024) {
            throw new RuntimeException('원본 크기가 접수 정보와 다릅니다.');
        }
        $current = $this->item($inbox, $item['id']);
        if (($current['eTag'] ?? null) !== $item['eTag']) {
            throw new RuntimeException('다운로드 중 원본 버전이 변경되었습니다. 다음 검사에서 새 버전을 접수합니다.');
        }

        return $bytes;
    }
}
