/* Shared request data, not permissions: every endpoint authorizes again on the server. */
(function (global) {
  'use strict';
  const base = '/purchase-requests';
  const labels = {submitted:'요청됨',needs_info:'정보 필요',reviewing:'검토 중',on_hold:'보류',out_of_stock:'품절',partially_ordered:'일부 구매',ordered:'구매완료',supplier_confirmed:'업체 납품 확정',partial:'일부 입고',received:'입고완료',cancelled:'취소'};
  const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  function errorText(data) { return Object.values(data.errors || {}).flat().join(' ') || data.error || data.message || '처리하지 못했습니다. 다시 시도해 주세요.'; }
  async function api(path, method, body) {
    const options = {method:method || 'GET',credentials:'same-origin',headers:{Accept:'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content || ''}};
    if (body instanceof FormData) options.body = body;
    else if (body !== undefined) { options.headers['Content-Type'] = 'application/json'; options.body = JSON.stringify(body); }
    const response = await fetch(base + path, options);
    const data = await response.json().catch(() => ({error:'서버 응답을 확인하지 못했습니다. 새로고침해 주세요.'}));
    if (!response.ok || data.success === false) {
      const error = new Error(errorText(data));
      error.code = data.code || null;
      throw error;
    }
    return data;
  }
  function reauthenticate() {
    global.location.href = '/login?erp=1';
  }
  function safeUrl(value) {
    if (typeof value !== 'string' || !value.trim()) return '';
    try { const u = new URL(value, location.origin); return ['http:','https:'].includes(u.protocol) ? u.href : ''; } catch (_) { return ''; }
  }
  function attachment(a) {
    const url = safeUrl(a.url || a.download_url || '');
    return url ? '<a href="'+esc(url)+'" target="_blank" rel="noopener">'+esc(a.name || a.original_name || '첨부파일')+'</a>' : esc(a.name || '첨부파일');
  }
  function linesHtml(lines) {
    return (lines || []).map(l => '<div class="pr-line"><strong>'+esc(l.name)+'</strong><span>'+esc(l.quantity == null ? '수량 확인 필요' : l.quantity)+' '+esc(l.unit || '단위 확인 필요')+'</span>'+
      '<small>'+esc([l.manufacturer,l.model_number].filter(Boolean).join(' · ') || '제조사·모델 미입력')+'</small>'+
      (l.specification ? '<small class="pr-note">'+esc(l.specification)+'</small>' : '')+
      '<small>사용 공정: '+esc(l.wbs_label || '미지정 · 담당자 확인 필요')+'</small>'+
      '<small class="pr-product-state">'+(l.product_confirmed ? '요청자가 제품·규격 확인 · 다른 제품은 재확인 필요' : '제품·규격 미확인')+'</small>'+
      (l.ordered_quantity ? '<small>주문 '+esc(l.ordered_quantity)+' '+esc(l.unit)+'</small>' : '')+
      (l.received_quantity ? '<small>입고 '+esc(l.received_quantity)+' '+esc(l.unit)+'</small>' : '')+
      (safeUrl(l.product_url) ? '<a href="'+esc(safeUrl(l.product_url))+'" target="_blank" rel="noopener">제품 보기 ↗</a>' : '')+'</div>').join('');
  }
  function candidateLine(c) {
    return {name:c.product || c.name || '',manufacturer:c.maker || '',model_number:c.model_number || '',
      specification:[c.specification,c.why ? '검색 참고 · 요청자 확인 필요: '+c.why : ''].filter(Boolean).join('\n'),
      product_url:safeUrl(c.url),quantity:null,unit:'',product_confirmed:false};
  }
  function wbsOptions(line, choices) {
    const rows=Array.isArray(choices)?choices:[];
    const current=Number(line.wbs_item_id || 0);
    const options=rows.map(w=>'<option value="'+esc(w.id)+'"'+(Number(w.id)===current?' selected':'')+'>'+esc(w.name || w.label || w.code || '공정')+' · '+esc(w.code || '')+'</option>').join('');
    const retained=current&&!rows.some(w=>Number(w.id)===current)?'<option value="'+esc(current)+'" selected>'+esc(line.wbs_label || '기존 연결 공정')+'</option>':'';
    return '<option value="">미지정 · 담당자 확인 필요</option>'+retained+options;
  }
  function editLinesHtml(lines, removable, wbsChoices) {
    return lines.map((l,i)=>'<div class="pr-edit-line" data-line="'+i+'"><div class="pr-edit-line-head"><strong>품목 '+(i+1)+'</strong>'+(removable?'<button type="button" data-remove="'+i+'">삭제</button>':'')+'</div>'+
      '<label>제품명<input data-field="name" required maxlength="255" value="'+esc(l.name || '')+'"></label>'+
      '<details'+([l.manufacturer,l.model_number,l.product_url].some(Boolean)?' open':'')+'><summary>제조사 · 모델 · 제품 링크</summary><div class="pr-intake"><div class="pr-pair"><label>제조사<input data-field="manufacturer" maxlength="160" value="'+esc(l.manufacturer || '')+'"></label><label>모델 · 품번<input data-field="model_number" maxlength="160" value="'+esc(l.model_number || '')+'"></label></div><label>제품 링크<input data-field="product_url" type="url" maxlength="2048" value="'+esc(l.product_url || '')+'"></label></div></details>'+
      '<label>규격 · 필요한 조건<textarea data-field="specification" maxlength="4000" placeholder="크기, 연결 방식, 정격 등 제품을 구분하는 조건">'+esc(l.specification || '')+'</textarea></label>'+
      '<label>사용할 공정<select data-field="wbs_item_id">'+wbsOptions(l,wbsChoices)+'</select></label>'+
      '<label class="pr-confirm"><input type="checkbox" data-field="product_confirmed"'+(l.product_confirmed?' checked':'')+'>원하는 제품·규격을 확인했습니다</label>'+
      '<div class="pr-pair"><label>수량<input data-field="quantity" type="number" min="0.001" step="any" placeholder="필요 수량" value="'+esc(l.quantity ?? '')+'"></label><label>단위<input data-field="unit" maxlength="32" placeholder="개, 박스, ft" value="'+esc(l.unit || '')+'"></label></div></div>').join('');
  }
  function readEditedLines(host) {
    return Array.from(host.querySelectorAll('[data-line]')).map(row=>Object.fromEntries(Array.from(row.querySelectorAll('[data-field]')).map(input=>[input.dataset.field,input.type==='checkbox'?input.checked:['quantity','wbs_item_id'].includes(input.dataset.field)?(input.value.trim()===''?null:Number(input.value)):input.value.trim()])));
  }
  function invalidateProductConfirmation(event) {
    if (['name','manufacturer','model_number','specification','product_url'].includes(event.target.dataset.field)) {
      const checkbox=event.target.closest('[data-line]')?.querySelector('[data-field="product_confirmed"]');
      if(checkbox)checkbox.checked=false;
    }
  }
  function details(r) {
    const events = r.events || [], files = r.attachments || [],orders=r.orders || [];
    return (Number.isSafeInteger(r.id)&&r.id>0?'<div class="pr-actions"><strong>'+esc(r.form_number || '#'+r.id)+'</strong><a href="/purchase-requests/'+r.id+'/print" target="_blank" rel="noopener">구매신청서 보기 · 인쇄 ↗</a></div>':'')+
      (r.origin&&/^\/attendance-app\/messages\/\d+\?focus=\d+$/.test(r.origin.url||'')?'<p><a href="'+esc(r.origin.url)+'" target="_blank" rel="noopener">'+(r.origin.removed?'원문 삭제됨':r.origin.changed?'원문 수정됨 · 제출 시점과 다름':'요청 원문 보기')+'</a></p>':'')+
      (r.approval_required ? '<p class="pr-note">구매 승인: '+esc({pending:'승인 대기',approved:'승인 완료',rejected:'반려'}[r.approval_status] || '대기')+(r.approved_budget != null ? ' · 예산 한도 '+esc(r.approval_currency)+' '+esc(Number(r.approved_budget).toLocaleString()) : '')+'</p>' : '')+'<div class="pr-summary"><span>'+esc(r.site_name)+'</span><span>필요일 '+esc(r.need_by || '미정')+'</span><span>도착 '+esc(r.eta || '미정')+'</span></div>'+linesHtml(r.lines)+
      (r.note ? '<p class="pr-note">'+esc(r.note)+'</p>' : '')+
      (orders.length ? '<details><summary>주문정보 '+orders.length+'건</summary>'+orders.map(o=>'<div class="pr-event"><strong>'+esc(o.vendor)+' · '+esc(o.order_number)+'</strong>'+((o.amount!=null)?'<p>'+esc(o.currency)+' '+esc(Number(o.amount).toLocaleString())+'</p>':'')+(o.lines || []).map(l=>{const source=(r.lines || []).find(x=>x.id===l.request_line_id);return '<p>'+esc(source?.name || '품목')+' · '+esc(l.quantity)+' '+esc(source?.unit || '')+'</p>';}).join('')+'</div>').join('')+'</details>' : '')+
      (r.context ? '<details><summary>기존 자재 · 요청 조회</summary><p class="pr-event">'+esc(r.context.match_basis)+'</p>'+
        (r.context.items || []).map(i=>'<p class="pr-event">품목 대장 · '+esc(i.name)+' · '+esc(i.unit)+'</p>').join('')+
        (r.context.stock_records || []).map(i=>'<p class="pr-event">재고 대장 · '+esc(i.name)+' · '+esc(i.quantity)+' · '+esc(i.status)+'</p>').join('')+
        (r.context.related_requests || []).map(i=>'<p class="pr-event">기존 요청 #'+esc(i.id)+' · '+esc(i.title)+' · '+esc(i.site_name)+' · '+esc(i.need_by || '필요일 미정')+'</p>').join('')+'</details>' : '')+
      (files.length ? '<details><summary>첨부파일 '+files.length+'개</summary><div class="pr-files">'+files.map(attachment).join('')+'</div></details>' : '')+
      (events.length ? '<details><summary>처리 이력</summary>'+events.map(e => '<p class="pr-event">'+esc(e.message || e.note || e.status_label || labels[e.status] || '')+'<small>'+esc(e.created_at || '')+'</small></p>').join('')+'</details>' : '');
  }
  async function upload(id, file, purpose) {
    const fd = new FormData(); fd.append('file',file); fd.append('purpose',purpose || 'request');
    return api('/'+id+'/attachments','POST',fd);
  }
  const pause = ms => new Promise(resolve => setTimeout(resolve,ms));
  async function analyze(data, progress) {
    if (!data.has('request_key')) data.append('request_key',crypto.randomUUID());
    const first = await api('/analyze','POST',data);
    if (first.result) return first.result;
    const id = first.job_id || first.job?.id;
    if (!id) throw new Error('분석 작업 번호를 받지 못했습니다.');
    for (let n=0;n<120;n++) {
      if (progress) progress('분석 중…');
      await pause(2500);
      const result = await api('/analysis/'+id);
      if (['failed','error'].includes(result.status)) throw new Error(result.error || '분석하지 못했습니다. 직접 입력하거나 다시 시도해 주세요.');
      if (result.result && (result.done || ['completed','complete','done','succeeded'].includes(result.status))) return {...result.result,analysis_job_id:id};
    }
    throw new Error('분석이 계속되고 있습니다. 잠시 후 다시 확인해 주세요. 작업번호 '+id);
  }
  global.PurchaseRequests = {api,esc,safeUrl,attachment,labels,details,linesHtml,candidateLine,editLinesHtml,readEditedLines,invalidateProductConfirmation,upload,analyze,reauthenticate,uuid:()=>crypto.randomUUID()};
})(window);
