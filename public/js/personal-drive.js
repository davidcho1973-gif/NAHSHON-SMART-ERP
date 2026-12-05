(() => {
    'use strict';
    const select = document.getElementById('personal-drive-connection');
    if (!select) return;
    const $ = id => document.getElementById(id);
    const status = $('personal-drive-status');
    const folderList = $('personal-drive-folders');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const configured = $('personal-drive').dataset.configured === '1';
    const cards = [...document.querySelectorAll('[data-document]')];
    let current = null, trail = [], browsing = 0, connectionBusy = false;
    function connectionOption(id) { return [...select.options].find(option => option.value === String(id)); }
    function canArchive(card) {
        const option = connectionOption(card.dataset.archiveConnection || select.value);
        return configured && !connectionBusy && card.dataset.submitting !== '1'
            && !['queued', 'saving', 'verified'].includes(card.dataset.archiveStatus)
            && option?.dataset.status === 'active'
            && (Boolean(card.dataset.archiveConnection) || option.dataset.hasFolder === '1');
    }
    function refreshControls() {
        const active = select.selectedOptions[0]?.dataset.status === 'active';
        select.disabled = connectionBusy;
        $('personal-drive-root').disabled = !configured || !active || connectionBusy;
        $('personal-drive-back').disabled = connectionBusy;
        $('personal-drive-save-folder').disabled = !configured || !active || connectionBusy;
        $('personal-drive-disconnect').disabled = !active || connectionBusy;
        for (const button of folderList.children) button.disabled = connectionBusy;
        for (const card of cards) card.querySelector('.archive-button').disabled = !canArchive(card);
    }
    function clearFolder() {
        current = null; folderList.replaceChildren();
        $('personal-drive-current').textContent = '';
        $('personal-drive-save-folder').hidden = true;
        $('personal-drive-back').hidden = true;
    }
    async function request(url, options = {}) {
        const response = await fetch(url, {credentials: 'same-origin', ...options,
            headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, ...options.headers}});
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.message || '요청을 완료하지 못했습니다. 연결과 권한을 확인해 주세요.');
        return data;
    }
    function connectionChanged() {
        browsing++;
        clearFolder(); trail = [];
        $('personal-drive-reconnect-id').value = select.value;
        const option = select.selectedOptions[0];
        $('personal-drive-selected').textContent = option.dataset.folder ? '현재 보관 폴더: ' + option.dataset.folder : '보관 폴더를 선택해 주세요.';
        status.textContent = '';
        refreshControls();
    }
    async function openFolder(id, back = false) {
        if (!configured || connectionBusy || select.selectedOptions[0]?.dataset.status !== 'active') return;
        const generation = ++browsing, connection = select.value;
        const previous = current;
        // Clear the selectable folder before I/O: failed or stale responses cannot leave an old destination active.
        clearFolder();
        status.textContent = '폴더를 확인하고 있습니다…';
        try {
            const data = await request('/personal-drive/connections/' + connection + '/folders' + (id ? '?folder=' + encodeURIComponent(id) : ''));
            if (generation !== browsing || select.value !== connection) return;
            if (back) trail.pop(); else if (previous) trail.push(previous.id);
            current = data.folder;
            $('personal-drive-current').textContent = current.name || '내 OneDrive';
            folderList.replaceChildren();
            for (const folder of data.items || []) {
                const button = document.createElement('button'); button.type = 'button';
                button.textContent = '폴더 · ' + folder.name;
                button.addEventListener('click', () => openFolder(folder.id)); folderList.append(button);
            }
            $('personal-drive-save-folder').hidden = Object.hasOwn(current, 'root');
            $('personal-drive-back').hidden = trail.length === 0;
            status.textContent = (data.items || []).length ? '' : '하위 폴더가 없습니다.';
            refreshControls();
        } catch (error) { if (generation === browsing) status.textContent = error.message; }
    }
    select.addEventListener('change', connectionChanged);
    $('personal-drive-root').addEventListener('click', () => { current = null; trail = []; return openFolder(); });
    $('personal-drive-back').addEventListener('click', () => openFolder(trail[trail.length - 1], true));
    $('personal-drive-save-folder').addEventListener('click', async () => {
        if (!current || Object.hasOwn(current, 'root') || connectionBusy || !configured
            || select.selectedOptions[0]?.dataset.status !== 'active') return;
        const connection = select.value, folder = current, generation = browsing;
        connectionBusy = true; refreshControls();
        try {
            await request('/personal-drive/connections/' + connection + '/folder', {method: 'POST', body: JSON.stringify({folder_id: folder.id})});
            const option = connectionOption(connection);
            option.dataset.folder = folder.name;
            option.dataset.hasFolder = '1';
            if (select.value !== connection || browsing !== generation) return;
            $('personal-drive-selected').textContent = '현재 보관 폴더: ' + folder.name;
            status.textContent = '보관 폴더를 저장했습니다. 아래에서 원본을 선택해 주세요.';
        } catch (error) { if (select.value === connection && browsing === generation) status.textContent = error.message; }
        finally { connectionBusy = false; refreshControls(); }
    });
    $('personal-drive-disconnect').addEventListener('click', async () => {
        if (connectionBusy || select.selectedOptions[0]?.dataset.status !== 'active') return;
        if (!window.confirm('이 개인 OneDrive 연결을 해제할까요? 보관된 원본 파일은 남습니다.')) return;
        const connection = select.value;
        connectionBusy = true; refreshControls();
        try {
            await request('/personal-drive/connections/' + connection, {method: 'DELETE'});
            connectionOption(connection).dataset.status = 'disconnected';
            connectionChanged(); location.reload();
        }
        catch (error) { status.textContent = error.message; }
        finally { connectionBusy = false; refreshControls(); }
    });
    function renderArchive(card, archive) {
        card.dataset.archiveStatus = archive.status || '';
        card.dataset.archiveConnection = archive.connection_id || '';
        card.querySelector('.archive-status').textContent = ({queued: '보관 대기 중', saving: '원본 보관·검증 중', verified: '원본 일치 확인 완료', failed: '보관 확인 필요'}[archive.status] || '아직 개인 보관하지 않은 원본')
            + (archive.folder_name ? ' · ' + archive.folder_name : '') + (archive.error ? ' · ' + archive.error : '');
        const button = card.querySelector('.archive-button');
        button.disabled = !canArchive(card);
        button.textContent = archive.status === 'failed' ? '처음 지정한 위치로 재시도' : '원본 보관';
        const link = card.querySelector('.archive-link'); link.replaceChildren();
        if (archive.status === 'verified' && archive.web_url) {
            try {
                const url = new URL(archive.web_url);
                if (url.protocol === 'https:' && ['onedrive.live.com', '1drv.ms'].includes(url.hostname)) {
                    const a = document.createElement('a'); a.href = url.href; a.target = '_blank'; a.rel = 'noopener noreferrer';
                    a.textContent = 'OneDrive 저장본 열기'; link.append(a);
                }
            } catch (_) { /* No link for an invalid provider URL. */ }
        }
    }
    for (const card of cards) {
        card.querySelector('.archive-button').addEventListener('click', async () => {
            if (!canArchive(card)) return;
            const connection = card.dataset.archiveConnection || select.value;
            card.dataset.submitting = '1'; refreshControls();
            try {
                const data = await request('/personal-drive/documents/' + card.dataset.document + '/archive', {method: 'POST', body: JSON.stringify({connection_id: Number(connection)})});
                renderArchive(card, data.archive);
            } catch (error) { card.querySelector('.archive-status').textContent = error.message; }
            finally { delete card.dataset.submitting; refreshControls(); }
        });
    }
    // Bounded status reads only. No AI operation or repeated archive request is issued by polling.
    let remaining = 120, polling = false;
    const timer = setInterval(async () => {
        if (--remaining <= 0) { clearInterval(timer); return; }
        if (document.hidden || polling) return;
        polling = true;
        try {
            for (const card of cards.filter(card => ['queued', 'saving'].includes(card.dataset.archiveStatus))) {
                try { renderArchive(card, (await request('/personal-drive/documents/' + card.dataset.document + '/archive')).archive); }
                catch (_) { /* Keep the last known state; a reload can resume status inspection. */ }
            }
        } finally { polling = false; }
    }, 5000);
    connectionChanged();
    for (const card of cards.filter(card => card.dataset.archiveStatus === 'verified')) {
        request('/personal-drive/documents/' + card.dataset.document + '/archive').then(data => renderArchive(card, data.archive)).catch(() => {});
    }
})();
