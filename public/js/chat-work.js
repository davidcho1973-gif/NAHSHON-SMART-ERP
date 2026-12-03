(function () {
    'use strict';
    const panel = document.getElementById('chat-work');
    if (!panel) return;
    const screen = document.getElementById('chat-work-screen');
    const list = document.getElementById('work-items');
    const status = document.getElementById('work-status');
    const more = document.getElementById('work-more');
    const config = JSON.parse(document.getElementById('chat-work-config').textContent);
    let next = null, busy = false, timer = null;
    const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const safe = value => typeof value === 'string' && /^\/(?!\/)[a-zA-Z0-9/?=&_.%\-]+$/.test(value);
    const link = (url, text) => safe(url) ? '<a href="'+esc(url)+'">'+esc(text)+'</a>' : '';
    function receiptForm(item) {
        if (item.expense_status) return '<p class="work-expense-state">정산 원장: '+esc(({pending:'승인 대기',approved:'승인됨',rejected:'반려됨',paid:'지급됨'})[item.expense_status] || item.expense_status)+'</p>';
        const receipt = item.receipt;
        if (!receipt || !safe(receipt.url)) return '';
        if (receipt.currency && String(receipt.currency).toUpperCase() !== 'USD') return '<p>통화 확인 필요: '+esc(receipt.currency)+' — 환산금액을 임의 등록하지 않습니다. 정산 담당자에게 확인하세요.</p>';
        return '<form class="work-receipt" data-receipt-url="'+esc(receipt.url)+'"><b>누가 결제했나요?</b><p>AI가 읽은 금액·날짜를 확인하면 기존 정산 원장에 승인 대기로 접수합니다. 원본은 이미 이 방에 공유되어 있습니다.</p><div><label>결제 구분<select name="payment_type" required><option value="">선택하세요</option><option value="personal">내 돈 · 개인카드</option><option value="corporate">회사카드 · 회사 결제</option></select></label><label>금액 (USD)<input name="amount" type="number" min="0.01" max="99999999.99" step="0.01" required value="'+esc(receipt.amount)+'"></label><label>사용일<input name="expense_date" type="date" required value="'+esc(receipt.date)+'"></label></div><label><input type="checkbox" name="currency" value="USD" required> 미국 달러 영수증이며 입력 내용을 확인했습니다.</label><button type="submit">확인하고 정산 접수</button><span role="status"></span></form>';
    }
    function card(item) {
        const archive = {queued:'보관 대기',saving:'보관 중',verified:'보관 검증 완료',failed:'보관 실패',paused:'보관 일시정지'};
        const tasks = item.actions.map(action => '<div class="work-task"><b>'+esc(action.title)+'</b><small>'+esc(action.assignee || '담당 미지정')+' · '+esc(action.due_at || '기한 미정')+' · '+esc(({open:'확인 필요',in_progress:'진행 중',completed:'완료',ignored:'제외'})[action.status] || action.status)+'</small>'+(action.evidence?'<blockquote>근거: '+esc(action.evidence)+'</blockquote>':'')+'</div>').join('');
        return '<article class="work-card"><div class="work-card-head"><b>'+esc(item.name)+'</b><span class="work-tag '+(item.state==='failed'?'failed':item.state==='review_required'?'review_required':'')+'">'+esc(item.state_label)+'</span></div><div class="work-card-meta">'+esc(item.sender)+' · '+esc(item.size)+' · '+esc(item.created_at ? new Date(item.created_at).toLocaleString() : '')+'</div>'+(item.type?'<small>'+esc(item.type)+(item.revision?' · 개정 '+esc(item.revision):'')+'</small>':'')+'<p>'+esc(item.summary || (item.state==='failed'?'처리되지 않았습니다. 원본을 확인하고 재시도하세요.':item.can_read_analysis?'분석 결과를 기다리고 있습니다.':'원본은 이 방에서 열 수 있습니다. 분석 상세는 문서 권한에 따라 표시됩니다.'))+'</p>'+tasks+receiptForm(item)+'<small>OneDrive: '+esc(item.archive_state?(archive[item.archive_state]||'상태 확인 필요'):'자동 보관 연결 없음')+'</small><div class="work-card-actions">'+link(item.source_url,'당시 대화')+link(item.file_url,'원본 파일')+link(item.preview_url,'문서 보기')+link(item.expense_review_url,'정산 검토 · 수정')+(safe(item.analysis_retry_url)?'<button type="button" data-work-retry="'+esc(item.analysis_retry_url)+'">분석 재시도</button>':'')+(safe(item.file_retry_url)?'<button type="button" data-work-retry="'+esc(item.file_retry_url)+'">파일 처리 재시도</button>':'')+'</div></article>';
    }
    async function load(append = false) {
        if (busy) return;
        busy = true; status.textContent = '실제 처리 상태를 확인하고 있습니다…';
        try {
            const response = await fetch(panel.dataset.url+(append&&next?'?before='+next:''), {headers:{Accept:'application/json'}, cache:'no-store'});
            if (!response.ok) throw new Error('자료를 불러오지 못했습니다. 로그인과 접근 권한을 확인하고 새로고침하세요.');
            const data = await response.json();
            if (!append) list.replaceChildren();
            list.insertAdjacentHTML('beforeend', data.items.map(card).join(''));
            next = data.next_before; more.hidden = !next;
            status.textContent = list.children.length ? '' : '아직 이 방에 올린 자료가 없습니다. 사진이나 파일을 올리면 여기에 처리 상태가 표시됩니다.';
            document.getElementById('work-scope').textContent = data.shared_intake
                ? '공용방 첨부는 문서 분석 대상으로 접수됩니다. 개인 영수증은 위의 비공개 정산 창구를 이용하세요. 분석 완료와 업무 확정은 별개입니다.'
                : '이 방은 비공개 대화입니다. 첨부를 회사 문서함이나 회사 분석으로 자동 전송하지 않습니다.';
        } catch (error) { status.textContent = error.message; }
        finally { busy = false; }
    }
    document.getElementById('chat-work-open').addEventListener('click', () => {
        panel.showModal(); load(); clearInterval(timer);
        timer = setInterval(() => { if (panel.open && !document.hidden && !next && !panel.querySelector('.work-receipt') && !panel.querySelector('button:disabled')) load(); }, 20000);
    });
    panel.querySelector('[data-work-close]').addEventListener('click', () => panel.close());
    panel.addEventListener('close', () => clearInterval(timer));
    document.getElementById('work-refresh').addEventListener('click', () => load());
    more.addEventListener('click', () => load(true));
    document.getElementById('chat-work-upload')?.addEventListener('click', () => document.getElementById('btn-file')?.click());
    document.getElementById('work-purchase')?.addEventListener('click', () => { panel.close(); document.getElementById('chat-purchase-new')?.click(); });
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-work-screen]');
        if (!button) return;
        const page = config[button.dataset.workScreen]; if (!page || !safe(page.url)) return;
        panel.close();
        document.getElementById('work-screen-title').textContent = page.title;
        document.getElementById('work-screen-context').textContent = page.context;
        const frame = document.getElementById('work-screen-frame');
        if (frame.getAttribute('src') !== page.url) {
            // Do not leave the previous financial form clickable below a new tool title.
            frame.style.visibility = 'hidden';
            frame.onload = () => { frame.style.visibility = 'visible'; };
            frame.src = page.url;
        }
        screen.showModal();
    });
    document.getElementById('work-screen-close').addEventListener('click', () => screen.close());
    list.addEventListener('submit', async event => {
        const form = event.target.closest('[data-receipt-url]'); if (!form) return;
        event.preventDefault(); if (!safe(form.dataset.receiptUrl)) return;
        const button = form.querySelector('button'), note = form.querySelector('[role=status]');
        if (button.disabled) return;
        button.disabled = true; note.textContent = '접수 중…';
        try {
            const response = await fetch(form.dataset.receiptUrl, {method:'POST', body:new FormData(form), headers:{Accept:'application/json','X-CSRF-TOKEN':document.querySelector('input[name="_token"]')?.value || ''}});
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || '접수하지 못했습니다. 입력 내용을 확인하세요.');
            await load();
            status.textContent = '정산 기록 #'+data.expense_id+' · '+(({pending:'승인 대기',approved:'승인됨',paid:'지급됨',rejected:'반려됨'})[data.status] || data.status);
        } catch (error) { note.textContent = error.message; }
        finally { button.disabled = false; }
    });
    // Keep a form alive when returning to chat; opening the same tool should not erase an unsent receipt.
    list.addEventListener('click', async event => {
        const button = event.target.closest('[data-work-retry]');
        if (!button || !safe(button.dataset.workRetry)) return;
        button.disabled = true;
        try {
            const response = await fetch(button.dataset.workRetry, {method:'POST', headers:{Accept:'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content || document.querySelector('input[name="_token"]')?.value || ''}});
            if (!response.ok) throw new Error('재시도하지 못했습니다. 이미 처리 중이거나 권한이 변경되었을 수 있습니다.');
            await load();
        } catch (error) { status.textContent = error.message; }
        finally { button.disabled = false; }
    });
})();
