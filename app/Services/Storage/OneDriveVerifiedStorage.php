<?php

namespace App\Services\Storage;

use RuntimeException;

/** One byte-verification rule for company, mail and independently connected file archives. */
class OneDriveVerifiedStorage
{
    public const GRAPH = 'https://graph.microsoft.com/v1.0';

    public function store(callable $request, string $itemsUrl, string $parentId, string $name, string $bytes, string $sha, ?callable $assertPrivate = null): array
    {
        if (! str_starts_with($itemsUrl, self::GRAPH.'/') || ! str_ends_with($itemsUrl, '/items')
            || ! hash_equals($sha, hash('sha256', $bytes))) {
            throw new RuntimeException('OneDrive 원본과 보관 위치를 확인하지 못했습니다.');
        }
        $path = $itemsUrl.'/'.rawurlencode($parentId).':/'.rawurlencode($name);
        $existing = $request()->get($path);
        if ($existing->successful()) {
            $item = $existing->json();
        } else {
            if ($existing->status() !== 404) {
                $existing->throw();
            }
            // A concurrent upload must never overwrite a different original.
            $uploaded = $request()->withBody($bytes, 'application/octet-stream')
                ->put($path.':/content?@microsoft.graph.conflictBehavior=fail', []);
            $item = $uploaded->status() === 409 ? $request()->get($path)->throw()->json() : $uploaded->throw()->json();
        }
        if (! is_array($item) || ! is_string($item['id'] ?? null) || $item['id'] === '') {
            throw new RuntimeException('OneDrive 저장 파일의 식별자를 확인하지 못했습니다.');
        }
        if ($assertPrivate) {
            $assertPrivate($item);
        }
        $this->verify($request, $itemsUrl.'/'.rawurlencode($item['id']), $sha);

        return $item;
    }

    public function verify(callable $request, string $itemUrl, string $sha): void
    {
        if (! str_starts_with($itemUrl, self::GRAPH.'/')) {
            throw new RuntimeException('OneDrive 검증 주소를 확인하지 못했습니다.');
        }
        // Graph's signed download redirect is followed without forwarding Authorization across hosts.
        $download = $request()->get($itemUrl.'/content')->throw();
        if (! hash_equals($sha, hash('sha256', $download->body()))) {
            throw new RuntimeException('OneDrive 저장본과 원본의 해시가 다릅니다 (checksum mismatch). 덮어쓰지 않았습니다.');
        }
    }
}
