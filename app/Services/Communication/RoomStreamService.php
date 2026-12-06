<?php

namespace App\Services\Communication;

use App\Models\CommunicationMessage;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationRoom;
use App\Models\PurchaseRequest;
use App\Models\User;
use App\Services\Procurement\PurchaseRequestService;
use App\Support\AccessPolicy;
use App\Support\JobAccess;
use App\Support\PurchaseAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * "내가 마지막으로 본 뒤로 새로 온 것" 만 돌려준다.
 *
 * 새로고침해야 새 글이 보이는 대화창은 대화창이 아니다. 그렇다고 방 전체를 몇 초마다
 * 다시 내려받으면 현장 통신망과 요금이 함께 죽는다 — 그래서 <b>마지막으로 받은
 * 메시지 번호 이후</b>만 준다.
 *
 * 유튜브 라이브 채팅도 웹소켓이 아니라 이 방식이다: 서버가 응답에 "다음엔 몇 초 뒤에
 * 물어봐" 를 함께 실어 보내고, 클라이언트는 그 간격을 따른다. 연결을 계속 붙들고
 * 있는 것보다 싸고, 어떤 환경에서도 동작한다.
 *
 * 폴링 간격을 <b>서버가 정하는</b> 이유가 여기 있다. 화면에 3초를 박아 두면 나중에
 * 요금이 문제가 됐을 때 앱을 새로 배포해야 바꿀 수 있다. 서버가 정하면 조용한 방은
 * 알아서 느려지고, 대화가 오가는 방만 빨라진다.
 *
 * 나중에 WebSocket(Reverb)으로 갈아탈 때 화면은 그대로 둔다 — 화면은 "새 메시지
 * 목록" 만 받을 뿐, 그것이 폴링으로 왔는지 소켓으로 왔는지 모른다.
 */
class RoomStreamService
{
    /** 대화가 방금 오간 방 — 빠르게 본다. */
    private const HOT_SECONDS = 8;

    /** 조용한 방 — 천천히 본다. 조용할수록 더 천천히. */
    private const WARM_SECONDS = 30;

    private const COLD_SECONDS = 30;

    private const IDLE_SECONDS = 60;

    /** 처음 열 때 보여줄 최근 대화 수. 위로 올리면 이만큼씩 더 불러온다. */
    private const FIRST_PAGE = 60;

    /** 알림을 눌러 특정 글로 들어올 때, 그 글 위로 함께 보여줄 앞 대화 수. */
    private const FOCUS_CONTEXT = 20;

    /**
     * 바뀐 글을 찾을 때 겹쳐 보는 초. 시각은 초 단위로 저장되므로, 같은 초 안에 생긴
     * 변화를 놓치지 않으려고 조금 겹친다(겹쳐 온 글은 화면이 제자리에서 다시 그릴 뿐이다).
     */
    private const CHANGE_OVERLAP_SECONDS = 2;

    public function __construct(private readonly CommunicationService $communication) {}

    /**
     * @param  int  $focusId  알림에서 눌러 들어온 글 — 처음 열 때 그 글 주변을 준다
     * @param  string|null  $changedSince  지난번 응답의 cursor — 그 뒤로 바뀐(고침·지움·반응) 글도 준다
     * @return array<string, mixed>
     */
    public function since(CommunicationRoom $room, User $user, int $afterId, int $focusId = 0, ?string $changedSince = null): array
    {
        // Capture before querying: changes committed while this response is built
        // must remain eligible for the next poll.
        $startedAt = now();
        $nextCursor = $startedAt->toIso8601String();
        // 이 사람이 지금 이 방을 보고 있다고 표시한다 — 상대가 화면 앞에 있는지 알 수 있게.
        $this->communication->touchPresence($user, $room);

        $base = $this->baseQuery($room);
        $hasOlder = false;

        if ($afterId <= 0 && $focusId > 0) {
            // 알림을 눌러 들어온 경우 — 가장 최근이 아니라 <b>그 글</b>이 보여야 한다.
            $before = (clone $base)->where('id', '<', $focusId)->orderByDesc('id')->limit(self::FOCUS_CONTEXT)->get();
            $from = (clone $base)->where('id', '>=', $focusId)->orderBy('id')->limit(100)->get();
            $messages = $before->merge($from)->sortBy('id')->values();
        } elseif ($afterId <= 0) {
            // 처음 여는 화면 — 방의 첫 글이 아니라 <b>가장 최근</b> 대화가 보여야 한다.
            // 오래된 것부터 100개를 주면 1년 전 대화를 보며 스크롤을 내려야 한다.
            $messages = (clone $base)->orderByDesc('id')->limit(self::FIRST_PAGE)->get()->sortBy('id')->values();
        } else {
            // 새 글뿐 아니라 <b>그사이 바뀐 글</b>(고침·지움·반응)도 내려보낸다 —
            // 안 그러면 지운 글이 남의 화면에는 그대로 남아 있는다.
            // One shared LIMIT used to let old edits starve new arrivals, then
            // advance the time cursor past edits that had never been returned.
            $new = (clone $base)->where('id', '>', $afterId)->orderBy('id')->limit(100)->get();
            [$changed, $nextCursor] = $this->changes($room, $afterId, $changedSince, $startedAt);
            $messages = $changed->merge($new)->sortBy('id')->values();
        }

        if ($afterId <= 0 && $messages->isNotEmpty()) {
            $hasOlder = CommunicationMessage::query()
                ->where('communication_room_id', $room->id)
                ->active()
                ->where('id', '<', (int) $messages->min('id'))
                ->exists();
        }

        // 받아 간 순간 읽은 것으로 친다 — 화면에 떠 있는데 안 읽음으로 남으면
        // 미읽음 숫자가 영원히 줄지 않는다.
        if ($messages->isNotEmpty() || $afterId <= 0) {
            $this->communication->markRoomRead($user, $room, (int) $messages->max('id'));
        }

        // 고쳐진 옛 글이 섞여 오므로 마지막 줄이 곧 최신 번호는 아니다 — 가장 큰 번호를 쓴다.
        $lastId = max($afterId, (int) $messages->max('id'));

        $presence = $this->communication->presence($room);

        // 사람 수를 셀 때 AI 는 빼고 센다 — "3명" 이 사람 셋을 뜻하지 않으면
        // 그 숫자를 보고 아무도 판단할 수 없다. AI 는 목록에만 보인다.
        $humans = array_values(array_filter($presence, fn (array $m): bool => ! ($m['bot'] ?? false)));

        return [
            'messages' => $this->rows($messages, $room, $user),
            'lastId' => $lastId,
            'unreadCount' => $this->communication->unreadCountInRoom($user, $room),
            'hasOlder' => $hasOlder,
            'cursor' => $nextCursor,
            'nextPollMs' => $this->nextPollMs($room, $messages->isNotEmpty()) * 1000,
            'membersCount' => count($humans),
            'onlineCount' => count(array_filter($humans, fn (array $m): bool => $m['online'])),
            'members' => $presence,
        ];
    }

    /**
     * 위로 올려 더 오래된 대화를 본다 — 처음 60개 밖의 과거.
     *
     * 이것이 없으면 두 달 전 지시는 "있었는데 못 찾는" 것이 된다. 읽음 표시나 접속
     * 표시는 건드리지 않는다 — 과거를 뒤지는 것은 새 글을 받는 일이 아니다.
     *
     * @return array{messages: list<array<string, mixed>>, hasOlder: bool}
     */
    /**
     * 스레드 한 줄기 — 원글과 그 아래 답글 전부.
     *
     * @return array{parent: array<string, mixed>|null, replies: list<array<string, mixed>>}
     */
    public function thread(CommunicationRoom $room, User $user, CommunicationMessage $parent): array
    {
        $messages = $this->baseQuery($room)
            ->where(fn ($q) => $q->whereKey($parent->id)->orWhere('parent_id', $parent->id))
            ->orderBy('id')
            ->get();

        $rows = collect($this->rows($messages, $room, $user));

        return [
            'parent' => $rows->firstWhere('id', (int) $parent->id),
            'replies' => $rows->where('id', '!=', (int) $parent->id)->values()->all(),
        ];
    }

    public function older(CommunicationRoom $room, User $user, int $beforeId): array
    {
        $messages = $this->baseQuery($room)
            ->where('id', '<', $beforeId)
            ->orderByDesc('id')
            ->limit(self::FIRST_PAGE)
            ->get()
            ->sortBy('id')
            ->values();

        $hasOlder = $messages->isNotEmpty() && CommunicationMessage::query()
            ->where('communication_room_id', $room->id)
            ->active()
            ->where('id', '<', (int) $messages->min('id'))
            ->exists();

        return [
            'messages' => $this->rows($messages, $room, $user),
            'hasOlder' => $hasOlder,
        ];
    }

    /**
     * 이 글이 보는 사람을 불렀는가. 내가 쓴 글의 "@모두" 는 나를 부른 것이 아니다.
     *
     * @param  array<int, array<string, mixed>>  $mentions
     */
    private function calls(?User $viewer, CommunicationMessage $message, array $mentions, bool $everyone): bool
    {
        if ($viewer === null || (int) $message->sender_user_id === (int) $viewer->id) {
            return false;
        }

        if ($everyone) {
            return true;
        }

        foreach ($mentions as $p) {
            if (isset($p['user_id']) && (int) $p['user_id'] === (int) $viewer->id) {
                return true;
            }
            if (isset($p['employee_id']) && $viewer->employee_id && (int) $p['employee_id'] === (int) $viewer->employee_id) {
                return true;
            }
        }

        return false;
    }

    /**
     * 여러 글을 한 번에 — 방 권한(고정할 수 있나)은 글마다 묻지 않고 한 번만 구한다.
     *
     * @param  Collection<int, CommunicationMessage>  $messages
     * @return list<array<string, mixed>>
     */
    private function rows($messages, CommunicationRoom $room, User $user): array
    {
        $canPostHere = $this->communication->canPost($user, $room);
        $ids = $messages->where('related_type', PurchaseRequest::class)->pluck('related_id')->all();
        $cards = $ids === [] ? [] : app(PurchaseRequestService::class)->roomCards($ids, $room, $user);
        $receipts = app(ChatReceiptStatus::class)->forMessages($messages, $room, $user);
        $records = app(ChatRecordPresentation::class)->forMessages($messages, $room);

        return $messages->map(fn (CommunicationMessage $m): array => array_replace($this->row($m, $room, $user, $canPostHere, $receipts), $records[$m->id] ?? [])
            + ['purchaseCard' => ! $m->isRemoved() && $m->related_type === PurchaseRequest::class ? ($cards[$m->related_id] ?? null) : null])->values()->all();
    }

    private function baseQuery(CommunicationRoom $room)
    {
        return CommunicationMessage::query()
            ->with(['senderEmployee', 'senderUser.employee', 'parent.files', 'parent.senderEmployee', 'parent.senderUser', 'files', 'room', 'reactions.employee:id,name', 'reactions.user:id,name'])
            // 원글 아래 "답글 N개" — 지운 답글은 세지 않는다.
            ->withCount(['replies as reply_count' => fn ($q) => $q->where('status', 'active')->whereNull('removed_at')
                ->when($room->type !== CommunicationRoom::TYPE_ASSISTANT, fn ($q) => $q->whereRaw("COALESCE(payload->>'bot', '') != ?", [ChatAssistant::BOT_MARKER]))])
            ->where('communication_room_id', $room->id)
            ->active();
    }

    private function parseCursor(?string $cursor): ?Carbon
    {
        if (blank($cursor)) {
            return null;
        }

        try {
            // 표의 시각은 앱 시간대로 저장된다 — 같은 시간대로 맞춰 비교한다.
            return Carbon::parse($cursor)->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Page a fixed change window independently of new-message IDs. Clients already
     * round-trip cursor strings unchanged, including tabs open before deployment.
     * The overlap is applied once per window, not on each continuation page.
     *
     * @return array{Collection<int, CommunicationMessage>, string}
     */
    private function changes(CommunicationRoom $room, int $afterId, ?string $cursor, Carbon $startedAt): array
    {
        $state = null;
        if (is_string($cursor) && strlen($cursor) <= 1024 && str_starts_with($cursor, 'v1:')) {
            $decoded = json_decode(base64_decode(substr($cursor, 3), true) ?: '', true);
            if (is_array($decoded) && is_string($decoded['since'] ?? null) && is_string($decoded['until'] ?? null)
                && is_int($decoded['after'] ?? null) && is_int($decoded['max'] ?? null)
                && is_bool($decoded['legacy'] ?? null)) {
                $since = $this->parseCursor($decoded['since']);
                $until = $this->parseCursor($decoded['until']);
                if ($since && $until && $since->lte($until) && $until->lte($startedAt)
                    && $decoded['after'] >= 0 && $decoded['after'] <= $decoded['max'] && $decoded['max'] <= $afterId) {
                    $state = $decoded;
                }
            }
        }

        if ($state === null) {
            $parsed = is_string($cursor) && strlen($cursor) <= 100 ? $this->parseCursor($cursor) : null;
            if ($parsed?->gt($startedAt)) {
                $parsed = null;
            }
            $state = [
                'since' => ($parsed?->subSeconds(self::CHANGE_OVERLAP_SECONDS) ?? $startedAt->copy()->subMinutes(2))->toIso8601String(),
                'until' => $startedAt->toIso8601String(),
                'after' => 0,
                'max' => $afterId,
                'legacy' => $parsed === null,
            ];
        }

        $since = $this->parseCursor($state['since']);
        $until = $this->parseCursor($state['until']);
        $messages = $this->baseQuery($room)
            ->where('id', '>', $state['after'])->where('id', '<=', $state['max'])
            ->where('updated_at', '<=', $until)
            ->when($state['legacy'],
                fn ($q) => $q->where(fn ($q) => $q->where('edited_at', '>=', $since)->orWhere('removed_at', '>=', $since)),
                fn ($q) => $q->where('updated_at', '>=', $since))
            ->orderBy('id')->limit(101)->get();

        $hasMore = $messages->count() > 100;
        $messages = $messages->take(100)->values();
        if ($hasMore) {
            $state['after'] = (int) $messages->last()->id;

            return [$messages, 'v1:'.base64_encode(json_encode($state, JSON_THROW_ON_ERROR))];
        }

        return [$messages, $state['until']];
    }

    /**
     * 다음에 언제 다시 물어볼지. 방금 대화가 오갔으면 빠르게, 조용하면 천천히.
     * 앱이 잠들 수 있는 배포(scale to zero)에서는 이 간격이 곧 요금이다.
     */
    private function nextPollMs(CommunicationRoom $room, bool $gotSomething): int
    {
        if ($gotSomething) {
            return self::HOT_SECONDS;
        }

        $lastAt = $room->last_message_at ?? $room->updated_at;
        $quietMinutes = $lastAt ? $lastAt->diffInMinutes(now()) : 999;

        return match (true) {
            $quietMinutes < 3 => self::HOT_SECONDS,
            $quietMinutes < 20 => self::WARM_SECONDS,
            $quietMinutes < 120 => self::COLD_SECONDS,
            default => self::IDLE_SECONDS,
        };
    }

    /**
     * 화면이 그대로 그릴 수 있는 모양으로. 여기서 정한 모양이 나중에 소켓으로
     * 바뀌어도 그대로 쓰이도록, 전송 방식과 무관한 순수한 내용만 담는다.
     *
     * @return array<string, mixed>
     */
    private function row(CommunicationMessage $message, CommunicationRoom $room, ?User $viewer = null, ?bool $canPostHere = null, array $receipts = []): array
    {
        $withdrawn = $message->hasWithdrawnSource();
        $removed = $message->isRemoved() || $withdrawn;
        $mentions = $removed ? [] : (array) ($message->payload['mentions'] ?? []);
        $everyone = ! $removed && (bool) ($message->payload['mention_everyone'] ?? false);

        return [
            'id' => (int) $message->id,
            'parentId' => $message->parent_id ? (int) $message->parent_id : null,
            'kind' => (string) $message->kind,
            'assistantAnswer' => ($message->payload['bot'] ?? null) === ChatAssistant::BOT_MARKER,
            'title' => $removed ? null : $message->title,
            'body' => $message->visibleBody(),
            'sourceWithdrawn' => $withdrawn,
            'parentContext' => $message->parent_id ? [
                'removed' => ! $message->parent || $message->parent->isRemoved(),
                'sender' => $message->parent?->senderEmployee?->name ?? $message->parent?->senderUser?->name,
                'body' => $message->parent?->visibleBody(),
                'fileNames' => $message->parent && ! $message->parent->isRemoved() ? $message->parent->files->pluck('original_name')->all() : [],
            ] : null,
            'sources' => $removed ? [] : $this->assistantSources($message),
            'priority' => (string) $message->priority,
            'sender' => $message->senderEmployee?->name
                ?? $message->senderUser?->employee?->name
                ?? $message->senderUser?->name
                ?? ($message->kind === CommunicationMessage::KIND_SYSTEM ? '🤖 AI' : 'SMART ERP'),
            // 내 말풍선은 오른쪽 노란색, 남의 것은 왼쪽 흰색 — 카카오톡과 같은 규칙.
            'mine' => $viewer !== null && (int) $message->sender_user_id === (int) $viewer->id,
            'sentAt' => $message->sent_at?->format('H:i'),
            'sentOn' => $message->sent_at?->toDateString(),
            'edited' => $message->edited_at !== null && ! $removed,
            'removed' => $removed,
            'senderRole' => $message->sender_user_id ? JobAccess::label($message->senderUser) : null,
            'canPurchase' => ! $removed && $message->kind === CommunicationMessage::KIND_MESSAGE && $canPostHere && PurchaseAccess::canRequest($viewer)
                && in_array($room->type, ['topic', 'group', 'site_chat', 'site_ops', 'company', 'team'], true),
            'canEdit' => $this->communication->canEdit($viewer, $message),
            'canRemove' => $this->communication->canRemove($viewer, $message),
            // 부른 이름 — 화면이 "@이름" 을 강조한다. 나를 부른 글은 말풍선째 눈에 띄게.
            'mentions' => array_values(array_filter(array_map(fn ($p): string => (string) ($p['name'] ?? ''), $mentions))),
            'mentionEveryone' => $everyone,
            'mentionsMe' => $this->calls($viewer, $message, $mentions, $everyone),
            // ✅ 확인 · 👍 … — 누가 눌렀는지까지. 지운 글에는 반응도 감춘다.
            'reactions' => $removed ? [] : $this->communication->reactionSummary($message, $viewer),
            // 스레드: 답글은 원글 아래로 접힌다. "방에도 보내기" 를 고른 답글만 방에도 보인다.
            'replyCount' => (int) ($message->reply_count ?? 0),
            'broadcast' => (bool) ($message->payload['broadcast'] ?? false),
            'pinned' => (bool) $message->is_pinned && ! $removed,
            'pinnedBy' => $message->payload['pinned_by']['name'] ?? null,
            'canPin' => $this->communication->canPin($viewer, $message, $canPostHere),
            'files' => $removed ? [] : $message->files->map(fn (CommunicationMessageFile $f): array => [
                'id' => (int) $f->id,
                'name' => (string) $f->original_name,
                'size' => $f->humanSize(),
                'isImage' => $f->isImage(),
                'receipt' => $receipts[$f->id] ?? null,
                'analysisNotice' => $f->processing_status === 'unsupported' ? __('원본 보관됨 · AI 미지원 형식: JPEG·PNG·PDF로 다시 올려 주세요.') : null,
                'archiveStatus' => $f->cloud_archive['status'] ?? ($f->chat_drive_destination_id ? 'queued' : null),
                'archiveClassification' => isset($f->cloud_archive['classification']['segments'])
                    ? __('AI 분류').' · '.implode(' / ', $f->cloud_archive['classification']['segments']).' · '.__('원본 폴더 유지') : null,
                'retryUrl' => (($f->cloud_archive['status'] ?? null) === 'failed' || ($f->processing_status === 'failed' && ! $f->intelligent_document_id))
                    && ((int) $message->sender_user_id === (int) $viewer->id || AccessPolicy::canManageSystem($viewer))
                    ? route('communication.file.retry', ['room' => $room, 'file' => $f], false) : null,
                'url' => ($f->disk && $f->path)
                    ? route('communication.file', ['room' => $room, 'file' => $f], false)
                    : null,
            ])->all(),
        ];
    }

    private function assistantSources(CommunicationMessage $message): array
    {
        if (($message->payload['bot'] ?? null) !== ChatAssistant::BOT_MARKER
            || ($message->payload['assistant_provider'] ?? null) !== 'openai') {
            return [];
        }

        return collect($message->payload['sources'] ?? [])->filter(fn ($source): bool => is_array($source)
            && is_string($source['id'] ?? null)
            && preg_match('/^(doc|file|message|erp):[1-9][0-9]*$/', $source['id'])
            && is_string($source['title'] ?? null))->take(30)->map(function (array $source): array {
                $url = $source['url'] ?? null;
                $safe = is_string($url) && preg_match('~^/(?:document-hub/documents/[1-9][0-9]*/preview|attendance-app/messages/[1-9][0-9]*(?:/files/[1-9][0-9]*|\?focus=[1-9][0-9]*)?)$~', $url);

                return ['id' => $source['id'], 'title' => mb_substr($source['title'], 0, 240),
                    'url' => $safe && ($source['can_open'] ?? false) ? $url : null];
            })->values()->all();
    }
}
