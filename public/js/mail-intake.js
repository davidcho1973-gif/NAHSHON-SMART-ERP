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
    const findingStyle = document.createElement('style');
    findingStyle.textContent = `
      #mail-findings{margin:20px 0;color:#183047}
      .mail-finding-section{margin:24px 0}.mail-finding-heading{display:flex;align-items:center;gap:8px;margin:0 0 6px;font-size:16px}
      .mail-finding-count{font-size:11px;padding:3px 8px;border-radius:20px;background:#e9f0f7;color:#466079}
      .mail-finding-hint{font-size:12px;color:#64748b;margin:0 0 12px;line-height:1.6}
      .mail-finding-card{border:1px solid #e0e8f0;border-radius:14px;padding:16px;margin:10px 0;background:#fff;box-shadow:0 2px 5px #16345105;overflow-wrap:anywhere;min-width:0}
      .mail-finding-top{display:flex;align-items:center;gap:8px;margin-bottom:10px}
      .mail-finding-number{display:inline-grid;place-items:center;flex:none;width:25px;height:25px;border-radius:8px;background:#edf3fb;color:#35608b;font-size:11px;font-weight:700}
      .mail-finding-card h5{font-size:12px;color:#577089;margin:0;font-weight:600}
      .mail-finding-lead{margin:0;font-size:15px;font-weight:600;line-height:1.75;white-space:pre-wrap}
      .mail-finding-card strong{font-variant-numeric:tabular-nums;color:#123f71;font-weight:750}
      .mail-finding-caution{padding:11px 12px;border-radius:9px;background:#fff7e8;border-left:3px solid #d89720;margin-top:12px;font-size:13px;line-height:1.75;white-space:pre-wrap}
      .mail-finding-caution-label{display:block;color:#805215;font-size:11px;font-weight:700;margin-bottom:3px}
      .mail-finding-card details{margin-top:12px;border-top:1px solid #edf1f5;padding-top:10px}
      .mail-finding-card summary{cursor:pointer;color:#426583;font-size:12px;padding:4px 0;min-height:28px;display:list-item}
      .mail-finding-card summary:focus-visible{outline:2px solid #2684da;outline-offset:4px}
      .mail-finding-detail{font-size:13px;line-height:1.8;color:#526376;margin:10px 0 0;white-space:pre-wrap}
      .mail-finding-actions .mail-finding-number{background:#e9f6f1;color:#23725d}
      @media(max-width:600px){.mail-finding-card{padding:13px}.mail-finding-lead{font-size:14px}}
    `;
    document.head.appendChild(findingStyle);

    // Preserve every analysis sentence. Presentation must never infer approval,
    // convert units, or hide uncertainty just to produce a shorter dashboard.
    function findingText(value) {
        if (typeof value === 'string') return value.trim();
        if (!value || typeof value !== 'object') return '';
        return [['title', ''], ['details', ''], ['recommended_action', '제안'], ['source_excerpt', '원문 근거'], ['due_on', '기한']]
            .filter(([key]) => typeof value[key] === 'string' && value[key].trim())
            .map(([key, label]) => (label ? label + ': ' : '') + value[key].trim()).join('\n');
    }
    function emphasizeNumbers(node, text) {
        // Text nodes only: emails and model output are untrusted content.
        const pattern = /[+−–-]?\d[\d,]*(?:\.\d+)?(?:\s*(?:LF|SF|FT2|FT²|SF|GA|%|개|장|박스|원|달러))?/g;
        let start = 0;
        for (const match of text.matchAll(pattern)) {
            node.append(document.createTextNode(text.slice(start, match.index)));
            const strong = document.createElement('strong'); strong.textContent = match[0]; node.append(strong);
            start = match.index + match[0].length;
        }
        node.append(document.createTextNode(text.slice(start)));
    }
    function renderFindings(target, title, values, actions = false) {
        const entries = (Array.isArray(values) ? values : Object.values(values || {})).map(findingText).filter(Boolean);
        if (!entries.length) return;
        const section = document.createElement('section'); section.className = 'mail-finding-section' + (actions ? ' mail-finding-actions' : '');
        const heading = document.createElement('h4'); heading.className = 'mail-finding-heading'; heading.textContent = title;
        const count = document.createElement('span'); count.className = 'mail-finding-count'; count.textContent = entries.length + '건'; heading.append(count);
        const hint = document.createElement('p'); hint.className = 'mail-finding-hint';
        hint.textContent = actions ? 'AI 제안입니다. 담당자 확인 후 진행하세요.' : '자료에서 추출한 내용입니다. 승인·확정 여부는 각 항목의 조건을 확인하세요.';
        section.append(heading, hint);
        entries.forEach((text, index) => {
            // A period inside a decimal or filename is not a sentence break.
            const sentences = text.match(/[^\n]+?(?:[.!?](?=\s|$)|(?=\n)|$)/g)?.map(s => s.trim()).filter(Boolean) || [text];
            const caution = sentences.filter(s => /확인되지|미확인|확인.{0,8}없|기록.{0,8}없|근거.{0,8}없|불일치|위험|주의|확정.{0,8}아니|확정.{0,8}않|구분.{0,8}없|한도|일부만|not confirmed|unverified|mismatch/i.test(s));
            const card = document.createElement('article'); card.className = 'mail-finding-card';
            const top = document.createElement('div'); top.className = 'mail-finding-top';
            const number = document.createElement('span'); number.className = 'mail-finding-number'; number.textContent = String(index + 1).padStart(2, '0');
            const label = document.createElement('h5');
            const topic = [
                [/입찰|계약|변경내역/, '계약·변경 내역'],
                [/FT2|FT²|단가|금액표/, '수량·단위 대조'],
                [/벽 상부|벽체|시공 기준/, '벽체 시공 물량'],
                [/제외|별도/, '포함·제외 범위'],
                [/스테인리스|스테인레스/, '스테인리스 자재'],
                [/승인/, '승인 관련 내용'],
                [/도면|상세도/, '도면 검토'],
            ].find(([pattern]) => pattern.test(sentences[0]));
            label.textContent = actions ? '제안 업무' : topic?.[1] || '자료에서 확인'; top.append(number, label);
            const lead = document.createElement('p'); lead.className = 'mail-finding-lead'; emphasizeNumbers(lead, sentences[0]); card.append(top, lead);
            const warnings = caution.filter(s => s !== sentences[0]);
            if (warnings.length) {
                const note = document.createElement('div'); note.className = 'mail-finding-caution';
                const caption = document.createElement('span'); caption.className = 'mail-finding-caution-label'; caption.textContent = '놓치면 안 되는 조건'; note.append(caption);
                emphasizeNumbers(note, warnings.join('\n')); card.append(note);
            }
            const remaining = sentences.slice(1).filter(s => !warnings.includes(s));
            if (remaining.length) {
                const details = document.createElement('details'), summary = document.createElement('summary');
                summary.textContent = '상세 내용·근거 보기 (' + remaining.length + ')'; details.append(summary);
                remaining.forEach(sentence => { const p = document.createElement('p'); p.className = 'mail-finding-detail'; emphasizeNumbers(p, sentence); details.append(p); });
                card.append(details);
            }
            section.append(card);
        });
        target.append(section);
    }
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
        renderFindings(findings, '확인한 사실', documentRecord.keyFacts);
        renderFindings(findings, '다음 할 일', documentRecord.proposedActions, true);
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
