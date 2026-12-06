<?php

namespace App\Services\Storage;

use App\Models\MicrosoftFileConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/** Personal file access has its own identity, consent and token lifecycle. */
class MicrosoftFileClient
{
    public const GRAPH = 'https://graph.microsoft.com/v1.0';

    public const SCOPES = 'openid profile offline_access User.Read Files.ReadWrite';

    private const AUTHORITY = 'https://login.microsoftonline.com/consumers/oauth2/v2.0';

    public function configured(): bool
    {
        return filled(config('services.microsoft_files.client_id'))
            && filled(config('services.microsoft_files.client_secret'));
    }

    public function redirectUri(): string
    {
        return rtrim((string) config('app.url'), '/').'/personal-drive/microsoft/callback';
    }

    public function authorizationUrl(string $state, string $verifier): string
    {
        $this->assertConfigured();
        $this->assertVerifier($verifier);

        return self::AUTHORITY.'/authorize?'.http_build_query([
            'client_id' => config('services.microsoft_files.client_id'),
            'response_type' => 'code', 'response_mode' => 'query',
            'redirect_uri' => $this->redirectUri(), 'scope' => self::SCOPES,
            'state' => $state, 'prompt' => 'select_account',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);
    }

    public function exchangeCode(string $code, string $verifier): array
    {
        $this->assertVerifier($verifier);

        return $this->token(['grant_type' => 'authorization_code', 'code' => $code,
            'code_verifier' => $verifier, 'redirect_uri' => $this->redirectUri(), 'scope' => self::SCOPES], self::SCOPES);
    }

    public function profile(string $accessToken): array
    {
        return $this->json($this->withToken($accessToken), self::GRAPH.'/me', [
            '$select' => 'id,displayName,mail,userPrincipalName',
        ]);
    }

    public function drive(string $accessToken): array
    {
        $drive = $this->json($this->withToken($accessToken), self::GRAPH.'/me/drive', [
            '$select' => 'id,driveType,owner,webUrl',
        ]);
        if (empty($drive['id']) || ($drive['driveType'] ?? null) !== 'personal') {
            throw new RuntimeException('개인 Microsoft OneDrive 계정으로 연결해 주세요.');
        }

        return $drive;
    }

    public function request(MicrosoftFileConnection $connection): PendingRequest
    {
        $fresh = $this->current($connection);
        if (! $fresh->token_expires_at || $fresh->token_expires_at->isBefore(now()->addMinutes(3))) {
            try {
                $fresh = Cache::lock('microsoft-file-refresh:'.$fresh->id, 120)->block(5, function () use ($connection): MicrosoftFileConnection {
                    // A second request may already have rotated the refresh token while we waited.
                    $current = $this->current($connection);
                    if ($current->token_expires_at && $current->token_expires_at->isAfter(now()->addMinutes(3))) {
                        return $current;
                    }
                    if (blank($current->refresh_token)) {
                        throw new RuntimeException('개인 OneDrive 연결이 만료되었습니다. 같은 계정으로 다시 연결해 주세요.');
                    }
                    $previousAccess = $current->getRawOriginal('access_token');
                    $previousRefresh = $current->getRawOriginal('refresh_token');
                    $token = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $current->refresh_token,
                        'scope' => self::SCOPES], (string) $current->granted_scopes);

                    return DB::transaction(function () use ($connection, $token, $previousAccess, $previousRefresh): MicrosoftFileConnection {
                        // The refresh cache lock does not cover disconnect or OAuth callbacks.
                        // Recheck under a row lock after HTTP before persisting any old response.
                        $latest = $this->current($connection, lock: true);
                        if ($latest->getRawOriginal('access_token') !== $previousAccess
                            || $latest->getRawOriginal('refresh_token') !== $previousRefresh) {
                            if (! $latest->token_expires_at || $latest->token_expires_at->isPast()) {
                                throw new RuntimeException('OneDrive 인증 상태가 변경되었습니다. 다시 시도해 주세요.');
                            }

                            return $latest;
                        }
                        $latest->forceFill([
                            'access_token' => $token['access_token'],
                            'refresh_token' => $token['refresh_token'] ?? $latest->refresh_token,
                            'token_expires_at' => now()->addSeconds(max(60, (int) ($token['expires_in'] ?? 3600))),
                            'granted_scopes' => $token['scope'],
                        ])->save();

                        return $latest;
                    });
                });
            } catch (Throwable) {
                // OAuth bodies can contain account details and tokens. Never expose or chain them.
                throw new RuntimeException('개인 OneDrive 인증을 갱신하지 못했습니다. 같은 계정으로 다시 연결해 주세요.');
            }
        }
        $connection->setRawAttributes($fresh->getAttributes(), true);
        $connection->setRelation('user', $fresh->user);

        return $this->withToken((string) $fresh->access_token);
    }

    public function folder(MicrosoftFileConnection $connection, string $id): array
    {
        $item = $this->json($this->request($connection), $this->itemUrl($connection, $id));
        $this->assertOwnItem($connection, $item, ownRoot: $id === 'root');
        if (! array_key_exists('folder', $item)) {
            throw new RuntimeException('OneDrive 폴더를 선택해 주세요.');
        }

        return $item;
    }

    public function folders(MicrosoftFileConnection $connection, ?string $folderId = null): array
    {
        $folder = $this->folder($connection, $folderId ?: 'root');
        $base = $this->itemUrl($connection, (string) $folder['id']).'/children';
        $url = $base.'?'.http_build_query(['$select' => 'id,name,folder,root,parentReference,webUrl,remoteItem', '$top' => 200]);
        $items = [];
        $seen = [];
        $count = 0;
        while ($url) {
            if (! $this->isPageUrl($url, $base) || isset($seen[$url])) {
                throw new RuntimeException('OneDrive 폴더 목록 주소를 확인하지 못했습니다.');
            }
            if (count($seen) >= 20) {
                throw new RuntimeException('폴더 목록이 너무 큽니다. 더 작은 하위 폴더를 선택해 주세요.');
            }
            $seen[$url] = true;
            $page = $this->json($this->request($connection), $url);
            if (! isset($page['value']) || ! is_array($page['value'])) {
                throw new RuntimeException('OneDrive 폴더 목록을 확인하지 못했습니다.');
            }
            foreach ($page['value'] as $item) {
                if (++$count > 1000) {
                    throw new RuntimeException('폴더의 항목이 1,000개를 넘습니다. 더 작은 하위 폴더를 선택해 주세요.');
                }
                if (! is_array($item) || isset($item['remoteItem'])) {
                    continue;
                }
                $this->assertOwnItem($connection, $item);
                if (array_key_exists('folder', $item)) {
                    $items[] = $item;
                }
            }
            $url = $page['@odata.nextLink'] ?? null;
            if ($url !== null && ! is_string($url)) {
                throw new RuntimeException('OneDrive 폴더 목록 주소를 확인하지 못했습니다.');
            }
        }

        return ['folder' => $folder, 'items' => $items];
    }

    public function assertPrivate(MicrosoftFileConnection $connection, string $itemId): void
    {
        $item = $this->json($this->request($connection), $this->itemUrl($connection, $itemId));
        $this->assertOwnItem($connection, $item);
        $payload = $this->json($this->request($connection), $this->itemUrl($connection, $itemId).'/permissions');
        if (! isset($payload['value']) || ! is_array($payload['value']) || ! empty($payload['@odata.nextLink'])) {
            throw new RuntimeException('OneDrive 폴더의 비공개 권한을 확인하지 못했습니다.');
        }
        foreach ($payload['value'] as $permission) {
            $identities = $permission['grantedToIdentitiesV2'] ?? $permission['grantedToIdentities'] ?? [];
            if (isset($permission['grantedToV2'])) {
                $identities[] = $permission['grantedToV2'];
            } elseif (isset($permission['grantedTo'])) {
                $identities[] = $permission['grantedTo'];
            }
            $ownerNavigation = count($payload['value']) === 1
                && $this->isPersonalOwnerNavigation($connection, $item, $permission);
            if ((isset($permission['link']) && ! $ownerNavigation) || isset($permission['invitation']) || $identities === []) {
                throw new RuntimeException('OneDrive 보관 위치에 공유 권한이 있거나 소유자를 확인할 수 없습니다.');
            }
            foreach ($identities as $identity) {
                $email = mb_strtolower((string) ($identity['user']['email'] ?? $identity['siteUser']['email'] ?? ''));
                $userId = (string) ($identity['user']['id'] ?? '');
                if (($email === '' || $email !== mb_strtolower((string) $connection->email))
                    && ($userId === '' || $userId !== $connection->provider_user_id)) {
                    throw new RuntimeException('다른 사용자도 접근할 수 있는 OneDrive 위치에는 개인 원문을 저장하지 않습니다.');
                }
            }
        }
    }

    private function isPersonalOwnerNavigation(MicrosoftFileConnection $connection, array $item, array $permission): bool
    {
        // Personal Graph returns this owner-only URL even for a newly created
        // private item. Independently verified in OneDrive: one owner, no other
        // people, no sharing links, and no shared facet on the full driveItem.
        // Accept only that observed shape; missing scope alone proves nothing.
        $link = $permission['link'] ?? null;
        if (isset($item['shared']) || ($permission['roles'] ?? null) !== ['owner']
            || isset($permission['invitation'])
            || ! is_array($link) || array_keys($link) !== ['webUrl']
            || ! is_string($link['webUrl'])) {
            return false;
        }
        $url = parse_url($link['webUrl']);
        if (! is_array($url) || ($url['scheme'] ?? '') !== 'https' || ($url['host'] ?? '') !== '1drv.ms'
            || empty($url['path']) || isset($url['user']) || isset($url['pass']) || isset($url['fragment'])
            || (isset($url['port']) && $url['port'] !== 443)) {
            return false;
        }
        $identities = [];
        foreach (['grantedToIdentities', 'grantedToIdentitiesV2'] as $field) {
            if (isset($permission[$field])) {
                if (! is_array($permission[$field]) || ! array_is_list($permission[$field])) {
                    return false;
                }
                $identities = array_merge($identities, $permission[$field]);
            }
        }
        foreach (['grantedTo', 'grantedToV2'] as $field) {
            if (isset($permission[$field])) {
                $identities[] = $permission[$field];
            }
        }
        if ($identities === []) {
            return false;
        }
        foreach ($identities as $identity) {
            if (! is_array($identity) || ! in_array(array_keys($identity), [['user'], ['siteUser']], true)) {
                return false;
            }
            $user = $identity['user'] ?? $identity['siteUser'];
            if (! is_array($user)) {
                return false;
            }
            // Both representations can have IDs different from the profile ID.
            // Prefer the exact owner email; only user.id can be a fallback.
            $id = (string) ($identity['user']['id'] ?? '');
            $email = mb_strtolower((string) ($user['email'] ?? ''));
            if ($email !== '' ? $email !== mb_strtolower((string) $connection->email)
                : ($id === '' || $id !== $connection->provider_user_id)) {
                return false;
            }
        }

        return true;
    }

    private function current(MicrosoftFileConnection $connection, bool $lock = false): MicrosoftFileConnection
    {
        $this->assertConfigured();
        $fresh = $connection->exists ? MicrosoftFileConnection::query()
            ->when($lock, fn ($query) => $query->lockForUpdate())->find($connection->getKey()) : null;
        if ($fresh) {
            $fresh->setRelation('user', $fresh->user()->when($lock, fn ($query) => $query->lockForUpdate())->first());
        }
        if (! $fresh || $fresh->status !== 'active' || $fresh->user?->account_status !== 'active'
            || $fresh->client_id !== (string) config('services.microsoft_files.client_id')
            || blank($fresh->provider_user_id) || blank($fresh->drive_id) || blank($fresh->access_token)) {
            throw new RuntimeException('개인 OneDrive 연결과 계정 상태를 확인해 주세요.');
        }
        $this->assertScopes((string) $fresh->granted_scopes);

        return $fresh;
    }

    private function assertOwnItem(MicrosoftFileConnection $connection, array $item, bool $ownRoot = false): void
    {
        // A root has no parent. Only the fixed /drives/{our-id}/root response may
        // omit parentReference; an explicit foreign drive is never accepted.
        $unparentedRoot = $ownRoot && array_key_exists('root', $item) && array_key_exists('folder', $item)
            && ! isset($item['parentReference']['driveId']);
        if (empty($item['id']) || isset($item['remoteItem'])
            || (! $unparentedRoot && ($item['parentReference']['driveId'] ?? null) !== $connection->drive_id)) {
            throw new RuntimeException('연결된 개인 OneDrive 안의 폴더만 사용할 수 있습니다.');
        }
    }

    private function itemUrl(MicrosoftFileConnection $connection, string $id): string
    {
        return self::GRAPH.'/drives/'.rawurlencode($connection->drive_id).($id === 'root' ? '/root' : '/items/'.rawurlencode($id));
    }

    private function isPageUrl(string $url, string $base): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') === 'graph.microsoft.com'
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['fragment'])
            && (! isset($parts['port']) || $parts['port'] === 443)
            && ($parts['path'] ?? '') === parse_url($base, PHP_URL_PATH);
    }

    private function token(array $fields, string $defaultScopes): array
    {
        $this->assertConfigured();
        try {
            $response = Http::asForm()->acceptJson()->withoutRedirecting()->timeout(30)->post(self::AUTHORITY.'/token', $fields + [
                'client_id' => config('services.microsoft_files.client_id'),
                'client_secret' => config('services.microsoft_files.client_secret'),
            ]);
            $token = $response->successful() ? $response->json() : null;
            if (! is_array($token) || ! is_string($token['access_token'] ?? null) || $token['access_token'] === '') {
                throw new RuntimeException;
            }
            $token['scope'] = $token['scope'] ?? $defaultScopes;
            $this->assertScopes((string) $token['scope']);

            return $token;
        } catch (Throwable) {
            throw new RuntimeException('Microsoft 개인 파일 인증에 실패했습니다. 연결을 다시 시작해 주세요.');
        }
    }

    private function json(PendingRequest $request, string $url, ?array $query = null): array
    {
        try {
            // Passing an empty query array discards an opaque Graph pagination query.
            $request->withoutRedirecting();
            $response = ($query === null ? $request->get($url) : $request->get($url, $query))->throw()->json();
            if (! is_array($response)) {
                throw new RuntimeException;
            }

            return $response;
        } catch (Throwable) {
            throw new RuntimeException('OneDrive 정보를 확인하지 못했습니다. 연결과 폴더 권한을 확인해 주세요.');
        }
    }

    private function withToken(string $token): PendingRequest
    {
        return Http::withToken($token)->acceptJson()->timeout(60);
    }

    private function assertScopes(string $scopes): void
    {
        $granted = preg_split('/\s+/', trim($scopes)) ?: [];
        if (! in_array('Files.ReadWrite', $granted, true)) {
            throw new RuntimeException('개인 OneDrive 파일 읽기·쓰기 권한을 먼저 승인해 주세요.');
        }
    }

    private function assertVerifier(string $verifier): void
    {
        if (! preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier)) {
            throw new RuntimeException('OneDrive 연결 요청이 만료되었습니다. 다시 시작해 주세요.');
        }
    }

    private function assertConfigured(): void
    {
        if (! $this->configured()) {
            throw new RuntimeException('개인 OneDrive 연결 환경변수가 아직 설정되지 않았습니다.');
        }
    }
}
