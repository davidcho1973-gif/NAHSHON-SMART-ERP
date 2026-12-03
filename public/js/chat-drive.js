(function () {
  'use strict';
  const t = text => (window.ChatFileTranslations || {})[text] || text;
  const account = document.getElementById('drive-connection'); if (!account) return;
  const status = document.getElementById('drive-status'), list = document.getElementById('drive-folders');
  const save = document.getElementById('drive-save'), back = document.getElementById('drive-back');
  const root = document.getElementById('drive-root');
  let current = null, history = [], busy = false;
  function setBusy(value) {
    busy = value;
    [account, save, back, root].forEach(control => { control.disabled = value; });
  }
  async function load(target, nextHistory) {
    if (busy) return; setBusy(true); status.textContent = t('폴더를 불러오는 중…');
    try {
      const params = new URLSearchParams({connection_id: account.value});
      if (target) { params.set('drive', target.drive_id); params.set('folder', target.id); }
      const response = await fetch('/attendance-app/messages/drive/folders?' + params, {headers: {Accept: 'application/json'}});
      const data = await response.json(); if (!response.ok) throw new Error(data.message || t('폴더를 읽지 못했습니다.'));
      current = data.current; history = nextHistory; list.replaceChildren();
      document.getElementById('drive-current').textContent = current.name;
      data.folders.forEach(folder => {
        const button = document.createElement('button'); button.type = 'button'; button.textContent = '📁 ' + folder.name;
        button.addEventListener('click', () => load(folder, [...history, current])); list.append(button);
      });
      save.hidden = history.length === 0; back.hidden = history.length === 0;
      status.textContent = data.folders.length ? '' : t('하위 폴더가 없습니다.');
    } catch (error) { status.textContent = error.message; }
    finally { setBusy(false); }
  }
  root.addEventListener('click', () => load(null, []));
  account.addEventListener('change', () => { current = null; history = []; list.replaceChildren(); save.hidden = true; back.hidden = true; document.getElementById('drive-current').textContent = ''; status.textContent = ''; });
  back.addEventListener('click', () => load(history[history.length - 1], history.slice(0, -1)));
  save.addEventListener('click', async () => {
    if (!current || busy) return; setBusy(true); status.textContent = t('자동 보관 폴더 구성 중…');
    try {
      const response = await fetch('/attendance-app/messages/drive', {method: 'POST', headers: {'Content-Type':'application/json', Accept:'application/json', 'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},
        body: JSON.stringify({connection_id: account.value, drive_id: current.drive_id, folder_id: current.id})});
      const data = await response.json(); if (!response.ok || !data.success) throw new Error(data.message || t('설정하지 못했습니다.'));
      status.textContent = data.folder + ' · ' + t('새 첨부파일이 자동 보관됩니다.');
    } catch (error) { status.textContent = error.message; }
    finally { setBusy(false); }
  });
})();
