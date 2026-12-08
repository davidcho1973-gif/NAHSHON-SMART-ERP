<?php

namespace App\Http\Controllers;

use App\Models\ChatDriveDestination;
use App\Models\CommunicationMessage;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationMessageReaction;
use App\Models\CommunicationNotification;
use App\Models\CommunicationRoom;
use App\Models\CommunicationRoomMember;
use App\Models\Employee;
use App\Services\Admin\CommunicationAdminService;
use App\Services\Communication\ChatAttachmentService;
use App\Services\Communication\CommunicationService;
use App\Services\Communication\MessageSearch;
use App\Services\Communication\RoomStreamService;
use App\Services\Procurement\PurchaseRequestService;
use App\Support\PurchaseAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CommunicationController extends Controller
{
    public function __construct(
        private readonly CommunicationService $communicationService,
        private readonly ChatAttachmentService $attachments,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $selectedSite = $request->integer('site_id')
            ? $this->communicationService->sitesForUser($user)->findOrFail($request->integer('site_id')) : null;
        $rooms = $this->communicationService->roomsForUser($user);
        if ($selectedSite) {
            $rooms = $rooms->where('site_id', $selectedSite->id)->values();
        }

        $roomLabels = [];
        foreach ($rooms as $room) {
            $roomLabels[$room->id] = $this->roomLabel($room, $user);
        }

        return view('communication.index', [
            'selectedSite' => $selectedSite,
            'user' => $user,
            'employee' => $user->employee,
            'rooms' => $rooms,
            'roomLabels' => $roomLabels,
            'unreadCounts' => $this->communicationService->unreadCountsForUser($user),
            // 방마다 "나를 부른 것" 수 · 알림 수준 — 조용히 해 둔 방은 흐리게, 부른 방은 @ 로.
            'personalUnread' => $this->communicationService->personalUnreadByRoom($user),
            'notifyLevels' => $this->communicationService->notifyLevelsForUser($user, $rooms),
            'activityUnread' => $this->communicationService->unreadNotificationCountForUser($user),
            'dmCandidates' => $user->employee_id
                ? $this->communicationService->directCandidatesForUser($user, $request->query('people'))
                : collect(),
            'peopleSearch' => (string) $request->query('people', ''),
            // 방을 만들 수 있는 사람에게만 [+] 를 보여준다 — 눌러도 막히는 버튼은 안 만든다.
            'canManageRooms' => app(CommunicationAdminService::class)->canManage($user),
            'siteOptions' => $this->communicationService->sitesForUser($user)->where('status', 'active')->orderBy('code')->get(['id', 'code', 'name']),
        ]);
    }

    /** Open (creating if needed) the 1:1 DM room with another employee. */
    public function startDirect(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->employee_id, 403);

        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
        ]);

        $target = Employee::query()
            ->where('employment_status', 'active')
            ->findOrFail((int) $data['employee_id']);

        abort_if((int) $target->id === (int) $user->employee_id, 422);
        abort_unless($this->communicationService->reachablePeopleQuery($user)->whereKey($target->id)->exists(), 403);

        $room = $this->communicationService->directRoomFor($user->employee, $target);

        return redirect()->route('communication.show', ['room' => $room]);
    }

    /** Poll authorized foreground events without marking them read. */
    public function foregroundNotifications(Request $request): JsonResponse
    {
        $data = $request->validate([
            'message' => ['nullable', 'integer', 'min:0'],
            'invite' => ['nullable', 'integer', 'min:0'],
        ]);

        return response()->json($this->communicationService->foregroundNotifications(
            $request->user(), isset($data['message']) ? (int) $data['message'] : null,
            isset($data['invite']) ? (int) $data['invite'] : null,
        ))->header('Cache-Control', 'no-store, private');
    }

    /** Mark the whole notification feed read. */
    public function readNotifications(Request $request): RedirectResponse
    {
        $this->communicationService->markNotificationsRead($request->user());

        return redirect()->route('communication.activity');
    }

    /**
     * 활동함 — 나를 부른 글 · 내 글에 달린 답글 · 공지를 한곳에.
     *
     * 방이 열 개가 되면 "누가 나를 찾았나" 를 방마다 들어가 확인할 수 없다.
     * 슬랙의 "활동" 탭과 같은 자리다.
     */
    public function activity(Request $request): View
    {
        $user = $request->user();
        $filter = (string) $request->query('type', 'all');
        $types = [
            'mention' => CommunicationNotification::TYPE_MENTION,
            'reply' => CommunicationNotification::TYPE_REPLY,
            'announcement' => CommunicationNotification::TYPE_ANNOUNCEMENT,
            'purchase' => 'purchase_request',
        ];

        return view('communication.activity', [
            'user' => $user,
            'employee' => $user->employee,
            'filter' => isset($types[$filter]) ? $filter : 'all',
            'items' => $this->communicationService->activityForUser($user, $types[$filter] ?? null),
            'unread' => $this->communicationService->unreadNotificationCountForUser($user),
        ]);
    }

    /** 활동함의 한 줄을 눌렀다 — 읽음으로 두고 그 글이 보이는 자리로 데려간다. */
    public function openActivity(Request $request, CommunicationNotification $notification): RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->communicationService->ownsNotification($user, $notification), 404);

        $this->communicationService->markNotificationRead($notification);

        if ($notification->type === 'purchase_request'
            && preg_match('~^/attendance-app/purchase-requests\?request=([0-9]+)$~', (string) $notification->action_url, $purchaseMatch)) {
            app(PurchaseRequestService::class)->visible((int) $purchaseMatch[1], $user);

            return redirect($notification->action_url);
        }
        if ($notification->type === 'purchase_request'
            && preg_match('~^/\?view=purchase-requests&request=([0-9]+)$~', (string) $notification->action_url, $purchaseMatch)) {
            PurchaseAccess::assertBuyer($user);
            app(PurchaseRequestService::class)->visible((int) $purchaseMatch[1], $user);

            return redirect($notification->action_url);
        }

        $room = $notification->room;
        if (! $room || ! $this->communicationService->canAccessRoom($user, $room)) {
            return redirect()->route('communication.activity')->with('error', __('이제 볼 수 없는 방입니다.'));
        }

        $params = ['room' => $room];
        if ($notification->communication_message_id) {
            $params['focus'] = $notification->communication_message_id;
        }

        return redirect()->route('communication.show', $params);
    }

    /**
     * 대화 검색 — 볼 수 있는 방의 글만. 방 하나 안에서만 찾을 수도 있다.
     * 권한 규칙은 MessageSearch 가 방 목록과 같은 한 벌을 쓴다.
     */
    public function search(Request $request, MessageSearch $search): View
    {
        $user = $request->user();
        $selectedSite = $request->integer('site_id')
            ? $this->communicationService->sitesForUser($user)->findOrFail($request->integer('site_id')) : null;
        $query = trim((string) $request->query('q', ''));

        $room = null;
        if ($request->filled('room')) {
            $room = CommunicationRoom::query()->find((int) $request->query('room'));
            abort_unless($room && $this->communicationService->canAccessRoom($user, $room), 404);
        }

        return view('communication.search', [
            'selectedSite' => $selectedSite,
            'user' => $user,
            'query' => $query,
            'terms' => $search->terms($query),
            'room' => $room,
            'roomLabel' => $room ? $this->roomLabel($room, $user) : null,
            'results' => $query !== '' ? $search->search($user, $query, $room, $selectedSite?->id) : [],
        ]);
    }

    /** ✅ 확인 · 👍 … 반응을 누르거나 거둔다. 응답은 그 글의 반응 요약. */
    public function react(Request $request, CommunicationRoom $room, CommunicationMessage $message): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->communicationService->canAccessRoom($user, $room), 403);
        abort_unless((int) $message->communication_room_id === (int) $room->id, 404);

        $data = $request->validate([
            'emoji' => ['required', 'string', 'in:'.implode(',', CommunicationMessageReaction::ALLOWED)],
        ]);

        if (! $this->communicationService->toggleReaction($user, $message, $data['emoji'])) {
            return response()->json(['success' => false, 'error' => __('지운 글에는 반응할 수 없습니다.')], 422);
        }

        return response()->json([
            'success' => true,
            'reactions' => $this->communicationService->reactionSummary($message->fresh(), $user),
        ]);
    }

    /** 글을 방 위에 꽂거나 뺀다. */
    public function pin(Request $request, CommunicationRoom $room, CommunicationMessage $message): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->communicationService->canAccessRoom($user, $room), 403);
        abort_unless((int) $message->communication_room_id === (int) $room->id, 404);
        abort_unless($this->communicationService->canPin($user, $message), 403);

        return response()->json(['success' => true, 'pinned' => $this->communicationService->togglePin($user, $message)]);
    }

    /** 방에 꽂아 둔 글 목록. */
    public function pins(Request $request, CommunicationRoom $room): JsonResponse
    {
        abort_unless($this->communicationService->canAccessRoom($request->user(), $room), 403);

        return response()->json(['pins' => $this->communicationService->pinsFor($room)]);
    }

    /** 이 방에서 언제 내 폰을 울릴지 — 모든 글 / 부를 때만 / 끄기. */
    public function notifyLevel(Request $request, CommunicationRoom $room): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->communicationService->canAccessRoom($user, $room), 403);

        $data = $request->validate([
            'level' => ['required', 'string', 'in:'.implode(',', CommunicationRoom::NOTIFY_LEVELS)],
        ]);

        if (! $this->communicationService->setNotifyLevel($user, $room, $data['level'])) {
            return response()->json(['success' => false, 'error' => __('이 계정은 방 알림을 바꿀 수 없습니다.')], 422);
        }

        return response()->json(['success' => true, 'level' => $data['level']]);
    }

    private function roomLabel(CommunicationRoom $room, $user): string
    {
        if ($room->type === CommunicationRoom::TYPE_DIRECT) {
            return $this->communicationService->directCounterpart($room, $user)?->name ?? '1:1 메시지';
        }

        return $room->name;
    }

    public function show(Request $request, CommunicationRoom $room): View|RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->communicationService->canAccessRoom($user, $room), 403);
        // Old AI-room links remain valid, but the canonical interface is the unified workspace.
        if ($room->type === CommunicationRoom::TYPE_ASSISTANT && ! $request->routeIs('communication.assistant', 'communication.assistant.site')) {
            return redirect()->route($room->site_id ? 'communication.assistant.site' : 'communication.assistant',
                array_filter(['site' => $room->site_id, 'focus' => max(0, $request->integer('focus'))], fn ($value) => $value !== null));
        }
        $this->communicationService->restoreRoomForUser($user, $room);

        // 대화 목록은 여기서 싣지 않는다 — 화면은 처음부터 stream 한 통로로만 그린다
        // (서버 렌더와 실시간 렌더를 두 벌 두면 언젠가 둘이 달라진다).
        $room->load(['site', 'team']);
        // 옆 목록은 시작 화면 목록과 같은 한 벌이다. 예전엔 들어온 방의 현장으로 몰래 걸러,
        // 방 하나 들어갔다 나오면 회사 공통방·다른 현장 방이 "사라진" 것처럼 보였다.
        // 현장 거르기는 사람이 고른 경우(시작 화면 ?site_id=)에만 한다.
        $rooms = $this->communicationService->roomsForUser($user);
        $roomLabels = $rooms->mapWithKeys(fn (CommunicationRoom $item): array => [$item->id => $this->roomLabel($item, $user)])->all();

        return view('communication.show', [
            'user' => $user,
            'selectedSite' => $room->site,
            'employee' => $user->employee,
            'room' => $room,
            'rooms' => $rooms,
            'roomLabels' => $roomLabels,
            'unreadCounts' => $this->communicationService->unreadCountsForUser($user),
            'roomLabel' => $room->type === CommunicationRoom::TYPE_ASSISTANT ? __('통합 물어보기') : $this->roomLabel($room, $user),
            'membersCount' => $room->activeMembers()->count(),
            'canPostTopLevel' => $this->communicationService->canPost($user, $room),
            'canManageRoom' => $this->communicationService->canManageRoom($user, $room),
            'notifyLevel' => $this->communicationService->notifyLevelFor($user, $room),
            'canCallEveryone' => $this->communicationService->canCallEveryone($user),
            'canPostUrgent' => $this->communicationService->canPostUrgent($user),
            // 주제방·그룹방에 들어와 있으면 초대도 하고 나갈 수도 있다(같은 조건).
            'canInvite' => $insideSelfServe = $this->communicationService->canInvite($user, $room),
            'canLeave' => $insideSelfServe,
            'canEditAbout' => $this->communicationService->canEditAbout($user, $room),
            // 활동함에서 눌러 들어온 글 — 처음 그릴 때 그 글 주변을 보여 준다.
            'focusId' => max(0, (int) $request->integer('focus')),
            // Reuse authenticated transport with a separate, uncluttered AI presentation.
            'isUnifiedAi' => $room->type === CommunicationRoom::TYPE_ASSISTANT,
            'driveFolderName' => ChatAttachmentService::shouldFileToHub($room)
                ? ChatDriveDestination::where('company_id', $room->company_id)->where('enabled', true)->latest('id')->value('folder_name') : null,
        ]);
    }

    /**
     * 마지막으로 본 뒤로 새로 온 메시지만 — 새로고침 없이 대화가 흐르게.
     *
     * 응답에 "다음엔 몇 밀리초 뒤에 물어봐"(nextPollMs)를 함께 실어 보낸다. 화면에
     * 간격을 박아 두면 나중에 요금이 문제가 됐을 때 앱을 새로 배포해야 바꿀 수 있다.
     */
    public function stream(Request $request, CommunicationRoom $room): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->communicationService->canAccessRoom($user, $room), 403);

        $stream = app(RoomStreamService::class);

        // 위로 올려 과거를 불러오는 요청 — 새 글 받기와는 다른 일이다.
        if ($request->integer('before') > 0) {
            return response()->json($stream->older($room, $user, (int) $request->integer('before')));
        }

        return response()->json($stream->since(
            $room,
            $user,
            (int) $request->integer('after'),
            (int) $request->integer('focus'),
            $request->query('changed') !== null ? (string) $request->query('changed') : null,
        ));
    }

    public function store(Request $request, CommunicationRoom $room): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless($this->communicationService->canAccessRoom($user, $room), 403);

        // 사진 한 장만 보내는 것도 메시지다 — 글이 없어도 첨부가 있으면 받는다.
        $data = $request->validate([
            'body' => ['required_without:files', 'nullable', 'string', 'max:4000'],
            'client_message_id' => ['nullable', 'uuid'],
            'title' => ['nullable', 'string', 'max:255'],
            'parent_id' => ['nullable', 'integer'],
            'urgent' => ['nullable', 'boolean'],
            'broadcast' => ['nullable', 'boolean'],
            'receipt_intake' => ['nullable', 'boolean'],
            'attendance_event' => ['nullable', 'in:none,both,clock_in,clock_out'],
            'attendance_required' => ['nullable', 'boolean'],
            'attendance_expires' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'files' => ['nullable', 'array', 'min:1', 'max:10'],
            'files.*' => ['file', 'max:'.config('document-intelligence.max_upload_kb', 51200)],
        ]);

        $parent = null;
        if (filled($data['parent_id'] ?? null)) {
            $parent = CommunicationMessage::query()
                ->where('communication_room_id', $room->id)
                ->whereNull('parent_id')
                ->findOrFail((int) $data['parent_id']);
        }

        abort_unless($this->communicationService->canPost($user, $room, $parent), 403);
        if ($data['receipt_intake'] ?? false) {
            abort_unless(ChatAttachmentService::shouldFileToHub($room), 403);
            $request->validate(['files' => ['required', 'array', 'min:1'],
                'files.*' => ['file', 'mimes:jpg,jpeg,png,webp,heic,pdf']]);
            if (! ChatDriveDestination::where('company_id', $room->company_id)->where('enabled', true)->exists()) {
                throw ValidationException::withMessages(['files' => __('OneDrive 공용 보관 폴더를 먼저 연결해 주세요.')]);
            }
        }
        if (($data['attendance_event'] ?? 'none') !== 'none') {
            abort_unless($parent === null && $room->type === CommunicationRoom::TYPE_SITE_ANNOUNCEMENT
                && $this->communicationService->isLead($user), 403);
        }

        $kind = $room->type === CommunicationRoom::TYPE_SITE_ANNOUNCEMENT && $parent === null
            ? CommunicationMessage::KIND_ANNOUNCEMENT
            : CommunicationMessage::KIND_MESSAGE;

        // 긴급은 알림을 꺼 둔 사람도 울린다 — 권한 없는 사람의 긴급 표시는 조용히 무시한다
        // (글 자체는 보내진다. 표시 하나 때문에 현장 보고가 막히면 안 된다).
        $urgent = (bool) ($data['urgent'] ?? false) && $this->communicationService->canPostUrgent($user);
        $priority = match (true) {
            $urgent => 'urgent',
            $kind === CommunicationMessage::KIND_ANNOUNCEMENT => 'important',
            default => 'normal',
        };

        $clientId = $data['client_message_id'] ?? null;
        $existing = fn () => $clientId ? CommunicationMessage::query()->where('communication_room_id', $room->id)
            ->where('sender_user_id', $user->id)->where('client_message_id', $clientId)->first() : null;
        $message = $existing();
        if (! $message) {
            try {
                $message = DB::transaction(function () use ($user, $room, $data, $parent, $kind, $priority, $request, $clientId) {
                    $message = $this->communicationService->postMessage($user, $room, (string) ($data['body'] ?? ''), [
                        'client_message_id' => $clientId,
                        'parent_id' => $parent?->id,
                        'kind' => $kind,
                        'title' => $parent ? null : ($data['title'] ?? null),
                        'priority' => $priority,
                        'is_pinned' => $kind === CommunicationMessage::KIND_ANNOUNCEMENT,
                        // 답글을 방에도 보인다(슬랙의 "채널에도 보내기") — 모두가 알아야 할 결론일 때.
                        'payload' => $kind === CommunicationMessage::KIND_ANNOUNCEMENT && ($data['attendance_event'] ?? 'none') !== 'none'
                            ? ['attendance_notice' => [
                                'event' => $data['attendance_event'],
                                'required' => (bool) ($data['attendance_required'] ?? false),
                                'expires_at' => Carbon::parse($data['attendance_expires'] ?? now()->addDays(14)->toDateString(), $room->site?->timezone ?: config('app.timezone'))->endOfDay()->utc()->toIso8601String(),
                            ]]
                            : ($parent && ($data['broadcast'] ?? false) ? ['broadcast' => true] : null),
                    ]);

                    // 첨부는 메시지에 붙는 동시에 문서함으로도 들어가 분석·모듈 배달을 탄다.
                    if ($data['receipt_intake'] ?? false) {
                        $message->update(['payload' => array_merge($message->payload ?? [], ['receipt_intake' => true])]);
                    }
                    $files = $request->file('files', []);
                    if ($files !== []) {
                        $this->attachments->attachAll($message, is_array($files) ? $files : [$files], $user);
                    }

                    return $message;
                });
            } catch (UniqueConstraintViolationException $e) {
                $message = $existing();
                if (! $message) {
                    throw $e;
                }
            }
        }

        // 스레드 창은 제자리에서 보낸다 — 방 화면 전체를 다시 불러오면 보던 스레드가 닫힌다.
        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'id' => (int) $message->id]);
        }

        return redirect()->route('communication.show', ['room' => $room]);
    }

    /** 스레드 — 원글과 그 아래 답글 전부. */
    public function thread(Request $request, CommunicationRoom $room, CommunicationMessage $message): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->communicationService->canAccessRoom($user, $room), 403);
        abort_unless((int) $message->communication_room_id === (int) $room->id, 404);

        // 답글을 눌러도 그 답글이 속한 줄기를 연다.
        $parent = $message->parent_id ? ($message->parent ?? $message) : $message;

        return response()->json(app(RoomStreamService::class)->thread($room, $user, $parent));
    }

    /** 방 찾기 — 같은 회사의 주제방 중 아직 안 들어간 곳. */
    public function browse(Request $request): View
    {
        $selectedSite = $request->integer('site_id')
            ? $this->communicationService->sitesForUser($request->user())->findOrFail($request->integer('site_id')) : null;
        $topics = $this->communicationService->browsableTopicsFor($request->user());

        return view('communication.browse', [
            'selectedSite' => $selectedSite,
            'topics' => $selectedSite ? $topics->where('site_id', $selectedSite->id)->values() : $topics,
        ]);
    }

    public function join(Request $request, CommunicationRoom $room): RedirectResponse
    {
        abort_unless($this->communicationService->joinRoom($request->user(), $room), 403);

        return redirect()->route('communication.show', ['room' => $room]);
    }

    public function leave(Request $request, CommunicationRoom $room): RedirectResponse
    {
        abort_unless($this->communicationService->leaveRoom($request->user(), $room), 403);

        return redirect()->route('communication.index')->with('success', __('방에서 나왔습니다.'));
    }

    /** 초대할 만한 사람 — 이름으로 찾는다. */
    public function invitees(Request $request, CommunicationRoom $room): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->communicationService->canInvite($user, $room), 403);

        return response()->json([
            'people' => $this->communicationService->inviteCandidates($user, $room, (string) $request->query('q', ''))
                ->map(fn (Employee $e): array => ['id' => (int) $e->id, 'name' => (string) $e->name])
                ->all(),
        ]);
    }

    public function invite(Request $request, CommunicationRoom $room): JsonResponse
    {
        $data = $request->validate(['employee_id' => ['required', 'integer']]);
        $target = Employee::query()->where('employment_status', 'active')->find((int) $data['employee_id']);

        abort_unless($target && $this->communicationService->invite($request->user(), $room, $target), 403);

        return response()->json(['success' => true]);
    }

    /** 방 설명 — 무슨 이야기를 하는 방인지 한 줄. */
    public function about(Request $request, CommunicationRoom $room): JsonResponse
    {
        abort_unless($this->communicationService->canAccessRoom($request->user(), $room), 403);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'work_purpose' => ['sometimes', 'required', 'in:'.implode(',', array_keys(CommunicationRoom::WORK_PURPOSES))],
        ]);

        abort_unless($this->communicationService->updateAbout($request->user(), $room,
            array_key_exists('description', $data) ? $data['description'] : $room->description,
            $data['name'] ?? null, $data['work_purpose'] ?? null), 403);

        return response()->json(['success' => true, 'name' => $room->fresh()->name, 'description' => $room->description]);
    }

    /** 잘못 쓴 글 고치기 — 본인만. 고친 흔적((수정됨))은 남는다. */
    public function updateMessage(Request $request, CommunicationRoom $room, CommunicationMessage $message): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->communicationService->canAccessRoom($user, $room), 403);
        abort_unless((int) $message->communication_room_id === (int) $room->id, 404);
        abort_unless($this->communicationService->canEdit($user, $message), 403);

        $data = $request->validate(['body' => ['required', 'string', 'max:4000']]);
        $this->communicationService->editMessage($user, $message, $data['body']);

        return response()->json(['success' => true]);
    }

    /** 글 지우기 — 자리는 남기고 내용만 감춘다. 현장 지시는 증거이기 때문이다. */
    public function destroyMessage(Request $request, CommunicationRoom $room, CommunicationMessage $message): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->communicationService->canAccessRoom($user, $room), 403);
        abort_unless((int) $message->communication_room_id === (int) $room->id, 404);
        abort_unless($this->communicationService->canRemove($user, $message), 403);

        $this->communicationService->removeMessage($user, $message);

        return response()->json(['success' => true]);
    }

    /**
     * 채팅 화면에서 방 만들기.
     *
     * 방을 만들려면 관리 화면(ERP)까지 들어가야 했다 — 현장 사람은 폰만 보는데
     * 거기서 못 만들면 없는 기능이다. 규칙(누가 만들 수 있는가, 어떤 유형이 되는가)은
     * CommunicationAdminService 한 곳에 있고 여기서는 그것을 부르기만 한다.
     */
    public function storeRoom(Request $request, CommunicationAdminService $admin): RedirectResponse
    {
        abort_unless($admin->canManage($request->user()), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', 'in:'.implode(',', CommunicationRoom::SELF_SERVE)],
            'site_id' => ['nullable', 'integer'],
            'description' => ['nullable', 'string', 'max:500'],
            'work_purpose' => ['sometimes', 'required', 'in:'.implode(',', array_keys(CommunicationRoom::WORK_PURPOSES))],
        ]);

        if (! empty($data['site_id'])) {
            abort_unless($this->communicationService->sitesForUser($request->user())->whereKey($data['site_id'])->exists(), 403);
        }
        $result = $admin->saveRoom($data);

        if (! ($result['success'] ?? false)) {
            return back()->with('error', $result['error'] ?? '방을 만들지 못했습니다.');
        }

        // 만든 사람은 그 방에 들어가 있어야 한다 — 만들고 못 들어가면 앞뒤가 안 맞는다.
        // 직원 기록이 없는 관리자 계정도 계정으로 들어간다(그래야 그룹방에 사람을 초대할 수 있다).
        $room = CommunicationRoom::query()->find((int) ($result['id'] ?? 0));
        if ($room) {
            $this->communicationService->addMember($room, $request->user(), 'owner');
        }

        return $room
            ? redirect()->route('communication.show', ['room' => $room])
            : redirect()->route('communication.index');
    }

    /**
     * Remove a room from everyone's active list while retaining its history and files.
     *
     * Empty rooms are retained too, so system-room synchronization cannot recreate them.
     */
    public function destroyRoom(Request $request, CommunicationRoom $room): RedirectResponse
    {
        abort_unless($this->communicationService->canManageRoom($request->user(), $room), 403);
        $request->validate(['confirmation_name' => ['required', 'string', Rule::in([$room->name])]]);
        $room->update(['status' => 'archived', 'payload' => array_merge($room->payload ?? [], [
            'archived_by_user_id' => $request->user()->id, 'archived_at' => now()->toIso8601String(),
        ])]);

        return redirect()->route('communication.index')->with('success', __('대화방을 보관했습니다. 기존 대화와 파일은 보존됩니다.'));
    }

    public function hideRoom(Request $request, CommunicationRoom $room): RedirectResponse
    {
        abort_unless($this->communicationService->hideRoomForUser($request->user(), $room), 403);

        return redirect()->route('communication.index')->with('success', __('내 목록에서 삭제했습니다. 대화와 파일은 보존됩니다.'));
    }

    /** 이 방에 누가 있는지 — 그리고 지금 보고 있는지. */
    public function members(Request $request, CommunicationRoom $room): JsonResponse
    {
        abort_unless($this->communicationService->canAccessRoom($request->user(), $room), 403);

        $members = $room->activeMembers()->get()->keyBy('id');
        $people = array_map(function (array $person) use ($members, $request, $room): array {
            $member = $members->get($person['id'] ?? 0);
            $person['canRemove'] = $member && $this->communicationService->canRemoveMember($request->user(), $room, $member);

            return $person;
        }, $this->communicationService->presence($room));

        return response()->json(['members' => $people]);
    }

    public function removeMember(Request $request, CommunicationRoom $room, CommunicationRoomMember $member): JsonResponse
    {
        abort_unless($this->communicationService->removeMember($request->user(), $room, $member), 403);

        return response()->json(['success' => true]);
    }

    /**
     * 첨부 파일 내려주기 — 그 방의 사람만.
     *
     * 파일은 비공개 저장소에 있으므로 링크를 아는 것만으로는 열 수 없다.
     * 영수증·급여 서류가 오가는 방이라 이 확인이 곧 잠금장치다.
     */
    public function file(Request $request, CommunicationRoom $room, CommunicationMessageFile $file): StreamedResponse|Response
    {
        abort_unless($this->communicationService->canAccessRoom($request->user(), $room), 403);
        abort_unless((int) $file->message?->communication_room_id === (int) $room->id, 404);
        abort_if($file->message->isRemoved(), 404);
        abort_if(blank($file->disk) || blank($file->path), 404);

        $disk = Storage::disk((string) $file->disk);
        abort_unless($disk->exists((string) $file->path), 404);

        // A PDF navigation in the installed messenger used to hand the raw,
        // sandboxed response to Chrome's PDF plugin. Render it in our own
        // authenticated viewer instead; the raw endpoint keeps the same access
        // checks and restrictive policy, and is only consumed as PDF.js data.
        if ($file->mime_type === 'application/pdf' && ! $request->boolean('raw') && ! $request->boolean('download')) {
            return response()->view('communication.file-preview', [
                'room' => $room,
                'file' => $file,
                'contentUrl' => route('communication.file', ['room' => $room, 'file' => $file, 'raw' => 1]),
                'downloadUrl' => route('communication.file', ['room' => $room, 'file' => $file, 'download' => 1]),
            ])->header('Cache-Control', 'private, no-store')
                ->header('X-Content-Type-Options', 'nosniff')
                ->header('X-Frame-Options', 'SAMEORIGIN');
        }

        $inline = ! $request->boolean('download')
            && in_array($file->mime_type, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'], true);

        return $disk->response((string) $file->path, $file->original_name, [
            'Content-Type' => $inline ? $file->mime_type : 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
        ], $inline ? 'inline' : 'attachment');
    }
}
