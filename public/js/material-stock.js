(() => {
    'use strict';
    const $ = id => document.getElementById(id);
    const escape = value => String(value ?? '').replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch]));
    const labels = {use:'사용',transfer:'현장 이동',return:'공급사 반품',reversal:'역거래',pending:'승인 대기',approved:'승인',paid:'처리 완료',rejected:'반려'};
    let state = {rows:[],sites:[],wbs_choices:[]}, action = null, requestKey = null;
    const date = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}`; };
    async function api(url, body) {
        const options = {credentials:'same-origin',headers:{Accept:'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content}};
        if (body) { options.method='POST'; if(body instanceof FormData) options.body=body; else {options.headers['Content-Type']='application/json';options.body=JSON.stringify(body);} }
        const response = await fetch(url, options); const data = await response.json().catch(()=>({message:'응답을 읽지 못했습니다.'}));
        if(!response.ok || data.success === false) throw new Error(data.message || data.error || Object.values(data.errors||{}).flat()[0] || '처리하지 못했습니다.');
        return data;
    }
    function message(text, error=false) { $('ms-message').textContent=text; $('ms-message').dataset.error=String(error); }
    function button(text, kind, line, movement, credit, extra='') { return `<button type="button" data-action="${kind}" data-line="${line}" data-movement="${movement||''}" data-credit="${credit||''}" ${extra}>${text}</button>`; }
    function render() {
        $('ms-list').innerHTML = state.rows.length ? state.rows.map(row => `<article class="ms-card"><h2>${escape(row.name)} <small class="ms-muted">입고 #${row.receipt_id} · ${escape(row.unit)}</small></h2>
            <div class="ms-counts"><span>원입고 <strong>${row.received_quantity}</strong></span><span>사용 ${row.used_quantity}</span><span>반품 ${row.returned_quantity}</span><span>잔량 <strong>${row.balance}</strong></span></div>
            <p class="ms-muted">보유 현장: ${(row.holdings||[]).map(h=>escape(h.name)+' '+h.quantity+' '+escape(row.unit)).join(' · ')}</p>
            ${(row.usage_by_wbs||[]).map(u=>`<p class="ms-muted">사용 공정 ${escape(u.wbs_code+' '+u.name)} · ${u.quantity} ${escape(row.unit)} ${u.reference_cost!==undefined?'· 사용 참조액 '+(u.reference_cost??'미확인'):''}<br>${escape(u.note)}</p>`).join('')}
            ${row.cost ? `<p class="ms-muted">입고액 ${row.cost.receipt_amount??'미확인'} · 사용 참조액 ${row.cost.used_reference??'미확인'} · 잔량 참조액 ${row.cost.remaining_reference??'미확인'} · 반품 참조액 ${row.cost.returned_reference??'미확인'} (${escape(row.cost.currency||'통화 확인 필요')})</p><p class="ms-muted">${escape(row.cost.note)}</p>`:''}
            ${state.can_manage ? `<div class="ms-toolbar">${button('사용 기록','use',row.line_id)}${button('현장 이동','transfer',row.line_id)}${button('공급사 반품','return',row.line_id)}</div>`:''}
            <details ${new URLSearchParams(location.search).has('movement_id')?'open':''}><summary>수불 이력 ${row.movements.length}건</summary>${row.movements.map(m => `<section class="ms-history" id="movement-${m.id}"><p><strong>${escape(labels[m.kind])} ${m.quantity} ${escape(row.unit)}</strong> · ${escape(m.occurred_on)} ${m.reversed?'<span class="ms-status">역거래됨</span>':''}</p><p>${escape(m.note)} ${m.wbs_label?'· '+escape(m.wbs_label):''}</p>
                ${state.can_manage && m.can_reverse?button('잘못된 기록 정정','reversal',row.line_id,m.id):''}
                ${m.finance && !m.reversed ? `<p class="ms-credit-note">${escape(m.finance.action)}</p>${state.can_finance&&m.finance.can_credit_finance?button('공급사 credit 증빙 등록','credit',row.line_id,m.id):''}`:''}
                ${(m.finance?.credits||[]).map(c=>`<div class="ms-credit"><strong>${escape(c.supplier_reference)}</strong> · ${c.quantity} ${escape(row.unit)} · ${c.amount} ${escape(c.currency)} · ${escape(labels[c.status]||c.status)}<p>원경비 #${c.source_expense_id} → 차감 경비 #${c.expense_id} ${c.cancelled?'· 정정 완료':''}</p><a href="/material-stock/credits/${c.id}/evidence">증빙 다운로드</a>
                    ${state.can_review&&!c.cancel_requested&&c.status==='pending'?button('차감 승인','approve',row.line_id,m.id,c.id)+button('반려','reject',row.line_id,m.id,c.id):''}
                    ${state.can_finance&&!c.cancel_requested?button('credit 취소·상쇄 요청','cancel_credit',row.line_id,m.id,c.id):''}
                    ${state.can_finance&&c.cancel_requested&&c.reversal_status==='rejected'?button('반려 사유 보완 후 새 상쇄 제출','cancel_credit',row.line_id,m.id,c.id):''}
                    ${state.can_finance&&c.cancelled&&!m.reversed?button('정정된 원경비로 같은 증빙 재대조','credit',row.line_id,m.id,c.id):''}
                    ${c.reversal_expense_id?`<p>상쇄 경비 #${c.reversal_expense_id}: ${escape(labels[c.reversal_status]||c.reversal_status)}</p>${state.can_review&&c.reversal_status==='pending'?button('상쇄 승인','approve_reversal',row.line_id,m.id,c.id):''}`:''}</div>`).join('')}
            </section>`).join('')}</details></article>`).join('') : '<p>이 현장에 확정 입고 또는 이동된 자재가 없습니다.</p>';
    }
    async function load() { try {state=await api('/material-stock?site_id='+encodeURIComponent($('ms-site').value||new URLSearchParams(location.search).get('site_id')||''));$('ms-site').innerHTML=state.sites.map(s=>`<option value="${s.value}">${escape(s.label)}</option>`).join('');$('ms-site').value=state.site_id;render();}catch(e){message(e.message,true);} }
    const input=(name,label,type='text',extra='')=>`<label>${label}<input name="${name}" type="${type}" ${extra} required></label>`;
    $('ms-list').addEventListener('click', async event => {
        const target=event.target.closest('[data-action]');if(!target)return;
        const row=state.rows.find(r=>r.line_id===Number(target.dataset.line)); const movement=row.movements.find(m=>m.id===Number(target.dataset.movement));
        action={kind:target.dataset.action,row,movement,credit:Number(target.dataset.credit)};requestKey=crypto.randomUUID();$('ms-form-error').textContent='';
        if(['approve','reject','approve_reversal'].includes(action.kind)) {
            if(!confirm(action.kind==='reject'?'차감 초안을 반려하시겠습니까?':'증빙·수량·금액·공정을 확인했으며 재무 승인하시겠습니까?'))return;
            target.disabled=true;try{await api(`/material-stock/credits/${action.credit}/review`,{decision:action.kind==='reject'?'rejected':'approved',reversal:action.kind==='approve_reversal'});message('재무 결정을 기록했습니다.');await load();}catch(e){message(e.message,true);target.disabled=false;}return;
        }
        let fields='';$('ms-form-title').textContent=(labels[action.kind]||{credit:'공급사 credit 증빙 확인',cancel_credit:'credit 취소·상쇄'}[action.kind])+' · '+row.name;
        if(action.kind==='credit') fields='<p class="ms-muted">공급사 원문 금액을 입력하세요. 세금·배송비·restocking 차이까지 확인하며 수량×단가로 환불을 추정하지 않습니다. USD 원문임을 직접 확인한 뒤 제출하세요.</p>'+input('supplier_reference','공급사 credit 번호')+input('quantity','이번 증빙에 해당하는 반품 수량','number','min="0.001" step="0.001"')+input('amount','증빙 차감 금액 (USD)','number','min="0.01" step="0.01"')+input('evidence','공급사 credit 원문','file','accept="application/pdf,image/jpeg,image/png,image/webp"')+'<label>확인 내용<textarea name="note" minlength="8" required placeholder="원문 금액·통화·수량·세금 및 수수료를 확인한 내용"></textarea></label><label><input type="checkbox" required> 원문 통화가 USD이며 같은 반품 거래임을 확인했습니다.</label>';
        else if(action.kind==='cancel_credit') fields='<p>미승인 차감은 반려하고, 승인 차감은 원본을 보존한 양수 상쇄 초안을 만듭니다. 상쇄 승인 후 물리 반품을 역거래할 수 있습니다.</p><label>정정 사유<textarea name="reason" minlength="8" required></textarea></label>';
        else {
            fields=input('quantity',action.kind==='reversal'?'원거래 전체 수량':'수량','number',`min="0.001" step="0.001" ${action.kind==='reversal'?`value="${movement.quantity}" readonly`:''}`)+input('occurred_on','실제 처리일','date',`value="${date()}" max="${date()}"`);
            if(action.kind==='use')fields+=`<label>실제 사용 공정<select name="wbs_item_id" required><option value="">공정 선택</option>${state.wbs_choices.map(w=>`<option value="${w.id}">${escape(w.wbs_code+' '+w.name)}</option>`).join('')}</select></label>`;
            if(action.kind==='transfer')fields+=`<label>받는 현장<select name="to_site_id" required><option value="">현장 선택</option>${state.sites.filter(s=>s.value!==state.site_id).map(s=>`<option value="${s.value}">${escape(s.label)}</option>`).join('')}</select></label>`;
            fields+='<label>실제 사용·이동·반품 근거 또는 정정 사유<textarea name="note" minlength="3" required></textarea></label>';
        }
        $('ms-fields').innerHTML=fields;$('ms-dialog').showModal();
        if(action.kind==='credit'&&action.credit){const prior=movement.finance.credits.find(c=>c.id===action.credit);$('ms-fields').insertAdjacentHTML('beforeend',`<input type="hidden" name="replaces_credit_id" value="${action.credit}">`);$('ms-fields').querySelector('[name=supplier_reference]').value=prior.supplier_reference;$('ms-fields').querySelector('[name=quantity]').value=prior.quantity;$('ms-fields').querySelector('[name=amount]').value=prior.amount;}
    });
    $('ms-form').addEventListener('submit',async event=>{event.preventDefault();$('ms-submit').disabled=true;try{const form=new FormData(event.target);let url,body;
        if(action.kind==='credit'){url=`/material-stock/movements/${action.movement.id}/credits`;form.set('currency','USD');form.set('request_key',requestKey);body=form;}
        else if(action.kind==='cancel_credit'){url=`/material-stock/credits/${action.credit}/cancel`;body=Object.fromEntries(form);}
        else {url='/material-stock/movements';body={...Object.fromEntries(form),line_id:action.row.line_id,site_id:state.site_id,kind:action.kind,request_key:requestKey};if(action.kind==='reversal')body.reversal_of_id=action.movement.id;}
        await api(url,body);$('ms-dialog').close();message('기록했습니다. 잔량과 후속 처리 상태를 확인하세요.');await load();
    }catch(e){$('ms-form-error').textContent=e.message;}finally{$('ms-submit').disabled=false;}});
    $('ms-close').onclick=()=>$('ms-dialog').close();$('ms-refresh').onclick=load;$('ms-site').onchange=load;load();
})();



