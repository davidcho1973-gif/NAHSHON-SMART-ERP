<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $site?->code ?: __('현장 선택') }} · {{ \App\Support\Org::name() }}</title>
    @include('partials.field-app-theme')
    <style>
        .site-shell{max-width:1100px;margin:auto;padding:24px}.site-head{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap}.site-head h1{margin:8px 0}.site-muted{color:#64748b;font-size:14px}.site-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:16px;margin:24px 0}.site-card{display:block;background:#fff;border:1px solid #dce5ee;border-radius:18px;padding:24px;text-decoration:none;color:#17283e}.site-card:hover{border-color:#4464ef;box-shadow:0 8px 26px #17283e0c}.site-card h2{font-size:20px;margin:8px 0}.site-code{color:#3656d9;font-weight:800;font-size:13px}.site-actions{display:flex;gap:12px;flex-wrap:wrap;margin-top:20px}.site-actions a,.site-back{color:#3656d9;text-decoration:none}.site-ai{display:block;border-radius:16px;padding:22px;background:#304fd5;color:#fff;text-decoration:none}.site-note{padding:18px;border-radius:14px;background:#edf2f8;font-size:14px}.site-disabled{opacity:.6}.site-head select{max-width:100%;padding:12px;border:1px solid #dce5ee;border-radius:12px;background:white;font-size:14px}@media(max-width:600px){.site-shell{padding:18px}.site-grid{grid-template-columns:1fr 1fr;gap:10px}.site-card{padding:18px}.site-card h2{font-size:18px}}
    </style>
</head>
<body class="field-app">
<main class="site-shell">
    <a class="site-back" href="{{ route('communication.index') }}">← {{ __('대화 목록') }}</a>
    <header class="site-head">
        @include('partials.lang-switch')
        <div><p class="site-code">{{ \App\Support\Org::name() }} · {{ __('현장별 업무') }}</p><h1>{{ $site?->name ?: __('현장을 선택하세요') }}</h1><p class="site-muted">{{ $site ? $site->code.' · '.__('이 현장의 대화와 자료를 모았습니다.') : __('배정받은 현장만 표시됩니다.') }}</p></div>
        @if($site)<form action="{{ route('site-workspaces.index') }}"><select aria-label="{{ __('현장 선택') }}" onchange="window.location.href=this.value"><option value="{{ route('site-workspaces.index') }}">{{ __('현장 목록') }}</option>@foreach($sites as $option)<option value="{{ route('site-workspaces.show', $option) }}" @selected($option->id === $site->id)>{{ $option->code }} · {{ $option->name }}</option>@endforeach</select><noscript><button>{{ __('현장 목록') }}</button></noscript></form>@endif
    </header>
    @if($site)
        <a class="site-ai" href="{{ route('communication.assistant.site', $site) }}">✦ <strong>{{ $site->code }} {{ __('AI에게 물어보기') }}</strong><br><small>{{ __('이 현장의 자료와 대화에서 답을 찾습니다.') }}</small></a>
        <div class="site-grid">
            <a class="site-card" href="{{ route('communication.index', ['site_id' => $site->id]) }}"><span class="site-code">01</span><h2>{{ __('대화') }}</h2><p class="site-muted">{{ $roomCounts[$site->id] ?? 0 }} {{ __('개 대화방') }}</p></a>
            <section class="site-card"><span class="site-code">02</span><h2>{{ __('업무') }}</h2><p class="site-muted">{{ __('구매 · 입고 · 현장 보고') }}</p><div class="site-actions">@if($canPurchase)<a href="{{ route('attendance-app.purchase-requests', ['site_id' => $site->id]) }}">{{ __('구매요청') }}</a>@endif @if(\App\Support\AccessPolicy::canManageSite($user))<a href="{{ url('/?'.http_build_query(['view'=>'opsroom', 'site'=>$site->code])) }}">{{ __('현장 업무') }}</a>@endif</div></section>
            @if($canDocuments)<a class="site-card" href="{{ route('document-intelligence.index', ['site_id'=>$site->id]) }}"><span class="site-code">03</span><h2>{{ __('자료') }}</h2><p class="site-muted">{{ $documentCounts[$site->id] ?? 0 }} {{ __('개 자료 · 올리기와 검색') }}</p></a>@else<section class="site-card site-disabled"><span class="site-code">03</span><h2>{{ __('자료') }}</h2><p class="site-muted">{{ __('문서함 열람 권한이 필요합니다.') }}</p></section>@endif
            @if($canBilling)<a class="site-card" href="{{ url('/?'.http_build_query(['view'=>'billing-admin', 'site'=>$site->code])) }}"><span class="site-code">04</span><h2>{{ __('기성') }}</h2><p class="site-muted">{{ __('공정 · 증빙 · 청구') }}</p></a>@else<section class="site-card site-disabled"><span class="site-code">04</span><h2>{{ __('기성') }}</h2><p class="site-muted">{{ __('기성 열람 권한이 필요합니다.') }}</p></section>@endif
        </div>
    @else
        <div class="site-grid">@forelse($sites as $option)<a class="site-card" href="{{ route('site-workspaces.show', $option) }}"><span class="site-code">{{ $option->code }}</span><h2>{{ $option->name }}</h2><p class="site-muted">{{ __('대화방') }} {{ $roomCounts[$option->id] ?? 0 }}@if($canDocuments) · {{ __('자료') }} {{ $documentCounts[$option->id] ?? 0 }}@endif</p><small>{{ $option->status === 'active' ? __('운영 중') : __('보관 현장') }}</small></a>@empty<p class="site-note">{{ __('배정된 현장이 없습니다. 관리자에게 현장 배정을 요청해 주세요.') }}</p>@endforelse</div>
        <div class="site-actions"><a href="{{ route('communication.index') }}">{{ __('회사 공통 · 개인 대화') }}</a><a href="{{ route('communication.assistant') }}">{{ __('권한 내 통합 AI · 기존 기록') }}</a></div>
        @if($user->access_role === 'super_admin')<p class="site-note">{{ __('현장 미지정 자료는 그대로 보존됩니다. 현장 확인 후 문서함에서 배정하세요.') }} <a href="{{ route('document-intelligence.index', ['site_id'=>'none', 'embed'=>1]) }}">{{ __('미지정 자료 확인') }}</a></p>@endif
    @endif
</main>
</body></html>
