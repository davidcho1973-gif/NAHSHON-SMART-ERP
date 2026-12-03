<dialog id="chat-install-dialog" class="chat-install-dialog" aria-labelledby="chat-install-title" data-ready-text="{{ __('홈 화면에서 바로 대화를 여세요.') }}" data-installed-text="{{ __('홈 화면 앱으로 실행 중입니다.') }}">
    <form method="dialog"><button class="chat-install-close" aria-label="{{ __('닫기') }}">×</button></form>
    <img src="{{ asset('images/chat-icon-192.png') }}" alt="" width="64" height="64">
    <h2 id="chat-install-title">{{ __(':company 채팅 설치', ['company' => \App\Support\Org::shortName()]) }}</h2>
    <p id="chat-install-summary">{{ __('홈 화면에서 바로 대화를 여세요.') }}</p>
    <div id="chat-install-ios" hidden>
        <ol><li>{{ __('Safari에서 이 페이지를 여세요.') }}</li><li>{{ __('공유 버튼을 누르세요.') }}</li><li>{{ __('홈 화면에 추가 → 추가를 누르세요.') }}</li></ol>
    </div>
    <div id="chat-install-manual" hidden>
        <p>{{ __('브라우저 메뉴 ⋮ → 홈 화면에 추가 / 앱 설치를 선택하세요.') }}</p>
        <p>{{ __('카카오톡 안에서 열었다면 외부 브라우저에서 열기로 Chrome 또는 Safari에서 다시 여세요.') }}</p>
    </div>
    <button type="button" id="chat-install-native" hidden>{{ __('앱 설치') }}</button>
    <p class="chat-install-note">{{ __('설치 후 앱을 열고 알림 켜기를 허용하면 새 메시지 알림을 받을 수 있습니다.') }}</p>
    <a class="chat-install-home" href="{{ route('communication.index') }}">{{ __('채팅 시작 화면 열기') }}</a>
</dialog>
<style>
    .chat-install-dialog{box-sizing:border-box;border:1px solid #e6eaf3;border-radius:24px;padding:28px;color:#17223b;background:#fff;max-width:420px;width:calc(100% - 32px);box-shadow:0 24px 90px #101c3340;font-family:inherit}
    .chat-install-dialog::backdrop{background:#121c3380;backdrop-filter:blur(3px)}
    .chat-install-dialog img{border-radius:16px}.chat-install-dialog h2{font-size:21px;margin:16px 0 8px}.chat-install-dialog p,.chat-install-dialog li{font-size:14px;line-height:1.7}.chat-install-dialog ol{padding-left:22px}.chat-install-dialog li{padding:5px 0}
    .chat-install-close{position:absolute;right:16px;top:12px;background:none;border:0;font-size:26px;color:#738097;cursor:pointer}.chat-install-note{background:#f3f5fc;border-radius:12px;padding:12px;color:#54617a}
    #chat-install-native{width:100%;padding:13px;border:0;border-radius:12px;background:#4a5cf0;color:#fff;font-weight:800;font-size:15px;cursor:pointer}.chat-install-home{display:block;text-align:center;margin-top:15px;font-size:13px;color:#4a5cf0}.chat-install-dialog [hidden]{display:none!important}
</style>
<script src="{{ asset('js/chat-install.js') }}?v={{ filemtime(public_path('js/chat-install.js')) }}" defer></script>
