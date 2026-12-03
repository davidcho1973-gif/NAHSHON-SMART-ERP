<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="color-scheme" content="light">
    <title>{{ $file->original_name }} · {{ __('파일 미리보기') }}</title>
    <style>
        * { box-sizing: border-box; }
        html { scrollbar-gutter: stable; }
        [hidden] { display: none !important; }
        body { margin: 0; color: #17253b; background: #edf1f6; font: 15px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; }
        button, a { -webkit-tap-highlight-color: transparent; }
        a, button { color: inherit; }
        button, .action { min-height: 42px; border: 1px solid #d7dfeb; border-radius: 10px; background: #fff; padding: 9px 13px; font: inherit; text-decoration: none; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; gap: 6px; white-space: nowrap; }
        button:disabled { opacity: .38; cursor: default; }
        :focus-visible { outline: 3px solid #559bff; outline-offset: 2px; }
        .header { position: sticky; top: 0; z-index: 2; background: #fff; border-bottom: 1px solid #dce3ed; }
        .top { max-width: 1500px; margin: auto; display: flex; gap: 14px; align-items: center; padding: 14px 20px; }
        .name { flex: 1; min-width: 0; }
        h1 { margin: 0; font-size: 16px; font-weight: 650; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .meta { color: #718096; font-size: 12px; margin-top: 2px; }
        .download { background: #245ddd; border-color: #245ddd; color: #fff; font-weight: 600; }
        .toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 16px; padding: 10px 16px; border-top: 1px solid #edf0f5; }
        .group { display: flex; align-items: center; gap: 6px; }
        .page-count { min-width: 64px; text-align: center; font-variant-numeric: tabular-nums; }
        .zoom-value { min-width: 48px; text-align: center; font-size: 13px; font-variant-numeric: tabular-nums; }
        .icon { width: 42px; padding: 7px; font-size: 20px; }
        .status { min-height: 31px; padding: 5px 16px; font-size: 13px; text-align: center; color: #566b85; }
        .status[data-error="true"] { color: #a32828; background: #fff1f1; padding: 12px 16px; }
        .stage { width: 100%; overflow: auto; min-height: calc(100vh - 185px); padding: 16px; }
        .page { width: max-content; min-width: 100%; display: flex; justify-content: center; align-items: flex-start; }
        canvas { display: block; background: #fff; box-shadow: 0 4px 24px #23365221; }
        .noscript { margin: 24px; padding: 16px; background: #fff; border-radius: 10px; text-align: center; }
        @media (max-width: 600px) {
            .top { gap: 8px; padding: 10px; }
            h1 { font-size: 14px; }
            .action { padding: 8px 10px; font-size: 13px; }
            .toolbar { gap: 8px 16px; padding: 8px; }
            .stage { padding: 12px; }
        }
    </style>
</head>
<body>
    <main id="chat-file-preview"
        data-content-url="{{ $contentUrl }}"
        data-loading="{{ __('문서를 불러오는 중입니다.') }}"
        data-rendering="{{ __('페이지를 여는 중입니다.') }}"
        data-ready="{{ __('문서 미리보기') }}"
        data-login-error="{{ __('로그인이 만료되었습니다. 대화방으로 돌아가 다시 로그인해 주세요.') }}"
        data-access-error="{{ __('이 파일을 볼 권한이 없거나 파일이 삭제되었습니다.') }}"
        data-pdf-error="{{ __('미리보기를 열 수 없습니다. 파일을 다운로드해 확인해 주세요.') }}"
        data-password-error="{{ __('암호가 설정된 PDF입니다. 다운로드한 후 열어 주세요.') }}"
        data-network-error="{{ __('파일을 불러오지 못했습니다. 연결을 확인하고 다시 시도해 주세요.') }}">
        <header class="header">
            <div class="top">
                <a class="action" href="{{ route('communication.show', $room) }}">← {{ __('대화방') }}</a>
                <div class="name">
                    <h1 title="{{ $file->original_name }}">{{ $file->original_name }}</h1>
                    <div class="meta">PDF · {{ $file->humanSize() }}</div>
                </div>
                <a class="action download" href="{{ $downloadUrl }}" download>↓ {{ __('다운로드') }}</a>
            </div>
            <nav class="toolbar" aria-label="{{ __('문서 보기 도구') }}">
                <div class="group">
                    <button type="button" class="icon" data-action="previous" aria-label="{{ __('이전 페이지') }}" disabled>‹</button>
                    <span class="page-count" data-page-count aria-live="polite">— / —</span>
                    <button type="button" class="icon" data-action="next" aria-label="{{ __('다음 페이지') }}" disabled>›</button>
                </div>
                <div class="group">
                    <button type="button" class="icon" data-action="zoom-out" aria-label="{{ __('축소') }}" disabled>−</button>
                    <span class="zoom-value" data-zoom>100%</span>
                    <button type="button" class="icon" data-action="zoom-in" aria-label="{{ __('확대') }}" disabled>+</button>
                    <button type="button" data-action="fit" disabled>{{ __('화면 맞춤') }}</button>
                </div>
            </nav>
        </header>
        <div class="status" data-status role="status" aria-live="polite">{{ __('문서를 불러오는 중입니다.') }}</div>
        <div class="stage" data-stage aria-busy="true">
            <div class="page" data-page></div>
        </div>
        <noscript><p class="noscript">{{ __('미리보기를 사용하려면 JavaScript를 켜거나 파일을 다운로드해 주세요.') }}</p></noscript>
    </main>
    <script type="module" src="{{ asset('js/chat-file-preview.js') }}?v={{ hash_file('sha256', public_path('js/chat-file-preview.js')) }}"></script>
</body>
</html>
