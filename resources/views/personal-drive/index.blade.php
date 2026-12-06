<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ __('개인 OneDrive 원본 보관') }}</title>
    @include('partials.field-app-theme')
    <style>
        *{box-sizing:border-box}.personal-drive{max-width:880px;margin:auto;padding:24px;color:#172b47;font:15px/1.6 system-ui,sans-serif}.personal-drive h1{font-size:26px;margin:12px 0}.personal-drive h2{font-size:19px}.personal-drive section{background:white;border:1px solid #dce5ef;border-radius:14px;padding:20px;margin:16px 0}.personal-drive button,.personal-drive select{font:inherit;min-height:44px;padding:9px 14px;border:1px solid #cbd8e6;border-radius:9px;background:white;color:#163b61;max-width:100%}.personal-drive button{cursor:pointer}.personal-drive button:disabled{opacity:.5;cursor:default}.personal-drive .primary{background:#176bd1;color:white;border-color:#176bd1}.drive-actions{display:flex;gap:10px;flex-wrap:wrap;align-items:center}.drive-actions form{margin:0}.folder-list{display:grid;gap:8px;margin:12px 0}.folder-list button{text-align:left;overflow-wrap:anywhere}.drive-document{border-top:1px solid #e5ebf2;padding:16px 0;display:grid;grid-template-columns:1fr auto;gap:8px;align-items:start}.drive-document h3{font-size:15px;margin:0;overflow-wrap:anywhere}.drive-document p{margin:5px 0;color:#5e7085;font-size:13px;overflow-wrap:anywhere}.drive-status{min-height:24px;overflow-wrap:anywhere}.drive-note{color:#5e7085;font-size:13px}.drive-document a{color:#165db2}@media(max-width:540px){.personal-drive{padding:12px}.personal-drive section{padding:15px}.drive-document{grid-template-columns:1fr}.drive-document button{justify-self:start}}
    </style>
    <style>
        .slack-archive{border-top:1px solid #e5ebf2;padding:14px 0}.slack-archive summary{cursor:pointer;overflow-wrap:anywhere}.slack-archive summary strong{display:inline}.slack-archive-summary{display:block;color:#5e7085;font-size:13px;margin:5px 0}.slack-archive .drive-document:last-child{padding-bottom:0}.slack-archive .drive-document a{display:inline-block;min-height:44px;padding:9px 0}.slack-archive-state{font-weight:600;color:#245448}.slack-archive-state.needs-check{color:#8a4b12}
    </style>
</head>
<body class="field-app">
<main class="personal-drive" id="personal-drive" data-configured="{{ $configured ? '1' : '0' }}">
    <a href="{{ route('email-ai.index') }}">‹ {{ __('이메일 원본함') }}</a>
    <h1>{{ __('개인 OneDrive 원본 보관') }}</h1>
    <p>{{ __('Outlook과 다른 개인 Microsoft 계정을 연결하고, 선택한 폴더에 원본을 보관할 수 있습니다.') }}</p>
    <p class="drive-note">{{ __('이 화면에서는 원본 보관만 실행합니다. 저장한 파일을 다시 내려받아 원본과 일치하는지 확인합니다.') }}</p>
    @if(session('personal_drive_notice'))<p role="status">{{ session('personal_drive_notice') }}</p>@endif
    @if(session('personal_drive_error'))<p role="alert">{{ session('personal_drive_error') }}</p>@endif
    @include('personal-drive.slack-history')
    <section aria-labelledby="connection-heading">
        <h2 id="connection-heading">{{ __('1. 개인 계정 연결') }}</h2>
        @unless($configured)<p role="status">{{ __('개인 OneDrive용 Microsoft 앱 연결 설정이 필요합니다. 설정이 준비되면 아래에서 본인 계정으로 로그인할 수 있습니다.') }}</p>@endunless
        <p class="drive-note">{{ __('Microsoft 승인 화면에서 개인 OneDrive 파일의 읽기·쓰기 권한을 요청합니다. ERP의 원본 보관은 선택한 폴더에 수행합니다.') }}</p>
        <div class="drive-actions">
            <form method="post" action="{{ route('personal-drive.connect') }}">@csrf<button class="primary" @disabled(!$configured)>{{ __('개인 Microsoft 계정 연결') }}</button></form>
            @if($connections->isNotEmpty())
                <label>{{ __('연결 계정') }} <select id="personal-drive-connection">
                    @foreach($connections as $connection)<option value="{{ $connection->id }}" data-status="{{ $connection->status }}" data-folder="{{ $connection->selected_folder_name }}" data-has-folder="{{ $connection->selected_folder_id ? '1' : '0' }}">{{ $connection->email ?: $connection->display_name ?: __('개인 계정') }}{{ $connection->status === 'active' ? '' : ' · '.__('연결 해제됨') }}</option>@endforeach
                </select></label>
                <form method="post" action="{{ route('personal-drive.connect') }}" id="personal-drive-reconnect">@csrf<input type="hidden" name="connection_id" id="personal-drive-reconnect-id"><button @disabled(!$configured)>{{ __('같은 계정으로 다시 연결') }}</button></form>
                <button type="button" id="personal-drive-disconnect">{{ __('연결 해제') }}</button>
            @endif
        </div>
    </section>
    @if($connections->isNotEmpty())
    <section aria-labelledby="folder-heading">
        <h2 id="folder-heading">{{ __('2. 보관 폴더 선택') }}</h2>
        <p id="personal-drive-selected" class="drive-note"></p>
        <div class="drive-actions"><button type="button" id="personal-drive-root">{{ __('내 OneDrive 폴더 찾기') }}</button><button type="button" id="personal-drive-back" hidden>{{ __('이전 폴더') }}</button></div>
        <h3 id="personal-drive-current"></h3><div class="folder-list" id="personal-drive-folders"></div>
        <button type="button" class="primary" id="personal-drive-save-folder" hidden>{{ __('이 폴더에 원본 보관') }}</button>
        <p class="drive-note">{{ __('공유되지 않은 개인 폴더를 선택하세요. 폴더 변경은 새 보관 요청에 적용되며, 진행 중이거나 실패한 요청은 처음 지정한 위치를 유지합니다.') }}</p>
        <div id="personal-drive-status" class="drive-status" role="status" aria-live="polite"></div>
    </section>
    <section aria-labelledby="documents-heading">
        <h2 id="documents-heading">{{ __('3. 보관할 이메일 원본 선택') }}</h2>
        <p class="drive-note">{{ __('본인 소유의 비공개 이메일 원본 중 최근 50개를 표시합니다. Slack 보관 결과는 위의 보관 기록에서 확인할 수 있습니다.') }}</p>
        @forelse($documents as $document)
            @php($archive = app(\App\Services\Storage\PersonalOneDriveArchive::class)->publicStatus($document))
            <article class="drive-document" data-document="{{ $document->id }}" data-archive-status="{{ $archive['status'] ?? '' }}" data-archive-connection="{{ $archive['connection_id'] ?? '' }}">
                <div><h3>{{ $document->original_file_name ?: __('원본 파일') }}</h3><p>{{ number_format(($document->file_size ?? 0) / 1024, 1) }} KB</p><p class="archive-status">{{ ['queued'=>__('보관 대기 중'), 'saving'=>__('원본 보관·검증 중'), 'verified'=>__('원본 일치 확인 완료'), 'failed'=>__('보관 확인 필요')][$archive['status'] ?? ''] ?? __('아직 개인 보관하지 않은 원본') }}{{ isset($archive['folder_name']) ? ' · '.$archive['folder_name'] : '' }}</p><p class="archive-link"></p></div>
                <button type="button" class="archive-button" @disabled(!$configured || in_array($archive['status'] ?? '', ['queued','saving','verified']))>{{ ($archive['status'] ?? '') === 'failed' ? __('처음 지정한 위치로 재시도') : __('원본 보관') }}</button>
            </article>
        @empty<p>{{ __('보관할 비공개 이메일 원본이 없습니다.') }}</p>@endforelse
    </section>
    @endif
</main>
<script src="{{ asset('js/personal-drive.js') }}?v={{ hash_file('sha256', public_path('js/personal-drive.js')) }}" defer></script>
</body>
</html>
