<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $purchase['form_number'] }} · {{ \App\Support\Org::name() }} 구매신청서</title>
    <style>
        *{box-sizing:border-box}body{margin:0;background:#edf1f5;color:#152b3e;font-family:Arial,"Malgun Gothic",sans-serif;font-size:12px;line-height:1.5}.toolbar{max-width:210mm;margin:18px auto;display:flex;justify-content:space-between;align-items:center;gap:12px;padding:0 16px}.toolbar button{padding:12px 20px;border:0;border-radius:8px;background:#174964;color:#fff;font:inherit;cursor:pointer}.toolbar a{color:inherit}.sheet{max-width:210mm;margin:0 auto 24px;padding:16mm;background:#fff;box-shadow:0 2px 20px #152b3e12}header{border-bottom:3px solid #174964;padding-bottom:16px;margin-bottom:18px;display:flex;align-items:center;justify-content:space-between;gap:16px}header img{max-width:140px;max-height:50px}h1{margin:5px 0;font-size:25px;letter-spacing:1px}h2{margin:22px 0 8px;font-size:14px}.brand{font-size:16px;font-weight:bold}.caption{color:#526576;font-size:11px}.number{text-align:right;white-space:nowrap}.meta{display:grid;grid-template-columns:1fr 1fr;border-top:1px solid #b9c8d2;border-left:1px solid #b9c8d2}.meta div{padding:9px;border-right:1px solid #b9c8d2;border-bottom:1px solid #b9c8d2;overflow-wrap:anywhere}.meta b{display:block;font-size:10px;color:#526576}.wide{grid-column:1/-1}table{border-collapse:collapse;width:100%;table-layout:fixed}th,td{padding:8px;border:1px solid #b9c8d2;vertical-align:top;overflow-wrap:anywhere}th{background:#edf3f6;text-align:left;font-size:11px}.num{width:7%;text-align:center}.qty{width:13%;text-align:center}.product strong{font-size:13px}.spec,.note{white-space:pre-wrap;overflow-wrap:anywhere;margin:6px 0}.product a{font-size:10px;color:#244b64;overflow-wrap:anywhere}.state{display:block;margin-top:6px;font-size:10px;font-weight:bold}.photos{display:grid;grid-template-columns:1fr 1fr;gap:12px}figure{margin:0;border:1px solid #b9c8d2;padding:8px;break-inside:avoid}figure img{width:100%;height:52mm;object-fit:contain}figcaption{overflow-wrap:anywhere;font-size:10px}.files{overflow-wrap:anywhere;padding-left:18px}footer{border-top:1px solid #b9c8d2;margin-top:22px;padding-top:10px;font-size:10px;color:#526576}a{color:inherit}thead{display:table-header-group}tr{break-inside:avoid}
        @page{size:A4 portrait;margin:12mm}@@media print{body{background:white;color:#111}.toolbar{display:none}.sheet{max-width:none;margin:0;padding:0;box-shadow:none}header,h2{break-after:avoid}a{text-decoration:none}.photos{gap:8px}footer{break-inside:avoid}}@@media screen and (max-width:600px){.sheet{padding:20px}.toolbar{flex-wrap:wrap}header{align-items:flex-start}h1{font-size:21px}.number{white-space:normal}.meta{grid-template-columns:1fr}.photos{grid-template-columns:1fr}}
    </style>
</head>
<body>
<nav class="toolbar" aria-label="신청서 작업"><span>제출한 신청서 · A4 인쇄 / PDF 저장</span><button type="button" id="print-form">인쇄 · PDF 저장</button></nav>
<main class="sheet">
    <header><div>@if(\App\Support\Org::hasLogo())<img src="{{ route('org.logo', ['v' => \App\Support\Org::logoVersion()]) }}" alt="회사 로고">@endif<div class="brand">{{ \App\Support\Org::name() }}</div><h1>자재·장비 구매신청서</h1><div class="caption">PURCHASE REQUISITION</div></div><div class="number"><strong>{{ $purchase['form_number'] }}</strong><div>문서 버전 {{ $purchase['version'] }}</div><div>{{ $purchase['status_label'] }}</div></div></header>
    <section class="meta" aria-label="신청 정보">
        <div><b>요청자</b>{{ $purchase['requester_name'] }}</div><div><b>신청일</b>{{ $purchase['requested_on'] }}</div>
        <div><b>현장</b>{{ $purchase['site_name'] }}</div><div><b>필요일</b>{{ $purchase['need_by'] ?: '미정' }}</div>
        @if($purchase['site_address'])<div class="wide"><b>현장 주소</b>{{ $purchase['site_address'] }}</div>@endif
        <div class="wide"><b>구매 승인 상태</b>{{ $purchase['approval_required'] ? (['pending' => '승인 대기', 'approved' => '승인 완료', 'rejected' => '반려'][$purchase['approval_status']] ?? '확인 필요') : '별도 전자승인 절차 미지정' }}</div>
    </section>
    @if($purchase['origin'] ?? null)<p>요청 원문: <a href="{{ url($purchase['origin']['url']) }}">{{ $purchase['origin']['removed'] ? '원문 삭제됨' : ($purchase['origin']['changed'] ? '원문 수정됨 · 제출 시점과 다름' : '대화방 원문 보기') }}</a> · 메시지 #{{ $purchase['origin']['id'] }}</p>@endif
    <h2>요청 제품</h2>
    <table><thead><tr><th class="num">No.</th><th>제품 · 제조사 · 모델 · 규격</th><th class="qty">수량</th><th class="qty">단위</th></tr></thead><tbody>
    @foreach($purchase['lines'] as $line)
        <tr><td class="num">{{ $loop->iteration }}</td><td class="product"><strong>{{ $line['name'] }}</strong><div>제조사: {{ $line['manufacturer'] ?: '미입력' }} · 모델/품번: {{ $line['model_number'] ?: '미입력' }}</div>
            <div>사용 공정: {{ $line['wbs_label'] ?? '미지정 · 담당자 확인 필요' }}</div>
            @if($line['specification'])<p class="spec">{{ $line['specification'] }}</p>@endif
            @if($line['product_url'] && preg_match('~^https?://~i', $line['product_url']))<a href="{{ $line['product_url'] }}" target="_blank" rel="noopener">{{ $line['product_url'] }}</a>@endif
            <span class="state">{{ $line['product_confirmed'] ? '요청자가 제품·규격 확인 · 다른 제품은 요청자 재확인 필요' : '제품·규격 미확인' }}</span>
        </td><td class="qty">{{ $line['quantity'] ?? '미확인' }}</td><td class="qty">{{ $line['unit'] ?: '미확인' }}</td></tr>
    @endforeach
    </tbody></table>
    @if($purchase['note'])<h2>요청 메모</h2><p class="note">{{ $purchase['note'] }}</p>@endif
    @php($photos = collect($purchase['attachments'])->filter(fn ($file) => in_array($file['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)))
    @if($photos->isNotEmpty())
        <h2>요청 첨부사진</h2><div class="photos">@foreach($photos as $photo)<figure><img src="{{ $photo['download_url'] }}" alt="{{ $photo['name'] }}"><figcaption>{{ $photo['name'] }}</figcaption></figure>@endforeach</div>
    @endif
    @if($purchase['attachments'])<h2>첨부자료 목록</h2><ul class="files">@foreach($purchase['attachments'] as $file)<li>{{ $file['name'] }}</li>@endforeach</ul>@endif
    <footer>요청자는 필요한 제품 정보를 확인하고, 구매 담당자는 견적·주문·배송을 처리합니다.<br>이 문서는 구매신청서입니다. 발주서·결제 증빙을 대신하지 않습니다. 출력 시점의 최신 버전이며, 처리 상태는 ERP에서 확인하세요.</footer>
</main>
<script>document.getElementById('print-form').addEventListener('click', function () { window.print(); });</script>
</body>
</html>
