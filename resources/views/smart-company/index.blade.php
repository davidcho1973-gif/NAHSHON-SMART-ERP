<!DOCTYPE html>
<html lang="ko">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <meta name="save-user" content="{{ auth()->id() }}">
  <script defer src="{{ asset('js/claim-save-safety.js') }}?v={{ filemtime(public_path('js/claim-save-safety.js')) }}"></script>
  <title>{{ \App\Support\Org::name() }} SMART ERP</title>
  {{-- 고객사 이름은 배포마다 다르다. 화면 스크립트가 이 하나만 보게 한다. --}}
  <script>window.ORG_NAME = @json(\App\Support\Org::name()); window.ORG_COLOR = @json(\App\Support\Org::color());</script>
  <meta name="description" content="{{ \App\Support\Org::name() }} 현장 통합 관리 시스템">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link
    href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap"
    rel="stylesheet">
  @include('partials.phosphor-icons')
  <script src="{{ asset('js/admin-shell.js') }}?v={{ filemtime(public_path('js/admin-shell.js')) }}" defer></script>
  <link rel="stylesheet" href="{{ asset('css/purchase-requests.css') }}?v={{ substr(hash_file('sha256', public_path('css/purchase-requests.css')), 0, 16) }}">
  <script src="{{ asset('js/purchase-common.js') }}?v={{ substr(hash_file('sha256', public_path('js/purchase-common.js')), 0, 16) }}" defer></script>
  <script src="{{ asset('js/admin-purchases.js') }}?v={{ substr(hash_file('sha256', public_path('js/admin-purchases.js')), 0, 16) }}" defer></script>
  <script src="{{ asset('js/admin-meetings.js') }}?v={{ filemtime(public_path('js/admin-meetings.js')) }}" defer></script>
  <script src="{{ asset('js/erp-history.js') }}?v={{ filemtime(public_path('js/erp-history.js')) }}" defer></script>
  <script src="{{ asset('js/wbs-schedule.js') }}?v={{ filemtime(public_path('js/wbs-schedule.js')) }}" defer></script>
  <script src="{{ asset('js/wbs-photos.js') }}?v={{ filemtime(public_path('js/wbs-photos.js')) }}" defer></script>
  <script src="{{ asset('js/guest-links.js') }}?v={{ filemtime(public_path('js/guest-links.js')) }}" defer></script>
    <script src="{{ asset('js/job-permissions.js') }}?v={{ filemtime(public_path('js/job-permissions.js')) }}" defer></script>
    <script src="{{ asset('js/admin-access.js') }}?v={{ filemtime(public_path('js/admin-access.js')) }}" defer></script>
    <script src="{{ asset('js/admin-attendance.js') }}?v={{ filemtime(public_path('js/admin-attendance.js')) }}" defer></script>
    <script src="{{ asset('js/admin-items.js') }}?v={{ filemtime(public_path('js/admin-items.js')) }}" defer></script>
    <script src="{{ asset('js/admin-material-receipts.js') }}?v={{ filemtime(public_path('js/admin-material-receipts.js')) }}" defer></script>
    <script src="{{ asset('js/admin-week-board.js') }}?v={{ filemtime(public_path('js/admin-week-board.js')) }}" defer></script>
    <script src="{{ asset('js/admin-section-drawings.js') }}?v={{ filemtime(public_path('js/admin-section-drawings.js')) }}" defer></script>
    <link rel="stylesheet" href="{{ asset('css/claim-record-studio.css') }}?v={{ filemtime(public_path('css/claim-record-studio.css')) }}">
    <script src="{{ asset('js/admin-claim-editor.js') }}?v={{ filemtime(public_path('js/admin-claim-editor.js')) }}" defer></script>
    <link rel="stylesheet" href="{{ asset('css/drawing-studio.css') }}?v={{ filemtime(public_path('css/drawing-studio.css')) }}">
    <script src="{{ asset('js/drawing-studio-core.js') }}?v={{ filemtime(public_path('js/drawing-studio-core.js')) }}" defer></script>
    <script src="{{ asset('js/drawing-studio.js') }}?v={{ filemtime(public_path('js/drawing-studio.js')) }}" defer></script>
    <script src="{{ asset('js/drawing-marker.js') }}?v={{ filemtime(public_path('js/drawing-marker.js')) }}" defer></script>
    <script src="{{ asset('js/claim-drawing-evidence.js') }}?v={{ filemtime(public_path('js/claim-drawing-evidence.js')) }}" defer></script>
    <script src="{{ asset('js/claim-line-workspace.js') }}?v={{ filemtime(public_path('js/claim-line-workspace.js')) }}" defer></script>
    <script src="{{ asset('js/admin-registers.js') }}?v={{ filemtime(public_path('js/admin-registers.js')) }}" defer></script>
    <script src="{{ asset('js/admin-crew.js') }}?v={{ filemtime(public_path('js/admin-crew.js')) }}" defer></script>
    <script src="{{ asset('js/admin-kakao.js') }}?v={{ filemtime(public_path('js/admin-kakao.js')) }}" defer></script>
    <script src="{{ asset('js/admin-employees.js') }}?v={{ filemtime(public_path('js/admin-employees.js')) }}" defer></script>
    <script src="{{ asset('js/admin-contracts.js') }}?v={{ filemtime(public_path('js/admin-contracts.js')) }}" defer></script>
    <script src="{{ asset('js/admin-billing.js') }}?v={{ filemtime(public_path('js/admin-billing.js')) }}" defer></script>
    <script src="{{ asset('js/admin-claim-evidence.js') }}?v={{ filemtime(public_path('js/admin-claim-evidence.js')) }}" defer></script>
    <script src="{{ asset('js/admin-applicants.js') }}?v={{ filemtime(public_path('js/admin-applicants.js')) }}" defer></script>
    <script src="{{ asset('js/admin-payprofiles.js') }}?v={{ filemtime(public_path('js/admin-payprofiles.js')) }}" defer></script>
    <script src="{{ asset('js/admin-sites.js') }}?v={{ filemtime(public_path('js/admin-sites.js')) }}" defer></script>
    <script src="{{ asset('js/admin-org.js') }}?v={{ filemtime(public_path('js/admin-org.js')) }}" defer></script>
    <script src="{{ asset('js/admin-messenger.js') }}?v={{ filemtime(public_path('js/admin-messenger.js')) }}" defer></script>
    <script src="{{ asset('js/admin-dailyreport.js') }}?v={{ filemtime(public_path('js/admin-dailyreport.js')) }}" defer></script>
    <script src="{{ asset('js/admin-sitecost.js') }}?v={{ filemtime(public_path('js/admin-sitecost.js')) }}" defer></script>
    <script src="{{ asset('js/admin-equipment-checks.js') }}?v={{ filemtime(public_path('js/admin-equipment-checks.js')) }}" defer></script>
    <script src="{{ asset('js/admin-correspondence.js') }}?v={{ filemtime(public_path('js/admin-correspondence.js')) }}" defer></script>
    <script src="{{ asset('js/smart-language.js') }}?v={{ substr(hash_file('sha256', public_path('js/smart-language.js')), 0, 16) }}" defer></script>
  <link rel="stylesheet" href="{{ asset('css/smart-company.css') }}">
  {{-- 대표 색은 고객이 화면(조직 설정)에서 고른다. 파일에 박아 두면 고객마다
       CSS 가 갈라져서, 한 곳을 고쳐 전부에 반영할 길이 막힌다.
       밝은 테마 규칙보다 뒤에 와야 두 테마 모두에서 이긴다. --}}
  <style>
    /* Author display rules must not override permission-driven hidden state. */
    [data-view][hidden], [data-mobile-view][hidden], .nav-section[hidden] { display: none !important; }
    .nav-sub.permission-standalone { display: block; }
    :root, body[data-theme="light"], body[data-theme="dark"] {
      --brand-primary: {{ \App\Support\Org::color() }};
      --brand-primary-dim: {{ \App\Support\Org::colorDim() }};
    }
  </style>
  <style>

    .context-switcher {
      background: var(--surface);
      border: 1px solid var(--border-color);
      color: var(--text-primary);
      padding: 6px 12px;
      border-radius: 8px;
      font-size: 13px;
      font-weight: 600;
      cursor: pointer;
      outline: none;
      transition: all 0.2s ease;
      font-family: inherit;
    }
    .context-switcher:hover {
      border-color: var(--primary-color);
    }


    .language-switcher-wrap {
      display: flex;
      align-items: center;
      gap: 8px;
      background: var(--bg-base);
      border: 1px solid var(--border-subtle);
      border-radius: var(--radius-md);
      padding: 4px 8px;
      flex-shrink: 0;
    }
    .language-switcher-label {
      color: var(--text-tertiary);
      font-size: 11px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: .04em;
    }
    .language-switcher {
      background: transparent;
      border: none;
      color: var(--text-primary);
      font-size: 12px;
      font-weight: 700;
      outline: none;
      cursor: pointer;
    }
    .language-switcher option {
      background: #1e2030;
      color: #e2e8f0;
    }
  </style>
</head>

<body>
  <script>
    (function() {
      try {
        var pref = localStorage.getItem('smartCompanyThemePreference') || 'auto';
        var theme = pref === 'auto' && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : (pref === 'auto' ? 'light' : pref);
        document.body.setAttribute('data-theme', theme);
      } catch (e) {
        // ignore storage errors
      }
    })();
  </script>
  @php
    $authUser = $authUser ?? [
      'name' => 'ERP User',
      'email' => '',
      'role' => 'ERP User',
      'initials' => 'ER',
    ];
  @endphp
  <div class="erp-layout">
    <aside class="sidebar">
      <div class="sidebar-brand">
        {{-- 로고 자리. 그림을 올리지 않았으면 이름에서 뽑은 머리글자를 쓴다 --}}
        @if (\App\Support\Org::hasLogo())
          <img class="brand-logo brand-logo-image" src="{{ route('org.logo') }}?v={{ \App\Support\Org::logoVersion() }}" alt="{{ \App\Support\Org::name() }}">
        @else
          <div class="brand-logo">{{ \App\Support\Org::initials() }}</div>
        @endif
        <div class="brand-name">
          <span class="title">{{ \App\Support\Org::name() }}</span>
          <span class="subtitle">SMART ERP</span>
        </div>
      </div>
      <div class="sidebar-scroll">
        <nav class="sidebar-nav">
          <div class="nav-section">
            <div class="nav-section-title">오늘</div>
            <ul class="nav-list">
              <li class="nav-item active" data-view="dashboard" id="nav-dashboard" data-group="g-today">
                <i class="ph ph-squares-four"></i><span>대시보드</span>
              </li>
            <ul class="nav-sub" data-sub="g-today">
              <li class="nav-item nav-child" data-view="command" id="nav-command">
                <i class="ph ph-command" style="color:#38bdf8"></i><span>AI 현장 지휘실</span>
              </li>
            </ul>
              <li class="nav-item" data-view="alerts" id="nav-alerts">
                <i class="ph ph-bell-ringing" style="color:#f97316"></i><span>알림</span><span class="nav-badge alert" id="alert-unread-badge" style="background:#ef4444">0</span>
              </li>
            </ul>
          </div>
          <div class="nav-section">
            <div class="nav-section-title">현장</div>
            <ul class="nav-list">
              {{-- 공정 관리 = 이번 주 작업판. 현장이 매일 만지는 것이 먼저다. 원청 보고용
                   정식 공정표는 하위 메뉴로 — 사장 지시(2026-09-23): 「원청 보고용은 신경 쓰지 마,
                   우리한테 필요한 것만. 매일 살아 움직이는 공정표」. --}}
              <li class="nav-item" data-view="week-board" id="nav-week-board" data-group="g-site">
                <i class="ph ph-calendar-check" style="color:#16a34a"></i><span>공정 관리</span>
              </li>
            <ul class="nav-sub" data-sub="g-site">
              <li class="nav-item nav-child" data-view="section-drawings" id="nav-section-drawings">
                <i class="ph ph-map-trifold" style="color:#0891b2"></i><span>공정별 도면</span>
              </li>
              <li class="nav-item nav-child" data-view="wbs" id="nav-wbs">
                <i class="ph ph-tree-structure" style="color:#7c3aed"></i><span>정식 공정표 (원청용)</span><span class="nav-badge alert" id="wbs-ai-badge" style="background:#7c3aed;display:none">AI</span>
              </li>
              <li class="nav-item nav-child" data-view="opsroom" id="nav-opsroom">
                <i class="ph ph-broadcast" style="color:#22c55e"></i><span>현장 상황실</span>
              </li>
              <li class="nav-item nav-child" data-view="daily-report" id="nav-daily-report">
                <i class="ph ph-paper-plane-tilt" style="color:#0ea5e9"></i><span>일일 보고</span>
              </li>
              <li class="nav-item nav-child" data-view="correspondence" id="nav-correspondence">
                <i class="ph ph-envelope-simple" style="color:#64748b"></i><span>서신 원장</span>
              </li>
            </ul>
              <li class="nav-item" data-view="safety" id="nav-safety">
                <i class="ph ph-shield-check"></i><span>작업안전</span><span class="nav-badge alert" id="alert-badge">5</span>
              </li>
              <li class="nav-item" data-view="attendance-logs" id="nav-attendance-logs" data-group="g-att">
                <i class="ph ph-clock"></i><span>출퇴근</span>
              </li>
            <ul class="nav-sub" data-sub="g-att">
              <li class="nav-item nav-child" data-view="my-attendance" id="nav-my-attendance">
                <i class="ph ph-user-circle"></i><span>내 출퇴근 기록</span>
              </li>
            </ul>
            </ul>
          </div>
          <div class="nav-section">
            <div class="nav-section-title">사람</div>
            <ul class="nav-list">
              <li class="nav-item" data-view="hr" id="nav-hr" data-group="g-hr">
                <i class="ph ph-users"></i><span>인원</span>
              </li>
            <ul class="nav-sub" data-sub="g-hr">
              <li class="nav-item nav-child" data-view="employee-admin" id="nav-employee-admin">
                <i class="ph ph-identification-card"></i><span>직원 등록 · 관리</span>
              </li>
              <li class="nav-item nav-child" data-view="applicant-admin" id="nav-applicant-admin">
                <i class="ph ph-user-plus"></i><span>입사지원 · 온보딩</span>
              </li>
              <li class="nav-item nav-child" data-view="access-control" id="nav-access-control">
                <i class="ph ph-lock-key"></i><span>계정 · 권한 관리</span>
              </li>
            </ul>
              <li class="nav-item" data-view="payroll" id="nav-payroll" data-group="g-pay">
                <i class="ph ph-coins"></i><span>급여 / 정산</span>
              </li>
            <ul class="nav-sub" data-sub="g-pay">
              <li class="nav-item nav-child" data-view="pay-profiles" id="nav-pay-profiles">
                <i class="ph ph-sliders"></i><span>임금 프로필</span>
              </li>
            </ul>
            </ul>
          </div>
          <div class="nav-section">
            <div class="nav-section-title">물자 · 돈</div>
            <ul class="nav-list">
              <li class="nav-item" data-view="inventory" id="nav-inventory" data-group="g-inv">
                <i class="ph ph-package"></i><span>자재 · 장비</span>
              </li>
            <ul class="nav-sub" data-sub="g-inv">
              @if(\App\Support\PurchaseAccess::hasBuyerPermission(auth()->user()))
              <li class="nav-item nav-child" data-view="purchase-requests" id="nav-purchase-requests">
                <i class="ph ph-shopping-cart"></i><span>구매 요청</span>
              </li>
              @endif
              <li class="nav-item nav-child" data-view="material-receipts" id="nav-material-receipts">
                <i class="ph ph-truck-trailer"></i><span>자재 입고</span>
              </li>
              <li class="nav-item nav-child" data-view="item-master" id="nav-item-master">
                <i class="ph ph-list-bullets"></i><span>품목 · 분류</span>
              </li>
              <li class="nav-item nav-child" data-view="equipment-checks" id="nav-equipment-checks">
                <i class="ph ph-clipboard-text" style="color:#dc2626"></i><span>장비 사용 점검</span>
              </li>
              <li class="nav-item nav-child" data-view="boq" id="nav-boq">
                <i class="ph ph-calculator"></i><span>물량 / BOQ</span>
              </li>
              <li class="nav-item nav-child" data-view="vendors" id="nav-vendors">
                <i class="ph ph-shopping-cart"></i><span>구매 / 렌트</span>
              </li>
              <li class="nav-item nav-child" data-view="vehicle" id="nav-vehicle">
                <i class="ph ph-truck"></i><span>차량 관리</span>
              </li>
              <li class="nav-item nav-child" data-view="housing" id="nav-housing">
                <i class="ph ph-house-line"></i><span>숙소 관리</span>
              </li>
            </ul>
              <li class="nav-item" data-view="finance" id="nav-finance">
                <i class="ph ph-chart-line"></i><span>재무</span>
              </li>
              <li class="nav-item" data-view="billing-admin" id="nav-billing-admin">
                <i class="ph ph-hand-coins"></i><span>기성 청구 · 수금</span>
              </li>
              <li class="nav-item" data-view="site-cost" id="nav-site-cost">
                <i class="ph ph-scales"></i><span>현장 손익</span>
              </li>
            </ul>
          </div>
          <div class="nav-section">
            <div class="nav-section-title">문서</div>
            <ul class="nav-list">
              <li class="nav-item" data-view="document-hub" id="nav-document-hub" data-group="g-doc">
                <i class="ph ph-files" style="color:#2563eb"></i><span>문서함</span>
              </li>
            <ul class="nav-sub" data-sub="g-doc">
              <li class="nav-item nav-child" data-view="docs" id="nav-docs">
                <i class="ph ph-folders" style="color:#818cf8"></i><span>문서통합관리</span>
              </li>
              <li class="nav-item nav-child" data-view="email-ai" id="nav-email-ai">
                <i class="ph ph-envelope-simple-open" style="color:#087be6"></i><span>회사 이메일 분석함</span>
              </li>
              <li class="nav-item nav-child" data-view="contract-admin" id="nav-contract-admin">
                <i class="ph ph-file-text"></i><span>원청 계약 · 서류</span>
              </li>
              <li class="nav-item nav-child" data-view="submittals" id="nav-submittals">
                <i class="ph ph-clipboard-text"></i><span>제출물 대장</span>
              </li>
            </ul>
            </ul>
          </div>
          <div class="nav-section">
            <div class="nav-section-title">설정</div>
            <ul class="nav-list">
              @if(in_array(auth()->user()?->access_role, \App\Services\Admin\CrewSetupService::VIEW_ROLES, true))
              <li class="nav-item" data-view="crew-setup" id="nav-crew-setup"><i class="ph ph-users-three"></i><span>회사·팀 등록</span></li>
              @if(in_array(auth()->user()?->access_role, \App\Support\AccessPolicy::SYSTEM_ROLES, true))
              <li class="nav-item" data-view="kakao-reminders"><i class="ph ph-chat-circle-dots"></i><span>카카오 업무 알림</span></li>
              @endif
              @endif
              <li class="nav-item" data-view="site-admin" id="nav-site-admin">
                <i class="ph ph-map-pin"></i><span>현장 · 프로젝트</span>
              </li>
              <li class="nav-item" data-view="org-settings" id="nav-org-settings" data-group="g-set">
                <i class="ph ph-gear"></i><span>조직 설정</span>
              </li>
            <ul class="nav-sub" data-sub="g-set">
              <li class="nav-item nav-child" data-view="messenger" id="nav-messenger">
                <i class="ph ph-chat-circle-text"></i><span>메신저 (채팅방)</span>
              </li>
              <li class="nav-item nav-child" data-view="messenger-admin" id="nav-messenger-admin">
                <i class="ph ph-gear-six"></i><span>메신저 관리</span>
              </li>
            </ul>
            </ul>
          </div>
        </nav>
      </div>
      <div class="sidebar-footer">
        <a href="{{ route('user-manual') }}" style="display:block;padding:8px 4px;margin-bottom:8px;color:var(--text-secondary);font-size:13px;text-decoration:none"><i class="ph ph-book-open"></i> 사용자 설명서</a>
        <div class="user-block">
          <div class="user-avatar">{{ $authUser['initials'] }}</div>
          <div class="user-details">
            <div class="user-name">{{ $authUser['name'] }}</div>
            <div class="user-role">{{ $authUser['role'] }}</div>
          </div>
          <i class="ph ph-caret-right" style="color:var(--text-tertiary)"></i>
        </div>
      </div>
    </aside>

    <nav class="mobile-tabbar" aria-label="Mobile primary navigation">
      <button class="mobile-tabbar-item" type="button" data-mobile-view="attendance" aria-label="출퇴근 현황">
        <i class="ph ph-clock"></i>
        <span>출퇴근 현황</span>
      </button>
      <button class="mobile-tabbar-item" type="button" data-mobile-view="messages" aria-label="알림 센터">
        <i class="ph ph-chat-circle-text"></i>
        <span>알림 센터</span>
      </button>
      <button class="mobile-tabbar-item mobile-tabbar-more" id="mobile-more-button" type="button" aria-label="More" aria-expanded="false">
        <span class="mobile-more-icon">
          <span class="mobile-more-mark" aria-hidden="true"><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span></span>
        </span>
        <span>More</span>
      </button>
      <button class="mobile-tabbar-item" type="button" data-mobile-view="schedule" aria-label="공정 관리">
        <i class="ph ph-calendar"></i>
        <span>공정 관리</span>
      </button>
      <button class="mobile-tabbar-item" type="button" data-mobile-view="receipts" aria-label="재무">
        <i class="ph ph-receipt"></i>
        <span>재무</span>
      </button>
    </nav>

    <div class="mobile-more-backdrop" id="mobile-more-backdrop" hidden>
      <section class="mobile-more-sheet" role="dialog" aria-modal="true" aria-labelledby="mobile-more-title">
        <div class="mobile-more-handle" aria-hidden="true"></div>
        <div class="mobile-more-header">
          <h2 id="mobile-more-title">More</h2>
          <button class="mobile-more-close" type="button" data-mobile-more-close aria-label="Close More">
            <span aria-hidden="true">&times;</span>
          </button>
        </div>
        <div class="mobile-more-grid">
          <button class="mobile-more-tile" type="button" data-mobile-view="dashboard"><i class="ph ph-squares-four"></i><span>대시보드</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="command"><i class="ph ph-command"></i><span>AI 현장 지휘실</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="alerts"><i class="ph ph-bell-ringing"></i><span>알림</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="week-board"><i class="ph ph-calendar-check"></i><span>공정 관리 (작업판)</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="section-drawings"><i class="ph ph-map-trifold"></i><span>공정별 도면</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="wbs"><i class="ph ph-tree-structure"></i><span>정식 공정표</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="opsroom"><i class="ph ph-broadcast"></i><span>현장 상황실</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="safety"><i class="ph ph-shield-check"></i><span>작업안전</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="attendance-logs"><i class="ph ph-clock"></i><span>출퇴근</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="my-attendance"><i class="ph ph-user-circle"></i><span>내 출퇴근 기록</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="hr"><i class="ph ph-users"></i><span>인원</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="employee-admin"><i class="ph ph-identification-card"></i><span>직원 등록 · 관리</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="applicant-admin"><i class="ph ph-user-plus"></i><span>입사지원 · 온보딩</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="access-control"><i class="ph ph-lock-key"></i><span>계정 · 권한 관리</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="payroll"><i class="ph ph-coins"></i><span>급여 / 정산</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="pay-profiles"><i class="ph ph-sliders"></i><span>임금 프로필</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="inventory"><i class="ph ph-package"></i><span>자재 · 장비</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="material-receipts"><i class="ph ph-truck-trailer"></i><span>자재 입고</span></button>
          @if(\App\Support\PurchaseAccess::hasBuyerPermission(auth()->user()))
          <button class="mobile-more-tile" type="button" data-mobile-view="purchase-requests"><i class="ph ph-shopping-cart"></i><span>구매 요청</span></button>
          @endif
          <button class="mobile-more-tile" type="button" data-mobile-view="item-master"><i class="ph ph-list-bullets"></i><span>품목 · 분류</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="boq"><i class="ph ph-calculator"></i><span>물량 / BOQ</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="vendors"><i class="ph ph-shopping-cart"></i><span>구매 / 렌트</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="vehicle"><i class="ph ph-truck"></i><span>차량 관리</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="housing"><i class="ph ph-house-line"></i><span>숙소 관리</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="finance"><i class="ph ph-chart-line"></i><span>재무</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="document-hub"><i class="ph ph-files"></i><span>문서함</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="docs"><i class="ph ph-folders"></i><span>문서통합관리</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="contract-admin"><i class="ph ph-file-text"></i><span>원청 계약 · 서류</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="submittals"><i class="ph ph-clipboard-text"></i><span>제출물 대장</span></button>
          @if(in_array(auth()->user()?->access_role, \App\Services\Admin\CrewSetupService::VIEW_ROLES, true))
          <button class="mobile-more-tile" type="button" data-mobile-view="crew-setup"><i class="ph ph-users-three"></i><span>회사·팀 등록</span></button>
          @if(in_array(auth()->user()?->access_role, \App\Support\AccessPolicy::SYSTEM_ROLES, true))
          <button class="mobile-more-tile" type="button" data-mobile-view="kakao-reminders"><i class="ph ph-chat-circle-dots"></i><span>카카오 업무 알림</span></button>
          @endif
          @endif
          <button class="mobile-more-tile" type="button" data-mobile-view="site-admin"><i class="ph ph-map-pin"></i><span>현장 · 프로젝트</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="org-settings"><i class="ph ph-gear"></i><span>조직 설정</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="messenger"><i class="ph ph-chat-circle-text"></i><span>메신저</span></button>
          <button class="mobile-more-tile" type="button" data-mobile-view="messenger-admin"><i class="ph ph-chat-circle-text"></i><span>메신저 관리</span></button>
          <button class="mobile-more-tile mobile-more-tile-accent" type="button" data-mobile-action="scanner"><i class="ph ph-magic-wand"></i><span>AI 스캔등록</span></button>
        </div>
      </section>
    </div>

    <main class="main-content">
      <header class="topbar">
        <div class="topbar-left" style="display:flex;align-items:center;gap:0;">
          {{-- 현장 전환기. 색을 코드에 박지 않고 테마 변수를 쓴다 — 예전에는 선택
               목록 배경이 어두운 색으로 고정돼 있어서, 밝은 테마에서 열면 어두운 바탕에
               어두운 글자가 겹쳐 아무것도 안 보였다(테두리·바탕도 어두운 상단바 기준이었다). --}}
          <div class="site-switcher">
            <span>📍 현장</span>
            @if($singleAssignedSite ?? false)<strong>{{ $siteNames[$initialSiteCode] }}</strong>@endif
            <select id="project-context-switcher" @if($singleAssignedSite ?? false) hidden @endif onchange="window.setProjectContext(this.value)">
               <option value="ALL" @selected(($initialSiteCode ?? 'ALL') === 'ALL')>{{ $siteNames['ALL'] }}</option>
               @foreach (($siteOptions ?? []) as $site)
                 <option value="{{ $site['code'] }}" @selected(($initialSiteCode ?? 'ALL') === $site['code']) data-setup-pending="{{ ($site['setup_pending'] ?? false) ? 'true' : 'false' }}">{{ $site['label'] }}</option>
               @endforeach
            </select>
          </div>
          <div class="breadcrumbs" style="margin-left: 14px; border-left: 1px solid var(--border-color); padding-left: 14px;">
            <button type="button" class="btn-secondary" onclick="window.erpBack()" aria-label="이전 화면으로 돌아가기" style="padding:4px 8px;margin-right:8px"><i class="ph ph-arrow-left" aria-hidden="true"></i></button>
            <span>{{ \App\Support\Org::name() }}</span>
            <i class="ph ph-caret-right"></i>
            <span class="active-crumb" id="breadcrumb-current">Overview</span>
          </div>
        </div>
        <div class="topbar-right">
          <div class="language-switcher-wrap">
            <span class="language-switcher-label">Language</span>
            <select id="language-switcher" class="language-switcher" aria-label="Language selector" data-no-i18n>
              <option value="ko">한국어</option>
              <option value="en">English</option>
              <option value="es">Español</option>
            </select>
          </div>
          <div class="search-container">
            <i class="ph ph-magnifying-glass"></i>
            <input type="text" placeholder="인원, 장비, 거래ID 검색..." class="global-search" id="global-search-input">
            <span class="shortcut">⌘K</span>
          </div>
          <div class="topbar-actions">
            @if ($companySwitcher ?? null)
              {{-- 회사 전환. 여러 법인을 오가는 사람만 보인다 — 고를 것이 하나면 감춘다. --}}
              <form method="POST" action="{{ route('company.switch') }}" style="margin:0">
                @csrf
                <select name="company_id" onchange="this.form.submit()" aria-label="회사 전환"
                  style="padding:6px 10px;border-radius:8px;border:1px solid var(--border-strong);
                         background:var(--bg-elevated);color:var(--text-primary);font-size:12px;cursor:pointer">
                  @foreach ($companySwitcher['companies'] as $company)
                    <option value="{{ $company['id'] }}" @selected($companySwitcher['current'] === $company['id'])>
                      {{ $company['name'] }}
                    </option>
                  @endforeach
                </select>
              </form>
            @endif
            <button class="btn-primary" id="btn-global-commute" title="내 출퇴근 등록" onclick="window.openMyCommuteModal()" style="display:inline-flex; align-items:center; gap:6px; padding:6px 12px; font-size:12px; font-weight:600; border-radius:8px; border:none; background:var(--brand-primary); color:white; cursor:pointer; margin-right:8px;">
              <i class="ph ph-clock" style="font-size:14px;"></i>
              <span>내 출퇴근</span>
            </button>
            <button class="icon-btn" id="btn-notifications" title="알림">
              <i class="ph ph-bell"></i>
              <span class="status-dot"></span>
            </button>
            <button class="icon-btn" id="btn-settings" title="설정">
              <i class="ph ph-gear"></i>
            </button>
          </div>
          <div class="account-menu-wrap">
            <button class="account-button" id="account-menu-button" type="button" aria-expanded="false">
              <span class="account-avatar">{{ $authUser['initials'] }}</span>
              <span>{{ $authUser['name'] }}</span>
              <i class="ph ph-caret-down"></i>
            </button>
            <div class="account-dropdown" id="account-dropdown" hidden>
              <div class="account-dropdown-section">
                <div class="account-dropdown-label">Current Company</div>
                <div class="account-company">
                  <span class="account-company-icon"><i class="ph ph-buildings"></i></span>
                  <div>
                    <div class="account-company-name">{{ \App\Support\Org::name() }}</div>
                    <div class="account-company-sub">Your Company</div>
                  </div>
                </div>
              </div>
              <div class="account-menu-group">
                <div class="account-menu-heading">My Profile</div>
                <button class="account-menu-item" type="button" data-account-view="profile">
                  <i class="ph ph-user-circle"></i><span>View Profile</span>
                </button>
                <button class="account-menu-item" type="button" data-account-view="profile-update">
                  <i class="ph ph-identification-card"></i><span>Update Profile</span>
                </button>
                <button class="account-menu-item" type="button" data-account-view="ui-settings">
                  <i class="ph ph-sliders-horizontal"></i><span>UI Settings</span>
                </button>
                <a class="account-menu-item" href="{{ route('password.setup') }}">
                  <i class="ph ph-lock-key"></i><span>이메일 비밀번호 설정 / Password</span>
                </a>
              </div>
              <div class="account-menu-group">
                <button class="account-menu-item" type="button" data-account-logout>
                  <i class="ph ph-sign-out"></i><span>Logout ({{ $authUser['name'] }})</span>
                </button>
              </div>
            </div>
          </div>
        </div>
      </header>
      <div class="page-container" id="page-container"></div>
    </main>
  </div>

  <script>
    // 서버가 SPA 에 넘기는 값은 이 한 곳뿐이다(본체는 public/js/erp-app.js, 캐시됨).
    window.ERP_BOOT = {
      initialSiteCode: @json($initialSiteCode ?? 'ALL'),
      singleAssignedSite: @json($singleAssignedSite ?? false),
      siteNames: @json($siteNames ?? ['ALL' => 'Global']),
      siteDbIds: @json(collect($siteOptions ?? [])->pluck('id', 'code')),
      authUser: @json($authUser),
      logoutUrl: @json(route('logout')),
      purchaseCanBuy: @json(\App\Support\PurchaseAccess::canBuy(auth()->user())),
      meetingAllowed: @json(\App\Services\Ops\MeetingAccess::allowed(auth()->user())),
      opsPhotoUrl: @json(route('ops.photo')),
    };
  </script>
  <script src="{{ asset('js/wbs-cost-summary.js') }}?v={{ substr(hash_file('sha256', public_path('js/wbs-cost-summary.js')), 0, 16) }}"></script>
  <script src="{{ asset('js/erp-app.js') }}?v={{ substr(hash_file('sha256', public_path('js/erp-app.js')), 0, 16) }}"></script>

  <!-- Document Modal UI -->
  <div id="doc-modal" class="doc-modal">
    <div class="doc-modal-content">
      <div class="doc-modal-header">
        <div class="doc-modal-title"><i class="ph ph-file-text" style="color:var(--brand-primary);font-size:20px"></i>
          LGES AZ Plant 장비설치 마스터 실행계획서</div>
        <button class="doc-modal-close" onclick="closeProjectDoc()"><i class="ph ph-x"></i></button>
      </div>
      <div class="doc-modal-body md-content" id="doc-modal-body">
        <!-- Markdown Data -->
        <h1>LGES AZ Plant 배터리 제조 장비 설치 마스터 실행계획서 (Project Execution Plan)</h1>

        <h2>1. 프로젝트 개요 (Project Overview)</h2>
        <p>본 실행계획서는 LG Energy Solution (LGES) AZ Plant의 배터리 제조 라인 장비 반입, 조립, 설치 및 시운전을 위한 마스터 계획서입니다. NFF 46-Series 장비
          스펙과 각 벤더의 설치 매뉴얼(PPTX/PDF) 텍스트 분석 데이터를 바탕으로 전체 설치 작업을 통제하고 단계별 실행 방안을 확립하여 안전하고 체계적인 라인 셋업을 목표로 합니다.</p>

        <h3>1.1 대상 공정 및 라인 구성 (NFF 46-Series Process)</h3>
        <p>설치 대상은 크게 3가지 주요 배터리 제조 공정으로 나뉘며, 각 공정별 하위 장비군과 환경 제어 기기로 세분화됩니다.</p>
        <ul>
          <li><strong>100. Winder (권취 공정)</strong>: 젤리롤(Jelly Roll) 제조 영역. AZ #1 라인 기준 12대의 Winder Machine (#1-1 ~
            #1-12) 구성.</li>
          <li><strong>200. Assembly (조립 공정)</strong>: NFF Cell Assembly Line (Zone 1 & Zone 2)</li>
          <li><strong>300. Formation (활성화 공정)</strong>: 전극 활성화, 디개싱 및 품질 검사 영역</li>
        </ul>

        <hr>

        <h2>2. 사전 준비 및 EHS (환경·보건·안전)</h2>
        <p>모든 장비 반입 및 설치는 현장 지정 안전수칙(ESAZ Safety Manual) 및 승인된 기본 안전 준수(Basic Safety Prevention) 지침에 기반하여 수행됩니다.</p>

        <h3>2.1 사이트 공통 철칙 (Basic Safety Prevention)</h3>
        <ul>
          <li><strong>의무 교육</strong>: 교육(training) 미이수자의 장비 컨트롤 절대 금지.</li>
          <li><strong>보호구 착용</strong>: 설치 구역 내 하드햇, 안전화, 보안경 착용 필수.</li>
          <li><strong>Interlock 통제</strong>: 안전용 전자 인터락 장치의 임의 해제 금지 (유지보수 목적 제외).</li>
          <li><strong>P&P Gripper 접근 금지</strong>: 작동 중인 체인, 컨베이어 영역 무단 투입 금지.</li>
        </ul>

        <h3>2.2 장비 접지 및 전원 차단 통제</h3>
        <ul>
          <li><strong>접지(Grounding)</strong>: 기계 기구 및 전자 측정 장치의 접지 상태 항시 유지.</li>
          <li><strong>LOTO (Lockout/Tagout)</strong>: 모터 교체 또는 전장 커넥터 결합 시 전원(Power) 차단 상태 집중 확인.</li>
        </ul>

        <h3>2.3 중장비 안전 통제 (Heavy Equipment EHS)</h3>
        <ul>
          <li><strong>지게차 및 텔레핸들러 운용</strong>: 실내/외 하역 및 이송 시 전담 스팟터(Spotter) 1인 필수 배치.</li>
          <li><strong>크레인 (Mobile Crane)</strong>: 출입 통제 바리케이드 확립 및 규정 신호수 배치, 풍속계(10m/s) 확인.</li>
        </ul>

        <hr>

        <h2>3. 장비 반입 및 양중 계획 (Move-In & Rigging Plan)</h2>

        <h3>3.1 팩토리(Factory) 게이트 진입 규정</h3>
        <ul>
          <li><strong>Zone 1 장비군</strong>: 폭 4.5m 이상. <strong>Gate 7 (4.5m x 4.5m)</strong> 활용.</li>
          <li><strong>Zone 2 장비군</strong>: 폭 4.0m 이하. <strong>Gate 8 (4.0m x 3.5m)</strong> 활용.</li>
        </ul>

        <h3>3.2 투입 예상 중장비 (Heavy Equipment)</h3>
        <ul>
          <li><strong>Winder</strong>: 초정밀 진동 통제를 위한 10~20톤급 에어캐스터(Air Casters) 및 머신 스케이트 적용.</li>
          <li><strong>Assembly</strong>: 좁은 구역에서의 세밀한 부품 조립을 위한 전동 스태커 및 전동 시저 리프트 운용.</li>
        </ul>

        <hr>

        <h2>4. 공정별 세부 설치 계획 (Installation Plan by Process)</h2>

        <h3>4.1 [STAGE 1] Winder 공정 </h3>
        <ul>
          <li><strong>주요 설치 시퀀스</strong>: Lay-down Area 수령 ➔ Air Caster 이동 ➔ Docking ➔ Leveling ➔ Anchoring</li>
          <li><strong>권취기 기계 연결</strong>: <strong>샤프트 핀(Shaft Pin)과 커플링(Coupling) 결합</strong>을 선행하여 동력 축 일치.</li>
          <li><strong>레벨링 오차 기준</strong>: 1차 Rough(±5mm) ➔ 2차 Final(<strong>±0.5mm</strong>) 이내 정밀 교정.</li>
        </ul>

        <h3>4.2 [STAGE 2] Assembly 공정 (NFF Cell Assembly Line)</h3>
        <ul>
          <li><strong>Zone 1 기준 설비</strong>: <strong>[CAN LOADER]</strong> 머신을 축(Datum)으로 지정.</li>
          <li><strong>Zone 2 기준 설비</strong>: <strong>[IOU]</strong> 머신을 축(Datum)으로 지정, 좌/우 순차 조립 전개.</li>
          <li><strong>설치 유의사항</strong>: 1, 2차 레벨링 공차가 완벽히 측정된 직후에만 바닥 타공 및 팩다운(Anchoring) 진행.</li>
        </ul>

        <hr>

        <h2>5. 검사 및 전기 연동 (Interconnection & Inspection)</h2>

        <h3>5.1 전기(Electrical) 연동 타겟</h3>
        <ul>
          <li>Turn Table 상/하단 케이블 및 Eject Conveyor의 EtherCAT, Limit Sensor 통신선 체결.</li>
        </ul>

        <h3>5.2 벤더 마감 이관 절차</h3>
        <p>모든 설비가 정상 가동 범위(±0.5mm) 내에 들어오면, LGES 파견 엔지니어 및 벤더 합동으로 Punch Item 보완 후 검수 및 이관(Hand-over) 승인을 진행합니다.</p>
      </div>
    </div>
  </div>

  <!-- Personnel Integrated Card Modal -->
  <div class="doc-modal" id="personnel-card-modal" style="z-index:9998;">
    <div class="doc-modal-content"
      style="max-width:560px; background:var(--bg-panel); padding:0; border-radius:var(--radius-lg); overflow:hidden;">
      <div
        style="display:flex;justify-content:space-between;align-items:center;padding:18px 24px;border-bottom:1px solid var(--border-strong);background:var(--bg-surface-elevated);">
        <h3 style="margin:0;font-size:17px;display:flex;align-items:center;gap:8px;"><i
            class="ph ph-identification-card" style="color:var(--brand-primary);font-size:22px;"></i> 인원 통합 카드</h3>
        <button class="icon-btn" onclick="document.getElementById('personnel-card-modal').classList.remove('active')"><i
            class="ph ph-x"></i></button>
      </div>
      <div id="personnel-card-body" style="padding:24px;overflow-y:auto;max-height:75vh;">
        <div style="text-align:center;padding:40px;color:var(--text-tertiary)"><i class="ph ph-spinner ph-spin"
            style="font-size:32px;"></i><br>로딩중...</div>
      </div>
      <div
        style="padding:14px 24px;border-top:1px solid var(--border-subtle);display:flex;gap:10px;justify-content:flex-end;background:var(--bg-surface);">
        <select id="personnel-status-select"
          style="padding:7px 12px;border-radius:var(--radius-md);border:1px solid var(--border-strong);background:var(--bg-body);color:var(--text-primary);font-size:13px;">
          <option value="active">🟢 파견중</option>
          <option value="on_leave">🟡 귀국</option>
          <option value="terminated">🔴 퇴사</option>
        </select>
        <button class="btn-primary" id="btn-personnel-status-save" onclick="window.savePersonnelStatus()"><i
            class="ph ph-floppy-disk"></i> 상태 저장</button>
        <button class="btn-secondary"
          onclick="document.getElementById('personnel-card-modal').classList.remove('active')">닫기</button>
      </div>
    </div>
  </div>

  <!-- Quick Action Command Center Modal -->
  <div class="doc-modal" id="quick-action-modal" style="z-index:10000;">
    <div class="doc-modal-content"
      style="max-width: 540px; background:var(--bg-panel); padding: 24px; border-radius:var(--radius-lg); position:relative;">
      <div
        style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px; border-bottom:1px solid var(--border-strong); padding-bottom:12px;">
        <h3 style="margin:0; font-size:18px; display:flex; align-items:center; gap:8px;"><i class="ph ph-lightning"
            style="color:var(--brand-primary); font-size:24px;"></i> 퀵 액션 커맨드 센터</h3>
        <button class="icon-btn" onclick="document.getElementById('quick-action-modal').classList.remove('active')"><i
            class="ph ph-x"></i></button>
      </div>

      <div
        style="font-size:13px; color:var(--text-secondary); margin-bottom:8px; display:flex; align-items:center; gap:6px;">
        <i class="ph ph-info"></i> 대시보드에서 시스템의 가장 핵심적인 기능을 즉시 실행합니다.
      </div>

      <div class="qa-grid">
        <div class="qa-card"
          onclick="document.getElementById('quick-action-modal').classList.remove('active'); window.goToView('command')">
          <div class="qa-icon project"><i class="ph ph-command"></i></div>
          <div class="qa-title">AI 현장 지휘실</div>
          <div class="qa-desc">오늘 결정할 일과<br>공짜 작업 위험 한 번에 확인</div>
        </div>

        <div class="qa-card"
          onclick="document.getElementById('quick-action-modal').classList.remove('active'); openUniversalScanner()">
          <div class="qa-icon scanner"><i class="ph ph-scan"></i></div>
          <div class="qa-title">AI 스마트 스캐너</div>
          <div class="qa-desc">영수증 및 각종 서류 촬영<br>Gemini 멀티모달 자동입력</div>
        </div>

        <div class="qa-card"
          onclick="document.getElementById('quick-action-modal').classList.remove('active'); promptNewProject()">
          <div class="qa-icon project"><i class="ph ph-kanban"></i></div>
          <div class="qa-title">신규 현장 개설</div>
          <div class="qa-desc">새로운 PM 책임자 배정 및<br>신규 프로젝트 초기 셋업</div>
        </div>

        <div class="qa-card"
          onclick="document.getElementById('quick-action-modal').classList.remove('active'); promptActionItem()">
          <div class="qa-icon action"><i class="ph ph-warning-circle"></i></div>
          <div class="qa-title">작업 지시 하달</div>
          <div class="qa-desc">특정 현장 인원에게 긴급<br>Action Item 수동 발행</div>
        </div>

        <div class="qa-card"
          onclick="document.getElementById('quick-action-modal').classList.remove('active'); openGoogleForm('hr')">
          <div class="qa-icon form"><i class="ph ph-user-plus"></i></div>
          <div class="qa-title">신규 인원 등록</div>
          <div class="qa-desc">새로운 근로자 HR 정보<br>기본 데이터 수동 기입 폼</div>
        </div>
      </div>
    </div>
  </div>

  <!-- Universal AI Scanner Modal -->
  <div class="doc-modal" id="ai-scanner-modal" style="z-index:9999;">
    <div class="doc-modal-content"
      style="max-width: 450px; background:var(--bg-panel); padding: 24px; border-radius:var(--radius-lg); position:relative;">
      <div
        style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px; border-bottom:1px solid var(--border-strong); padding-bottom:12px;">
        <h3 style="margin:0; font-size:18px; display:flex; align-items:center; gap:8px;"><i class="ph ph-scan"
            style="color:var(--brand-primary); font-size:24px;"></i> 스마트 문서 AI 스캐너</h3>
        <button class="icon-btn" onclick="closeUniversalScanner()"><i class="ph ph-x"></i></button>
      </div>
      <div style="font-size: 14px; color: var(--text-secondary); margin-bottom: 20px; line-height:1.5;">
        스마트폰으로 촬영한 문서를 업로드하거나 실시간 카메라로 촬영하세요.<br>Gemini AI 엔진이 사진을 자동으로 판독하여 장부에 즉시 등록합니다.
      </div>

      <div style="margin-bottom: 20px;">
        <label
          style="display:block; font-size:12px; color:var(--text-secondary); margin-bottom:6px; font-weight:600;">스캔 문서 종류 선택</label>
        <select id="ai-scan-target-category"
          style="width:100%; padding: 10px; border-radius: var(--radius-md); border: 1px solid var(--border-strong); background: var(--bg-body); color: var(--text-primary); font-size:14px; outline:none;">
          <option value="EXPENSE">비용 영수증 (재무/결의)</option>
          <option value="VEHICLE">차량 렌트 및 보험 서류</option>
          <option value="HOUSING">부동산 임대/렌트 계약서</option>
          <option value="FLIGHTS">항공 E-Ticket / 보딩패스</option>
          <option value="OFFICE">현장 비품/구매 인보이스</option>
          <option value="VENDORS">거래처 명함/사업자등록증 스캔</option>
        </select>
      </div>

      <!-- Toggle Scanner Mode -->
      <div style="display: flex; gap: 8px; margin-bottom: 20px;">
        <button id="btn-toggle-upload" class="btn-primary" onclick="switchScannerMode('upload')" style="flex: 1; justify-content: center; height: 38px; border-radius: 6px;">
          <i class="ph ph-upload-simple"></i> 파일 업로드 (Upload)
        </button>
        <button id="btn-toggle-camera" class="btn-secondary" onclick="switchScannerMode('camera')" style="flex: 1; justify-content: center; height: 38px; border-radius: 6px;">
          <i class="ph ph-camera"></i> 실시간 카메라 (Webcam)
        </button>
      </div>

      <!-- Upload Mode Area -->
      <div id="ai-upload-area"
        style="border: 2px dashed var(--border-strong); border-radius: var(--radius-md); padding: 40px 20px; text-align: center; cursor: pointer; transition: 0.2s;"
        onmouseover="this.style.borderColor='var(--brand-primary)'"
        onmouseout="this.style.borderColor='var(--border-strong)'"
        onclick="document.getElementById('ai-file-input').click()">
        <i class="ph ph-upload-simple" style="font-size: 36px; color: var(--text-tertiary); margin-bottom: 12px;"></i>
        <div style="font-weight: 500; font-size:15px; color:var(--text-primary);">클릭하여 촬영 또는 사진 선택</div>
        <div style="font-size: 13px; color: var(--text-tertiary); margin-top: 6px;">지원: JPG, PNG, HEIC 등 이미지</div>
        <input type="file" id="ai-file-input" style="display: none;" accept="image/*"
          onchange="handleAiFileSelect(event)">
      </div>

      <!-- Camera Mode Area -->
      <div id="ai-camera-area" style="display: none; text-align: center; background: var(--bg-body); border-radius: var(--radius-md); padding: 12px; border: 1px solid var(--border-strong); margin-bottom: 20px;">
        <div style="position: relative; border-radius: var(--radius-sm); overflow: hidden; background: #000; aspect-ratio: 4/3; display: flex; align-items: center; justify-content: center;">
          <video id="ai-video-stream" autoplay playsinline style="width: 100%; height: 100%; object-fit: cover;"></video>
        </div>
        <button type="button" class="btn-primary" onclick="captureCameraFrame()" style="margin: 12px auto 0; justify-content: center; width: 100%; height: 38px; font-weight: 600; border-radius: 6px;">
          <i class="ph ph-camera" style="font-size: 16px;"></i> 사진 촬영 (Capture)
        </button>
      </div>

      <div id="ai-preview-container"
        style="display: none; margin-top: 16px; border: 1px solid var(--border-strong); border-radius: var(--radius-md); overflow: hidden; position: relative;">
        <img id="ai-image-preview" src=""
          style="width: 100%; height: 240px; object-fit: contain; background:#000; display: block;">
        <button class="icon-btn"
          style="position: absolute; top: 12px; right: 12px; background: rgba(0,0,0,0.6); color: #fff; width:36px; height:36px;"
          onclick="clearAiPreview()"><i class="ph ph-trash"></i></button>
      </div>

      <div id="ai-scan-loading"
        style="display: none; margin-top: 24px; text-align: center; padding: 20px; background: var(--bg-body); border-radius: var(--radius-md);">
        <i class="ph ph-spinner ph-spin" style="font-size: 32px; color: var(--brand-primary); margin-bottom: 12px;"></i>
        <div style="font-size: 14px; font-weight: 600; color:var(--text-primary);">AI가 문서를 해독 중입니다...</div>
        <div style="font-size: 12px; color: var(--text-tertiary); margin-top: 6px;">서류 종류에 따라 최대 10~15초가 소요됩니다.</div>
      </div>

      <div style="display:flex; justify-content:flex-end; gap:12px; margin-top: 24px;">
        <button class="btn-secondary" onclick="closeUniversalScanner()">취소</button>
        <button class="btn-primary" id="btn-ai-scan-submit" onclick="submitUniversalAiScan()"><i
            class="ph ph-magic-wand"></i> AI 분석 및 자동 기입</button>
      </div>
    </div>
  </div>

  <script>
    let currentAiBase64 = null;
    let currentAiMime = null;
    let _currentPersonnelUid = null;

    // ─── 인원 통합 카드 열기 ───────────────────────────────────
    window.openPersonnelCard = function (uid) {
      _currentPersonnelUid = uid;
      var modal = document.getElementById('personnel-card-modal');
      var body = document.getElementById('personnel-card-body');
      body.innerHTML = '<div style="text-align:center;padding:40px;color:var(--text-tertiary)"><i class="ph ph-spinner ph-spin" style="font-size:32px;display:block;margin-bottom:12px;"></i>인원 데이터 불러오는 중...</div>';
      modal.classList.add('active');

      if (typeof google === 'undefined') {
        body.innerHTML = '<div style="padding:20px;color:var(--text-tertiary)">로컬 테스트 모드: 실제 데이터 조회 불가</div>';
        return;
      }
      google.script.run
        .withSuccessHandler(function (result) {
          if (!result || !result.success) {
            body.innerHTML = '<div style="padding:20px;color:var(--status-danger)">⚠️ ' + (result && result.error ? result.error : '데이터 조회 실패') + '</div>';
            return;
          }
          var p = result.person;
          var v = result.vehicle;
          var h = result.housing;
          var flights = result.flights || [];

          // 상태 드롭다운 동기화
          var sel = document.getElementById('personnel-status-select');
          if (sel) sel.value = p.workerStatus || '파견중';

          // 비자 만료 경고 색상
          var visaColor = 'var(--text-primary)';
          if (p.visaExpiry && p.visaExpiry !== '-') {
            var vExp = new Date(p.visaExpiry);
            var now = new Date();
            if (vExp < now) visaColor = 'var(--status-danger)';
            else if (vExp < new Date(now.getTime() + 30 * 24 * 60 * 60 * 1000)) visaColor = 'var(--status-warning)';
          }
          var wsColor = p.workerStatus === '귀국' ? 'var(--text-tertiary)' : p.workerStatus === '퇴사' ? 'var(--status-danger)' : 'var(--status-success)';

          var flightsHtml = flights.length > 0
            ? flights.map(function (f) {
              return '<div style="display:flex;gap:8px;align-items:center;padding:6px 0;border-bottom:1px solid var(--border-subtle)">' +
                '<i class="ph ph-airplane-takeoff" style="color:var(--brand-primary)"></i>' +
                '<span class="cell-mono" style="font-size:12px">' + (f.depDateTime || '') + '</span>' +
                '<span>' + (f.from || '') + ' → ' + (f.to || '') + '</span>' +
                '<span style="color:var(--text-tertiary);font-size:12px">' + (f.airline || '') + ' ' + (f.pnr || '') + '</span></div>';
            }).join('')
            : '<div style="color:var(--text-tertiary);font-size:13px;padding:8px 0">등록된 항공 정보 없음</div>';

          body.innerHTML =
            // 기본 정보
            '<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:20px">' +
            _cardRow('👤 영문 성명', p.nameEn) +
            _cardRow('🇰🇷 한국어 이름', p.nameKr || '-') +
            _cardRow('🔖 UID', '<code style="font-size:12px;background:var(--bg-base);padding:2px 6px;border-radius:4px">' + p.id + '</code>') +
            _cardRow('🏢 회사', p.company) +
            _cardRow('💼 직종', p.role) +
            _cardRow('📍 현장', p.site || '-') +
            '</div>' +
            '<hr style="border:none;border-top:1px solid var(--border-subtle);margin:12px 0">' +
            // 여권 / 비자
            '<div style="font-size:12px;font-weight:700;color:var(--text-tertiary);margin-bottom:8px;text-transform:uppercase;letter-spacing:0.5px">여권 / 비자</div>' +
            '<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:18px">' +
            _cardRow('🛂 여권번호', p.passport || '-') +
            _cardRow('🎂 생년월일', p.birthday || '-') +
            _cardRow('📋 비자타입', p.visa || '-') +
            _cardRow('📅 비자만료', '<span style="color:' + visaColor + ';font-weight:600">' + (p.visaExpiry || '-') + '</span>') +
            _cardRow('🌍 국적', p.nationality || '-') +
            _cardRow('📊 현재상태', '<span style="color:' + wsColor + ';font-weight:600">' + (p.workerStatus || '파견중') + '</span>') +
            '</div>' +
            '<hr style="border:none;border-top:1px solid var(--border-subtle);margin:12px 0">' +
            // 차량
            '<div style="font-size:12px;font-weight:700;color:var(--text-tertiary);margin-bottom:8px;text-transform:uppercase;letter-spacing:0.5px">🚙 배정 차량</div>' +
            (v ? '<div style="background:var(--bg-base);border-radius:6px;padding:10px 14px;font-size:13px;margin-bottom:16px">' +
              '<b>' + (v.model || '') + '</b>&nbsp;&nbsp;<code style="font-size:11px">' + (v.plate || '') + '</code><br>' +
              '<span style="color:var(--text-tertiary);font-size:12px">렌트만료: ' + (v.rentEnd || '-') + ' | 현재마일: ' + (v.mileage || 0).toLocaleString() + 'mi</span>' +
              '</div>' : '<div style="color:var(--text-tertiary);font-size:13px;padding:6px 0;margin-bottom:16px">배정된 차량 없음</div>') +
            // 숙소
            '<div style="font-size:12px;font-weight:700;color:var(--text-tertiary);margin-bottom:8px;text-transform:uppercase;letter-spacing:0.5px">🏠 배정 숙소</div>' +
            (h ? '<div style="background:var(--bg-base);border-radius:6px;padding:10px 14px;font-size:13px;margin-bottom:16px">' +
              '<b>' + (h.building || '') + '</b> ' + (h.unit || '') + '<br>' +
              '<span style="color:var(--text-tertiary);font-size:12px">' + (h.address || '') + ' | 월임대: $' + (h.rent || 0).toLocaleString() + '</span>' +
              '</div>' : '<div style="color:var(--text-tertiary);font-size:13px;padding:6px 0;margin-bottom:16px">배정된 숙소 없음</div>') +
            // 항공
            '<div style="font-size:12px;font-weight:700;color:var(--text-tertiary);margin-bottom:8px;text-transform:uppercase;letter-spacing:0.5px">✈️ 항공 이력</div>' +
            '<div style="font-size:13px">' + flightsHtml + '</div>';
        })
        .withFailureHandler(function (err) {
          body.innerHTML = '<div style="padding:20px;color:var(--status-danger)">⚠️ 오류: ' + err.message + '</div>';
        })
        .api_getPersonnelCard(uid);
    };

    function _cardRow(label, value) {
      return '<div style="background:var(--bg-base);border-radius:6px;padding:8px 12px">' +
        '<div style="font-size:10px;color:var(--text-tertiary);margin-bottom:3px">' + label + '</div>' +
        '<div style="font-size:13px;font-weight:500">' + (value || '-') + '</div>' +
        '</div>';
    }

    // ─── 인원 상태 저장 (Cascade 처리) ───────────────────────
    window.savePersonnelStatus = function () {
      if (!_currentPersonnelUid) return;
      var newStatus = document.getElementById('personnel-status-select').value;
      var btn = document.getElementById('btn-personnel-status-save');
      if (btn) { btn.disabled = true; btn.innerHTML = '<i class="ph ph-spinner ph-spin"></i> 저장중...'; }

      if (typeof google === 'undefined') {
        alert('[로컬] 상태를 [' + newStatus + ']으로 변경 시뮬레이션');
        if (btn) { btn.disabled = false; btn.innerHTML = '<i class="ph ph-floppy-disk"></i> 상태 저장'; }
        return;
      }
      google.script.run
        .withSuccessHandler(function (result) {
          if (btn) { btn.disabled = false; btn.innerHTML = '<i class="ph ph-floppy-disk"></i> 상태 저장'; }
          if (result && result.success) {
            document.getElementById('personnel-card-modal').classList.remove('active');
            alert('✅ ' + result.messages.join('\n'));
            window.loadView && window.loadView('hr'); // HR 화면 새로고침
          } else {
            alert('⚠️ 저장 실패: ' + (result && result.error ? result.error : '알 수 없는 오류'));
          }
        })
        .withFailureHandler(function (err) {
          if (btn) { btn.disabled = false; btn.innerHTML = '<i class="ph ph-floppy-disk"></i> 상태 저장'; }
          alert('⚠️ 오류: ' + err.message);
        })
        .api_syncWorkerStatus(_currentPersonnelUid, newStatus);
    };


    let currentScannerMode = 'upload'; // Track active scanner mode

    window.switchScannerMode = function (mode) {
      currentScannerMode = mode;
      if (mode === 'camera') {
        document.getElementById('btn-toggle-upload').className = 'btn-secondary';
        document.getElementById('btn-toggle-camera').className = 'btn-primary';
        document.getElementById('ai-upload-area').style.display = 'none';
        document.getElementById('ai-camera-area').style.display = 'block';
        startCameraStream();
      } else {
        document.getElementById('btn-toggle-upload').className = 'btn-primary';
        document.getElementById('btn-toggle-camera').className = 'btn-secondary';
        document.getElementById('ai-upload-area').style.display = 'block';
        document.getElementById('ai-camera-area').style.display = 'none';
        stopCameraStream();
      }
    };

    window.startCameraStream = function () {
      stopCameraStream();
      const video = document.getElementById('ai-video-stream');
      if (navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
        navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } })
          .then(function (stream) {
            video.srcObject = stream;
          })
          .catch(function (err) {
            console.error('Camera stream error:', err);
            alert('카메라를 활성화할 수 없습니다: ' + err.message);
            switchScannerMode('upload');
          });
      } else {
        alert('이 브라우저에서는 카메라 스트리밍을 지원하지 않습니다. 파일 업로드 모드를 사용해 주세요.');
        switchScannerMode('upload');
      }
    };

    window.stopCameraStream = function () {
      const video = document.getElementById('ai-video-stream');
      if (video && video.srcObject) {
        const stream = video.srcObject;
        const tracks = stream.getTracks();
        tracks.forEach(track => track.stop());
        video.srcObject = null;
      }
    };

    window.captureCameraFrame = function () {
      const video = document.getElementById('ai-video-stream');
      if (!video || !video.srcObject) return;

      const canvas = document.createElement('canvas');
      canvas.width = video.videoWidth || 640;
      canvas.height = video.videoHeight || 480;
      const ctx = canvas.getContext('2d');
      ctx.drawImage(video, 0, 0, canvas.width, canvas.height);

      currentAiBase64 = canvas.toDataURL('image/jpeg');
      currentAiMime = 'image/jpeg';

      document.getElementById('ai-image-preview').src = currentAiBase64;
      document.getElementById('ai-camera-area').style.display = 'none';
      document.getElementById('ai-preview-container').style.display = 'block';
      document.getElementById('btn-ai-scan-submit').style.opacity = '1';
      document.getElementById('btn-ai-scan-submit').style.pointerEvents = 'auto';

      stopCameraStream();
    };

    window.openUniversalScanner = function (category, title) {
      if (category) {
        document.getElementById('ai-scan-target-category').value = category;
      }
      document.getElementById('ai-scanner-modal').classList.add('active');
      switchScannerMode('upload'); // Default to upload mode when opening
      clearAiPreview();
    };


    // ── Vendor Management Functions ──────────────────────────────
    window.openVendorCreateModal = function() {
      // Remove existing modal if any
      var existing = document.getElementById('vendorCreateModalOverlay');
      if (existing) existing.remove();

      // Build modal HTML
      var overlay = document.createElement('div');
      overlay.id = 'vendorCreateModalOverlay';
      overlay.style.cssText = 'position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.6);z-index:9999;display:flex;justify-content:center;align-items:center;';
      overlay.innerHTML = [
        '<div style="background:#1e2433;width:90%;max-width:480px;padding:28px;border-radius:12px;box-shadow:0 10px 40px rgba(0,0,0,0.5);border:1px solid #2d3748;">',
          '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;padding-bottom:14px;border-bottom:1px solid #2d3748;">',
            '<h2 style="margin:0;font-size:17px;color:#e2e8f0;font-weight:600;">신규 거래처 등록</h2>',
            '<button id="vc-close" style="background:none;border:none;color:#94a3b8;font-size:22px;cursor:pointer;line-height:1;">&times;</button>',
          '</div>',
          '<div style="display:flex;flex-direction:column;gap:12px;">',
            '<select id="vc-category" style="width:100%;padding:9px 12px;border-radius:6px;background:#0f172a;border:1px solid #2d3748;color:#e2e8f0;font-size:13px;">',
              '<option>차량 렌트</option>',
              '<option>컨테이너/숙소</option>',
              '<option>중장비/발전기</option>',
              '<option>이동식 화장실</option>',
              '<option>기타 자재</option>',
            '</select>',
            '<input type="text" id="vc-name" placeholder="업체명 *" style="width:100%;padding:9px 12px;border-radius:6px;background:#0f172a;border:1px solid #2d3748;color:#e2e8f0;font-size:13px;box-sizing:border-box;">',
            '<input type="text" id="vc-manager" placeholder="담당자 성함" style="width:100%;padding:9px 12px;border-radius:6px;background:#0f172a;border:1px solid #2d3748;color:#e2e8f0;font-size:13px;box-sizing:border-box;">',
            '<input type="text" id="vc-phone" placeholder="연락처 (Phone)" style="width:100%;padding:9px 12px;border-radius:6px;background:#0f172a;border:1px solid #2d3748;color:#e2e8f0;font-size:13px;box-sizing:border-box;">',
            '<input type="email" id="vc-email" placeholder="이메일 주소" style="width:100%;padding:9px 12px;border-radius:6px;background:#0f172a;border:1px solid #2d3748;color:#e2e8f0;font-size:13px;box-sizing:border-box;">',
            '<button id="vc-submit" style="width:100%;padding:12px;background:#3b82f6;color:white;border:none;border-radius:6px;cursor:pointer;font-size:14px;font-weight:600;margin-top:4px;">마스터 시트에 등록</button>',
          '</div>',
        '</div>'
      ].join('');

      document.body.appendChild(overlay);

      // Wire up buttons
      document.getElementById('vc-close').onclick = function() { overlay.remove(); };
      overlay.onclick = function(e) { if (e.target === overlay) overlay.remove(); };
      document.getElementById('vc-submit').onclick = function() {
        var data = {
          category: document.getElementById('vc-category').value,
          name: document.getElementById('vc-name').value.trim(),
          manager: document.getElementById('vc-manager').value.trim(),
          phone: document.getElementById('vc-phone').value.trim(),
          email: document.getElementById('vc-email').value.trim()
        };
        if (!data.name) { alert('업체명을 입력해주세요.'); return; }
        window.API.createVendor(data).then(function(res) {
          if (res.success) {
            alert('등록 완료!');
            overlay.remove();
            if (typeof renderVendors === 'function') renderVendors();
          } else {
            alert('실패: ' + (res.error || '오류'));
          }
        });
      };
    };

    
window.submitVendorCreateBtn = function() {
    var data = {
        category: document.getElementById('vc-category').value,
        name: document.getElementById('vc-name').value.trim(),
        manager: document.getElementById('vc-manager').value.trim(),
        phone: document.getElementById('vc-phone').value.trim(),
        email: document.getElementById('vc-email').value.trim()
    };
    if (!data.name) { alert('업체명을 입력해주세요.'); return; }
    window.API.createVendor(data).then(function(res) {
        if (res.success) {
            alert('등록 완료!');
            var over = document.getElementById('vendorCreateModalOverlay');
            if (over) over.style.display='none';
            if (typeof renderVendors === 'function') renderVendors();
        } else {
            alert('실패: ' + (res.error || '오류'));
        }
    });
};

window.submitVendorCreate = function() {
      var catEl = document.getElementById('vc-category');
      var data = {
        category: catEl ? catEl.value : '',
        name: (document.getElementById('vc-name') || {}).value ? document.getElementById('vc-name').value.trim() : '',
        manager: (document.getElementById('vc-manager') || {}).value ? document.getElementById('vc-manager').value.trim() : '',
        phone: (document.getElementById('vc-phone') || {}).value ? document.getElementById('vc-phone').value.trim() : '',
        email: (document.getElementById('vc-email') || {}).value ? document.getElementById('vc-email').value.trim() : ''
      };
      if (!data.name) { alert('업체명을 입력해주세요.'); return; }
      window.API.createVendor(data).then(function(res) {
        if (res.success) {
          alert('등록 완료!');
          var m = document.getElementById('vendorCreateModalOverlay');
          if(m) m.style.display = 'none';
          if (typeof renderVendors === 'function') renderVendors();
        } else {
          alert('실패: ' + (res.error || '오류'));
        }
      });
    };

    window.openVendorModal = function(enc) {
      var v = JSON.parse(decodeURIComponent(enc));
      document.getElementById('vm-name').innerText = v.name || '';
      document.getElementById('vm-category').innerText = v.category || '';
      document.getElementById('vm-manager').innerText = v.manager || '-';
      document.getElementById('vm-phone').innerText = v.phone || '-';
      document.getElementById('vm-email').innerText = v.email || '미등록';
      document.getElementById('vm-email-val').value = v.email || '';
      document.getElementById('vm-draft').value = '';
      document.getElementById('vm-replies').innerHTML = '<div style="color:var(--text-secondary)">이력 조회 중...</div>';
      document.getElementById('vendorModalOverlay').style.display = 'flex';
      if (v.email) {
        window.API.getVendorReplies(v.email).then(function(res) {
          function safeReply(value) { var el = document.createElement('span'); el.textContent = value || ''; return el.innerHTML; }
          if (res && res.success && res.replies && res.replies.length > 0) {
            document.getElementById('vm-replies').innerHTML = res.replies.map(function(r) {
              return '<div style="margin-bottom:12px;padding-bottom:12px;border-bottom:1px solid var(--border-color);"><b style="color:var(--brand-primary);font-size:12px;">' + safeReply(r.date) + '</b><div style="margin:4px 0;white-space:pre-wrap;">' + safeReply(r.body) + '</div>' + (r.summaryKr ? '<div style="color:#b45309;font-size:12px;">AI: ' + safeReply(r.summaryKr) + '</div>' : '') + '</div>';
            }).join('');
          } else {
            document.getElementById('vm-replies').textContent = (res && (res.error || res.notice)) || '저장된 답장 없음';
          }
        }).catch(function() { document.getElementById('vm-replies').innerHTML = '<div style="color:var(--text-secondary);">조회 실패</div>'; });
      } else {
        document.getElementById('vm-replies').innerHTML = '<div style="color:var(--text-secondary);">이메일 미등록</div>';
      }
    };

    window.generateDraft = function() {
      var input = document.getElementById('vm-draft').value;
      if (!input) { alert('상황을 입력하세요'); return; }
      var email = document.getElementById('vm-email-val').value;
      if (!email) { alert('이메일 미등록'); return; }
      document.getElementById('vm-draft').value = '초안 작성 중...';
      window.API.generateVendorEmailPrompt(input, email, document.getElementById('vm-name').innerText).then(function(res) {
        document.getElementById('vm-draft').value = res.success ? res.draft : '실패: ' + res.error;
      });
    };

    window.translateDraft = function() {
      var d = document.getElementById('vm-draft').value;
      if (!d || d.endsWith('...')) { alert('초안 먼저 작성'); return; }
      document.getElementById('vm-draft').value = '번역 중...';
      window.API.translateToEnglish(d).then(function(res) {
        document.getElementById('vm-draft').value = res.success ? res.english : '실패: ' + res.error;
      });
    };

    window.sendDraft = function() {
      var msg = document.getElementById('vm-draft').value;
      var email = document.getElementById('vm-email-val').value;
      var name = document.getElementById('vm-name').innerText;
      if (!msg || msg.endsWith('...')) { alert('메시지 완성 후 발송'); return; }
      if (!email) { alert('이메일 미등록'); return; }
      if (!confirm(name + '에게 발송?')) return;
      window.API.sendVendorEmail(email, '[' + ORG_NAME + '] 업무연락', msg, name).then(function(res) {
        if (res.success) { alert('발송 완료! ' + res.tag); document.getElementById('vendorModalOverlay').style.display = 'none'; }
        else { alert('실패: ' + res.error); }
      });
    };


    window.closeUniversalScanner = function () {
      stopCameraStream();
      document.getElementById('ai-scanner-modal').classList.remove('active');
    }

    // ── Quick Action Controllers ───────────────────
    function openQuickActions() {
      document.getElementById('quick-action-modal').classList.add('active');
    }
    function promptNewProject() {
      alert("🚧 신규 현장(프로젝트) 개설 마법사는 다음 릴리즈에서 지원될 예정입니다.");
    }
    function promptActionItem() {
      alert("🚧 새 작업 지시를(Action Item) 생성하고 Discord로 전송하는 패널은 준비 중입니다.");
    }

    window.handleAiFileSelect = function (e) {
      var file = e.target.files[0];
      if (!file) return;
      var reader = new FileReader();
      reader.onload = function (evt) {
        currentAiBase64 = evt.target.result;
        currentAiMime = file.type;
        document.getElementById('ai-image-preview').src = currentAiBase64;
        document.getElementById('ai-upload-area').style.display = 'none';
        document.getElementById('ai-preview-container').style.display = 'block';
        document.getElementById('btn-ai-scan-submit').style.opacity = '1';
        document.getElementById('btn-ai-scan-submit').style.pointerEvents = 'auto';
      };
      reader.readAsDataURL(file);
    };

    window.clearAiPreview = function () {
      currentAiBase64 = null;
      currentAiMime = null;
      document.getElementById('ai-file-input').value = '';
      document.getElementById('ai-preview-container').style.display = 'none';
      document.getElementById('btn-ai-scan-submit').style.opacity = '1';
      document.getElementById('btn-ai-scan-submit').style.pointerEvents = 'auto';
      document.getElementById('ai-scan-loading').style.display = 'none';
      if (document.getElementById('ai-preview-container')) {
        document.getElementById('ai-preview-container').style.opacity = '1';
      }

      // Return to current active mode
      if (currentScannerMode === 'camera') {
        document.getElementById('ai-upload-area').style.display = 'none';
        document.getElementById('ai-camera-area').style.display = 'block';
        startCameraStream();
      } else {
        document.getElementById('ai-upload-area').style.display = 'block';
        document.getElementById('ai-camera-area').style.display = 'none';
        stopCameraStream();
      }
    };

    window.submitUniversalAiScan = function () {
      if (!currentAiBase64) {
        // 이미지 없으면 업로드 영역을 흔들어 안내
        var zone = document.getElementById('ai-upload-area');
        if (zone) {
          zone.style.border = '2px solid var(--status-warning)';
          zone.style.animation = 'none';
          zone.offsetHeight; // reflow
          zone.style.animation = 'aiShake 0.4s ease';
          setTimeout(function () {
            zone.style.border = '2px dashed var(--border-strong)';
            zone.style.animation = 'none';
          }, 500);
        }
        return;
      }
      var category = document.getElementById('ai-scan-target-category').value;

      document.getElementById('btn-ai-scan-submit').style.opacity = '0.5';
      document.getElementById('btn-ai-scan-submit').style.pointerEvents = 'none';
      document.getElementById('ai-scan-loading').style.display = 'block';
      document.getElementById('ai-preview-container').style.opacity = '0.5';

      if (typeof google === 'undefined') {
        // 믹스 모드(로컬 테스트) 동작
        setTimeout(() => {
          alert('Mock Mode: AI 분류 완료 -> ' + category);
          window.closeUniversalScanner();
        }, 2000);
        return;
      }

      google.script.run
        .withSuccessHandler(function (res) {
          document.getElementById('ai-scan-loading').style.display = 'none';
          // Guard against an empty/null server response so the handler never throws
          // "Cannot read properties of null (reading 'success')".
          if (res == null || typeof res !== 'object') {
            res = { success: false, error: 'Empty or invalid server response. Please retry.' };
          }
          if (res.success) {
            alert('🚀 [AI 자동 기입 완료]\n' + category + ' 장부에 성공적으로 등록되었습니다.');
            window.closeUniversalScanner();
            // View Refresh
            if (category === 'VEHICLE') loadView('vehicle');
            if (category === 'HOUSING') loadView('housing');
            if (category === 'FLIGHTS') loadView('flights');
            if (category === 'OFFICE') loadView('office');
          } else {
            alert('⚠️ AI 인식 실패: ' + res.error);
            document.getElementById('btn-ai-scan-submit').style.opacity = '1';
            document.getElementById('btn-ai-scan-submit').style.pointerEvents = 'auto';
            document.getElementById('ai-preview-container').style.opacity = '1';
          }
        })
        .withFailureHandler(function (err) {
          document.getElementById('ai-scan-loading').style.display = 'none';
          alert('통신 오류: ' + err.message);
          document.getElementById('btn-ai-scan-submit').style.opacity = '1';
          document.getElementById('btn-ai-scan-submit').style.pointerEvents = 'auto';
          document.getElementById('ai-preview-container').style.opacity = '1';
        })
        .api_universalAIScan(category, currentAiBase64, currentAiMime);
    };

    window.downloadFinanceExcel = function () {
      var btn = document.getElementById('btn-fin-export');
      if (btn) {
        btn.innerHTML = '<i class="ph ph-spinner ph-spin"></i> 링크 확인중...';
        btn.disabled = true;
      }
      if (typeof google === 'undefined') {
        setTimeout(function () {
          alert('로컬 테스트 모드: 다운로드 링크를 시뮬레이션 합니다.');
          if (btn) {
            btn.innerHTML = '<i class="ph ph-download-simple"></i> 조회 결과 엑셀';
            btn.disabled = false;
          }
        }, 1000);
        return;
      }
      google.script.run
        .withSuccessHandler(function (base64) {
          if (btn) {
            btn.innerHTML = '<i class="ph ph-download-simple"></i> 조회 결과 엑셀';
            btn.disabled = false;
          }
          if (base64) {
            var link = document.createElement('a');
            link.href = 'data:application/vnd.openxmlformats-officedocument.spreadsheetml.sheet;base64,' + base64;
            link.download = '비용_조회보고서_' + new Date().toISOString().slice(0,10) + '.xlsx';
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
          } else {
            alert('엑셀 파일을 생성할 수 없습니다. (접근 권한 또는 시트 이름 오류)');
          }
        })
        .withFailureHandler(function (err) {
          if (btn) {
            btn.innerHTML = '<i class="ph ph-download-simple"></i> 조회 결과 엑셀';
            btn.disabled = false;
          }
          alert('엑셀 생성 실패: ' + err.message);
        })
        .api_getFinanceExcelBase64(window.financeExportOptions ? window.financeExportOptions() : {});
    };
  </script>

  <!-- NFC 차량 배정 모달 -->
    <!-- NFC 공용 배정 모달 -->
    <div id="nfcAssignModal" style="display:none; position:fixed; inset:0; z-index:9000; background:rgba(0,0,0,0.6);"
      class="flex-center">
      <div class="card" style="width:400px; padding:30px; text-align:center;">
        <h3 id="nfcModalTitle" style="margin-bottom:15px; font-size:20px;">NFC 대상 배정</h3>
        <p id="nfcModalSubtitle" style="color:var(--text-secondary); margin-bottom:20px; font-size:14px;">1. 배정할 대상을
          선택하세요.</p>
        <select id="nfcAssignTargetSelect" class="form-control" style="margin-bottom:20px;">
          <option value="">(데이터를 불러오는 중...)</option>
        </select>

        <div id="nfcScanArea" style="display:none;">
          <p style="color:var(--status-danger); font-weight:600; margin-bottom:15px;">2. 담당자의 사원증(NFC)을 태그하세요.</p>
          <div
            style="width:80px; height:80px; margin:0 auto 20px; border-radius:50%; background:var(--bg-primary); display:flex; align-items:center; justify-content:center; box-shadow:0 0 0 5px rgba(245, 166, 35, 0.2); animation: pulse 2s infinite;">
            <i class="ph ph-identification-card" style="font-size:36px; color:var(--status-warning);"></i>
          </div>
          <input type="text" id="nfcAssignInput" style="opacity:0; height:1px; width:1px; position:absolute;"
            autocomplete="off" />
        </div>

        <div style="display:flex; justify-content:center; gap:10px;">
          <button class="btn-secondary" onclick="closeNfcAssignModal()">닫기</button>
        </div>
      </div>
    </div>

    <script>
      // NFC 통합 배정 로직 (차량/숙소 공용)
      function openNfcAssignModal(mode) {
        document.getElementById('nfcAssignModal').style.display = 'flex';
        const sel = document.getElementById('nfcAssignTargetSelect');
        const scanArea = document.getElementById('nfcScanArea');
        const nfcInput = document.getElementById('nfcAssignInput');
        const title = document.getElementById('nfcModalTitle');
        const subtitle = document.getElementById('nfcModalSubtitle');

        sel.innerHTML = '<option value="">로딩 중...</option>';
        scanArea.style.display = 'none';
        nfcInput.value = '';

        if (mode === 'VEHICLE') {
          title.innerText = 'NFC 차량 배정 및 해제';
          subtitle.innerText = '1. 대상 차량을 선택하세요. (기존 배정자는 해제됩니다)';
          window.API.getVehicleList().then(function (list) {
            if (list.length === 0) {
              sel.innerHTML = '<option value="">등록된 차량이 없습니다.</option>';
              return;
            }
            sel.innerHTML = '<option value="">-- 차량 선택 --</option>' + list.map(v => {
              const mark = v.assignee ? `[배정:${v.assignee}] ` : '[미배정] ';
              return `<option value="${v.id}">${mark}${v.model} (${v.plate})</option>`;
            }).join('');
          });
        } else if (mode === 'HOUSING') {
          title.innerText = 'NFC 숙소 입주/퇴거';
          subtitle.innerText = '1. 대상 숙소를 선택하세요. (기존 입주자는 퇴거됩니다)';
          window.API.getHousingList().then(function (list) {
            if (list.length === 0) {
              sel.innerHTML = '<option value="">등록된 숙소가 없습니다.</option>';
              return;
            }
            sel.innerHTML = '<option value="">-- 숙소 선택 --</option>' + list.map(h => {
              const mark = (h.currentOcc >= h.maxOcc) ? '[만실] ' : `[여유:${h.maxOcc - h.currentOcc}] `;
              return `<option value="${h.id}">${mark}${h.building} - ${h.unit}</option>`;
            }).join('');
          });
        }

        sel.onchange = function () {
          if (sel.value) {
            scanArea.style.display = 'block';
            nfcInput.focus();
          } else {
            scanArea.style.display = 'none';
          }
        };

        // 모달 영역 클릭시 커서 유지 방어코드
        document.getElementById('nfcAssignModal').onclick = function () {
          if (sel.value) {
            setTimeout(() => nfcInput.focus(), 100);
          }
        };

        nfcInput.onkeypress = function (e) {
          if (e.key === 'Enter') {
            const uid = nfcInput.value.trim();
            const targetId = sel.value;
            nfcInput.value = '';
            if (!uid || !targetId) return;

            document.getElementById('nfcAssignModal').style.display = 'none';
            showToast('배정 정보를 전송하는 중...');

            const runner = google.script.run
              .withSuccessHandler(function (res) {
                if (res.success) {
                  showToast(res.message);
                  // The current SPA exposes loadView, not the retired sidebar-item/data-tab renderer.
                  window.loadView('vehicle');
                } else {
                  alert('배정 실패: ' + res.error);
                }
              })
              .withFailureHandler(function (err) {
                alert('서버 오류: ' + err.message);
              });

            // 모드에 따라 백엔드 API 호출 분기
            if (mode === 'VEHICLE') runner.api_nfcAssignVehicle(uid, targetId);
            else if (mode === 'HOUSING') runner.api_nfcAssignHousing(uid, targetId);
          }
        };
      }

      function closeNfcAssignModal() {
        document.getElementById('nfcAssignModal').style.display = 'none';
      }
    

</script>

<style>
.vendor-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 16px; margin-top: 16px; }
.vendor-card { background: var(--bg-surface); border: 1px solid var(--border-color); border-radius: 8px; padding: 16px; display: flex; flex-direction: column; gap: 8px; transition: all 0.2s; cursor: pointer; }
.vendor-card:hover { border-color: var(--brand-primary); transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,0.1); }
.vendor-card .v-cat { font-size: 11px; font-weight: 700; color: var(--brand-primary); }
.vendor-card .v-name { font-size: 16px; font-weight: 600; color: var(--text-primary); margin: 0; }
.vendor-card .v-contact { font-size: 13px; color: var(--text-secondary); display: flex; align-items: center; gap: 6px; }
.vendor-card .v-tag { align-self: flex-start; padding: 2px 6px; border-radius: 4px; font-size: 11px; background: rgba(16,185,129,0.1); color: var(--status-ok); font-weight: 600; }
</style>

<div id="vendorCreateModalOverlay" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9999; justify-content:center; align-items:center;">
  <div style="background:var(--bg-surface); width:90%; max-width:500px; padding:24px; border-radius:12px; box-shadow:0 10px 40px rgba(0,0,0,0.3);">
    <div style="display:flex; justify-content:space-between; align-items:center; padding-bottom:12px; margin-bottom:20px; border-bottom:1px solid var(--border-color);">
      <h2 style="margin:0; font-size:18px; color:var(--text-primary);"><i class="ph ph-plus-circle"></i> 신규 거래처 등록</h2>
      <button onclick="document.getElementById(\'vendorCreateModalOverlay\').style.display=\'none\'" style="background:none;border:none;cursor:pointer;font-size:20px;"><i class="ph ph-x"></i></button>
    </div>
    <div style="display:flex; flex-direction:column; gap:12px;">
      <select id="vc-category" style="width:100%; padding:8px; border-radius:6px; background:var(--bg-body); border:1px solid var(--border-color); color:var(--text-primary);">
        <option>차량 렌트</option><option>컨테이너/숙소</option><option>중장비/발전기</option><option>이동식 화장실</option><option>기타 자재</option>
      </select>
      <input type="text" id="vc-name" placeholder="업체명 *" style="width:100%; padding:8px; border-radius:6px; background:var(--bg-body); border:1px solid var(--border-color); color:var(--text-primary); box-sizing:border-box;">
      <input type="text" id="vc-manager" placeholder="담당자 성함" style="width:100%; padding:8px; border-radius:6px; background:var(--bg-body); border:1px solid var(--border-color); color:var(--text-primary); box-sizing:border-box;">
      <input type="text" id="vc-phone" placeholder="연락처 (Phone)" style="width:100%; padding:8px; border-radius:6px; background:var(--bg-body); border:1px solid var(--border-color); color:var(--text-primary); box-sizing:border-box;">
      <input type="email" id="vc-email" placeholder="이메일" style="width:100%; padding:8px; border-radius:6px; background:var(--bg-body); border:1px solid var(--border-color); color:var(--text-primary); box-sizing:border-box;">
      <button onclick="submitVendorCreate()" style="padding:12px; background:var(--brand-primary); color:white; border:none; border-radius:6px; cursor:pointer; font-weight:600;"><i class="ph ph-check"></i> 마스터 시트에 등록</button>
    </div>
  </div>
</div>

<div id="vendorModalOverlay" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9999; justify-content:center; align-items:center;">
  <div style="background:var(--bg-surface); width:90%; max-width:800px; max-height:90vh; border-radius:12px; display:flex; flex-direction:column; overflow:hidden; box-shadow:0 10px 40px rgba(0,0,0,0.3);">
    <div style="padding:16px 24px; border-bottom:1px solid var(--border-color); display:flex; justify-content:space-between; align-items:center;">
      <h2 style="margin:0; font-size:18px; color:var(--text-primary);"><i class="ph ph-storefront"></i> 거래처 이메일 통신</h2>
      <button onclick="document.getElementById('vendorModalOverlay').style.display='none'" style="background:none;border:none;cursor:pointer;color:var(--text-secondary);font-size:14px;"><i class="ph ph-x"></i> 닫기</button>
    </div>
    <div style="display:flex; flex:1; overflow:hidden;">
      <div style="flex:1; padding:20px; border-right:1px solid var(--border-color); overflow-y:auto; background:var(--bg-body);">
        <h3 id="vm-name" style="margin-top:0; color:var(--text-primary);"></h3>
        <p id="vm-category" style="color:var(--brand-primary); font-weight:bold; margin-bottom:12px;"></p>
        <div style="font-size:13px; color:var(--text-secondary); line-height:1.8; margin-bottom:16px;">
          <div>담당자: <span id="vm-manager"></span></div>
          <div>전화: <span id="vm-phone"></span></div>
          <div>Email: <span id="vm-email"></span></div>
          <input type="hidden" id="vm-email-val">
        </div>
        <div style="font-weight:600; margin-bottom:8px; color:var(--text-primary);">최근 커뮤니케이션 이력</div>
        <div id="vm-replies" style="font-size:13px; color:var(--text-secondary);">조회 중...</div>
      </div>
      <div style="flex:1.2; padding:20px; display:flex; flex-direction:column;">
        <div style="display:flex; justify-content:space-between; margin-bottom:8px;">
          <span style="font-weight:600; color:var(--text-primary);">AI 편지 비서</span>
          <button onclick="translateDraft()" style="padding:4px 10px; background:var(--brand-primary); color:white; border:none; border-radius:4px; cursor:pointer; font-size:12px;">영어로 번역</button>
        </div>
        <textarea id="vm-draft" style="flex:1; min-height:180px; width:100%; border:1px solid var(--border-color); border-radius:6px; padding:12px; background:var(--bg-body); color:var(--text-primary); resize:none; margin-bottom:12px; box-sizing:border-box; font-family:inherit;" placeholder="상황을 한국어로 입력하면 AI가 초안을 작성합니다."></textarea>
        <div style="display:flex; gap:8px;">
          <button onclick="generateDraft()" style="flex:1; padding:10px; background:var(--bg-surface); border:1px solid var(--border-color); border-radius:6px; cursor:pointer; color:var(--text-primary); font-weight:600;">AI 초안</button>
          <button onclick="sendDraft()" style="flex:1; padding:10px; background:#059669; color:white; border:none; border-radius:6px; cursor:pointer; font-weight:600;">발송</button>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
async function renderVendors() {
  document.getElementById('page-container').innerHTML = '<div class="skeleton-loader"><div class="sk-line sk-w60"></div><div class="sk-line sk-w80"></div><div class="sk-line sk-w40"></div></div>';
  try {
    var vendors = await window.API.getVendorList();
    var h = '<div class="header-section"><div><h1 class="page-title">구매/렌트 담당자</h1><p class="page-subtitle">비상연락망 및 AI 메일 발송 센터</p></div>' +
            '<div class="action-row"><button onclick="document.getElementById(\'vendorCreateModalOverlay\').style.display=\'flex\'" style="padding:8px 16px;background:var(--brand-primary);color:white;border:none;border-radius:6px;cursor:pointer;font-weight:600;"><i class="ph ph-plus"></i> 신규 거래처 등록</button></div></div>' +
            '<div class="vendor-grid">';
    if (!vendors || vendors.length === 0) {
      h += '<div style="grid-column:1/-1;text-align:center;padding:60px;color:var(--text-secondary);">등록된 거래처가 없습니다. 상단 버튼을 눌러 추가하세요.</div>';
    } else {
      var escVendorText = function(s) {
        return String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
      };
      vendors.forEach(function(v) {
        // encodeURIComponent 는 작은따옴표를 인코딩하지 않아 inline onclick 이 깨짐 — %27 로 치환 (예: O'Reilly)
        var enc = encodeURIComponent(JSON.stringify(v)).replace(/'/g, '%27');
        h += '<div class="vendor-card" onclick="openVendorModal(\'' + enc + '\')">' +
             '<div style="display:flex;justify-content:space-between;"><span class="v-cat">' + escVendorText(v.category||'') + '</span><span class="v-tag">' + escVendorText(v.contractStatus||'진행중') + '</span></div>' +
             '<h3 class="v-name">' + escVendorText(v.name||'') + '</h3>' +
             '<div class="v-contact"><i class="ph ph-user"></i> ' + escVendorText(v.manager||'-') + '</div>' +
             '<div class="v-contact"><i class="ph ph-phone"></i> ' + escVendorText(v.phone||'-') + '</div>' +
             '</div>';
      });
    }
    h += '</div>';
    
    
    h += '<div id="vendorCreateModalOverlay" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.65);backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px);z-index:9999;justify-content:center;align-items:center;animation:fadeIn 0.2s ease-out;">' +
         '<div style="background:var(--bg-surface-elevated);width:90%;max-width:550px;border-radius:16px;box-shadow:0 24px 48px rgba(0,0,0,0.4);border:1px solid rgba(255,255,255,0.08);overflow:hidden;animation:slideUp 0.3s cubic-bezier(0.16, 1, 0.3, 1);">' +
         '<div style="display:flex;justify-content:space-between;align-items:center;padding:24px 28px;background:linear-gradient(135deg, rgba(59,130,246,0.1), transparent);border-bottom:1px solid var(--border-color);">' +
         '<h2 style="margin:0;font-size:20px;color:var(--text-primary);font-weight:700;display:flex;align-items:center;gap:10px;"><i class="ph ph-buildings" style="color:var(--brand-primary);font-size:24px;"></i> 신규 거래처 마스터 등록</h2>' +
         '<button onclick="document.getElementById(\'vendorCreateModalOverlay\').style.display=\'none\'" style="background:var(--bg-surface);border:1px solid var(--border-color);color:var(--text-secondary);font-size:18px;cursor:pointer;width:32px;height:32px;border-radius:8px;display:flex;align-items:center;justify-content:center;transition:all 0.2s;">&times;</button>' +
         '</div>' +
         
         '<div style="padding:24px 28px;display:flex;flex-direction:column;gap:16px;">' +
         '<div style="background:rgba(16,185,129,0.08);border:1px dashed rgba(16,185,129,0.4);padding:16px;border-radius:12px;display:flex;align-items:center;justify-content:space-between;cursor:pointer;transition:all 0.2s;"' +
         ' onmouseover="this.style.background=\'rgba(16,185,129,0.15)\'" onmouseout="this.style.background=\'rgba(16,185,129,0.08)\'"' +
         ' onclick="document.getElementById(\'vendorCreateModalOverlay\').style.display=\'none\'; window.openUniversalScanner(\'VENDORS\', \'거래처 명함 / 사업자등록증 로드\');">' +
         '<div style="display:flex;align-items:center;gap:12px;"><div style="width:40px;height:40px;background:var(--status-success);border-radius:8px;display:flex;align-items:center;justify-content:center;color:#000;"><i class="ph ph-scan" style="font-size:24px;bold"></i></div>' +
         '<div><div style="font-weight:700;color:var(--status-success);font-size:15px;">AI 자동 스캔 기입</div><div style="font-size:13px;color:var(--text-secondary);margin-top:2px;">명함, 인보이스 사진을 넣으면 3초만에 자동 등록</div></div></div>' +
         '<i class="ph ph-caret-right" style="color:var(--status-success);font-size:20px;"></i>' +
         '</div>' +
         
         '<div style="display:flex;align-items:center;gap:16px;"><div style="flex:1;height:1px;background:var(--border-color);"></div><div style="font-size:12px;color:var(--text-tertiary);font-weight:600;">또는 수동 입력</div><div style="flex:1;height:1px;background:var(--border-color);"></div></div>' +

         '<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">' +
         '<div style="grid-column:1/-1;"><label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:6px;font-weight:600;">업종 카테고리</label><div style="position:relative;"><select id="vc-category" style="width:100%;padding:12px 14px;border-radius:8px;background:rgba(15,23,42,0.6);border:1px solid rgba(255,255,255,0.12);box-shadow:inset 0 2px 4px rgba(0,0,0,0.2);color:var(--text-primary);font-size:14px;appearance:none;outline:none;">' +
         '<option>차량 렌트</option><option>컨테이너/숙소</option><option>중장비/발전기</option><option>이동식 화장실</option><option>기타 자재</option></select>' +
         '<i class="ph ph-caret-down" style="position:absolute;right:14px;top:14px;color:var(--text-tertiary);pointer-events:none;"></i></div></div>' +
         
         '<div style="grid-column:1/-1;"><label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:6px;font-weight:600;">상호명 (업체명) <span style="color:#f43f5e;">*</span></label><input type="text" id="vc-name" placeholder="(주) 나손 기업" style="width:100%;padding:12px 14px;border-radius:8px;background:rgba(15,23,42,0.6);border:1px solid rgba(255,255,255,0.12);box-shadow:inset 0 2px 4px rgba(0,0,0,0.2);color:var(--text-primary);font-size:14px;box-sizing:border-box;outline:none;"></div>' +
         
         '<div><label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:6px;font-weight:600;">담당자 성함</label><input type="text" id="vc-manager" placeholder="홍길동 이사" style="width:100%;padding:12px 14px;border-radius:8px;background:rgba(15,23,42,0.6);border:1px solid rgba(255,255,255,0.12);box-shadow:inset 0 2px 4px rgba(0,0,0,0.2);color:var(--text-primary);font-size:14px;box-sizing:border-box;outline:none;"></div>' +
         '<div><label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:6px;font-weight:600;">연락처 (Phone)</label><input type="text" id="vc-phone" placeholder="000-000-0000" style="width:100%;padding:12px 14px;border-radius:8px;background:rgba(15,23,42,0.6);border:1px solid rgba(255,255,255,0.12);box-shadow:inset 0 2px 4px rgba(0,0,0,0.2);color:var(--text-primary);font-size:14px;box-sizing:border-box;outline:none;"></div>' +
         '<div style="grid-column:1/-1;"><label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:6px;font-weight:600;">수신용 이메일 주소</label><input type="email" id="vc-email" placeholder="billing@company.com" style="width:100%;padding:12px 14px;border-radius:8px;background:rgba(15,23,42,0.6);border:1px solid rgba(255,255,255,0.12);box-shadow:inset 0 2px 4px rgba(0,0,0,0.2);color:var(--text-primary);font-size:14px;box-sizing:border-box;outline:none;"></div>' +
         '</div>' +
         
         '<button onclick="window.submitVendorCreateBtn()" style="width:100%;padding:14px;background:var(--brand-primary);color:white;border:none;border-radius:8px;cursor:pointer;font-size:15px;font-weight:700;margin-top:10px;display:flex;align-items:center;justify-content:center;gap:8px;box-shadow:0 4px 14px rgba(59,130,246,0.3);transition:all 0.2s;"><i class="ph ph-floppy-disk"></i> 마스터 시트에 수동 등록</button>' +
         '</div></div></div>';

    document.getElementById('page-container').innerHTML = h;
  } catch(e) {
    document.getElementById('page-container').innerHTML = '<div style="padding:40px;">오류: ' + e.message + '</div>';
  }
}

    // ============================================================
    // TEAM QR COMMUTE / ATTENDANCE logic
    // ============================================================
    window._scannedTeamCode = null;

    // ── 내 출퇴근 기록 전용 페이지 ───────────────────────────────
    // ── 자동 출퇴근(GPS 지오펜스) — 브라우저 위치를 하이브리드 판정 엔드포인트로 전송 ──
    window._autoAtt = window._autoAtt || { watchId: null };
    function autoAttCsrf() { var e = document.querySelector('meta[name="csrf-token"]'); return e ? e.getAttribute('content') : ''; }
    function autoAttFmtDur(sec) { sec = Math.max(0, sec || 0); return Math.floor(sec / 3600) + '시간 ' + Math.floor((sec % 3600) / 60) + '분'; }
    async function autoAttScApi(fn, args) {
      var r = await fetch('/smart-company-api/' + fn, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': autoAttCsrf(), 'Accept': 'application/json' }, body: JSON.stringify({ args: args || [] }) });
      return await r.json();
    }

    window.initAutoAttendance = function () { autoAttRefresh(); };

    async function autoAttRefresh() {
      var body = document.getElementById('auto-att-body'); var pill = document.getElementById('auto-att-state');
      if (!body) return;
      var st = null;
      try { var r = await fetch('/attendance-geo/status', { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' }); st = await r.json(); } catch (e) { /* ignore */ }
      if (!st || st.success === false) {
        body.innerHTML = '<div style="color:var(--status-warning);font-size:13px">' + ((st && st.error) || '출퇴근 상태를 불러올 수 없습니다. 계정에 직원 정보가 연결되어 있어야 합니다.') + '</div>';
        if (pill) { pill.textContent = '연결 안됨'; pill.style.color = 'var(--status-warning)'; }
        return;
      }
      var stateMap = { on_site: ['근무중', 'var(--status-success)'], left: ['이탈', 'var(--status-warning)'], finalized: ['마감', 'var(--text-tertiary)'], off_site: ['현장 밖', 'var(--text-tertiary)'] };
      var sm = stateMap[st.state] || stateMap.off_site;
      if (pill) { pill.textContent = sm[0]; pill.style.color = sm[1]; }
      var running = window._autoAtt.watchId != null;
      var site = st.site; var noGeo = !site || !site.radius;
      body.innerHTML =
        '<div style="display:flex;flex-wrap:wrap;gap:22px;align-items:center;margin-bottom:14px">' +
        '<div><div style="font-size:11px;color:var(--text-tertiary)">현재 상태</div><div style="font-size:19px;font-weight:800;color:' + sm[1] + '">' + sm[0] + '</div></div>' +
        '<div><div style="font-size:11px;color:var(--text-tertiary)">오늘 근무시간</div><div style="font-size:19px;font-weight:800;color:var(--text-primary)">' + autoAttFmtDur(st.onSiteSeconds) + '</div></div>' +
        '<div><div style="font-size:11px;color:var(--text-tertiary)">현장</div><div style="font-size:14px;font-weight:600;color:var(--text-primary)">' + (site ? (site.code + ' · 반경 ' + (site.radius || '미설정') + (site.radius ? 'm' : '')) : '미배정') + '</div></div>' +
        (st.needsReview ? '<div style="color:var(--status-warning);font-size:12px">⚠ 어제 미마감(관리자 확인 필요)</div>' : '') +
        '</div>' +
        '<div style="margin-bottom:12px"><button class="btn-secondary" style="padding:7px 12px;font-size:12px" onclick="window.autoAttShowLocation()"><i class="ph ph-crosshair"></i> 내 위치 확인</button><span id="auto-att-loc" style="font-size:12px;color:var(--text-tertiary);margin-left:10px"></span></div>' +
        '<div id="auto-att-geo-admin"></div>' +
        (noGeo
          ? '<div style="background:rgba(245,158,11,.12);border:1px solid rgba(245,158,11,.4);border-radius:8px;padding:12px;font-size:12.5px;color:#b45309">이 현장(' + (site ? site.code : '미배정') + ')은 GPS 지오펜스가 아직 설정되지 않아 자동 판정이 안 됩니다. 관리자는 아래 <b>현장 지오펜스 관리</b>에서 현장을 골라 <b>현장에 서서</b> 현재 위치를 중심으로 등록하세요.</div>'
          : '<div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap"><button class="btn-' + (running ? 'secondary' : 'primary') + '" onclick="window.autoAttToggle()" style="padding:10px 18px;font-weight:700">' + (running ? '<i class="ph ph-stop-circle"></i> 자동 감지 중지' : '<i class="ph ph-play-circle"></i> 자동 출퇴근 시작') + '</button><span style="font-size:11.5px;color:var(--text-tertiary);max-width:420px">' + (running ? '위치 감지 중… 이 화면을 열어두면 현장 진입=출근/근무중, 이탈이 자동 기록됩니다. 자정에 마지막 이탈이 퇴근으로 확정됩니다.' : '시작을 누르고 위치 권한을 허용하세요. 현장 반경 안=근무중, 밖 10분=이탈.') + '</span></div>');
      autoAttLoadGeoManager();
    }

    // 관리자: 현장을 골라 그 현장의 지오펜스를 현재 위치로 등록한다.
    async function autoAttLoadGeoManager() {
      var host = document.getElementById('auto-att-geo-admin');
      if (!host) return;
      var d = null;
      try { d = await autoAttScApi('api_getGeofenceSites', []); } catch (e) { /* ignore */ }
      if (!d || !d.canManage || !d.sites || !d.sites.length) { host.innerHTML = ''; return; }
      window._autoAttGeoSites = d.sites;
      var opts = d.sites.map(function (s) {
        var label = s.code + (s.name ? ' · ' + s.name : '') + (s.hasGeo ? ' (반경 ' + s.radius + 'm)' : ' (미설정)');
        var sel = (d.mySiteId && s.id === d.mySiteId) ? ' selected' : '';
        return '<option value="' + s.id + '"' + sel + '>' + label + '</option>';
      }).join('');
      host.innerHTML =
        '<div style="border:1px dashed var(--brand-primary);border-radius:8px;padding:12px;margin-bottom:12px;background:var(--brand-primary-dim)">' +
        '<div style="font-weight:700;font-size:12.5px;margin-bottom:8px"><i class="ph ph-gear-six"></i> 현장 지오펜스 관리 (관리자)</div>' +
        '<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">' +
          '<span style="font-size:12px">현장</span>' +
          '<select id="auto-att-site" onchange="window.autoAttSiteInfo()" style="padding:6px 8px;border:1px solid var(--border-default);border-radius:6px;background:var(--bg-base);color:var(--text-primary);max-width:280px">' + opts + '</select>' +
          '<span style="font-size:12px">반경</span>' +
          '<input id="auto-att-radius" type="number" value="322" style="width:82px;padding:6px 8px;border:1px solid var(--border-default);border-radius:6px;background:var(--bg-base);color:var(--text-primary)">' +
          '<span style="font-size:12px">m</span>' +
          '<button class="btn-primary" style="padding:7px 12px" onclick="window.autoAttSetGeofence()"><i class="ph ph-crosshair-simple"></i> 선택 현장에 현재 위치 등록</button>' +
        '</div>' +
        // 현장에 못 가는 경우 — 조지아 현장을 애리조나 사무실에서 설정해야 할 때가 있다.
        // 그때 길이 없으면 그 현장 사람들은 매일 «확인 필요» 로 쌓인다.
        '<div style="margin-top:10px;padding-top:10px;border-top:1px dashed var(--border-default)">' +
          '<div style="font-size:12px;font-weight:700;margin-bottom:6px">현장에 갈 수 없을 때</div>' +
          '<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">' +
            '<span style="font-size:12px">위도</span>' +
            '<input id="auto-att-lat" type="text" inputmode="decimal" placeholder="32.0809" style="width:120px;padding:6px 8px;border:1px solid var(--border-default);border-radius:6px;background:var(--bg-base);color:var(--text-primary)">' +
            '<span style="font-size:12px">경도</span>' +
            '<input id="auto-att-lng" type="text" inputmode="decimal" placeholder="-81.0912" style="width:120px;padding:6px 8px;border:1px solid var(--border-default);border-radius:6px;background:var(--bg-base);color:var(--text-primary)">' +
            '<button class="btn-secondary" style="padding:7px 12px" onclick="window.autoAttSetGeofenceManual()"><i class="ph ph-map-pin"></i> 입력한 좌표로 등록</button>' +
            '<button class="btn-secondary" style="padding:7px 12px" onclick="window.autoAttSuggestGeofence()"><i class="ph ph-magic-wand"></i> 기록된 출퇴근 위치에서 제안</button>' +
          '</div>' +
          '<div id="auto-att-suggest" style="font-size:11.5px;color:var(--text-tertiary);margin-top:6px"></div>' +
          '<div style="font-size:11px;color:var(--text-tertiary);margin-top:4px">※ 구글 지도에서 현장을 오른쪽 클릭하면 좌표가 나옵니다. 그대로 붙여 넣으세요(예: 32.0809, -81.0912).</div>' +
        '</div>' +
        '<div id="auto-att-site-info" style="font-size:11.5px;color:var(--text-tertiary);margin-top:8px"></div>' +
        '<div style="font-size:11px;color:var(--text-tertiary);margin-top:4px">※ 등록하려는 현장에 실제로 서 있는 상태에서(실내 진입 전, 현장 외곽 권장) 눌러야 정확합니다.</div>' +
        '</div>';
      window.autoAttSiteInfo();
    }

    window.autoAttSiteInfo = function () {
      var sel = document.getElementById('auto-att-site'); var info = document.getElementById('auto-att-site-info');
      if (!sel || !info) return;
      var s = (window._autoAttGeoSites || []).filter(function (x) { return String(x.id) === String(sel.value); })[0];
      if (!s) { info.textContent = ''; return; }
      if (s.hasGeo) {
        info.innerHTML = '현재 등록됨 — 위도 <b>' + Number(s.lat).toFixed(6) + '</b>, 경도 <b>' + Number(s.lng).toFixed(6) + '</b>, 반경 <b>' + s.radius + 'm</b>. 다시 등록하면 덮어씁니다.';
        var rad = document.getElementById('auto-att-radius'); if (rad) rad.value = s.radius;
      } else {
        info.innerHTML = '<span style="color:#b45309">아직 지오펜스가 없습니다. 이 현장에 서서 등록하세요.</span>';
      }
    };

    window.autoAttToggle = function () {
      if (window._autoAtt.watchId != null) { navigator.geolocation.clearWatch(window._autoAtt.watchId); window._autoAtt.watchId = null; autoAttRefresh(); return; }
      if (!navigator.geolocation) { alert('이 브라우저는 위치를 지원하지 않습니다.'); return; }
      window._autoAtt.watchId = navigator.geolocation.watchPosition(
        function (pos) { autoAttPing(pos.coords.latitude, pos.coords.longitude, pos.coords.accuracy); },
        function (err) { alert('위치 권한이 필요합니다: ' + err.message); if (window._autoAtt.watchId != null) { navigator.geolocation.clearWatch(window._autoAtt.watchId); window._autoAtt.watchId = null; } autoAttRefresh(); },
        { enableHighAccuracy: true, maximumAge: 10000, timeout: 20000 }
      );
      autoAttRefresh();
    };

    async function autoAttPing(lat, lng, acc) {
      try {
        var r = await fetch('/attendance-geo/ping', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': autoAttCsrf(), 'Accept': 'application/json' }, body: JSON.stringify({ lat: lat, lng: lng, accuracy: Math.round(acc || 0), clientTs: Math.floor(Date.now() / 1000) }) });
        var j = await r.json();
        var pill = document.getElementById('auto-att-state');
        if (j && j.success && pill) {
          var m = { on_site: ['근무중', 'var(--status-success)'], left: ['이탈', 'var(--status-warning)'], off_site: ['현장 밖', 'var(--text-tertiary)'] }[j.status] || ['현장 밖', 'var(--text-tertiary)'];
          pill.textContent = m[0] + (j.kind === 'enter' ? ' (출근)' : (j.kind === 'exit' ? ' (이탈)' : ''));
          pill.style.color = m[1];
        }
      } catch (e) { /* 일시 오류 무시 */ }
    }

    window.autoAttShowLocation = function () {
      var el = document.getElementById('auto-att-loc');
      if (!navigator.geolocation) { if (el) el.textContent = '이 브라우저는 위치를 지원하지 않습니다.'; return; }
      if (el) el.textContent = '위치 확인 중…';
      navigator.geolocation.getCurrentPosition(function (pos) {
        var la = pos.coords.latitude.toFixed(6), ln = pos.coords.longitude.toFixed(6), ac = Math.round(pos.coords.accuracy || 0);
        if (el) el.innerHTML = '위도 <b>' + la + '</b> · 경도 <b>' + ln + '</b> · 정확도 ±' + ac + 'm · <a href="https://maps.google.com/?q=' + la + ',' + ln + '" target="_blank" style="color:var(--brand-primary)">지도에서 보기</a>';
      }, function (err) { if (el) el.textContent = '위치 권한이 필요합니다: ' + err.message; }, { enableHighAccuracy: true, timeout: 20000 });
    };

    window.autoAttSetGeofence = function () {
      if (!navigator.geolocation) { alert('위치 미지원'); return; }
      var radius = (document.getElementById('auto-att-radius') || {}).value || 322;
      var siteSel = document.getElementById('auto-att-site');
      var siteId = siteSel ? siteSel.value : null;
      var siteLabel = siteSel && siteSel.selectedIndex >= 0 ? siteSel.options[siteSel.selectedIndex].text : '내 현장';
      if (!confirm('[' + siteLabel + '] 현장의 지오펜스를 지금 내 위치(반경 ' + radius + 'm)로 설정할까요?\n이 현장에 실제로 서 있어야 정확합니다.')) return;
      navigator.geolocation.getCurrentPosition(async function (pos) {
        var r = await autoAttScApi('api_setMySiteGeofence', [pos.coords.latitude, pos.coords.longitude, Number(radius), siteId]);
        if (r && r.success) { if (window.showToast) window.showToast('현장 ' + r.site + ' 지오펜스를 설정했습니다(반경 ' + r.radius + 'm). 해당 현장 작업자 전원에게 적용됩니다.', 'success'); autoAttRefresh(); }
        else alert('설정 실패: ' + ((r && r.error) || '오류'));
      }, function (err) { alert('위치 권한이 필요합니다: ' + err.message); }, { enableHighAccuracy: true });
    };

    // 좌표를 손으로 넣어 등록한다. 서버 쪽은 이미 위도·경도를 인자로 받고 있었다 —
    // 화면이 브라우저 위치로만 채워 넣고 있었을 뿐이다.
    window.autoAttSetGeofenceManual = async function () {
      var lat = parseFloat(((document.getElementById('auto-att-lat') || {}).value || '').trim());
      var lng = parseFloat(((document.getElementById('auto-att-lng') || {}).value || '').trim());
      if (!isFinite(lat) || !isFinite(lng)) { alert('위도와 경도를 숫자로 넣어 주세요. 예: 32.0809 / -81.0912'); return; }
      if (lat < -90 || lat > 90 || lng < -180 || lng > 180) { alert('좌표 범위가 올바르지 않습니다. 위도 -90~90, 경도 -180~180.'); return; }
      var radius = (document.getElementById('auto-att-radius') || {}).value || 322;
      var siteSel = document.getElementById('auto-att-site');
      var siteId = siteSel ? siteSel.value : null;
      var siteLabel = siteSel && siteSel.selectedIndex >= 0 ? siteSel.options[siteSel.selectedIndex].text : '내 현장';
      if (!confirm('[' + siteLabel + '] 의 중심을\n위도 ' + lat + ' · 경도 ' + lng + ' · 반경 ' + radius + 'm\n로 설정할까요?')) return;
      var r = await autoAttScApi('api_setMySiteGeofence', [lat, lng, Number(radius), siteId]);
      if (r && r.success) { if (window.showToast) window.showToast('현장 ' + r.site + ' 지오펜스를 설정했습니다(반경 ' + r.radius + 'm).'); autoAttLoadGeoManager(); }
      else alert('설정 실패: ' + ((r && r.error) || '오류'));
    };

    // 이미 찍힌 출퇴근 위치에서 현장 중심을 제안한다. 등록까지 하지는 않는다 —
    // 사람이 숫자를 보고 «맞다» 고 판단한 뒤에 누르는 편이 안전하다.
    window.autoAttSuggestGeofence = async function () {
      var out = document.getElementById('auto-att-suggest');
      var siteSel = document.getElementById('auto-att-site');
      var siteId = siteSel ? siteSel.value : null;
      if (out) out.textContent = '기록을 찾는 중…';
      var r = await autoAttScApi('api_suggestSiteGeofence', [siteId]);
      if (!r || !r.success) { if (out) out.textContent = (r && r.error) || '제안할 수 없습니다.'; return; }
      var la = document.getElementById('auto-att-lat');
      var ln = document.getElementById('auto-att-lng');
      var ra = document.getElementById('auto-att-radius');
      if (la) la.value = r.lat;
      if (ln) ln.value = r.lng;
      if (ra) ra.value = r.radius;
      if (out) out.innerHTML = '출퇴근 기록 <b>' + r.samples + '건</b>의 가운데입니다. 반경 <b>' + r.radius + 'm</b> 를 제안합니다. ' +
        '<a href="https://maps.google.com/?q=' + r.lat + ',' + r.lng + '" target="_blank" rel="noopener">지도에서 확인</a> 후 <b>입력한 좌표로 등록</b> 을 누르세요.';
    };

    window.renderMyAttendance = function() {
      const pc = document.getElementById('page-container');
      if (!pc) return;
      const now = new Date();
      const pad = n => String(n).padStart(2, '0');
      const fmt = d => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
      const monthStart = fmt(new Date(now.getFullYear(), now.getMonth(), 1));
      // 기본 종료일은 당월 말일 — 브라우저/서버 타임존 차이로 오늘 기록이 누락되지 않도록.
      const today = fmt(new Date(now.getFullYear(), now.getMonth() + 1, 0));

      pc.innerHTML =
        '<div class="header-section"><div><h1 class="page-title"><i class="ph ph-clock" style="color:var(--brand-primary);"></i> 내 출퇴근 기록</h1>' +
        '<p class="page-subtitle">기간별 출퇴근 이력과 근태 요약을 확인합니다.</p></div>' +
        '<div class="action-row"><button class="btn-primary" style="padding:8px 16px; border-radius:8px; border:none; background:var(--brand-primary); color:white; font-weight:600; cursor:pointer; display:inline-flex; align-items:center; gap:6px;" onclick="window.openMyCommuteModal()"><i class="ph ph-plus"></i> 출퇴근 등록</button></div></div>' +
        '<div class="panel" id="auto-att-card" style="margin-bottom:16px;border:1px solid var(--brand-primary);border-radius:12px;overflow:hidden">' +
        '<div class="panel-header" style="background:var(--brand-primary-dim);padding:14px 20px;display:flex;align-items:center;justify-content:space-between"><div class="panel-title" style="font-size:14px;font-weight:800"><i class="ph ph-map-pin-area" style="color:var(--brand-primary)"></i> 자동 출퇴근 (GPS)</div><span id="auto-att-state" style="font-size:12px;font-weight:700;color:var(--text-tertiary)">확인 중…</span></div>' +
        '<div class="panel-body" id="auto-att-body" style="padding:16px 20px"><div style="color:var(--text-tertiary);font-size:13px">GPS 상태 확인 중…</div></div>' +
        '</div>' +
        '<div class="panel" style="margin-bottom:16px; border:1px solid var(--border-color); background:var(--bg-surface); border-radius:12px; padding:16px 20px; display:flex; flex-wrap:wrap; align-items:center; gap:12px;">' +
        '<span style="font-size:12px; color:var(--text-tertiary); font-weight:600;">조회 기간</span>' +
        '<input type="date" id="my-att-start" value="' + monthStart + '" style="padding:8px 10px; border:1px solid var(--border-color); border-radius:8px; background:var(--bg-base); color:var(--text-primary); font-size:13px;">' +
        '<span style="color:var(--text-tertiary);">~</span>' +
        '<input type="date" id="my-att-end" value="' + today + '" style="padding:8px 10px; border:1px solid var(--border-color); border-radius:8px; background:var(--bg-base); color:var(--text-primary); font-size:13px;">' +
        '<button class="btn-secondary" style="padding:8px 16px; border-radius:8px; font-weight:600; cursor:pointer;" onclick="window.loadMyAttendance()"><i class="ph ph-magnifying-glass"></i> 조회</button>' +
        '</div>' +
        '<div id="my-att-kpis" style="display:grid; grid-template-columns:repeat(4, 1fr); gap:12px; margin-bottom:16px;"></div>' +
        '<div class="panel" style="border:1px solid var(--border-color); background:var(--bg-surface); border-radius:12px; overflow:hidden;">' +
        '<div class="panel-header" style="padding:14px 20px; border-bottom:1px solid var(--border-subtle);"><div class="panel-title" style="font-size:13px; font-weight:700;"><i class="ph ph-list-bullets"></i> 일자별 기록</div></div>' +
        '<div class="panel-body" style="padding:0; overflow-x:auto;">' +
        '<table class="data-table" style="width:100%; border-collapse:collapse;">' +
        '<thead><tr>' +
        '<th style="text-align:left; padding:10px 16px; font-size:11px; color:var(--text-tertiary);">날짜</th>' +
        '<th style="text-align:left; padding:10px 16px; font-size:11px; color:var(--text-tertiary);">출근</th>' +
        '<th style="text-align:left; padding:10px 16px; font-size:11px; color:var(--text-tertiary);">퇴근</th>' +
        '<th style="text-align:left; padding:10px 16px; font-size:11px; color:var(--text-tertiary);">근무시간</th>' +
        '</tr></thead>' +
        '<tbody id="my-att-body"><tr><td colspan="4" style="text-align:center; padding:24px; color:var(--text-tertiary);">조회 중...</td></tr></tbody>' +
        '</table></div></div>';

      window.loadMyAttendance();
      window.initAutoAttendance();
    };

    window.loadMyAttendance = async function() {
      const kpiEl = document.getElementById('my-att-kpis');
      const body = document.getElementById('my-att-body');
      if (!body) return;
      const start = (document.getElementById('my-att-start') || {}).value || null;
      const end = (document.getElementById('my-att-end') || {}).value || null;
      body.innerHTML = '<tr><td colspan="4" style="text-align:center; padding:24px; color:var(--text-tertiary);">조회 중...</td></tr>';

      const kpiCard = (label, value, color) =>
        '<div class="panel" style="border:1px solid var(--border-color); background:var(--bg-surface); border-radius:12px; padding:16px 18px;">' +
        '<div style="font-size:12px; color:var(--text-tertiary); margin-bottom:6px;">' + label + '</div>' +
        '<div style="font-size:24px; font-weight:700; color:' + (color || 'var(--text-primary)') + ';">' + value + '</div></div>';

      try {
        // 일자별 집계(출근·퇴근·근무시간을 하루 한 줄로) 조회 — KPI도 동일 응답에 포함된다.
        const summary = await window.API.getHrAttendanceSummary(start, end);

        if (!summary || !summary.success) {
          if (kpiEl) kpiEl.innerHTML = '';
          body.innerHTML = '<tr><td colspan="4" style="text-align:center; padding:24px; color:var(--status-warning);">' +
            ((summary && summary.message) || '출퇴근 기록을 불러올 수 없습니다.') +
            '<br><span style="font-size:11px; color:var(--text-tertiary);">계정에 연결된 직원 정보가 없으면 관리자에게 직원 연동을 요청하세요.</span></td></tr>';
          return;
        }

        const k = summary.kpis || {};
        if (kpiEl) {
          kpiEl.innerHTML =
            kpiCard('총 근무시간', (k.work_hours || 0) + ' h', 'var(--brand-primary)') +
            kpiCard('지각', (k.lates || 0) + ' 회', (k.lates ? 'var(--status-warning)' : 'var(--text-primary)')) +
            kpiCard('조기퇴근', (k.early_outs || 0) + ' 회', (k.early_outs ? 'var(--status-warning)' : 'var(--text-primary)')) +
            kpiCard('결근(평일)', (k.absences || 0) + ' 일', (k.absences ? 'var(--status-danger)' : 'var(--text-primary)'));
        }

        const records = summary.records || [];
        if (records.length === 0) {
          body.innerHTML = '<tr><td colspan="4" style="text-align:center; padding:24px; color:var(--text-tertiary);">해당 기간의 출퇴근 기록이 없습니다.</td></tr>';
          return;
        }
        body.innerHTML = records.map(r => {
          const hasIn = r.clock_in && r.clock_in !== '-';
          const hasOut = r.clock_out && r.clock_out !== '-';
          const cin = hasIn ? '<span style="color:var(--status-success); font-weight:700;">' + r.clock_in + '</span>' : '<span style="color:var(--text-tertiary);">미기록</span>';
          const cout = hasOut ? '<span style="color:var(--status-warning); font-weight:700;">' + r.clock_out + '</span>' : '<span style="color:var(--text-tertiary);">미기록</span>';
          const hours = r.work_hours && r.work_hours !== '-' ? r.work_hours : '-';
          return '<tr style="border-bottom:1px solid var(--border-subtle);">' +
            '<td style="padding:12px 16px; font-weight:600;">' + (r.date || '-') + '</td>' +
            '<td class="cell-mono" style="padding:12px 16px;">' + cin + '</td>' +
            '<td class="cell-mono" style="padding:12px 16px;">' + cout + '</td>' +
            '<td style="padding:12px 16px; font-weight:600;">' + hours + '</td></tr>';
        }).join('');
      } catch (err) {
        if (kpiEl) kpiEl.innerHTML = '';
        body.innerHTML = '<tr><td colspan="4" style="text-align:center; padding:24px; color:var(--status-danger);">조회 실패: ' + err.message + '</td></tr>';
      }
    };

    window._myCommuteHtmlTemplate = function(scannedCode) {
      const today = new Date().toLocaleDateString('ko-KR', { year: 'numeric', month: 'long', day: 'numeric', weekday: 'long' });
      const isQr = !!scannedCode;

      // 상단 "내 출퇴근" 버튼으로 진입하면 QR 없이 웹 포탈로 직접 출퇴근, QR 스캔으로 진입하면 팀 QR 검증 방식.
      const panelTitle = isQr
        ? '<i class="ph ph-qr-code" style="color:var(--brand-primary);"></i> QR 팀별 출퇴근'
        : '<i class="ph ph-desktop" style="color:var(--brand-primary);"></i> 웹 포탈 출퇴근';

      let validationHtml = '';
      if (isQr) {
        validationHtml = '<div style="background:rgba(37,99,235,0.08); border:1px dashed var(--brand-primary); padding:10px 14px; border-radius:8px; font-size:12px; margin-bottom:12px; text-align:center;">' +
          '<span style="color:var(--text-secondary);">스캔한 팀 코드:</span> ' +
          '<strong style="color:var(--brand-primary); font-size:13px;">' + scannedCode + '</strong>' +
          '</div>';
      }

      const statusRow = isQr
        ? '<div style="display:flex; justify-content:space-between;"><span style="color:var(--text-tertiary);">스캔 검증 상태</span><span id="commute-validation-status" style="font-weight:700; color:var(--status-warning);">스캔 대기 중</span></div>'
        : '<div style="display:flex; justify-content:space-between;"><span style="color:var(--text-tertiary);">기록 방식</span><span style="font-weight:700; color:var(--brand-primary);">웹 포탈</span></div>';

      // QR 모드는 스캔 검증 후 활성화되므로 disabled, 웹 포탈 모드는 즉시 활성화.
      const onIn = isQr ? "window.submitCommuteQr('clock_in')" : "window.submitMyCommute('clock_in')";
      const onOut = isQr ? "window.submitCommuteQr('clock_out')" : "window.submitMyCommute('clock_out')";
      const disabledAttr = isQr ? ' disabled' : '';
      const footerMsg = isQr
        ? '현장의 팀 QR 코드를 카메라로 정확히 스캔해 주세요.'
        : '버튼을 눌러 지금 시각으로 출근 또는 퇴근을 기록합니다.';

      return '<div class="panel" style="margin-bottom:16px; border:1px solid var(--border-color); background:var(--bg-surface); border-radius:12px; overflow:hidden;">' +
        '<div class="panel-header" style="display:flex; justify-content:space-between; align-items:center; padding:14px 20px; border-bottom:1px solid var(--border-subtle);">' +
        '<div class="panel-title" style="font-size:13px; font-weight:700;">' + panelTitle + '</div>' +
        '<span style="font-size:11px; font-weight:600; color:var(--brand-primary);">' + today + '</span>' +
        '</div>' +
        '<div class="panel-body padded" style="padding:20px; display:flex; flex-direction:column; gap:16px;">' +
        validationHtml +
        '<div style="background:var(--bg-base); border:1px solid var(--border-subtle); border-radius:8px; padding:14px; font-size:12px; display:flex; flex-direction:column; gap:10px;">' +
        '<div style="display:flex; justify-content:space-between;"><span style="color:var(--text-tertiary);">내 성명</span><span style="font-weight:700; color:var(--text-primary);">' + (authenticatedAccount.employee_name || authenticatedAccount.name) + '</span></div>' +
        '<div style="display:flex; justify-content:space-between;"><span style="color:var(--text-tertiary);">내 권한</span><span style="font-weight:700; color:var(--text-primary);">' + authenticatedAccount.role + '</span></div>' +
        statusRow +
        '</div>' +
        '<div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">' +
        '<button id="btn-clock-in" onclick="' + onIn + '" class="btn-primary" style="padding:14px; font-size:14px; font-weight:700; border-radius:8px; display:flex; flex-direction:column; align-items:center; gap:6px;"' + disabledAttr + '>' +
        '<i class="ph ph-sign-in" style="font-size:20px;"></i><span>출근 등록</span></button>' +
        '<button id="btn-clock-out" onclick="' + onOut + '" class="btn-secondary" style="padding:14px; font-size:14px; font-weight:700; border-radius:8px; display:flex; flex-direction:column; align-items:center; gap:6px;"' + disabledAttr + '>' +
        '<i class="ph ph-sign-out" style="font-size:20px;"></i><span>퇴근 등록</span></button>' +
        '</div>' +
        '<div id="commute-message" style="font-size:11px; text-align:center; color:var(--text-tertiary);">' + footerMsg + '</div>' +
        '</div></div>' +
        '<div class="panel" style="border:1px solid var(--border-color); background:var(--bg-surface); border-radius:12px; overflow:hidden;">' +
        '<div class="panel-header" style="padding:14px 20px; border-bottom:1px solid var(--border-subtle);"><div class="panel-title" style="font-size:13px;"><i class="ph ph-list-bullets"></i> 내 출퇴근 기록 (최근 90일)</div></div>' +
        '<div class="panel-body" style="padding:0; overflow-x:auto;">' +
        '<table class="data-table" id="my-attendance-table" style="width:100%; border-collapse:collapse;">' +
        '<thead><tr><th style="text-align:left; padding:10px 14px; font-size:11px; color:var(--text-tertiary);">날짜</th><th style="text-align:left; padding:10px 14px; font-size:11px; color:var(--text-tertiary);">출근</th><th style="text-align:left; padding:10px 14px; font-size:11px; color:var(--text-tertiary);">퇴근</th><th style="text-align:left; padding:10px 14px; font-size:11px; color:var(--text-tertiary);">근무시간</th></tr></thead>' +
        '<tbody id="my-attendance-logs-body"><tr><td colspan="4" style="text-align:center; padding:20px; color:var(--text-tertiary);">기록 조회 중...</td></tr></tbody>' +
        '</table></div></div>';
    };

    window.getUserGpsLocation = function() {
      return new Promise(function(resolve, reject) {
        if (!navigator.geolocation) {
          reject(new Error('이 브라우저는 GPS 위치 정보(Geolocation)를 지원하지 않습니다.'));
          return;
        }

        const options = {
          enableHighAccuracy: true,
          timeout: 10000,
          maximumAge: 0
        };

        navigator.geolocation.getCurrentPosition(
          function(position) {
            let isMocked = false;
            if (position.mocked === true || (position.coords && position.coords.mocked)) {
              isMocked = true;
            }
            if (position.coords.accuracy === 0) {
              isMocked = true;
            }
            resolve({
              lat: position.coords.latitude,
              lng: position.coords.longitude,
              accuracy: position.coords.accuracy,
              isMocked: isMocked,
              timestamp: Math.floor(Date.now() / 1000)
            });
          },
          function(error) {
            let msg = 'GPS 위치 정보를 가져오는데 실패했습니다.';
            if (error.code === error.PERMISSION_DENIED) {
              msg = '위치 정보 권한이 거부되었습니다. 브라우저 설정에서 위치 권한을 허용해 주세요.';
            } else if (error.code === error.POSITION_UNAVAILABLE) {
              msg = '위치 정보를 사용할 수 없습니다. GPS 신호 수신이 원활한 실외에서 시도해 주세요.';
            } else if (error.code === error.TIMEOUT) {
              msg = '위치 정보 수신 시간이 초과되었습니다. 다시 시도해 주세요.';
            }
            reject(new Error(msg));
          },
          options
        );
      });
    };

    window.saveOfflineCommute = async function(eventType, lat, lng, accuracy) {
      const now = new Date();
      const localTimeStr = now.getFullYear() + '-' + 
        String(now.getMonth() + 1).padStart(2, '0') + '-' + 
        String(now.getDate()).padStart(2, '0') + ' ' + 
        String(now.getHours()).padStart(2, '0') + ':' + 
        String(now.getMinutes()).padStart(2, '0') + ':' + 
        String(now.getSeconds()).padStart(2, '0');

      const empId = (window.authenticatedAccount || {}).employee_id || null;
      if (!empId) {
        throw new Error('인증 계정에 연동된 직원 정보가 없어 오프라인 기록을 할 수 없습니다.');
      }
      
      {{-- APP_KEY 를 그대로 보내면 화면 소스만 봐도 세션·쿠키를 여는 열쇠가 넘어간다. --}}
      const secret = @json(\App\Support\AttendanceSignature::key());
      const message = empId + '_' + eventType + '_' + localTimeStr + '_' + lat + '_' + lng;
      let token = '';
      try {
        const encoder = new TextEncoder();
        const keyData = encoder.encode(secret);
        const messageData = encoder.encode(message);
        const cryptoKey = await window.crypto.subtle.importKey(
          'raw', 
          keyData, 
          { name: 'HMAC', hash: 'SHA-256' }, 
          false, 
          ['sign']
        );
        const signature = await window.crypto.subtle.sign('HMAC', cryptoKey, messageData);
        const hashArray = Array.from(new Uint8Array(signature));
        token = hashArray.map(b => b.toString(16).padStart(2, '0')).join('');
      } catch (e) {
        token = 'fallback_token';
      }

      const logItem = {
        employee_id: empId,
        event_type: eventType,
        event_at: localTimeStr,
        latitude: lat,
        longitude: lng,
        accuracy: accuracy,
        token: token
      };

      let queue = [];
      try {
        queue = JSON.parse(localStorage.getItem('smart_attendance_offline_queue') || '[]');
      } catch (err) {
        queue = [];
      }
      
      const isDup = queue.some(item => item.event_type === eventType && item.event_at.slice(0, 10) === localTimeStr.slice(0, 10));
      if (!isDup) {
        queue.push(logItem);
        localStorage.setItem('smart_attendance_offline_queue', JSON.stringify(queue));
      }

      return {
        success: true,
        message: '인터넷 오프라인 상태입니다. 출퇴근 기록이 기기에 안전하게 저장되었으며, 네트워크 복구 시 자동 전송됩니다.'
      };
    };

    window.syncOfflineCommutes = async function() {
      if (!navigator.onLine) return;
      
      let queue = [];
      try {
        queue = JSON.parse(localStorage.getItem('smart_attendance_offline_queue') || '[]');
      } catch (err) {
        return;
      }
      
      if (queue.length === 0) return;
      
      console.log('오프라인 출퇴근 대기록 감지: ' + queue.length + '건 동기화 실행');
      
      try {
        const res = await gsRun('api_syncOfflineAttendance', [queue], { success: false });
        if (res && res.success) {
          localStorage.removeItem('smart_attendance_offline_queue');
          showToast('⚡ 오프라인 상태에서 기록된 출퇴근 내역이 서버에 동기화 완료되었습니다!');
          if (typeof window.loadMyCommuteLogs === 'function') {
            window.loadMyCommuteLogs();
          }
        } else {
          console.warn('동기화 실패:', res.message);
        }
      } catch (err) {
        console.error('동기화 처리 실패:', err);
      }
    };

    window.addEventListener('online', window.syncOfflineCommutes);
    setTimeout(window.syncOfflineCommutes, 3000);

    window.openMyCommuteModal = function(teamCode) {
      window._scannedTeamCode = teamCode || null;
      const modal = document.getElementById('myCommuteModalOverlay');
      if (modal) {
        modal.style.display = 'flex';
        document.getElementById('my-commute-modal-body').innerHTML = window._myCommuteHtmlTemplate(teamCode);
        window.loadMyCommuteLogs();
        // QR 스캔으로 진입한 경우에만 코드 검증으로 버튼을 활성화한다. 웹 포탈 모드는 이미 활성 상태.
        if (teamCode) window.validateScannedTeamCode(teamCode);
      }
    };

    window.closeMyCommuteModal = function() {
      const modal = document.getElementById('myCommuteModalOverlay');
      if (modal) {
        modal.style.display = 'none';
      }
    };

    window.loadMyCommuteLogs = async function() {
      const body = document.getElementById('my-attendance-logs-body');
      if (!body) return;
      try {
        const today = new Date().toISOString().slice(0, 10);
        // 오늘뿐 아니라 지난 기록도 함께 — 최근 90일 범위 조회.
        const fromDate = new Date(Date.now() - 90 * 24 * 60 * 60 * 1000).toISOString().slice(0, 10);
        const args = [authenticatedAccount.employee_id, fromDate, today];
        // 방금 기록한 출퇴근이 즉시 반영되도록 캐시를 무효화하고 항상 최신 기록을 조회한다.
        delete window.apiCache['api_getHrAttendanceRecords' + JSON.stringify(args)];
        const res = await gsRun('api_getHrAttendanceRecords', args, { success: false, records: [] });
        if (res && res.success && res.records && res.records.length > 0) {
          // 최신 날짜가 위로 오도록 정렬.
          const sorted = res.records.slice().sort((a, b) => String(b.date || '').localeCompare(String(a.date || '')));
          body.innerHTML = sorted.map(r => {
            const hasIn = r.clock_in && r.clock_in !== '-';
            const hasOut = r.clock_out && r.clock_out !== '-';
            const clockIn = hasIn ? '<span style="color:var(--status-success); font-weight:700;">' + r.clock_in + '</span>' : '<span style="color:var(--text-tertiary);">미기록</span>';
            const clockOut = hasOut ? '<span style="color:var(--status-warning); font-weight:700;">' + r.clock_out + '</span>' : '<span style="color:var(--text-tertiary);">미기록</span>';
            const hours = r.work_hours && r.work_hours !== '-' ? r.work_hours : '-';
            return '<tr style="border-bottom:1px solid var(--border-subtle);"><td style="padding:10px 14px; font-weight:600;">' + (r.date || '-') + '</td><td class="cell-mono" style="padding:10px 14px;">' + clockIn + '</td><td class="cell-mono" style="padding:10px 14px;">' + clockOut + '</td><td style="padding:10px 14px;">' + hours + '</td></tr>';
          }).join('');
        } else {
          body.innerHTML = '<tr><td colspan="4" style="text-align:center; padding:20px; color:var(--text-tertiary);">최근 출퇴근 기록이 존재하지 않습니다.</td></tr>';
        }
      } catch (err) {
        body.innerHTML = '<tr><td colspan="4" style="text-align:center; padding:20px; color:var(--status-danger);">이력 조회 실패: ' + err.message + '</td></tr>';
      }
    };

    window.validateScannedTeamCode = function(teamCode) {
      const statusEl = document.getElementById('commute-validation-status');
      const msgEl = document.getElementById('commute-message');
      const btnIn = document.getElementById('btn-clock-in');
      const btnOut = document.getElementById('btn-clock-out');

      if (!teamCode) {
        if (statusEl) statusEl.innerHTML = '<span style="color:var(--status-danger);">스캔 실패 (코드 없음)</span>';
        if (msgEl) msgEl.innerText = '올바른 QR 코드를 스캔해 주세요.';
        return;
      }

      if (statusEl) {
        statusEl.innerHTML = '<span style="color:var(--status-success);"><i class="ph ph-check-circle"></i> 스캔 확인 완료</span>';
      }
      if (msgEl) {
        msgEl.innerHTML = '<span style="color:var(--brand-primary); font-weight:700;">본인 인증이 활성화되었습니다. 출퇴근을 선택해주세요.</span>';
      }
      if (btnIn) btnIn.disabled = false;
      if (btnOut) btnOut.disabled = false;
    };

    window.submitMyCommute = async function(eventType) {
      const btnIn = document.getElementById('btn-clock-in');
      const btnOut = document.getElementById('btn-clock-out');
      const msgEl = document.getElementById('commute-message');
      if (btnIn) btnIn.disabled = true;
      if (btnOut) btnOut.disabled = true;

      showToast('GPS 위치 정보 수집 중...');
      let gpsData = null;
      try {
        gpsData = await window.getUserGpsLocation();
      } catch (gpsErr) {
        alert(gpsErr.message);
        if (msgEl) {
          msgEl.innerHTML = '<span style="color:var(--status-danger); font-weight:700;"><i class="ph ph-warning"></i> GPS 수집 실패</span>';
        }
        if (btnIn) btnIn.disabled = false;
        if (btnOut) btnOut.disabled = false;
        return;
      }

      if (!navigator.onLine) {
        showToast('오프라인 감지: 로컬 백업 중...');
        try {
          const offlineRes = await window.saveOfflineCommute(eventType, gpsData.lat, gpsData.lng, gpsData.accuracy, null);
          if (offlineRes.success) {
            showToast(offlineRes.message);
            if (msgEl) {
              msgEl.innerHTML = '<span style="color:var(--status-warning); font-weight:700;"><i class="ph ph-floppy-disk"></i> 오프라인 저장 완료</span>';
            }
            setTimeout(function() {
              window.closeMyCommuteModal();
            }, 2500);
          }
        } catch (err) {
          alert('오프라인 저장 실패: ' + err.message);
          if (btnIn) btnIn.disabled = false;
          if (btnOut) btnOut.disabled = false;
        }
        return;
      }

      showToast(eventType === 'clock_in' ? '출근 기록 중...' : '퇴근 기록 중...');
      try {
        const res = await gsRun('api_clockInWithGps', [
          eventType,
          gpsData.lat,
          gpsData.lng,
          gpsData.accuracy,
          gpsData.isMocked,
          gpsData.timestamp
        ], { success: false });

        if (res && res.success) {
          showToast(res.message);
          window.loadMyCommuteLogs();
          if (msgEl) {
            msgEl.innerHTML = '<span style="color:var(--status-success); font-weight:700;"><i class="ph ph-check-circle"></i> ' + res.message + '</span>';
          }
          setTimeout(function() {
            window.closeMyCommuteModal();
          }, 2000);
        } else {
          if (msgEl) {
            msgEl.innerHTML = '<span style="color:var(--status-danger); font-weight:700;"><i class="ph ph-x-circle"></i> ' + (res.message || '기록 실패') + '</span>';
          }
          alert(res.message || '출퇴근 기록에 실패했습니다.');
          if (btnIn) btnIn.disabled = false;
          if (btnOut) btnOut.disabled = false;
        }
      } catch (err) {
        console.warn('서버 전송 오류, 오프라인 임시 저장으로 전환합니다.', err);
        try {
          const offlineRes = await window.saveOfflineCommute(eventType, gpsData.lat, gpsData.lng, gpsData.accuracy, null);
          if (offlineRes.success) {
            showToast('네트워크 오류로 오프라인 저장 완료');
            if (msgEl) {
              msgEl.innerHTML = '<span style="color:var(--status-warning); font-weight:700;"><i class="ph ph-floppy-disk"></i> 오프라인 임시 저장 완료</span>';
            }
            setTimeout(function() {
              window.closeMyCommuteModal();
            }, 2500);
          }
        } catch (backupErr) {
          alert('서버 전송 오류 및 오프라인 백업 실패: ' + backupErr.message);
          if (btnIn) btnIn.disabled = false;
          if (btnOut) btnOut.disabled = false;
        }
      }
    };

    window.submitCommuteQr = async function(eventType) {
      if (!window._scannedTeamCode) {
        alert('스캔된 팀 코드가 없습니다. 다시 QR 코드를 스캔해 주세요.');
        return;
      }
      const btnIn = document.getElementById('btn-clock-in');
      const btnOut = document.getElementById('btn-clock-out');
      const msgEl = document.getElementById('commute-message');
      if (btnIn) btnIn.disabled = true;
      if (btnOut) btnOut.disabled = true;

      showToast('GPS 위치 정보 수집 중...');
      let gpsData = null;
      try {
        gpsData = await window.getUserGpsLocation();
      } catch (gpsErr) {
        alert(gpsErr.message);
        if (msgEl) {
          msgEl.innerHTML = '<span style="color:var(--status-danger); font-weight:700;"><i class="ph ph-warning"></i> GPS 수집 실패</span>';
        }
        if (btnIn) btnIn.disabled = false;
        if (btnOut) btnOut.disabled = false;
        return;
      }

      if (!navigator.onLine) {
        showToast('오프라인 감지: QR 스캔 정보 오프라인 저장 중...');
        try {
          const offlineRes = await window.saveOfflineCommute(eventType, gpsData.lat, gpsData.lng, gpsData.accuracy, window._scannedTeamCode);
          if (offlineRes.success) {
            showToast('QR 오프라인 저장 완료');
            if (msgEl) {
              msgEl.innerHTML = '<span style="color:var(--status-warning); font-weight:700;"><i class="ph ph-floppy-disk"></i> QR 오프라인 저장 완료</span>';
            }
            setTimeout(function() {
              window.closeMyCommuteModal();
            }, 2500);
          }
        } catch (err) {
          alert('오프라인 저장 실패: ' + err.message);
          if (btnIn) btnIn.disabled = false;
          if (btnOut) btnOut.disabled = false;
        }
        return;
      }

      showToast('스캔 정보 전송 및 소속 팀 검증 중...');
      try {
        const res = await window.API.clockInWithTeamQr(window._scannedTeamCode, eventType);
        if (res && res.success) {
          showToast(res.message);
          window.loadMyCommuteLogs();
          if (msgEl) {
            msgEl.innerHTML = '<span style="color:var(--status-success); font-weight:700;"><i class="ph ph-check-circle"></i> ' + res.message + '</span>';
          }
          setTimeout(function() {
            window.closeMyCommuteModal();
          }, 2000);
        } else {
          if (msgEl) {
            msgEl.innerHTML = '<span style="color:var(--status-danger); font-weight:700;"><i class="ph ph-x-circle"></i> ' + (res.message || '인증 오류') + '</span>';
          }
          alert('인증 반려: ' + (res.message || '소속 팀이 일치하지 않습니다.'));
          if (btnIn) btnIn.disabled = false;
          if (btnOut) btnOut.disabled = false;
        }
      } catch (err) {
        console.warn('QR 서버 검증 실패, 오프라인 임시 저장으로 전환합니다.', err);
        try {
          const offlineRes = await window.saveOfflineCommute(eventType, gpsData.lat, gpsData.lng, gpsData.accuracy, window._scannedTeamCode);
          if (offlineRes.success) {
            showToast('네트워크 오류로 QR 오프라인 저장 완료');
            if (msgEl) {
              msgEl.innerHTML = '<span style="color:var(--status-warning); font-weight:700;"><i class="ph ph-floppy-disk"></i> QR 오프라인 임시 저장 완료</span>';
            }
            setTimeout(function() {
              window.closeMyCommuteModal();
            }, 2500);
          }
        } catch (backupErr) {
          alert('서버 전송 오류 및 QR 오프라인 백업 실패: ' + backupErr.message);
          if (btnIn) btnIn.disabled = false;
          if (btnOut) btnOut.disabled = false;
        }
      }
    };
</script>

<div id="myCommuteModalOverlay" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.65); backdrop-filter:blur(8px); -webkit-backdrop-filter:blur(8px); z-index:9999; justify-content:center; align-items:center;">
  <div style="background:var(--bg-surface-elevated); width:90%; max-width:550px; border-radius:16px; box-shadow:0 24px 48px rgba(0,0,0,0.4); border:1px solid rgba(255,255,255,0.08); overflow:hidden; display:flex; flex-direction:column; max-height:90vh;">
    <div style="display:flex; justify-content:space-between; align-items:center; padding:20px 24px; background:linear-gradient(135deg, rgba(37,99,235,0.1), transparent); border-bottom:1px solid var(--border-color);">
      <h2 style="margin:0; font-size:18px; color:var(--text-primary); font-weight:700; display:flex; align-items:center; gap:8px;">
        <i class="ph ph-clock" style="color:var(--brand-primary); font-size:22px;"></i>
        내 출퇴근 등록
      </h2>
      <button onclick="window.closeMyCommuteModal()" style="background:var(--bg-surface); border:1px solid var(--border-color); color:var(--text-secondary); font-size:18px; cursor:pointer; width:30px; height:30px; border-radius:8px; display:flex; align-items:center; justify-content:center; transition:all 0.2s;">&times;</button>
    </div>
    <div style="padding:24px; overflow-y:auto; flex:1;" id="my-commute-modal-body">
    </div>
  </div>
</div>

</body>
</html>
