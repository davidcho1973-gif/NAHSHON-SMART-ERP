<aside class="chat-sidebar" aria-label="{{ __('대화방 목록') }}">
    <div class="sidebar-heading"><a href="{{ route('communication.index') }}">MESSENGER<span>{{ \App\Support\Org::shortName() }} {{ __('대화방') }}</span></a><a class="chat-icon" href="{{ route('communication.index') }}#new-room" aria-label="{{ __('새 대화방') }}">＋</a></div>
    <label class="room-filter"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="10" cy="10" r="6"/><path d="m15 15 5 5"/></svg><input type="search" data-room-filter placeholder="{{ __('대화방 찾기') }}" aria-label="{{ __('대화방 찾기') }}"></label>
    <div class="sidebar-room-list">
        @foreach($rooms as $navRoom)
            @php($navLabel = $roomLabels[$navRoom->id] ?? $navRoom->name)
            <a class="sidebar-room {{ $navRoom->id === $room->id ? 'selected' : '' }}" data-room-label="{{ $navLabel }}" href="{{ route('communication.show', $navRoom) }}" @if($navRoom->id === $room->id) aria-current="page" @endif>
                <span class="room-avatar">{{ mb_substr($navLabel, 0, 2) }}</span>
                <span><strong>{{ $navLabel }}</strong><small>{{ $navRoom->latestConversationMessage?->removed_at ? __('삭제된 메시지') : ($navRoom->latestConversationMessage?->visibleBody() ?: __('대화를 시작해 보세요')) }}</small></span>
                @if(($unreadCounts[$navRoom->id] ?? 0) > 0)<b class="chat-count">{{ min(99, $unreadCounts[$navRoom->id]) }}</b>@endif
            </a>
        @endforeach
    </div>
    <div class="sidebar-bottom"><button type="button" onclick="window.ChatInstall?.show()">{{ __('휴대폰에 앱 설치') }} <span>↗</span></button></div>
</aside>
