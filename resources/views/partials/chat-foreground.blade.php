@if(auth()->check() && \App\Support\PersonalAppAccess::eligible(auth()->user()))
    <script id="chat-foreground-config" type="application/json">{!! json_encode([
        'url' => route('communication.notifications.poll'),
        'user' => (string) auth()->id(),
        'sound' => asset('audio/nahshon-notification-03.wav').'?v='.hash_file('sha256', public_path('audio/nahshon-notification-03.wav')),
        'soundOn' => __('알림 소리 켜짐'), 'soundOff' => __('알림 소리 꺼짐'), 'close' => __('닫기'),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    <link rel="stylesheet" href="{{ asset('css/chat-foreground.css') }}?v={{ hash_file('sha256', public_path('css/chat-foreground.css')) }}">
    <script src="{{ asset('js/chat-foreground.js') }}?v={{ hash_file('sha256', public_path('js/chat-foreground.js')) }}" defer></script>
@endif
