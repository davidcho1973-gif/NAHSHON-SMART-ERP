<?php

namespace App\Services\Slack;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/** Read-only access to one explicitly configured human DM; never discovers conversations. */
class SlackOriginalClient
{
    public const MAX_FILE_BYTES = 50 * 1024 * 1024;

    private const API = 'https://slack.com/api/';

    private const HISTORY_FAILURE = '지정한 Slack 대화의 시간 구간을 완전히 확인하지 못했습니다. 범위·연결·페이지 상태를 확인한 뒤 다시 시도해 주세요.';

    private array $allowedFileIds = [];

    public function configured(): bool
    {
        if (config('slack-intake.enabled') !== true || (int) config('slack-intake.owner_user_id') < 1) {
            return false;
        }
        foreach (['team_id', 'user_id', 'peer_user_id', 'channel_id'] as $key) {
            if (! is_string(config('slack-intake.'.$key))
                || ! preg_match('/^[A-Z][A-Z0-9]{2,63}$/D', config('slack-intake.'.$key))) {
                return false;
            }
        }
        $token = config('slack-intake.user_token');

        return is_string($token) && strlen($token) >= 10 && strlen($token) <= 8192
            && ! preg_match('/[\x00-\x20\x7f]/', $token)
            && config('slack-intake.user_id') !== config('slack-intake.peer_user_id');
    }

    /** @return list<array<string,mixed>> */
    public function thread(string $channel, string $anchor): array
    {
        // A failed new request must not retain authorization from a previous thread.
        $this->allowedFileIds = [];
        $this->assertConfigured();
        if ($channel !== config('slack-intake.channel_id') || ! $this->timestamp($anchor)) {
            throw new RuntimeException('허용된 Slack 대화와 원문 시각을 확인해 주세요.');
        }
        $this->assertIdentity($channel);

        $messages = [];
        $seen = [];
        $cursor = null;
        $cursors = [];
        $rootFound = false;
        do {
            if (count($cursors) >= 10) {
                throw new RuntimeException('Slack 대화의 페이지 한도를 넘었습니다. 전체 보관으로 처리하지 않았습니다.');
            }
            $query = ['channel' => $channel, 'ts' => $anchor, 'limit' => 100];
            if ($cursor !== null) {
                $query['cursor'] = $cursor;
            }
            $page = $this->api('conversations.replies', $query);
            if (! empty($page['is_limited'])) {
                throw new RuntimeException('Slack에서 제한된 원문만 반환해 전체 보관으로 처리하지 않았습니다.');
            }
            if (! isset($page['messages']) || ! is_array($page['messages']) || ! array_is_list($page['messages'])) {
                throw new RuntimeException('Slack 원문 목록을 확인하지 못했습니다.');
            }
            foreach ($page['messages'] as $message) {
                $ts = is_array($message) ? ($message['ts'] ?? null) : null;
                if (! is_array($message) || ($message['type'] ?? null) !== 'message' || ! $this->timestamp($ts)
                    || ($ts !== $anchor && ($message['thread_ts'] ?? null) !== $anchor)
                    || (isset($message['channel']) && $message['channel'] !== $channel)
                    || (isset($message['thread_ts']) && $message['thread_ts'] !== $anchor)) {
                    throw new RuntimeException('요청한 Slack 원문과 답글의 연결을 확인하지 못했습니다.');
                }
                if (isset($seen[$ts])) {
                    // Pagination may repeat an identical boundary; conflicting versions need a fresh run.
                    if ($seen[$ts] !== $message) {
                        throw new RuntimeException('읽는 동안 Slack 원문이 변경됐습니다. 다시 시도해 주세요.');
                    }

                    continue;
                }
                $rootFound = $rootFound || $ts === $anchor;
                $seen[$ts] = $message;
                $messages[] = $message;
                if (count($messages) > 100) {
                    throw new RuntimeException('한 번에 100개 메시지까지 보관할 수 있습니다. 전체 보관으로 처리하지 않았습니다.');
                }
            }
            $next = $page['response_metadata']['next_cursor'] ?? '';
            if (! is_string($next) || strlen($next) > 2048 || preg_match('/[\x00-\x1f\x7f]/', $next)) {
                throw new RuntimeException('Slack 페이지 정보를 확인하지 못했습니다.');
            }
            if ($next === '') {
                if (! empty($page['has_more'])) {
                    throw new RuntimeException('Slack의 다음 원문 페이지를 확인하지 못했습니다.');
                }
                $cursor = null;
            } else {
                if (isset($cursors[$next])) {
                    throw new RuntimeException('Slack 원문 페이지가 반복되어 보관을 중단했습니다.');
                }
                $cursors[$next] = true;
                $cursor = $next;
            }
        } while ($cursor !== null);
        if (! $rootFound) {
            throw new RuntimeException('요청한 Slack 원문이 없어 전체 보관으로 처리하지 않았습니다.');
        }
        $replyCount = $seen[$anchor]['reply_count'] ?? null;
        if ($replyCount !== null && (! is_int($replyCount) || $replyCount < 0 || count($messages) - 1 < $replyCount)) {
            throw new RuntimeException('Slack 원문에 표시된 답글을 모두 받지 못했습니다. 다시 시도해 주세요.');
        }

        $allowed = [];
        foreach ($messages as $message) {
            if (isset($message['files']) && (! is_array($message['files']) || ! array_is_list($message['files']))) {
                throw new RuntimeException('Slack 첨부 목록을 확인하지 못했습니다.');
            }
            foreach ($message['files'] ?? [] as $file) {
                if (! is_array($file) || ! $this->fileId($file['id'] ?? null)) {
                    throw new RuntimeException('Slack 첨부 식별자를 확인하지 못했습니다.');
                }
                $allowed[$file['id']] = true;
            }
        }
        $this->allowedFileIds = $allowed;

        return $messages;
    }

    /** Discover roots in one complete bounded window; never grants file access or saves a cursor. */
    public function historyWindow(string $channel, string $oldest, string $latest): array
    {
        $enteredAtMicros = (int) now()->format('Uu');
        $this->allowedFileIds = [];
        $this->assertConfigured();
        if ($channel !== config('slack-intake.channel_id') || ! $this->timestamp($oldest) || ! $this->timestamp($latest)) {
            throw new RuntimeException(self::HISTORY_FAILURE);
        }
        $oldestMicros = (int) str_replace('.', '', $oldest);
        $latestMicros = (int) str_replace('.', '', $latest);
        if ($oldestMicros >= $latestMicros || $latestMicros - $oldestMicros > 7 * 86400 * 1000000
            || $latestMicros > $enteredAtMicros) {
            throw new RuntimeException(self::HISTORY_FAILURE);
        }
        $this->assertIdentity($channel);

        $seen = [];
        $cursors = [];
        $pageFingerprints = [];
        $cursor = null;
        $lastTs = null;
        $pageNumber = 0;
        do {
            if (++$pageNumber > 10) {
                throw new RuntimeException(self::HISTORY_FAILURE);
            }
            $query = ['channel' => $channel, 'oldest' => $oldest, 'latest' => $latest, 'inclusive' => 'true', 'limit' => 100];
            if ($cursor !== null) {
                $query['cursor'] = $cursor;
            }
            $page = $this->api('conversations.history', $query);
            if ((array_key_exists('is_limited', $page) && $page['is_limited'] !== false)
                || (array_key_exists('has_more', $page) && ! is_bool($page['has_more']))
                || ! isset($page['messages']) || ! is_array($page['messages']) || ! array_is_list($page['messages'])
                || (array_key_exists('response_metadata', $page) && (! is_array($page['response_metadata'])
                    || ($page['response_metadata'] !== [] && array_is_list($page['response_metadata']))))) {
                throw new RuntimeException(self::HISTORY_FAILURE);
            }
            $fingerprint = $this->historyFingerprint($page['messages']);
            if ($page['messages'] !== [] && isset($pageFingerprints[$fingerprint])) {
                throw new RuntimeException(self::HISTORY_FAILURE);
            }
            $pageFingerprints[$fingerprint] = true;
            foreach ($page['messages'] as $index => $message) {
                $ts = is_array($message) ? ($message['ts'] ?? null) : null;
                if (! is_array($message) || ($message['type'] ?? null) !== 'message' || ! $this->timestamp($ts)
                    || strcmp($ts, $oldest) < 0 || strcmp($ts, $latest) > 0
                    || (array_key_exists('channel', $message) && $message['channel'] !== $channel)
                    || (array_key_exists('thread_ts', $message) && $message['thread_ts'] !== $ts)
                    || ! in_array($message['user'] ?? null, [config('slack-intake.user_id'), config('slack-intake.peer_user_id')], true)
                    || array_key_exists('bot_id', $message) || array_key_exists('bot_profile', $message)
                    || ($message['subtype'] ?? null) === 'bot_message'
                    || ($lastTs !== null && strcmp($ts, $lastTs) > 0)) {
                    throw new RuntimeException(self::HISTORY_FAILURE);
                }
                $messageFingerprint = $this->historyFingerprint($message);
                if (isset($seen[$ts])) {
                    if ($index !== 0 || $pageNumber === 1 || $lastTs !== $ts || $seen[$ts] !== $messageFingerprint) {
                        throw new RuntimeException(self::HISTORY_FAILURE);
                    }
                } else {
                    $seen[$ts] = $messageFingerprint;
                    if (count($seen) > 100) {
                        throw new RuntimeException(self::HISTORY_FAILURE);
                    }
                }
                $lastTs = $ts;
            }
            $metadata = $page['response_metadata'] ?? [];
            $next = array_key_exists('next_cursor', $metadata) ? $metadata['next_cursor'] : '';
            if (! is_string($next) || strlen($next) > 2048 || preg_match('/[\x00-\x20\x7f]/', $next)) {
                throw new RuntimeException(self::HISTORY_FAILURE);
            }
            if ($next === '') {
                if (($page['has_more'] ?? false)
                    || (($page['has_more'] ?? null) !== false && ! array_key_exists('next_cursor', $metadata))) {
                    throw new RuntimeException(self::HISTORY_FAILURE);
                }
                $cursor = null;
            } else {
                if (isset($cursors[$next])) {
                    throw new RuntimeException(self::HISTORY_FAILURE);
                }
                $cursors[$next] = true;
                $cursor = $next;
            }
        } while ($cursor !== null);

        $anchors = array_keys($seen);
        sort($anchors, SORT_STRING);

        return ['oldest' => $oldest, 'latest' => $latest, 'complete' => true,
            'message_count' => count($anchors), 'anchors' => $anchors];
    }

    private function historyFingerprint(array $value): string
    {
        try {
            return hash('sha256', json_encode(self::normalizeHistory($value), JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            throw new RuntimeException(self::HISTORY_FAILURE);
        }
    }

    private static function normalizeHistory(array $values): array
    {
        // A self-capturing bound closure would retain this client until cyclic GC.
        if (! array_is_list($values)) {
            ksort($values, SORT_STRING);
        }
        foreach ($values as $key => $item) {
            if (is_array($item)) {
                $values[$key] = self::normalizeHistory($item);
            }
        }

        return $values;
    }

    private function assertIdentity(string $channel): void
    {
        $identity = $this->api('auth.test');
        if (($identity['team_id'] ?? null) !== config('slack-intake.team_id')
            || ($identity['user_id'] ?? null) !== config('slack-intake.user_id')
            || ! empty($identity['bot_id'])) {
            throw new RuntimeException('지정된 본인의 Slack 사용자 연결이 아닙니다.');
        }
        $conversation = $this->api('conversations.info', ['channel' => $channel, 'include_num_members' => 'true'])['channel'] ?? null;
        if (! is_array($conversation) || ($conversation['id'] ?? null) !== $channel
            || ($conversation['is_im'] ?? null) !== true || ! empty($conversation['is_mpim'])
            || ($conversation['user'] ?? null) !== config('slack-intake.peer_user_id')
            || (isset($conversation['num_members']) && $conversation['num_members'] !== 2)) {
            throw new RuntimeException('지정된 상대와의 일대일 Slack 대화만 보관할 수 있습니다.');
        }
    }

    /** Only file IDs in this instance's successfully validated thread may be read. */
    public function file(array $reference): array
    {
        $this->assertConfigured();
        $id = $reference['id'] ?? null;
        if (! $this->fileId($id) || ! isset($this->allowedFileIds[$id])) {
            throw new RuntimeException('검증한 Slack 원문에 포함된 첨부만 받을 수 있습니다.');
        }
        $file = $this->api('files.info', ['file' => $id])['file'] ?? null;
        if (! is_array($file) || ($file['id'] ?? null) !== $id
            || ! in_array($file['mode'] ?? null, ['hosted', 'snippet'], true) || ! empty($file['is_external'])) {
            throw new RuntimeException('Slack 외부 링크 또는 다운로드할 수 없는 첨부입니다. 원본 보관이 완료되지 않았습니다.');
        }
        $size = $file['size'] ?? null;
        if (! is_int($size) || $size < 0 || $size > self::MAX_FILE_BYTES) {
            throw new RuntimeException('Slack 첨부 크기를 확인해 주세요. 파일당 50MB까지 보관합니다.');
        }
        $url = $file['url_private_download'] ?? $file['url_private'] ?? null;
        $parts = is_string($url) && ! preg_match('/[\x00-\x20\x7f\\\\]/', $url) ? parse_url($url) : false;
        // Remote file url_private may be an arbitrary external_url. Never forward a token there.
        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https'
            || ! in_array($parts['host'] ?? null, ['files.slack.com', 'files-origin.slack.com'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443)
            || ! str_starts_with($parts['path'] ?? '', '/files-pri/')) {
            throw new RuntimeException('Slack 첨부의 비공개 다운로드 주소를 확인하지 못했습니다.');
        }
        if (! preg_match('~^/files-pri/[A-Z][A-Z0-9]{2,63}-(F[A-Z0-9]{2,63})/~D', $parts['path'], $match)
            || $match[1] !== $id) {
            throw new RuntimeException('Slack 다운로드 주소의 파일 식별자가 원문 첨부와 다릅니다.');
        }
        foreach (explode('/', $parts['path']) as $segment) {
            $decoded = rawurldecode($segment);
            if (in_array($decoded, ['.', '..'], true) || preg_match('/[\x00-\x1f\x7f\/\\\\]/', $decoded)
                || preg_match('/%[0-9a-f]{2}/i', $decoded)) {
                throw new RuntimeException('Slack 첨부 다운로드 경로를 확인하지 못했습니다.');
            }
        }
        $bytes = $this->read($url, [], self::MAX_FILE_BYTES);
        if (strlen($bytes) !== $size) {
            throw new RuntimeException('Slack 첨부의 실제 크기가 원본 정보와 다릅니다.');
        }
        $name = is_string($file['name'] ?? null) ? $file['name'] : $id.'.bin';
        $name = basename(str_replace('\\', '/', $name));
        $name = mb_substr(preg_replace('/[\x00-\x1f\x7f]/u', '_', $name) ?: $id.'.bin', 0, 200);
        $mime = is_string($file['mimetype'] ?? null) ? $file['mimetype'] : 'application/octet-stream';
        if (strlen($mime) > 255 || preg_match('/[\x00-\x20\x7f]/', $mime)) {
            $mime = 'application/octet-stream';
        }

        return ['id' => $id, 'name' => $name, 'mime_type' => $mime, 'bytes' => $bytes];
    }

    private function api(string $method, array $query = []): array
    {
        $bytes = $this->read(self::API.$method, $query, 2 * 1024 * 1024, identityCheck: $method === 'auth.test');
        try {
            $payload = json_decode($bytes, true, 128, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new RuntimeException('Slack 응답 형식을 확인하지 못했습니다.');
        }
        if (! is_array($payload) || ($payload['ok'] ?? null) !== true) {
            throw new RuntimeException('Slack 읽기 요청이 거부되었습니다. 사용자 연결과 읽기 권한을 확인해 주세요.');
        }

        return $payload;
    }

    private function read(string $url, array $query, int $maxBytes, bool $identityCheck = false): string
    {
        $stream = null;
        try {
            $request = Http::withToken((string) config('slack-intake.user_token'))->acceptJson()
                ->withoutRedirecting()->connectTimeout(10)->timeout(60)->withOptions(['stream' => true]);
            // Slack documents auth.test as POST; it checks identity without changing Slack data.
            // An empty explicit GET query would discard Slack's own download query string.
            $response = $identityCheck ? $request->asForm()->post($url, [])
                : ($query === [] ? $request->get($url) : $request->get($url, $query));
            if ($response->status() === 429) {
                throw new RuntimeException('rate_limited');
            }
            if (! $response->successful()) {
                throw new RuntimeException('read_failed');
            }
            $length = (string) $response->header('Content-Length');
            if ($length !== '' && ctype_digit($length) && (float) $length > $maxBytes) {
                throw new RuntimeException('oversize');
            }
            $stream = $response->toPsrResponse()->getBody();
            $bytes = '';
            while (! $stream->eof()) {
                $chunk = $stream->read(min(1024 * 1024, $maxBytes + 1 - strlen($bytes)));
                if ($chunk === '' && ! $stream->eof()) {
                    throw new RuntimeException('incomplete');
                }
                $bytes .= $chunk;
                if (strlen($bytes) > $maxBytes) {
                    throw new RuntimeException('oversize');
                }
            }

            return $bytes;
        } catch (Throwable) {
            // No provider response, signed URL, token or previous exception enters logs/CLI output.
            throw new RuntimeException('Slack 원본을 읽지 못했습니다. 권한·요청 제한·파일 크기를 확인한 뒤 다시 시도해 주세요.');
        } finally {
            $stream?->close();
        }
    }

    private function timestamp(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9]{10}\.[0-9]{6}$/D', $value) === 1;
    }

    private function fileId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^F[A-Z0-9]{2,63}$/D', $value) === 1;
    }

    private function assertConfigured(): void
    {
        if (! $this->configured()) {
            throw new RuntimeException('Slack 원본 보관이 꺼져 있거나 전용 사용자 연결 설정이 없습니다.');
        }
    }
}
