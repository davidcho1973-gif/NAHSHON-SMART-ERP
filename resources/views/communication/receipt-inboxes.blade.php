<!doctype html>
<html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}"><title>OneDrive 영수증 접수</title>
@include('partials.field-app-theme')
<style>body{font:16px system-ui;background:#f5f7fb;color:#17253a;margin:0}main{max-width:1080px;margin:auto;padding:24px}.card{background:white;border:1px solid #dce3ed;border-radius:16px;padding:20px;margin:16px 0}label{display:block;margin:12px 0}select,button{font:inherit;padding:10px;border:1px solid #ccd5e3;border-radius:8px;background:white;max-width:100%}button{cursor:pointer}button:disabled{opacity:.5}button.primary{background:#245480;color:white}a{color:#204e96}.muted{color:#52647b;font-size:.9rem}.row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}.error{color:#923400}summary{cursor:pointer}pre{white-space:pre-wrap;overflow-wrap:anywhere}.items{display:grid;gap:12px}.badge{font-size:.85rem;background:#edf1fa;padding:4px 8px;border-radius:20px}#feedback{min-height:1.5em}h1{font-size:1.6rem}h2{font-size:1.2rem}</style></head>
<body><main><a href="{{ route('communication.index') }}">‹ 대화방</a> · <a href="{{ route('communication.drive') }}">공용자료 연결</a>
<h1>OneDrive 영수증 자동 접수</h1><p>선택한 공용 폴더에 새로 올린 영수증을 보존하고 AI로 분석하여 재무 초안을 만듭니다. 담당자가 원본·금액·계정·결제자를 확인한 후 확정합니다.</p>
<p class="muted">최초 활성화 이후 변경분만 접수합니다. PDF·JPEG·PNG·WebP·TIFF, 20 MB 이하를 지원합니다. HEIC는 JPEG로 변환해 올려 주세요. 파일 삭제나 수정이 기존 ERP 원본·확정 장부를 지우거나 바꾸지 않습니다.</p>
<p id="feedback" role="status" aria-live="polite"></p>
@if($canManage)<section class="card"><h2>접수 폴더 추가</h2>
@if($destinations->isEmpty())<p>먼저 <a href="{{ route('communication.drive') }}">회사 OneDrive 공용자료</a>를 연결하세요.</p>@else
<label>회사 공용자료 <select id="destination">@foreach($destinations as $d)<option value="{{ $d->id }}" data-company="{{ $d->company_id }}">{{ $d->folder_name }}</option>@endforeach</select></label>
<label>영수증을 공유할 현장 대화방 <select id="room">@foreach($rooms as $r)<option value="{{ $r->id }}" data-company="{{ $r->company_id }}">{{ $r->site?->name }} · {{ $r->name }}</option>@endforeach</select></label>
<button id="browse" type="button">공용자료 안에서 폴더 찾기</button><div id="folder-list" class="row"></div><p id="selected" class="muted"></p>
<label><input id="children" type="checkbox"> 선택한 폴더의 하위 폴더도 접수</label>
<label><input id="sample" type="checkbox" checked> 샘플 모드 — 실제 AI 분석과 초안 미리보기만 생성 (재무 원장 미등록)</label>
<button id="save" class="primary" type="button" disabled>이 폴더에서 새 영수증 접수 시작</button>
@endif</section>@endif
<section class="card"><h2>접수 설정과 연결 상태</h2>
@forelse($inboxes as $inbox)<article><h3>{{ $inbox->folder_name }} <span class="badge">{{ $inbox->is_sample ? '샘플' : '재무 초안 자동 등록' }}</span></h3>
<p>{{ $inbox->room?->name }} · {{ $inbox->enabled ? '활성' : '중지' }} · {{ ['active'=>'연결 정상','failed'=>'확인 필요','paused'=>'중지'][$inbox->status] ?? $inbox->status }} · {{ $inbox->include_children ? '하위 폴더 포함' : '선택 폴더만' }}</p>
<p class="muted">시작 {{ $inbox->started_at?->setTimezone('America/New_York')->format('Y-m-d H:i T') }} · 마지막 확인 {{ $inbox->last_scanned_at?->diffForHumans() ?? '아직 검사 전' }}</p>
@if($inbox->last_error)<p class="error">{{ $inbox->last_error }}</p>@endif
@if($canManage)<div class="row"><button data-post="{{ route('receipt-inboxes.update',$inbox) }}" data-action="{{ $inbox->enabled ? 'pause' : 'resume' }}">{{ $inbox->enabled ? '접수 일시 중지' : '접수 다시 시작' }}</button><button data-post="{{ route('receipt-inboxes.update',$inbox) }}" data-action="scan">지금 검사</button></div>@endif</article>
@empty<p>설정된 접수 폴더가 없습니다.</p>@endforelse</section>
<section class="card"><h2>원본 및 처리 결과</h2><p class="muted">분석 완료는 재무 승인과 다릅니다. 수정본은 기존 기록과 대조하도록 확인 대기에 남습니다.</p><div class="items">
@forelse($items as $item)@php($expense = $expenses->get('document:'.$item->intelligent_document_id))<article class="card" id="item-{{ $item->id }}"><strong>{{ $item->name }}</strong> <span class="badge">{{ $expense ? (['pending'=>'재무 담당자 확정 대기','approved'=>'재무 승인 완료','paid'=>'지급 완료','rejected'=>'반려 — 보완 필요'][$expense->status] ?? $expense->status) : (['dismissed'=>'담당자가 업무대상 제외','queued'=>'접수 대기','stored'=>'원본 보존','analyzing'=>'AI 분석 중','ready'=>'재무 초안 확인 필요','review_required'=>'담당자 확인 필요','failed'=>'처리 실패','unsupported'=>'지원하지 않는 파일','superseded'=>'새 버전 대기','export_ignored'=>'ERP 보관본 — 재접수 제외','duplicate'=>'중복 원본'][$item->status] ?? $item->status) }}</span>
<p class="muted">접수 #{{ $item->id }} · {{ $item->inbox->folder_name }} · {{ $item->inbox->is_sample ? '샘플 — 원장 미등록' : '업무 접수' }} · {{ $item->created_at->diffForHumans() }}</p>
@if($item->error)<p class="error">{{ $item->error }}</p>@endif
@if($item->remote_deleted_at)<p class="error">OneDrive에서 삭제되었습니다. ERP에 보존된 원본과 기록은 유지합니다.</p>@endif
<div class="row">@if($item->path)<a href="{{ route('receipt-inboxes.original',$item) }}">보존 원본 다운로드</a>@endif
@if($item->intelligent_document_id)<a href="/document-hub?document={{ $item->intelligent_document_id }}">AI 분석 및 원문</a>@if($expense)<a href="/mobile-expense/{{ $expense->id }}/edit">재무 초안·확정 상태 확인</a>@endif@endif
@if($canManage && in_array($item->status,['failed','review_required']))<button data-post="{{ route('receipt-inboxes.retry',$item) }}">분석 재시도</button>@endif</div>
@if($item->status==='dismissed')<p>제외 사유: {{ $item->metadata['resolution']['reason'] ?? '' }}</p>@endif
@if($canManage && !$expense && in_array($item->status,['ready','failed','review_required','unsupported','superseded','duplicate']))<details><summary>업무 대상에서 제외</summary><p class="muted">영수증이 아니거나 중복 확인을 마친 경우 사유를 남깁니다. 원본은 보존되며 재무 내역을 삭제하지 않습니다.</p><label>제외 사유 <input id="reason-{{ $item->id }}" type="text" minlength="5" maxlength="1000"></label><button data-dismiss="{{ route('receipt-inboxes.dismiss',$item) }}" data-reason="reason-{{ $item->id }}">사유 기록 후 제외</button></details>@endif
@if($item->analysis_preview)<details><summary>AI 분석·초안 미리보기 (미확정)</summary><p>{{ $item->analysis_preview['data']['summary'] ?? '' }}</p><pre>{{ json_encode($item->analysis_preview['data']['money'] ?? [],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT) }}</pre><p class="muted">{{ $item->analysis_preview['engine'] ?? '' }} · {{ $item->analysis_preview['model'] ?? '' }}</p></details>@endif
</article>@empty<p>접수된 파일이 없습니다. 활성화한 폴더에 새 영수증을 올리면 이곳에서 처리 결과를 확인할 수 있습니다.</p>@endforelse</div>{{ $items->links() }}</section>
</main><script>
(()=>{const feedback=document.getElementById('feedback');let folder=null,history=[];async function api(url,data){const response=await fetch(url,{method:data?'POST':'GET',headers:{'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},...(data?{body:JSON.stringify(data)}:{})});const json=await response.json();if(!response.ok)throw Error(json.message||'요청을 완료하지 못했습니다.');return json;}
async function run(button,fn){button.disabled=true;feedback.textContent='처리 중…';try{await fn();feedback.textContent='완료했습니다.';}catch(error){feedback.textContent=error.message;}finally{button.disabled=false;}}
for(const button of document.querySelectorAll('[data-post]'))button.onclick=()=>run(button,async()=>{await api(button.dataset.post,button.dataset.action?{action:button.dataset.action}:{});location.reload();});
for(const button of document.querySelectorAll('[data-dismiss]'))button.onclick=()=>run(button,async()=>{await api(button.dataset.dismiss,{reason:document.getElementById(button.dataset.reason).value});location.reload();});
const browse=document.getElementById('browse');if(!browse)return;const dest=document.getElementById('destination'),room=document.getElementById('room'),save=document.getElementById('save'),list=document.getElementById('folder-list');
function mapping(){return{destination_id:dest.value,room_id:room.value};}
async function load(id,cursor=null){const params=new URLSearchParams({...mapping(),...(id?{folder_id:id}:{}),...(cursor?{cursor}:{})});const result=await api('{{ route('receipt-inboxes.folders') }}?'+params);folder=result.folder;document.getElementById('selected').textContent='선택한 폴더: '+folder.name;save.disabled=false;if(!cursor)list.replaceChildren();for(const item of result.folders){const b=document.createElement('button');b.type='button';b.textContent='📁 '+item.name;b.onclick=()=>run(b,()=>{history.push(folder.id);return load(item.id);});list.append(b);}if(result.next){const more=document.createElement('button');more.textContent='폴더 더 보기';more.onclick=()=>run(more,async()=>{more.remove();await load(folder.id,result.next);});list.append(more);}if(history.length&&!cursor){const back=document.createElement('button');back.textContent='상위 폴더';back.onclick=()=>run(back,()=>load(history.pop()));list.prepend(back);}}
browse.onclick=()=>run(browse,async()=>{history=[];await load(null);});for(const control of [dest,room])control.onchange=()=>{folder=null;list.replaceChildren();save.disabled=true;document.getElementById('selected').textContent='폴더를 다시 선택하세요.';};
save.onclick=()=>run(save,async()=>{await api('{{ route('receipt-inboxes.store') }}',{...mapping(),folder_id:folder.id,is_sample:document.getElementById('sample').checked,include_children:document.getElementById('children').checked});location.reload();});
})();</script></body></html>
