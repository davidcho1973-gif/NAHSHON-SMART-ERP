<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ __('구매신청') }}</title>
    @include('partials.field-app-theme')
    <link rel="stylesheet" href="{{ asset('css/purchase-requests.css') }}?v={{ substr(hash_file('sha256', public_path('css/purchase-requests.css')), 0, 16) }}">
</head>
<body class="field-app {{ ($embedded ?? false) ? 'pr-embedded' : '' }}">
<div class="field-shell">
    <header class="field-header">
        @unless($embedded ?? false)<a class="field-back" href="{{ route('attendance-app.index') }}">{{ __('← 홈') }}</a>@endunless
        @include('partials.lang-switch')
        <h1>{{ $purchaseRoom->name ?? __('구매신청') }}</h1>
        <a href="{{ route('user-manual') }}#purchase-requests">{{ __('사용 방법') }}</a>
    </header>
    <main class="field-content pr-mobile" id="purchase-mobile">
        <section class="field-card" id="pr-new">
            <div class="pr-toolbar"><h2>{{ __('Gemini 자재 구매 도우미') }}</h2></div>
            @if($purchaseRoom ?? null)<p class="pr-help">{{ __('제출하면 이 방에 제품·수량·진행상태 카드가 공유됩니다.') }}</p>@endif
            <form id="pr-request-form" class="pr-intake">
                <fieldset id="pr-fields" class="pr-intake">
                    @if($purchaseSource ?? null)
                    <section id="pr-source-context" class="pr-request-card">
                        <h3>{{ __('요청 원문') }}</h3>
                        <p style="white-space:pre-wrap">{{ $purchaseSource['body'] }}</p>
                        @foreach($purchaseSource['files'] as $file)<p><a href="{{ $file['url'] }}" target="_blank" rel="noopener">{{ $file['name'] }}</a></p>@endforeach
                        <p>{{ __('첨부 원문을 열어 제품 정보를 확인하세요. 필요한 자료는 아래에서 첨부할 수 있습니다.') }}</p>
                    </section>
                    @endif
                    <div class="pr-pair">
                        <label>{{ __('현장') }}<select id="pr-request-site" required><option value="">{{ __('선택하세요') }}</option></select></label>
                        <label>{{ __('필요일') }}<input id="pr-need-by" type="date"></label>
                    </div>
                    <label>{{ __('어떤 제품이 필요한가요?') }}<textarea id="pr-input" placeholder="제품명·모델·크기 등 아는 정보를 적거나 제품 라벨 사진·링크를 넣으세요.">{{ $purchaseSource['body'] ?? '' }}</textarea></label>
                    <p class="pr-help">{{ __('원하는 제품은 요청자가 확인하고, 견적·주문·배송은 구매 담당자가 처리합니다.') }}</p>
                    <div class="pr-actions">
                        <button id="pr-camera-button" type="button">{{ __('사진 찍기') }}</button>
                        <button id="pr-file-button" type="button">{{ __('라벨 사진 · 자료') }}</button>
                        <button id="pr-record" type="button">{{ __('말로 입력') }}</button>
                        <button id="pr-link-button" type="button">{{ __('제품 링크') }}</button>
                    </div>
                    <input id="pr-source-files" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.docx,.xlsx,.mp3,.m4a,.wav,.webm,.ogg" multiple hidden>
                    <input id="pr-camera-file" type="file" accept="image/*" capture="environment" hidden>
                    <div id="pr-link-field"><label>{{ __('제품 링크') }}<input id="pr-product-link" type="url" placeholder="https://"></label><p class="pr-help">{{ __('외부 상품이나 이전에 구매한 제품의 공개 링크를 붙여 넣으세요.') }}</p><div class="pr-actions"><button id="pr-link-read" type="button">{{ __('Gemini로 링크 읽기') }}</button><button id="pr-link-add" type="button">{{ __('링크 그대로 담기') }}</button></div></div>
                    <div id="pr-image-editor" hidden></div>
                    <div id="pr-file-list" class="pr-help"></div>
                    <div class="pr-actions">
                        <button id="pr-search" type="button" class="pr-primary">{{ __('Gemini로 자재 검색') }}</button>
                        <button id="pr-analyze" type="button">{{ __('내 자료 정리하기') }}</button>
                        <button id="pr-manual" type="button">{{ __('직접 입력') }}</button>
                    </div>
                    <p id="pr-analysis-message" role="status" class="pr-status-message"></p>
                    <div id="pr-candidates" hidden></div><div id="pr-research-sources" hidden></div><div id="pr-search-refine" hidden><label>{{ __('검색 조건 추가') }}<input id="pr-search-followup" placeholder="예: 흑관만, 1-1/2 × 3/4, 나사식"></label><button id="pr-search-again" type="button">{{ __('조건을 더해 다시 찾기') }}</button></div>
                    <div id="pr-draft" hidden>
                        <h3>{{ __('원하는 제품 확인') }} · {{ __('구매신청서') }}</h3>
                        <div id="pr-questions" class="pr-help"></div><div id="pr-conversation" hidden><label>답변 · 추가 설명<textarea id="pr-answer" placeholder="확인한 제품 정보나 추가 단서를 알려주세요."></textarea></label><button id="pr-answer-send" type="button">답변 반영하기</button><button id="pr-defer" type="button">미확인으로 남기기</button></div>
                        <p class="pr-help">{{ __('제품 원문과 모델·규격을 대조해 주세요. 모르는 정보는 비워두면 미확인으로 전달됩니다.') }}</p><div id="pr-edit-lines"></div>
                        <button id="pr-add-line" type="button">{{ __('+ 품목 추가') }}</button>
                        <details><summary>{{ __('메모') }}</summary><label><textarea id="pr-note" maxlength="5000"></textarea></label></details>
                        @if($purchaseSource ?? null)<label id="pr-source-check"><span><input id="pr-source-confirm" type="checkbox"> {{ __('원문과 신청서의 제품·재질·규격·수량을 대조했습니다.') }}</span></label>@endif
                        <button id="pr-submit" type="submit" class="pr-primary" style="width:100%;margin-top:18px">{{ __('구매신청서 제출') }}</button>
                    </div>
                </fieldset>
            </form>
            <p id="pr-save-message" role="status" class="pr-status-message"></p>
        </section>
        <section class="field-card">
            <div class="pr-toolbar"><h2>{{ __('내 요청') }}</h2><button type="button" id="pr-refresh">{{ __('새로고침') }}</button></div>
            <div id="pr-my-requests" aria-live="polite"></div>
        </section>
        <section id="pr-mobile-detail" class="field-card" hidden aria-live="polite"></section>
    </main>
    @unless($embedded ?? false)@include('partials.field-app-nav')@endunless
</div>
<script>window.purchaseRequestConfig = {source: @json($purchaseSource ?? null), userId: @json(auth()->id()), initialId: @json(request()->integer('request') ?: null), roomId: @json($purchaseRoom->id ?? null), siteId: @json($selectedSite->id ?? null)};</script>
<script src="{{ asset('js/purchase-common.js') }}?v={{ substr(hash_file('sha256', public_path('js/purchase-common.js')), 0, 16) }}" defer></script>
<script src="{{ asset('js/purchase-image-marker.js') }}?v={{ substr(hash_file('sha256', public_path('js/purchase-image-marker.js')), 0, 16) }}" defer></script>
<script src="{{ asset('js/purchase-requests-mobile.js') }}?v={{ substr(hash_file('sha256', public_path('js/purchase-requests-mobile.js')), 0, 16) }}" defer></script>
</body>
</html>
