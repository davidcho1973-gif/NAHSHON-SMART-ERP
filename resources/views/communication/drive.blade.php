<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ __('OneDrive 보관') }}</title>
    @include('partials.field-app-theme')
    <link rel="stylesheet" href="{{ asset('css/chat-messenger.css') }}?v={{ filemtime(public_path('css/chat-messenger.css')) }}">
    <style>.drive-panel{max-width:720px;margin:auto;padding:24px}.drive-folders{display:grid;gap:8px;margin:18px 0}.drive-folders button{text-align:left;overflow-wrap:anywhere;padding:12px;border:1px solid #dbe2e8;border-radius:10px;background:white}.drive-actions{display:flex;gap:10px;flex-wrap:wrap}.drive-panel select{max-width:100%;padding:12px}.drive-panel p{line-height:1.6}.drive-panel [role=status]{margin-top:14px}</style>
</head>
<body class="field-app field-messages chat-messenger">
    <main class="drive-panel chat-card">
        <a href="{{ route('communication.index') }}">‹ {{ __('메신저') }}</a>
        <h1>{{ __('OneDrive 보관') }}</h1>
        <p>{{ __('선택한 공용 폴더에 회사·현장 채팅의 새 첨부파일을 자동 보관합니다.') }}</p>
        <p>{{ __('개인 AI·1:1·비공개 그룹의 파일은 공용 폴더로 보내지 않습니다.') }}</p>
        @foreach($destinations as $destination)
            <p><strong>{{ __('현재 보관 폴더') }}:</strong> {{ $destination->folder_name }}</p>
        @endforeach
        @if($connections->isEmpty())
            <a class="chat-primary" href="/email-ai">{{ __('OneDrive 연결') }}</a>
        @else
            <label>{{ __('연결 계정') }} <select id="drive-connection">@foreach($connections as $connection)<option value="{{ $connection->id }}">{{ $connection->company?->name }} · {{ $connection->email }}</option>@endforeach</select></label>
            <div class="drive-actions" style="margin-top:16px"><button type="button" class="chat-secondary" id="drive-root">{{ __('폴더 찾기') }}</button><button type="button" class="chat-secondary" id="drive-back" hidden>{{ __('이전 폴더') }}</button></div>
            <h2 id="drive-current"></h2>
            <div class="drive-folders" id="drive-folders"></div>
            <button type="button" class="chat-primary" id="drive-save" hidden>{{ __('이 폴더에 자동 보관') }}</button>
            <div role="status" id="drive-status"></div>
        @endif
        <details style="margin-top:24px"><summary>{{ __('자동 폴더 구성') }}</summary><p>{{ __('현장자료 / 현장명 / 사진·영수증·문서 / 연도 / 월') }}<br>{{ __('분석이 불확실한 파일은 확인필요 폴더에 보관합니다.') }}</p></details>
    </main>
    <script>window.ChatFileTranslations = @json(\App\Support\AppLocale::dictionary());</script>
    <script src="{{ asset('js/chat-drive.js') }}?v={{ filemtime(public_path('js/chat-drive.js')) }}" defer></script>
</body>
</html>
