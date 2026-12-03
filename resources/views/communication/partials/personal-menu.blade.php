<details class="chat-personal-menu {{ ($mobilePersonal ?? false) ? 'chat-personal-mobile' : '' }}" data-personal-menu>
    <summary class="rail-profile" aria-label="{{ __('개인 메뉴') }}">{{ __('나') }}</summary>
    <div><strong>{{ __('개인 메뉴') }}</strong><a href="{{ route('attendance-app.index', ['tab' => 'me']) }}">{{ __('내 개인앱') }}</a><a href="{{ route('expense-app.index') }}">{{ __('내 정산') }}</a></div>
</details>
