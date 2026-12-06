(function (root) {
  'use strict';
  const labels = {waiting:'진행 확인 중',attention:'확인·결정 필요',verification:'완료 근거 확인 중',completed:'완료 확인',cancelled:'취소',blocked:'진행 막힘'};
  const terminal = row => ['completed','cancelled'].includes(row.status);
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const statusLabel = row => row.status_label || labels[row.status] || '상태 확인 필요';
  function date(value) {
    if (!value) return '미정';
    const time = new Date(value);
    return Number.isNaN(time.getTime()) ? '날짜 확인 필요' : time.toLocaleString('ko-KR', {month:'numeric',day:'numeric',hour:'2-digit',minute:'2-digit'});
  }
  function safeLink(value) {
    if (typeof value !== 'string' || /[\s\\]/.test(value)) return '';
    return /^\/(?!\/)/.test(value) ? value : '';
  }
  function badge(row) { return '<span class="wf-badge" data-state="'+esc(row.status)+'">'+esc(statusLabel(row))+'</span>'; }
  function counts(rows) {
    return {active:rows.filter(row=>!terminal(row)).length,attention:rows.filter(row=>['attention','blocked','verification'].includes(row.status)).length,completed:rows.filter(terminal).length};
  }
  function filtered(rows, filter) {
    if (filter === 'active') return rows.filter(row=>!terminal(row));
    if (filter === 'attention') return rows.filter(row=>['attention','blocked','verification'].includes(row.status));
    if (filter === 'completed') return rows.filter(terminal);
    return rows;
  }
  function historyHtml(events) {
    return events.length ? '<ol class="wf-history">'+events.map(event=>'<li><small>'+esc(date(event.created_at))+'</small><p>'+esc(event.message || event.kind)+'</p>'+(event.evidence_ref?'<small>근거: '+esc(typeof event.evidence_ref === 'string' ? event.evidence_ref : JSON.stringify(event.evidence_ref))+'</small>':'')+'</li>').join('')+'</ol>' : '<p class="wf-muted">아직 처리 이력이 없습니다.</p>';
  }
  function cardHtml(row) {
    const done = terminal(row), url=safeLink(row.source_url);
    const viewer=Number(root.workFollowupConfig?.userId);
    const canConfirm=row.status==='verification' && ['manual','chat','equipment_rental'].includes(row.source_type) && [Number(row.owner_id),Number(row.assignee_id)].includes(viewer);
    const next=done ? (row.status === 'completed'?'완료 근거 확인을 마쳐 추적을 종료했습니다.':'취소된 업무입니다.') : (row.next_action || '다음 행동 확인이 필요합니다.');
    const owner=row.assignee_name || (row.assignee_id ? '담당자 #'+row.assignee_id : '담당자 확인 필요');
    return '<article class="wf-card" data-state="'+esc(row.status)+'" data-work-id="'+esc(row.id)+'"><div class="wf-toolbar"><h3>'+esc(row.title)+'</h3>'+badge(row)+'</div>'+(row.is_sample?'<span class="wf-badge wf-sample">샘플 업무</span>':'')+
      '<div class="wf-meta"><span>'+esc(owner)+'</span><span>기한 '+esc(date(row.due_at))+'</span>'+(Number(row.escalation_level)>0?'<span>책임자 확인 단계 '+esc(row.escalation_level)+'</span>':'')+'</div>'+
      '<div class="wf-next"><strong>'+(done?'추적 결과':'다음 행동')+'</strong><p>'+esc(next)+'</p>'+(!done?'<time>다음 확인 · '+esc(date(row.next_check_at))+'</time>':'')+'</div>'+
      (url?'<a class="wf-source-link" href="'+esc(url)+'">연결된 업무 보기 ↗</a>':'')+
      '<details><summary>진행 이력 · 근거</summary>'+historyHtml(Array.isArray(row.events)?row.events:[])+'</details>'+
      (!done?'<details><summary>진행 내용 알려주기</summary><form class="wf-form wf-observation" data-work-id="'+esc(row.id)+'"><label>보고 종류<select name="kind"><option value="progress">진행 상황</option><option value="completion_claim">완료했다고 보고</option><option value="due_changed">기한 변경</option>'+(canConfirm?'<option value="confirm_completion">증거 확인 후 완료</option>':'')+'</select></label><label>내용<textarea name="text" required maxlength="2000" placeholder="예: 업체에 연락했고 내일 배송 여부를 회신받기로 했습니다."></textarea></label><label class="wf-observation-date" hidden>변경한 기한<input type="datetime-local" name="due_at"></label><label class="wf-observation-evidence" hidden>직접 확인한 완료 근거<input name="evidence" maxlength="470" placeholder="예: 12/8 반납증 R-123 및 임대료 종료 확인"><small>본인이 실제 확인한 기록을 적으세요. 장비는 ERP 반납 처리와 임대료 종료 확인이 필요합니다. 구매 주문 완료를 대신 처리하는 기능이 아닙니다.</small></label><p class="wf-muted">완료 보고만으로 구매·입고·반납을 확정하지 않습니다. 연결된 기록과 근거를 확인합니다.</p><button type="submit">내용 반영</button><p class="wf-form-message" role="status"></p></form></details>':'')+'</article>';
  }
  function demoHtml(result) {
    const steps=Array.isArray(result.steps)?result.steps:[];
    if (!steps.length) return '<p class="wf-error">샘플 실행 결과가 없습니다. 완료 여부를 확인할 수 없습니다.</p>';
    return (result.summary?'<p class="wf-demo-notice">'+esc(typeof result.summary==='string'?result.summary:JSON.stringify(result.summary))+'</p>':'')+'<p class="wf-demo-notice">샘플 자료 · 시뮬레이션 시간으로 실제 추적 엔진을 실행한 결과입니다.</p><ol class="wf-demo-steps">'+steps.map((step,i)=>'<li class="wf-demo-step"><span class="wf-step-number">'+(i+1)+'</span><div><h3>'+esc(({purchase:'구매',rental:'장비 반납'})[step.scenario] || step.scenario || step.title || '샘플')+' · '+esc(step.label || step.stage || step.action || '확인')+'</h3>'+badge(step)+'<p>'+esc(step.next_action || step.message || (terminal(step)?'추적 종료':'다음 행동 미확인'))+'</p>'+(!terminal(step)?'<small>다음 확인 · '+esc(date(step.next_check_at))+'</small>':'')+(step.evidence_ref?'<p class="wf-muted">근거: '+esc(typeof step.evidence_ref==='string'?step.evidence_ref:JSON.stringify(step.evidence_ref))+'</p>':'')+'</div></li>').join('')+'</ol>'+(result.ai_results?'<details><summary>AI가 읽은 샘플 내용</summary><pre class="wf-ai-result">'+esc(JSON.stringify(result.ai_results,null,2))+'</pre></details>':'');
  }
  function materialsHtml(data) {
    if(!data?.available)return '';
    const finance={pending:'재무 검토 대기',approved:'재무 확정',paid:'지급 기록 확인',rejected:'재무 반려',reconciliation_required:'재무 연결·금액 대조 필요'};
    return '<h2>공정별 자재 · 입고 · 재무 연결</h2><p class="wf-muted">같은 구매·입고 원장을 읽습니다. 입고 수량은 시공 완료율이 아닙니다. 단가 소계는 세금·운송비를 포함한 최종 결제 금액과 다를 수 있습니다.</p>'+(data.has_more?'<p class="wf-error">표시 한도를 넘어 일부 구매요청만 보입니다. 전체 합계로 사용하지 마세요.</p>':'')+(data.groups?.length?data.groups.map(group=>'<details><summary>'+esc(group.label)+' · '+esc(group.lines.length)+'품목</summary>'+group.lines.map(line=>'<div class="wf-next"><strong>'+esc(line.name)+'</strong><p>'+esc(line.form_number)+' · 요청 '+esc(line.requested ?? '미정')+' / 발주 '+esc(line.ordered)+' / 입고 '+esc(line.received)+' / 미확보 '+esc(line.remaining ?? '미정')+' '+esc(line.unit || '단위 미정')+'</p>'+(line.receipts || []).map(r=>'<p class="wf-muted">입고 #'+esc(r.receipt_id)+' · '+esc(r.quantity)+' '+esc(line.unit || '')+' · 단가 소계 '+(r.known_line_amount==null?'미확인':esc(r.known_line_amount)+' '+esc(r.currency || '(통화 확인 필요)'))+' · '+esc(finance[r.finance_status] || '재무 확인 필요')+'</p>').join('')+'<a href="/attendance-app/purchase-requests?request='+encodeURIComponent(line.request_id)+'">구매요청·입고 근거 보기</a></div>').join('')+'</details>').join(''):'<p class="wf-muted">연결할 구매요청이 없습니다.</p>');
  }
  const apiExports={esc,safeLink,counts,filtered,cardHtml,demoHtml,materialsHtml};
  if (typeof module !== 'undefined' && module.exports) module.exports=apiExports;
  if (!root.document) return;
  root.WorkFollowupUI=apiExports;
  const $=id=>root.document.getElementById(id), config=root.workFollowupConfig || {};
  const pendingDemoKey='work-followup-demo-'+config.userId;
  let rows=[],room=null,loading=false;
  function message(id,text,error=false){const el=$(id);el.textContent=text || '';el.classList.toggle('wf-error',error);}
  async function api(path,body) {
    const response=await fetch('/work-followups'+path,{method:body===undefined?'GET':'POST',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':root.document.querySelector('meta[name="csrf-token"]')?.content || ''},...(body===undefined?{}:{body:JSON.stringify(body)})});
    const data=await response.json().catch(()=>({}));
    if(!response.ok){const first=Object.values(data.errors || {}).flat()[0];throw new Error(first || data.message || '처리하지 못했습니다. 잠시 후 다시 확인하세요.');}
    return data;
  }
  function render() {
    const c=counts(rows);
    $('wf-summary').innerHTML=[['미완료',c.active],['확인·결정 필요',c.attention],['완료·취소',c.completed]].map(([label,count])=>'<div class="wf-stat">'+label+'<strong>'+count+'</strong></div>').join('');
    const visible=filtered(rows,$('wf-filter').value);
    $('wf-list').innerHTML=visible.length?visible.map(cardHtml).join(''):'<p class="wf-empty">이 조건에 해당하는 업무가 없습니다.</p>';
    $('wf-list').querySelectorAll('.wf-observation').forEach(form=>{
      const kind=form.elements.namedItem('kind'),due=form.elements.namedItem('due_at');
      kind.addEventListener('change',()=>{const visible=kind.value==='due_changed';form.querySelector('.wf-observation-date').hidden=!visible;due.required=visible;const confirm=kind.value==='confirm_completion';form.querySelector('.wf-observation-evidence').hidden=!confirm;form.elements.namedItem('evidence').required=confirm;});
      form.addEventListener('submit',async event=>{
        event.preventDefault();const button=form.querySelector('button[type=submit]'),output=form.querySelector('.wf-form-message');if(button.disabled)return;button.disabled=true;
        try{const body={key:crypto.randomUUID(),kind:kind.value,text:form.elements.namedItem('text').value};if(kind.value==='due_changed')body.due_at=new Date(due.value).toISOString();if(kind.value==='confirm_completion'){const evidence=form.elements.namedItem('evidence').value.trim();if(!evidence)throw new Error('직접 확인한 완료 근거를 입력하세요.');body.evidence_ref='human-confirmation:'+evidence;}await api('/'+encodeURIComponent(form.dataset.workId)+'/observations',body);await load();message('wf-message','진행 내용을 반영했습니다. 다음 행동과 확인 시점을 확인하세요.');}
        catch(error){output.textContent=error.message;output.classList.add('wf-error');button.disabled=false;}
      });
    });
  }
  function renderRoom() {
    const host=$('wf-room');host.hidden=!room;if(!room)return;
    host.innerHTML='<div class="wf-toolbar"><h2>'+esc(room.name || '이 대화방')+'</h2><span class="wf-badge">'+(room.enabled?'자동 추적 켜짐':'자동 추적 꺼짐')+'</span></div><p class="wf-muted">이 방의 구매요청과 활성화 이후 새 대화·문서의 후속 업무를 확인합니다. 전량 입고 후에도 공정 귀속·재무 확인까지 추적합니다. 이전 대화 전체를 소급 처리하지 않습니다.</p>'+(Number(room.failure_count ?? room.failures)>0?'<p class="wf-error">처리 실패 '+esc(room.failure_count ?? room.failures)+'건 · 확인이 필요합니다.</p>':'')+(room.last_error?'<p class="wf-error">'+esc(room.last_error)+'</p>':'')+(room.can_manage?'<button type="button" id="wf-room-toggle">'+(room.enabled?'이 방 자동 추적 끄기':'이 방 자동 추적 켜기')+'</button>':'');
    const button=$('wf-room-toggle');if(button)button.onclick=async()=>{button.disabled=true;try{await api('/rooms/'+encodeURIComponent(room.id),{enabled:!room.enabled});await load();message('wf-message','대화방 자동 추적 설정을 반영했습니다.');}catch(error){message('wf-message',error.message,true);button.disabled=false;}};
  }
  async function load() {
    if(loading)return;loading=true;$('wf-refresh').disabled=true;
    try{
      const site=$('wf-site').value || config.siteId || '';
      const params=new URLSearchParams();if(site)params.set('site_id',site);if(config.roomId)params.set('room_id',config.roomId);
      const result=await api('?'+params.toString());
      const sites=Array.isArray(result.sites)?result.sites:[];
      $('wf-site').innerHTML='<option value="">현장 선택</option>'+sites.map(item=>'<option value="'+esc(item.id)+'">'+esc(item.name)+'</option>').join('');
      const selected=result.site_id || site || sites[0]?.id;
      if(sites.some(item=>String(item.id)===String(selected)))$('wf-site').value=String(selected);
      $('wf-site').disabled=Boolean(config.roomId);
      rows=Array.isArray(result.rows)?result.rows:[];room=result.room || null;render();renderRoom();$('wf-materials').innerHTML=materialsHtml(result.materials);$('wf-materials').hidden=!result.materials?.available;message('wf-message',result.has_more?'일부 업무만 표시됩니다. 현장별로 확인하세요.':'');
    }catch(error){message('wf-message',error.message,true);}finally{loading=false;$('wf-refresh').disabled=false;}
  }
  $('wf-refresh').onclick=load;$('wf-site').onchange=()=>{config.siteId=$('wf-site').value;load();};$('wf-filter').onchange=render;
  $('wf-source').onchange=()=>{const connected=$('wf-source').value!=='manual';$('wf-source-id-field').hidden=!connected;$('wf-source-id').required=connected;};
  $('wf-create-form').onsubmit=async event=>{
    event.preventDefault();if(!$('wf-site').value){message('wf-message','현장을 먼저 선택하세요.',true);return;}
    const button=$('wf-create-submit');if(button.disabled)return;button.disabled=true;
    try{const body={site_id:Number($('wf-site').value),source_type:$('wf-source').value,title:$('wf-title').value};if(body.source_type!=='manual')body.source_id=Number($('wf-source-id').value);if($('wf-due').value)body.due_at=new Date($('wf-due').value).toISOString();await api('',body);$('wf-create-form').reset();$('wf-source').onchange();await load();message('wf-message','업무 추적을 시작했습니다. 다음 확인 시점까지 계속 관리합니다.');}
    catch(error){message('wf-message',error.message,true);}finally{button.disabled=false;}
  };
  async function pollDemo(jobId) {
    for(let n=0;n<240;n++) {
      const response=await api('/demo/'+encodeURIComponent(jobId));
      if(response.status==='failed'){localStorage.removeItem(pendingDemoKey);throw new Error(response.error || '샘플 실행을 완료하지 못했습니다.');}
      if(response.done || response.status==='done') {
        const result=response.result || {};localStorage.removeItem(pendingDemoKey);$('wf-demo-result').innerHTML=demoHtml(result);$('wf-demo-result').hidden=false;
        message('wf-demo-message',Array.isArray(result.steps)&&result.steps.length?'단계별 실행 결과를 확인하세요.':'실행 결과를 확인할 수 없습니다.',!(Array.isArray(result.steps)&&result.steps.length));return;
      }
      message('wf-demo-message',response.status==='running'?'AI 샘플 분석과 후속 처리 검증 중입니다…':'샘플 실행을 접수했습니다. 서버에서 처리 순서를 기다리고 있습니다…');
      await new Promise(resolve=>setTimeout(resolve,2500));
    }
    message('wf-demo-message','샘플 실행이 계속되고 있습니다. 이 화면을 다시 열면 결과 확인을 이어갑니다.');
  }
  $('wf-demo-run').onclick=async()=>{
    if(!$('wf-site').value){message('wf-demo-message','현장을 먼저 선택하세요.',true);return;}
    const button=$('wf-demo-run');if(button.disabled)return;button.disabled=true;$('wf-demo-result').hidden=true;$('wf-demo-result').replaceChildren();message('wf-demo-message','구매와 장비 반납 샘플을 실행하고 있습니다…');
    try{const result=await api('/demo',{site_id:Number($('wf-site').value)});if(!result.job_id)throw new Error('샘플 실행 번호를 받지 못했습니다.');localStorage.setItem(pendingDemoKey,String(result.job_id));await pollDemo(result.job_id);}
    catch(error){message('wf-demo-message',error.message,true);}finally{button.disabled=false;}
  };
  load();
  const pendingDemo=localStorage.getItem(pendingDemoKey);
  if(pendingDemo){$('wf-demo-run').disabled=true;pollDemo(pendingDemo).catch(error=>message('wf-demo-message',error.message,true)).finally(()=>{$('wf-demo-run').disabled=false;});}
})(typeof window !== 'undefined' ? window : globalThis);
