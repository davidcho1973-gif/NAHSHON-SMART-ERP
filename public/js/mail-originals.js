/* Use the existing authorized, sanitized original preview, not Outlook's truncated snippet. */
(() => {
    const mounted = new WeakMap();
    const text = (tag, value, className) => {
        const node = document.createElement(tag); node.textContent = value || '';
        if (className) node.className = className;
        return node;
    };
    function localUrl(value) {
        if (!value) return null;
        try { const url = new URL(value, location.origin); return url.origin === location.origin ? url : null; }
        catch { return null; }
    }
    function link(label, value, newWindow = false) {
        const url = localUrl(value); if (!url) return null;
        const a = text('a', label, 'btn'); a.href = url.href;
        if (newWindow) { a.target = '_blank'; a.rel = 'noopener noreferrer'; }
        return a;
    }
    window.renderMailOriginals = (pane, thread) => {
        const messages = thread.messages || [];
        const identity = JSON.stringify([thread.id, thread.subject, messages.map(m => [m.id, m.previewUrl, m.preview])]);
        let state = mounted.get(pane);
        // Analysis polling must not reload an original or jump its reading position.
        if (!state || state.identity !== identity) {
            pane.replaceChildren(text('div', thread.subject || '(제목 없음)', 'subject'));
            messages.forEach((message, index) => {
                const article = document.createElement('article'); article.className = 'mail-original';
                const url = localUrl(message.previewUrl);
                if (url) {
                    url.searchParams.set('embed', '1');
                    const frame = document.createElement('iframe');
                    frame.className = 'mail-original-frame'; frame.title = `메일 원문 ${index + 1} · ${message.sender || '발신자 미확인'}`;
                    frame.loading = index === 0 ? 'eager' : 'lazy';
                    frame.setAttribute('sandbox', 'allow-same-origin allow-downloads allow-popups allow-popups-to-escape-sandbox');
                    frame.referrerPolicy = 'no-referrer'; frame.src = url.href;
                    article.append(frame);
                    const fallback = link('새 창에서 보기', message.previewUrl, true);
                    if (fallback) { fallback.className = 'mail-original-fallback'; article.append(fallback); }
                } else {
                    article.append(text('p', '원본 파일이 연결되지 않아 저장된 미리보기만 표시합니다.', 'sub'), text('p', message.preview || '(본문 미리보기 없음)', 'mail-original-missing'));
                }
                pane.append(article);
            });
            const docs = document.createElement('div'); docs.className = 'docs'; pane.append(docs);
            state = {identity, docs}; mounted.set(pane, state);
        }
        // Original emails already have their own download and exact-message attachments in the frame.
        const originalIds = new Set(messages.map(m => m.documentId));
        const attachments = (thread.documents || []).filter(d => !originalIds.has(d.id));
        const attachmentIdentity = JSON.stringify(attachments.map(d => [d.id, d.title, d.previewUrl, d.downloadUrl, d.previewKind]));
        if (state.attachmentIdentity === attachmentIdentity) return;
        state.attachmentIdentity = attachmentIdentity;
        state.docs.replaceChildren(text('b', '첨부·분석 문서'));
        if (!attachments.length) state.docs.append(text('p', '별도로 수집된 첨부파일이 없습니다.', 'sub'));
        attachments.forEach(doc => {
            const card = document.createElement('section'); card.className = 'mail-attachment';
            const row = document.createElement('div'); row.className = 'doc';
            const name = document.createElement('div'); name.append(text('b', doc.title), text('div', doc.type || '첨부파일', 'sub')); row.append(name);
            const actions = document.createElement('div'); actions.className = 'mail-original-actions';
            const open = link('새 창', doc.previewUrl, true), download = link('다운로드', doc.downloadUrl);
            if (open) actions.append(open); if (download) actions.append(download);
            row.append(actions); card.append(row);
            const url = localUrl(doc.previewUrl);
            if (url && doc.previewKind === 'image') {
                const stage = document.createElement('div'); stage.className = 'mail-attachment-image';
                const image = document.createElement('img'); image.src = url.href; image.alt = doc.title || '첨부 이미지'; image.loading = 'lazy';
                image.onerror = () => stage.replaceChildren(text('p', '이미지를 표시하지 못했습니다. 원본 다운로드로 확인해 주세요.', 'sub'));
                stage.append(image); card.append(stage);
            } else if (url && ['pdf', 'office', 'text', 'email'].includes(doc.previewKind)) {
                url.searchParams.set('embed', '1');
                const frame = document.createElement('iframe'); frame.className = 'mail-attachment-frame';
                frame.title = '첨부 미리보기 · ' + (doc.title || '문서'); frame.loading = 'lazy'; frame.referrerPolicy = 'no-referrer';
                // Native PDF viewers need their built-in browser capabilities. Other
                // formats keep scripts disabled; the endpoint also applies its CSP.
                if (doc.previewKind !== 'pdf') frame.setAttribute('sandbox', 'allow-same-origin allow-downloads');
                frame.src = url.href; card.append(frame);
                card.append(text('p', '문서 안에서 스크롤할 수 있습니다. 표시되지 않으면 새 창 또는 다운로드로 확인하세요.', 'sub'));
            } else {
                card.append(text('p', '이 형식은 바로 보기를 지원하지 않습니다. 원본을 다운로드해 확인해 주세요.', 'sub'));
            }
            state.docs.append(card);
        });
    };
})();
