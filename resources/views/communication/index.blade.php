<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ \App\Support\Org::name() }} {{ __('메신저') }}</title>
    @include('partials.field-app-theme')
    @include('partials.chat-app-meta')
    <link rel="stylesheet" href="{{ asset('css/chat-messenger.css') }}?v={{ hash_file('sha256', public_path('css/chat-messenger.css')) }}">
    <style>.room{display:grid;grid-template-columns:auto minmax(0,1fr) auto;align-items:center;color:inherit}.face{display:grid;place-items:center;font-weight:800}.mid{min-width:0}.nm{display:flex;align-items:center;gap:7px;font-weight:700}.nm small{padding:2px 7px;border-radius:7px}.last{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.right{display:grid;justify-items:end;gap:8px}.time{font-size:11px;color:#97a2b7}.badges{display:flex;gap:4px}.badge{font-size:10px;font-weight:800;color:white;padding:2px 7px}.empty{padding:45px 20px;text-align:center;color:#8591a7;font-size:13px}.shortcuts{display:flex}.shortcut{flex:1;text-align:center;font-size:13px;font-weight:600}.count{background:#ec5269;color:white;border-radius:8px;padding:2px 6px;font-size:10px}.top{display:flex;justify-content:space-between;gap:14px;align-items:center;flex-wrap:wrap}.who{font-size:12px;color:#8792a6}.header-actions{display:flex;gap:10px;align-items:center}.icon-btn{border:0;background:#f1f4fb;border-radius:10px;min-width:38px;min-height:38px}.picker input{width:100%;padding:11px 13px}.cand{display:flex;align-items:center;justify-content:space-between;gap:10px;font-size:13px}.cand button{border:0;border-radius:8px}.cand span{min-width:0}.cand small{display:block}.room-filter{margin:0 0 18px}</style>
</head>
<body class="field-app field-messages chat-messenger">
    @include('communication.partials.rail')
    <div class="app field-shell">
        <header class="field-header"><div class="top">
            <div><div class="chat-eyebrow">{{ \App\Support\Org::shortName() }} · WORK TOGETHER</div><h1>{{ __('우리의 대화, 하나의 공간.') }}</h1><div class="who">{{ $employee?->name ?? $user->name }} · {{ \App\Support\Org::name() }}</div></div>
            <div class="header-actions">@include('communication.partials.personal-menu', ['mobilePersonal' => true])<button type="button" id="push-bell" class="icon-btn" hidden aria-label="{{ __('알림 설정') }}">🔕</button><button type="button" class="chat-secondary" onclick="window.ChatInstall?.show()">{{ __('앱 설치') }}</button>@if($canManageRooms)<button type="button" id="btn-new-room" class="chat-primary">＋ {{ __('새 대화방') }}</button>@endif</div>
        </div></header>
        <main class="field-content">
            <div class="chat-card"><a href="{{ route('site-workspaces.index') }}">{{ __('현장 선택') }}</a> · <strong>{{ $selectedSite ? $selectedSite->code.' · '.$selectedSite->name : __('권한 내 모든 대화') }}</strong>@if($selectedSite)<a href="{{ route('site-workspaces.show', $selectedSite) }}"> · {{ __('현장 업무') }}</a>@endif</div>
            <div class="pad">@include('partials.push-optin')</div>
            @if($errors->any())<div class="chat-error" role="alert">{{ $errors->first() }}</div>@endif
            @if(session('success') || session('error'))<div class="chat-card" role="status">{{ session('success') ?: session('error') }}</div>@endif
            <div class="chat-dashboard"><section>
                <div class="shortcuts">
                    <a class="shortcut" id="link-assistant" href="{{ $selectedSite ? route('communication.assistant.site', $selectedSite) : route('communication.assistant') }}">✦ {{ __('통합 물어보기') }}</a>
                    <a class="shortcut" id="link-activity" href="{{ route('communication.activity') }}">{{ __('활동') }} @if($activityUnread > 0)<span class="count">{{ $activityUnread > 99 ? '99+' : $activityUnread }}</span>@endif</a>
                    <a class="shortcut" id="link-search" href="{{ route('communication.search', ['site_id'=>$selectedSite?->id]) }}">{{ __('메시지 · 파일 검색') }}</a>
                    <a class="shortcut" id="link-browse" href="{{ route('communication.browse', ['site_id'=>$selectedSite?->id]) }}">{{ __('방 찾기') }}</a>
                </div>
                @if($canManageRooms)
                    <div id="new-room" class="chat-card" hidden><h2>{{ __('새 대화방') }}</h2>
                        <form method="POST" action="{{ route('communication.room.store') }}" class="chat-form">@csrf
                            <label>{{ __('방 이름') }}<input name="name" maxlength="255" value="{{ old('name') }}" placeholder="{{ __('예: 자재 구매 · 입고') }}" required></label>
                            <label>{{ __('방 목적') }}<select name="work_purpose">@foreach(\App\Models\CommunicationRoom::WORK_PURPOSES as $key => $label)<option value="{{ $key }}" @selected(old('work_purpose') === $key)>{{ __($label) }}</option>@endforeach</select></label>
                            <label>{{ __('공개 범위') }}<select name="type"><option value="group">{{ __('비공개 · 초대한 사람만') }}</option><option value="topic">{{ __('주제방 · 같은 회사에서 참여') }}</option></select></label>
                            @if($siteOptions->isNotEmpty())<label>{{ __('현장') }}<select name="site_id"><option value="">{{ __('회사 공통') }}</option>@foreach($siteOptions as $option)<option value="{{ $option->id }}" @selected((int)old('site_id', $selectedSite?->id) === $option->id)>{{ $option->code }} · {{ $option->name }}</option>@endforeach</select></label>@endif
                            <label>{{ __('설명') }}<input name="description" maxlength="500" placeholder="{{ __('이 방에서 나눌 이야기 (선택)') }}"></label>
                            <div class="chat-form-actions"><button type="button" id="new-room-cancel" class="chat-secondary">{{ __('취소') }}</button><button type="submit" class="chat-primary">{{ __('만들기') }}</button></div>
                        </form>
                    </div>
                @endif
                <div class="chat-section-title">{{ __('내 대화방') }} <small>{{ __(':count개', ['count' => $rooms->count()]) }}</small></div>
                <label class="room-filter"><input type="search" data-room-filter placeholder="{{ __('대화방 이름으로 찾기') }}" aria-label="{{ __('대화방 이름으로 찾기') }}"></label>
            <section class="rooms">
                @php
                    $typeLabels = [
                        'site_announcement' => __('공지'),
                        'site_chat' => __('현장'),
                        'site_ops' => __('상황실'),
                        'company' => __('회사'),
                        'team' => __('팀'),
                        'topic' => __('주제'),
                        'group' => __('비공개'),
                        'direct' => '1:1',
                        'assistant' => 'AI',
                    ];
                @endphp
                @forelse($rooms as $room)
                    @php
                        $latest = $room->latestConversationMessage;
                        $unread = $unreadCounts[$room->id] ?? 0;
                        $calledMe = $personalUnread[$room->id] ?? 0;
                        $quiet = ($notifyLevels[$room->id] ?? 'all') !== 'all';
                        $label = $roomLabels[$room->id] ?? $room->name;
                        // 1:1 은 회색 동그라미 — 사람 대 사람 대화는 브랜드 면이 아니다.
                        $faceClass = $room->type === 'direct' ? 'face plain' : 'face';
                        $initial = preg_match('/[가-힣]/u', $label)
                            ? mb_substr($label, 0, 2)
                            : mb_strtoupper(mb_substr($label, 0, 2));
                        $preview = $latest?->removed_at
                            ? __('삭제된 메시지입니다.')
                            : ($latest?->body ? \Illuminate\Support\Str::limit($latest->body, 40) : ($room->description ?: __('새 메시지가 없습니다.')));
                    @endphp
                    <div class="room room-with-actions" data-room-label="{{ $label }}">
                        <a class="room-open" href="{{ route('communication.show', ['room' => $room]) }}">
                            <div class="{{ $faceClass }}">{{ $initial }}</div>
                            <div class="mid">
                                <div class="nm">{{ $label }} <small>{{ $typeLabels[$room->type] ?? '' }}</small></div>
                                <div class="last">{{ $preview }}</div>
                            </div>
                        </a>
                        <div class="right">
                            <span class="time">
                                @if(($notifyLevels[$room->id] ?? 'all') === 'none')<span class="quiet-mark">🔕</span>@endif
                                {{ $room->last_message_at?->format('n/j') ?? '' }}
                            </span>
                            <span class="badges">
                                {{-- 나를 부른 글이 있으면 빨간 @ — 알림을 줄여 둔 방이라도 이것만은 보여야 한다. --}}
                                @if($calledMe > 0)
                                    <span class="badge">@</span>
                                @endif
                                @if($unread > 0)
                                    <span class="badge {{ $quiet ? 'quiet' : '' }}">{{ $unread > 99 ? '99+' : $unread }}</span>
                                @endif
                            </span>
                            <form method="POST" action="{{ route('communication.room.hide', ['room' => $room]) }}" class="chat-room-delete-form" data-room-hide="{{ $room->id }}"
                                  data-confirm="{{ __('“:name” 대화방을 내 목록에서 삭제할까요?', ['name' => $label]) }}&#10;&#10;{{ __('대화와 파일은 보존됩니다. 새 메시지가 오거나 직접 다시 열면 목록에 나타납니다.') }}"
                                  onsubmit="return confirm(this.dataset.confirm)">
                                @csrf @method('DELETE')
                                <button type="submit" class="chat-room-delete" aria-label="{{ __(':name 내 목록에서 삭제', ['name' => $label]) }}">{{ __('내 목록에서 삭제') }}</button>
                            </form>
                        </div>
                    </div>
                @empty
                    <div class="empty">{{ __('참여 중인 채팅방이 아직 없습니다.') }}<br>{{ __('관리자에게 방 참여를 요청해 주세요.') }}</div>
                @endforelse
            </section>


                <p id="room-filter-empty" class="empty" hidden>{{ __('일치하는 대화방이 없습니다.') }}</p>
            </section><aside class="chat-aside">
                <div class="chat-card chat-install-card"><div class="chat-eyebrow">ALWAYS WITH YOUR TEAM</div><h2>{{ __('현장에서도, 사무실에서도.') }}</h2><p>{{ __('휴대폰 홈 화면에서 바로 대화하고 새 메시지는 알림으로 확인하세요.') }}</p><button class="chat-primary" type="button" onclick="window.ChatInstall?.show()">{{ __('휴대폰에 설치하기') }} ↗</button></div>
                @if($employee)
                <div class="chat-card"><h2>{{ __('동료에게 바로 대화') }}</h2>
                    <form class="picker" method="GET" action="{{ route('communication.index') }}"><input type="search" name="people" value="{{ $peopleSearch }}" placeholder="{{ __('직원 이름 검색 후 Enter') }}" aria-label="{{ __('직원 이름 검색') }}"></form>
                    @forelse($dmCandidates as $candidate)
                        <div class="cand"><span>{{ $candidate->name }}<small>{{ $candidate->role ?? $candidate->site?->name ?? '' }}</small></span>
                            <form method="POST" action="{{ route('communication.direct.start') }}">@csrf<input type="hidden" name="employee_id" value="{{ $candidate->id }}"><button type="submit">{{ __('대화') }}</button></form>
                        </div>
                    @empty<p>{{ __('검색 가능한 동료가 없습니다.') }}</p>@endforelse
                </div>
                @endif
                @if(\App\Support\AccessPolicy::canManageSystem($user))<p><a class="chat-secondary" href="{{ route('communication.drive') }}">{{ __('OneDrive 보관') }} ↗</a></p>@endif
                <div class="header-actions"><a class="chat-secondary" href="{{ route('attendance-app.index', ['tab' => 'work']) }}">{{ __('근무') }} ↗</a><a class="chat-secondary" href="{{ route('attendance-app.index', ['tab' => 'me']) }}">{{ __('나') }} ↗</a></div>
            </aside></div>
        </main>
    </div>
    @include('partials.chat-install')
    <script src="{{ asset('js/chat-compose-menu.js') }}?v={{ hash_file('sha256', public_path('js/chat-compose-menu.js')) }}" defer></script>
    <script src="{{ asset('js/chat-messenger.js') }}?v={{ hash_file('sha256', public_path('js/chat-messenger.js')) }}" defer></script>
</body>
</html>
