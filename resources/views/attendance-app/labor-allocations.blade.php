<!doctype html>
<html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}">
<title>공정별 실제 근무시간 배분</title>@include('partials.field-app-theme')
<link rel="stylesheet" href="{{ asset('css/labor-allocations.css') }}?v={{ substr(hash_file('sha256', public_path('css/labor-allocations.css')),0,12) }}"></head>
<body class="field-app"><div class="field-shell"><header class="field-header"><a href="{{ route('attendance-app.index') }}">← 홈</a><h1>공정별 실제 근무시간 배분</h1><p>승인된 근무시간을 실제 작업 공정에 나누고, 확정 급여를 근거로 원가를 검토합니다.</p></header>
<main class="field-content" id="labor-app"><form id="labor-filter" class="field-card"><label>현장<select id="labor-site" required></select></label><label>작업일<input type="date" id="labor-date" required></label><button>조회</button></form>
<p id="labor-message" role="status" aria-live="polite"></p><div id="labor-list"></div>
<section class="field-card"><h2>배분과 지급의 구분</h2><p>정규·초과시간을 각각 분 단위로 입력합니다. 승인 근무시간을 넘길 수 없습니다. 배분 초안은 급여 담당자 확인 후 공정 원가에 반영됩니다.</p><p>일당·연봉은 명시금액 또는 승인된 기간 근무시간 비중을 선택하고 근거를 확인합니다. 시간 비중의 센트 미만 잔액은 미배분으로 남으며, 명시금액 정정으로 조정할 수 있습니다. 이 화면에서 급여 지급·경비를 새로 만들지 않습니다.</p></section>
</main></div><script src="{{ asset('js/labor-allocations.js') }}?v={{ substr(hash_file('sha256', public_path('js/labor-allocations.js')),0,12) }}" defer></script></body></html>
