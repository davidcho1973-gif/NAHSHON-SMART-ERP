<!doctype html>
<html lang="ko">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $mail['headers']['subject'] ?? $document->original_file_name }} — 메일 보기</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f3f6fa;color:#172b46;font:16px/1.65 system-ui,sans-serif}main{max-width:980px;margin:32px auto;padding:0 20px}header,.card{background:white;border:1px solid #dbe3ee;border-radius:14px;padding:24px;margin-bottom:18px}h1{font-size:24px;line-height:1.4;margin:8px 0 22px;overflow-wrap:anywhere}h2{font-size:18px;margin:0 0 14px}.eyebrow{color:#60728b;font-size:13px}dl{display:grid;grid-template-columns:100px 1fr;gap:8px;margin:0}dt{color:#60728b}dd{margin:0;overflow-wrap:anywhere}.body{white-space:pre-wrap;overflow-wrap:anywhere}.actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:20px}a{color:#1264be}.button{display:inline-block;padding:8px 14px;border:1px solid #c9d9ec;border-radius:8px;text-decoration:none;background:#f6faff}.attachment{padding:14px 0;border-top:1px solid #e4eaf2}.filename{overflow-wrap:anywhere}.note{font-size:14px;color:#60728b}.error{color:#a33120}@media(max-width:600px){main{margin:16px auto;padding:0 12px}header,.card{padding:18px}h1{font-size:21px}dl{grid-template-columns:75px 1fr}}
@if(request()->boolean('embed'))
body{background:#fff;font-size:14px}main{max-width:none;margin:0;padding:16px}header,.card{border:0;border-radius:0;padding:0 0 18px;margin-bottom:18px;border-bottom:1px solid #e4eaf2}h1{font-size:18px;margin:5px 0 14px}h2{font-size:14px}dl{grid-template-columns:75px 1fr;font-size:12px}.actions{margin-top:12px}.button{font-size:12px;padding:6px 10px}
@endif
</style></head>
<body><main>
<header><div class="eyebrow">메일 보기</div>
<h1>{{ ($mail['headers']['subject'] ?? '') ?: $document->original_file_name }}</h1>
<dl><dt>보낸 사람</dt><dd>{{ $mail['headers']['from'] ?? '확인 불가' }}</dd>
<dt>받는 사람</dt><dd>{{ $mail['headers']['to'] ?? '확인 불가' }}</dd>
@if(!empty($mail['headers']['cc']))<dt>참조</dt><dd>{{ $mail['headers']['cc'] }}</dd>@endif
<dt>날짜</dt><dd>{{ $mail['headers']['date'] ?? '확인 불가' }}</dd></dl>
<div class="actions"><a class="button" href="{{ route('document-intelligence.download', $document) }}">원본 이메일 다운로드 (.eml)</a></div>
</header>
<section class="card"><h2>본문</h2>
@if($error)<p class="error">{{ $error }}</p>@else<div class="body">{{ $mail['body'] ?: '(본문이 없습니다.)' }}</div>@endif
</section>
<section class="card"><h2>첨부파일</h2>
@forelse($attachments as $attachment)
<div class="attachment"><div class="filename">{{ $attachment->original_file_name }}</div>
<div class="actions"><a class="button" href="{{ route('document-intelligence.preview', $attachment) }}" target="_blank" rel="noopener noreferrer">첨부 열기</a>
<a class="button" href="{{ route('document-intelligence.download', $attachment) }}">첨부 다운로드</a></div></div>
@empty<p class="note">열람 가능한 별도 첨부파일이 없습니다.</p>@endforelse
@if($mail['has_attachments'])<p class="note">별도로 수집되고 열람 권한이 있는 첨부만 표시합니다. 누락된 첨부는 이메일 분석함에서 수집 상태를 확인해 주세요.</p>@endif
</section><p class="note">원본 이메일의 본문을 읽기 편한 텍스트로 표시합니다. 외부 이미지와 스크립트는 불러오지 않습니다. 원본 파일은 변경하지 않습니다.</p>
</main></body></html>
