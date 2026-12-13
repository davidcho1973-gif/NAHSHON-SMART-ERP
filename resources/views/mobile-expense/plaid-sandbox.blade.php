<!doctype html>
<html lang="ko">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>회사카드 영수증 대사 · {{ \App\Support\Org::name() }}</title>
    <style>
        *{box-sizing:border-box} [hidden]{display:none!important}
        body{margin:0;background:#f3f6f9;color:#172c43;font:15px/1.55 system-ui,"Malgun Gothic",sans-serif;font-variant-numeric:tabular-nums;word-break:keep-all}
        main{width:min(1100px,94%);margin:30px auto 65px}
        nav,header,.controls,.toolbar,.row div:first-child{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
        nav,header,.toolbar{justify-content:space-between}
        nav{font-size:13px;color:#42576c} nav a{color:inherit;text-decoration:none}
        h1,h2,p{margin:0} h1{font-size:clamp(23px,4vw,31px);letter-spacing:-.04em} h2{font-size:18px}
        header{margin:21px 0 17px} header p,.sub,small,footer{font-size:13px;color:#50657a}
        small{display:block} .tag,.status{display:inline-block;border-radius:6px;background:#e5ebf2;color:#40536a;padding:4px 9px;font-size:13px;font-weight:650}
        .tag{letter-spacing:.05em;color:#344d80;background:#e0e8fa}
        button{cursor:pointer;padding:10px 14px;border-radius:8px;border:1px solid #c8d4e0;background:#fff;color:#29435e;font:inherit;font-weight:600;font-size:14px}
        button:focus-visible,summary:focus-visible,a:focus-visible{outline:3px solid #287cca;outline-offset:3px}
        button:hover{border-color:#31577c} .primary,button[aria-pressed=true]{background:#143955;border-color:#143955;color:#fff}
        .source{border:1px solid #cadce9;background:#e9f3fa;border-radius:10px;padding:13px 18px;margin-bottom:20px;font-size:14px}
        .source strong{margin-right:10px} .error{background:#ffebe8;color:#983921;border-color:#f5b6a9}
        .panel{background:white;border:1px solid #dce4ed;border-radius:14px;overflow:hidden;margin-bottom:18px}
        .toolbar{padding:18px 20px}.filters{display:flex;gap:5px;flex-wrap:wrap}.filters button{padding:6px 11px;font-size:13px}
        .row{display:grid;grid-template-columns:1fr 1.65fr 1.12fr 1.65fr 2fr;align-items:center;gap:12px;padding:16px 20px;border-top:1px solid #e6edf3}
        .row>*{min-width:0;overflow-wrap:anywhere}.row b{font-weight:650}
        .cap{background:#f6f8fb;color:#50647a;padding-block:10px;font-size:13px;font-weight:600}
        .amt{font-weight:700;text-align:right;padding-right:10px}
        .matched{background:#dff5ed;color:#00644d}.review{background:#fff1d2;color:#8b4d00}.missing{background:#fde9e8;color:#a12127}.pending{background:#e7ecff;color:#364f99}
        .state small,.receipt small{margin-top:4px;line-height:1.45}
        .receipt+.receipt{margin-top:8px}.receipt a{color:#146091;text-underline-offset:3px}
        .empty,details{padding:16px 20px}summary{cursor:pointer;font-weight:650} details p{margin-top:10px}
        .separate{display:flex;justify-content:space-between;gap:12px;padding:12px 0;border-top:1px solid #e6edf3;margin-top:10px;overflow-wrap:anywhere}
        .separate a{color:#146091}footer{padding:0 2px}button:disabled{opacity:.65;cursor:wait}
        @media(max-width:760px){
            main{margin-top:16px}.cap{display:none}.row:not(.cap){grid-template-columns:1fr auto;gap:8px 12px;padding:16px}
            .date{grid-column:1/-1;font-size:13px;color:#52667d}.amt{padding-right:0}.row .state{grid-column:1/-1;display:flex;gap:10px;align-items:baseline;flex-wrap:wrap}
            .proof{grid-column:1/-1;background:#f5f8fb;padding:10px 12px;border-radius:8px}.receipt small{display:inline;margin-left:7px}
            .toolbar,.source,details{padding:14px}.filters button{padding:7px 10px}.separate{flex-wrap:wrap}
        }
    </style>
</head>
<body>
@php
    $money = static fn (int $cents) => ($cents < 0 ? '−' : '').'$'.number_format(abs($cents) / 100, 2);
    $labels = ['matched' => '자동 일치', 'review' => '검토 필요', 'missing' => '영수증 없음', 'pending' => '출금 대기', 'credit' => '입금·환불'];
    $counts = $report['counts'];
@endphp
<main>
    <nav><a href="{{ route('mobile-expense.index') }}">← 내 경비 지출 목록</a><span class="tag">{{ \App\Support\Org::code() }} · SANDBOX</span></nav>
    <header>
        <div>
            <h1>회사카드 영수증 대사</h1>
            <p>{{ $site->name }} · {{ $project?->name ?? '프로젝트 미지정분' }} · USD</p>
        </div>
        <form class="controls" method="post" action="{{ route('plaid-sandbox.refresh') }}">
            @csrf
            @if($fetched)
                <button name="source" value="offline">모의 자료로 전환</button>
            @endif
            @if($configured)
                <button class="primary" name="source" value="sandbox">Plaid Sandbox 거래 가져오기</button>
            @endif
        </form>
    </header>
    @if(session('plaid_error'))
        <div class="source error" role="alert">{{ session('plaid_error') }}</div>
    @endif
    <div class="source">
        <strong>{{ $fetched ? 'Plaid Sandbox 가상 거래' : '오프라인 모의 거래' }}</strong>
        {{ $fetched ? '조회 시각 '.$fetched.' · ' : 'Plaid 서버 호출 없이 예시 거래를 사용합니다. ' }}
        실제 은행 연결이나 지출 승인 없이 비교 결과만 보여줍니다.
    </div>
    <section class="panel" aria-label="카드 거래">
        <div class="toolbar">
            <h2>거래 {{ count($report['rows']) }}건</h2>
            <div class="filters" role="group" aria-label="대사 상태 필터">
                <button type="button" data-filter="all" aria-pressed="true">전체</button>
                @foreach($labels as $status => $label)
                    <button type="button" data-filter="{{ $status }}" aria-pressed="false">{{ $label }} {{ $counts[$status] ?? 0 }}</button>
                @endforeach
            </div>
        </div>
        <div class="row cap" aria-hidden="true"><span>거래일</span><span>가맹점</span><span class="amt">거래 금액</span><span>ERP 영수증</span><span>대사 결과</span></div>
        @foreach($report['rows'] as $row)
            <article class="row" data-state="{{ $row['state'] }}">
                <div class="date">{{ $row['date'] }}
                    @if(!$row['pending'] && $row['date'] !== $row['posted'])<small>출금일 {{ $row['posted'] }}</small>@endif
                </div>
                <b>{{ $row['merchant'] }}</b>
                <div class="amt">{{ $money($row['cents']) }}</div>
                <div class="proof">
                    @forelse($row['receipts'] as $receipt)
                        <div class="receipt">
                            <a href="{{ route('mobile-expense.receipt', $receipt['id']) }}" target="_blank" rel="noopener">영수증 #{{ $receipt['id'] }}</a>
                            <small>{{ $receipt['merchant'] }} · {{ $money($receipt['cents']) }} · {{ substr($receipt['date'], 5) }}</small>
                        </div>
                    @empty
                        <span class="sub">{{ $row['state'] === 'missing' ? '후보 없음' : '비교 제외' }}</span>
                    @endforelse
                </div>
                <div class="state">
                    <span class="status {{ $row['state'] }}">{{ $labels[$row['state']] }}</span>
                    <small>{{ $row['reason'] }}</small>
                </div>
            </article>
        @endforeach
        <p class="empty" role="status" hidden>이 상태에 해당하는 거래가 없습니다.</p>
    </section>
    <details class="panel">
        <summary>거래 후보가 없는 회사카드 영수증 {{ count($report['unpaired']) }}건</summary>
        <p class="sub">비교 기간 {{ $report['from'] }} ~ {{ $report['to'] }} · 아직 출금되지 않은 건도 포함될 수 있습니다.</p>
        @foreach($report['unpaired'] as $receipt)
            <div class="separate"><span>{{ $receipt['date'] }} · {{ $receipt['merchant'] }} · {{ $money($receipt['cents']) }}</span>
                <a href="{{ route('mobile-expense.receipt', $receipt['id']) }}" target="_blank" rel="noopener">영수증 #{{ $receipt['id'] }}</a>
            </div>
        @endforeach
    </details>
    <footer>거래일 전후 3일 이내에 가맹점과 금액이 같은 영수증이 양쪽에서 한 건씩이고 검토 표시가 없으면 자동 일치합니다. 영수증 등록·수정 후 새로고침하면 다시 비교합니다.</footer>
</main>
<script>
    const buttons = document.querySelectorAll('[data-filter]');
    const rows = document.querySelectorAll('[data-state]');
    buttons.forEach(button => button.addEventListener('click', () => {
        buttons.forEach(item => item.setAttribute('aria-pressed', String(item === button)));
        rows.forEach(row => row.hidden = button.dataset.filter !== 'all' && row.dataset.state !== button.dataset.filter);
        document.querySelector('.empty').hidden = Array.from(rows).some(row => !row.hidden);
    }));
</script>
</body>
</html>
