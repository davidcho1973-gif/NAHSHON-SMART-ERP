<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>자재 수불 · {{ config('app.name') }}</title>
    @include('partials.field-app-theme')
    <link rel="stylesheet" href="{{ asset('css/material-stock.css') }}?v={{ substr(hash_file('sha256', public_path('css/material-stock.css')), 0, 16) }}">
</head>
<body class="field-app"><div class="field-shell ms-shell">
    <header class="field-header"><a href="{{ route('attendance-app.index') }}">← 홈</a><h1>자재 사용·이동·반품</h1>
        <p>확정 입고에서 잔량까지 추적합니다. 사용 기록은 시공 완료나 추가 경비를 만들지 않습니다.</p>
        <a href="{{ route('attendance-app.material-receipts') }}">입고 등록·확인 →</a>
    </header>
    <main class="field-content">
        <section class="field-card ms-toolbar"><label>현장 <select id="ms-site" aria-label="현장"></select></label><button id="ms-refresh">새로고침</button></section>
        <p id="ms-message" role="status" aria-live="polite"></p>
        <section id="ms-list" aria-label="입고별 잔량"></section>
        <dialog id="ms-dialog"><form id="ms-form"><h2 id="ms-form-title"></h2><div id="ms-fields"></div><p id="ms-form-error" role="alert"></p><div class="ms-toolbar"><button type="submit" id="ms-submit">기록하기</button><button type="button" id="ms-close">닫기</button></div></form></dialog>
    </main>
    @include('partials.field-app-nav')
</div><script src="{{ asset('js/material-stock.js') }}?v={{ substr(hash_file('sha256', public_path('js/material-stock.js')), 0, 16) }}" defer></script></body>
</html>
