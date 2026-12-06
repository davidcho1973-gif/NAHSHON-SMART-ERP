<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>업무 끝까지 확인 · {{ config('app.name') }}</title>
    @include('partials.field-app-theme')
    <link rel="stylesheet" href="{{ asset('css/work-followups.css') }}?v={{ substr(hash_file('sha256', public_path('css/work-followups.css')), 0, 16) }}">
</head>
<body class="field-app">
<div class="field-shell wf-shell">
    <header class="field-header">
        <a class="field-back" href="{{ route('attendance-app.index') }}">← 홈</a>
        <h1>업무 끝까지 확인</h1>
        <p class="wf-muted">다음 행동과 확인 시점을 관리하고, 완료 근거를 확인할 때까지 추적합니다.</p>
    </header>
    <main class="field-content" id="work-followups">
        <section class="field-card wf-toolbar" aria-label="업무 조회">
            <label>현장<select id="wf-site"><option value="">현장 선택</option></select></label>
            <button type="button" id="wf-refresh">새로고침</button>
        </section>
        <p id="wf-message" role="status" aria-live="polite"></p>
        <section id="wf-room" class="field-card" hidden aria-label="대화방 자동 추적"></section>
        <section id="wf-summary" class="wf-summary" aria-label="업무 현황"></section>
        <div class="wf-toolbar wf-filter">
            <h2>추적 중인 업무</h2>
            <label><span class="wf-sr-only">업무 상태</span><select id="wf-filter"><option value="active">미완료</option><option value="attention">확인·결정 필요</option><option value="completed">완료·취소</option><option value="all">전체</option></select></label>
        </div>
        <div id="wf-list" aria-live="polite"></div>
        <section class="field-card" id="wf-materials" aria-label="공정별 자재 연결" hidden></section>
        <details class="field-card wf-create">
            <summary>추적할 업무 직접 등록</summary>
            <p class="wf-muted">이미 있는 구매요청·장비 대여 기록을 연결하거나 별도 업무를 등록합니다.</p>
            <form id="wf-create-form" class="wf-form">
                <label>업무 이름<input id="wf-title" required maxlength="200" placeholder="예: 리프트 반납 일정 확인"></label>
                <div class="wf-grid">
                    <label>연결할 기록<select id="wf-source"><option value="manual">별도 업무</option><option value="purchase_request">구매요청</option><option value="equipment_rental">장비 대여</option></select></label>
                    <label id="wf-source-id-field" hidden>기록 번호<input id="wf-source-id" type="number" min="1" step="1" placeholder="예: 구매요청 PR-000002 → 2"></label>
                    <label>기한 <span class="wf-muted">(모르면 비워두세요)</span><input id="wf-due" type="datetime-local"></label>
                </div>
                <button type="submit" class="wf-primary" id="wf-create-submit">추적 시작</button>
            </form>
        </details>
        <section class="field-card wf-demo">
            <div class="wf-toolbar"><h2>샘플로 동작 확인</h2><span class="wf-badge wf-sample">샘플</span></div>
            <p>구매요청과 장비 반납을 실제 추적 엔진으로 실행합니다. 시간은 앞당겨 시뮬레이션하며, 실제 업무·주문·외부 메시지를 만들지 않습니다.</p>
            <button type="button" id="wf-demo-run">구매·장비 반납 샘플 실행</button>
            <p id="wf-demo-message" role="status" aria-live="polite"></p>
            <div id="wf-demo-result" hidden></div>
        </section>
    </main>
    @include('partials.field-app-nav')
</div>
<script>window.workFollowupConfig = {siteId: @json(request()->integer('site_id') ?: null), roomId: @json(request()->integer('room_id') ?: null), userId: @json(auth()->id())};</script>
<script src="{{ asset('js/work-followups.js') }}?v={{ substr(hash_file('sha256', public_path('js/work-followups.js')), 0, 16) }}" defer></script>
</body>
</html>
