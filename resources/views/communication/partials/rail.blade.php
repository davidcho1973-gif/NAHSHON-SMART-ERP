<nav class="chat-rail" aria-label="{{ __('메신저 메뉴') }}">
    @php($personalAiRoom = isset($room) && $room->type === \App\Models\CommunicationRoom::TYPE_ASSISTANT)
    <a class="chat-brand" href="{{ route('communication.index', isset($selectedSite) ? ['site_id' => $selectedSite->id] : []) }}" aria-label="{{ \App\Support\Org::name() }} {{ __('메신저') }}">{{ mb_substr(\App\Support\Org::shortName(), 0, 1) }}<span></span></a>
    <a class="rail-link {{ ! $personalAiRoom && request()->routeIs('communication.index', 'communication.show') ? 'active' : '' }}" href="{{ route('communication.index', isset($selectedSite) ? ['site_id' => $selectedSite->id] : []) }}">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M20 11.5a8 8 0 0 1-8 8H4v-8a8 8 0 0 1 16 0Z"/><path d="M8 10h8M8 14h5"/></svg><span>{{ __('대화') }}</span>
    </a>
    <a class="rail-link {{ $personalAiRoom ? 'active' : '' }}" href="{{ isset($selectedSite) ? route('communication.assistant.site', $selectedSite) : route('communication.assistant') }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="m12 3 2.7 6.3L21 12l-6.3 2.7L12 21l-2.7-6.3L3 12l6.3-2.7Z"/></svg><span>{{ __('통합 물어보기') }}</span></a>
    <a class="rail-link" href="{{ route('communication.activity') }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M6 9a6 6 0 0 1 12 0v6l2 3H4l2-3V9ZM10 21h4"/></svg><span>{{ __('활동') }}</span></a>
    <a class="rail-link" href="{{ route('communication.search', isset($selectedSite) ? ['site_id' => $selectedSite->id] : []) }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="10" cy="10" r="6.5"/><path d="m15 15 6 6"/></svg><span>{{ __('검색') }}</span></a>
    <div class="rail-spacer"></div>
    <a class="rail-link" href="{{ route('site-workspaces.index') }}"><span>{{ __('현장 선택') }}</span></a>
    <button class="rail-link" type="button" onclick="window.ChatInstall?.show()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="6" y="2" width="12" height="20" rx="3"/><path d="M10 18h4M12 6v8m-3-3 3 3 3-3"/></svg><span>{{ __('앱 설치') }}</span></button>
    @include('communication.partials.personal-menu')
</nav>
