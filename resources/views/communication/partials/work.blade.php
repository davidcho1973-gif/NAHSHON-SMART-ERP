<link rel="stylesheet" href="{{ asset('css/chat-work.css') }}?v={{ hash_file('sha256', public_path('css/chat-work.css')) }}">
<nav class="chat-work-bar" aria-label="대화와 업무">
    <button type="button" id="chat-work-open">{{ __('업무 · 자료') }}</button>
    {{-- Unified AI intentionally hides room header actions; keep its workspace entry in this visible work bar. --}}
    @if($workspaceReady ?? false)
        <button type="button" id="assistant-workspace-open" aria-haspopup="dialog" aria-controls="assistant-workspace-dialog">{{ __('업무 초안·자료') }}</button>
    @endif
    @if($room->site_id)
        <a href="{{ route('attendance-app.work-followups', ['site_id' => $room->site_id, 'room_id' => $room->id]) }}">업무 끝까지 추적</a>
    @endif
</nav>
<dialog id="chat-work" class="chat-work" aria-labelledby="chat-work-title" data-url="{{ route('communication.work', $room, false) }}">
    <header><div><small>{{ $room->site?->code ?: $room->name }}</small><h2 id="chat-work-title">대화가 업무로 이어지는 곳</h2></div><button type="button" data-work-close aria-label="업무 패널 닫기">닫기</button></header>
    <div class="chat-work-content">
        <p class="chat-work-intro">올린 자료와 당시 대화를 함께 확인하세요. 분석 결과는 제안이며, 승인·주문·입고 확정은 각 업무에서 처리합니다.</p>
        <div class="chat-work-tools">
            @if($canRoomPurchase && in_array('purchase', $workFeatures, true))
                <button type="button" id="work-purchase"><b>구매요청</b><small>규격 · 수량 · 주문 진행</small></button>
            @endif
            @if(in_array('receiving', $workFeatures, true) && \App\Support\MaterialReceiptAccess::canManage($user))
                <button type="button" data-work-screen="receiving"><b>배송송장 · 입고</b><small>주문 수량과 실물 확인</small></button>
            @endif
            @if($room->site_id && \App\Support\MaterialReceiptAccess::canView($user))
                <button type="button" data-work-screen="stock"><b>자재 사용 · 이동 · 반품</b><small>입고 원본부터 수량과 비용 대조</small></button>
            @endif
            @if($room->site_id && app(\App\Services\Wbs\WbsTimeAllocationService::class)->canAccess($user))
                <button type="button" data-work-screen="labor"><b>공정별 인건비</b><small>승인 근태 · 급여 근거로 배분</small></button>
            @endif
            @if($room->site_id && \App\Support\AccessPolicy::canManageSystem($user))
                <button type="button" data-work-screen="receipt-inbox"><b>OneDrive 영수증 접수</b><small>공용 폴더 · AI 분석 · 경비 초안</small></button>
            @endif
            @if(in_array('report', $workFeatures, true))<button type="button" data-work-screen="report"><b>작업사진 · 오늘 보고</b><small>내 소속 현장에 기록 · 공정 반영</small></button>@endif
            @if(in_array('docs', $workFeatures, true))<button type="button" data-work-screen="docs"><b>도면 · 승인자료</b><small>권한에 맞는 자료 조회</small></button>@endif
        </div>
        <div class="chat-work-listhead"><h3>이 대화방의 자료</h3><button type="button" id="work-refresh">새로고침</button></div>
        <p class="chat-work-scope" id="work-scope"></p>
        <div id="work-status" role="status" aria-live="polite"></div>
        <div id="work-items"></div>
        <button type="button" id="work-more" hidden>이전 자료 더 보기</button>
    </div>
</dialog>
<dialog id="chat-work-screen" class="chat-work-screen" aria-labelledby="work-screen-title">
    <header><div><h2 id="work-screen-title">업무 처리</h2><small id="work-screen-context"></small></div><button type="button" id="work-screen-close">대화로 돌아가기</button></header>
    <iframe id="work-screen-frame" title="업무 처리 화면" referrerpolicy="same-origin"></iframe>
</dialog>
@php
$chatWorkConfig = [
    'receipt' => ['title' => '영수증 · 내 정산', 'url' => route('expense-app.index', [], false), 'context' => '본인과 정산 권한자용입니다. 이 대화방에는 사진과 금액을 게시하지 않습니다.'],
    'stock' => ['title' => '자재 사용 · 이동 · 반품', 'url' => '/attendance-app/material-stock'.'?site_id='.$room->site_id, 'context' => '확정 입고를 기준으로 실제 수량을 기록하고, 반품 금액은 공급사 증빙으로 확인합니다.'],
    'labor' => ['title' => '공정별 인건비', 'url' => '/attendance-app/labor-allocations'.'?site_id='.$room->site_id, 'context' => '승인 근태와 확정 급여를 배분합니다. 금액은 급여 권한자만 볼 수 있습니다.'],
    'receipt-inbox' => ['title' => 'OneDrive 영수증 접수', 'url' => '/attendance-app/messages/receipt-inboxes', 'context' => '영수증 폴더와 현장을 연결합니다. 자동 등록된 초안은 담당자가 확인해 확정합니다.'],
    'receiving' => ['title' => '배송송장 · 입고', 'url' => route('attendance-app.material-receipts', ['site_id' => $room->site_id], false), 'context' => '입고 현장과 주문을 확인하고 수량을 확정하세요.'],
    'report' => ['title' => '작업사진 · 오늘 보고', 'url' => route('attendance-app.ops-room', [], false), 'context' => '내 소속 현장 기준입니다. 현재 대화방 현장과 일치하는지 확인하세요.'],
    'docs' => ['title' => '도면 · 승인자료', 'url' => route('attendance-app.docs', [], false), 'context' => '자료 열람 권한을 유지합니다. 도면의 개정번호와 승인 상태를 확인하세요.'],
    'attendance' => ['title' => '출퇴근 · 내 업무', 'url' => route('attendance-app.index', [], false), 'context' => '개인 근무정보는 공용 대화에 게시하지 않습니다.'],
];
@endphp
<script id="chat-work-config" type="application/json">@json($chatWorkConfig)</script>
<script src="{{ asset('js/chat-work.js') }}?v={{ hash_file('sha256', public_path('js/chat-work.js')) }}" defer></script>
