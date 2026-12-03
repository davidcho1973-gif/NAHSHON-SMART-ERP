/* Extend the existing email inbox; originals and sharing remain distinct actions. */
(() => {
    const pane = document.getElementById('analysis-pane');
    if (!pane) return;
    const search = document.createElement('form'); search.method = 'GET'; search.action = '/email-ai';
    search.innerHTML = '<input class="search" name="q" aria-label="전체 메일 제목 검색" placeholder="전체 보관 메일 제목 검색"><button class="btn">찾기</button> <a class="btn" href="/email-ai?q=703K">703K 자료 보기</a>';
    document.getElementById('threads').before(search);
    let thread = null, documentRecord = null;
    const box = document.createElement('section');
    box.className = 'box hidden';
    box.id = 'mail-review';
    box.innerHTML = `<h3>자료 확인·수정</h3>
      <label>자료 선택<select id="mail-document"></select></label>
      <label>요약<textarea id="mail-summary" rows="5"></textarea></label>
      <label>프로젝트<select id="mail-project"></select></label>
      <label>분류<select id="mail-category"></select></label>
      <label>연결 업무<select id="mail-work"><option value="">아직 연결하지 않음</option></select></label>
      <p id="mail-status" role="status"></p>
      <div id="mail-findings"></div>
      <button class="btn" id="mail-save">수정 저장</button>
      <button class="btn" id="mail-analyze">이 자료만 AI 분석</button>
      <button class="btn primary" id="mail-archive">OneDrive 원본 저장</button>
      <p class="sub">OneDrive: 나손 ERP 개인보관 / 프로젝트 / 분류. 원본은 비공개 보관하고, 회사 분석은 아래에서 선택 승인합니다. 분류 수정 후 다시 저장하면 새 분류 폴더에 보관되며 기존 보관본은 보존됩니다.</p>
      <a class="btn" href="/email-ai/microsoft/connect?archive=1" target="_top">OneDrive 연결·권한 확인</a>`;
    pane.insertBefore(box, document.getElementById('share-box'));
    const style = document.createElement('style');
    style.textContent = '#mail-review label{display:block;margin:9px 0}#mail-review select,#mail-review textarea{width:100%;padding:8px;border:1px solid #dce5ef;border-radius:7px;font:inherit}#mail-review button{margin:4px 0}#mail-status{white-space:pre-wrap;font-size:12px}#mail-share-selection label{display:block;margin:6px 0}';
    document.head.appendChild(style);
    const field = id => document.getElementById(id);
    field('mail-project').innerHTML = field('share-project').innerHTML;
    const categories = {contract:'계약', correspondence:'메일·공문', rfi_submittal:'서브미탈·RFI', drawing_spec:'도면·시방서',schedule:'공정·일정',quality:'검사·품질',safety:'안전',finance:'기성·비용',procurement:'구매·자재',hr:'인사',closeout:'준공',legal:'법무',general:'일반'};
    Object.entries(categories).forEach(([value, text]) => field('mail-category').add(new Option(text, value)));
    const selection = document.createElement('div'); selection.id = 'mail-share-selection';
    field('share-box').insertBefore(selection, field('share-project'));
    field('share-button').textContent = '선택 자료 공유 승인';
    const originalOpen = openThread;
    openThread = async button => {
        await originalOpen(button);
        try {
            const result = await request('/email-ai/threads/' + button.dataset.id);
            if (selected !== button.dataset.id) return;
            const previousDocument = documentRecord?.id;
            thread = result.thread;
            box.classList.toggle('hidden', !thread.owner);
            field('summary').textContent = thread.summary || (thread.documents.some(d => d.status === 'failed') ? '분석 실패 자료가 있습니다. 아래에서 선택해 다시 분석하세요.' : '요약이 아직 없습니다. 분석 상태를 확인하세요.');
            field('mail-document').replaceChildren(); selection.replaceChildren();
            thread.documents.forEach(doc => {
                field('mail-document').add(new Option(doc.title, doc.id));
                const label = document.createElement('label'), check = document.createElement('input');
                check.type = 'checkbox'; check.value = doc.id; check.name = 'mail-share';
                // Existing approvals are visible; never preselect new private files.
                check.checked = doc.accessLevel !== 'private';
                label.append(check, document.createTextNode(' ' + doc.title + (doc.accessLevel === 'private' ? ' · 미승인' : ' · 공유 승인됨')));
                selection.append(label);
            });
            if (thread.documents.some(d => d.id === previousDocument)) field('mail-document').value = previousDocument;
            await choose();
        } catch (error) { toast(error.message); }
    };
    async function works() {
        const select = field('mail-work'), project = field('mail-project').value;
        select.replaceChildren(new Option('아직 연결하지 않음', ''));
        if (!project) return;
        const data = await request('/email-ai/work-items?project_id=' + encodeURIComponent(project));
        if (field('mail-project').value !== project) return;
        data.items.forEach(item => select.add(new Option(item.wbs_code + ' · ' + item.name, item.id)));
    }
    async function choose() {
        documentRecord = thread?.documents.find(d => String(d.id) === field('mail-document').value);
        if (!documentRecord) return;
        field('summary').textContent = documentRecord.summary || documentRecord.error || '선택한 자료의 분석 결과를 기다리고 있습니다.';
        field('mail-summary').value = documentRecord.summary || '';
        field('mail-project').value = documentRecord.projectId || '';
        field('mail-category').value = documentRecord.category || 'general';
        const archive = documentRecord.archive;
        const statuses = {queued:'분석 대기', analyzing:'AI 분석 중', ready:'분석 완료', review_required:'분석 완료 · 내용 확인 필요', failed:'분석 실패'};
        field('mail-status').textContent = '분석: ' + (statuses[documentRecord.status] || documentRecord.status) + ' / 회사 분석: ' + (documentRecord.accessLevel === 'private' ? '제외' : '공유 승인')
            + (documentRecord.error ? '\n' + documentRecord.error : '')
            + (documentRecord.reviewReason ? '\n확인 필요: ' + documentRecord.reviewReason : '')
            + (documentRecord.model ? '\n분석 모델: ' + documentRecord.model : '')
            + (documentRecord.analyzedAt ? '\n완료: ' + new Date(documentRecord.analyzedAt).toLocaleString() : '')
            + (archive?.status === 'verified' ? '\nOneDrive 검증 완료: ' + archive.path : '\nOneDrive 저장 미확인');
        const findings = field('mail-findings'); findings.replaceChildren();
        [['확인한 사실', documentRecord.keyFacts], ['다음 할 일 제안 · 실행 전 확인', documentRecord.proposedActions]].forEach(([title, values]) => {
            if (!values || !Object.keys(values).length) return;
            const heading = document.createElement('h4'), content = document.createElement('pre');
            heading.textContent = title; content.style.whiteSpace = 'pre-wrap'; content.style.font = 'inherit';
            content.textContent = (Array.isArray(values) ? values : Object.values(values)).map(value => {
                if (typeof value === 'string') return '• ' + value;
                if (!value || typeof value !== 'object') return '';
                return [['title', '할 일'], ['details', '내용'], ['recommended_action', '제안'], ['source_excerpt', '원문 근거'], ['due_on', '기한']]
                    .filter(([key]) => typeof value[key] === 'string' && value[key].trim())
                    .map(([key, label]) => label + ': ' + value[key]).join('\n');
            }).filter(Boolean).join('\n\n'); findings.append(heading, content);
        });
        const locked = documentRecord.accessLevel !== 'private';
        ['mail-save', 'mail-analyze'].forEach(id => field(id).disabled = locked);
        await works(); field('mail-work').value = documentRecord.workItemId || '';
    }
    field('mail-document').onchange = () => choose().catch(e => toast(e.message));
    field('mail-project').onchange = () => works().catch(e => toast(e.message));
    async function action(button, suffix, method, body) {
        if (!documentRecord) return;
        button.disabled = true;
        field('mail-status').textContent = '처리 중입니다…';
        try {
            const result = await request('/email-ai/documents/' + documentRecord.id + '/' + suffix, {method, body: body ? JSON.stringify(body) : undefined});
            toast(result.message);
            await openThread(document.querySelector('.thread[data-id="' + selected + '"]'));
        } catch (error) { field('mail-status').textContent = error.message; toast(error.message); }
        finally { button.disabled = button.id !== 'mail-archive' && documentRecord?.accessLevel !== 'private'; }
    }
    field('mail-save').onclick = function () { action(this, 'review', 'PATCH', {summary:field('mail-summary').value, category:field('mail-category').value,project_id:field('mail-project').value || null,work_item_id:field('mail-work').value || null}); };
    field('mail-analyze').onclick = function () { action(this, 'analyze', 'POST'); };
    field('mail-archive').onclick = function () { action(this, 'archive', 'POST'); };
    field('share-button').onclick = async () => {
        const ids = [...document.querySelectorAll('input[name="mail-share"]:checked')].map(x => Number(x.value));
        if (!ids.length || !selected) return toast('공유할 자료를 직접 선택하세요.');
        try {
            const result = await request('/email-ai/threads/' + selected + '/share', {method:'PATCH',body:JSON.stringify({visibility:'project',project_id:field('share-project').value,document_ids:ids})});
            toast(result.message); await openThread(document.querySelector('.thread[data-id="' + selected + '"]'));
        } catch (error) { toast(error.message); }
    };
    document.querySelectorAll('.connection .sync').forEach(sync => {
        const button = document.createElement('button'); button.className = 'btn primary'; button.textContent = '703K 3건 수집·첨부 재확인';
        button.onclick = async () => {
            button.disabled = true;
            try { const result = await request('/email-ai/connections/' + sync.dataset.id + '/pilot', {method:'POST'}); toast(result.message); location.href = '/email-ai?q=703K'; }
            catch(error) { toast(error.message); } finally { button.disabled = false; }
        };
        sync.before(button);
    });
    const current = document.querySelector('.thread.active') || document.querySelector('.thread');
    if (current) openThread(current);
    // Refresh only an active pending analysis; do not overwrite a review the owner is editing.
    let polling = false;
    setInterval(async () => {
        if (polling || !documentRecord || !['queued', 'analyzing'].includes(documentRecord.status)
            || (box.contains(document.activeElement) && document.activeElement.matches('input,textarea,select'))) return;
        const button = document.querySelector('.thread[data-id="' + selected + '"]');
        if (!button) return;
        polling = true;
        try { await openThread(button); } finally { polling = false; }
    }, 8000);
})();
