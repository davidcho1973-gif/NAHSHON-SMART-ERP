(function (root) {
  'use strict';
  const t = text => (window.ChatFileTranslations || {})[text] || text;
  const states = new WeakMap();
  const prepared = new WeakMap();
  let preparing = Promise.resolve();
  function photo(file, mode = 'auto') {
    if (mode === 'original') return Promise.resolve(file);
    if (!prepared.has(file)) prepared.set(file, new Map());
    const versions = prepared.get(file);
    if (!versions.has(mode)) {
      const result = preparing.then(() => root.ReceiptPhoto.prepare(file, {mode})).catch(() => file);
      versions.set(mode, result); preparing = result;
    }
    return versions.get(mode);
  }
  function bytes(size) { return size >= 1048576 ? (size / 1048576).toFixed(1) + ' MB' : Math.ceil(size / 1024) + ' KB'; }
  function bind(form, input, picked, textInput) {
    const state = { quality: 'auto', locked: false, urls: [], files: [], renderVersion: 0 };
    states.set(form, state);
    function render() {
      const version = ++state.renderVersion;
      state.urls.forEach(url => URL.revokeObjectURL(url)); state.urls = [];
      picked.replaceChildren();
      const files = Array.from(input.files);
      state.files = files;
      picked.style.display = files.length ? 'block' : 'none';
      const list = document.createElement('div'); list.className = 'chat-upload-list';
      files.forEach((file, index) => {
        const mode = state.quality === 'original' ? 'original' : receiptMode?.value === '1' ? 'document' : state.quality;
        const ready = photo(file, mode); // Cache separately by quality; never reuse a smaller version for high quality.
        const card = document.createElement('div'); card.className = 'chat-upload-preview';
        if (/^image\/(jpeg|png|webp|gif)$/.test(file.type)) {
          const img = document.createElement('img'); const url = URL.createObjectURL(file);
          state.urls.push(url); img.src = url; img.alt = ''; card.append(img);
        }
        const description = document.createElement('div'); description.className = 'chat-upload-description';
        const name = document.createElement('span'); name.textContent = file.name; name.title = file.name; description.append(name);
        if (/^image\//.test(file.type)) {
          const quality = document.createElement('small'); quality.textContent = t('사진 준비 중…'); description.append(quality);
          ready.then(result => {
            if (version !== state.renderVersion) return;
            const info = root.ReceiptPhoto.getInfo?.(result);
            quality.textContent = t(mode === 'original' || result === file ? '원본 유지' : info?.mode === 'document' ? '고화질 · 글씨 보호' : '일반 사진');
            quality.title = info?.width && info?.height ? info.width + ' × ' + info.height + ' · ' + bytes(result.size) : bytes(result.size);
          });
        }
        card.append(description);
        const remove = document.createElement('button'); remove.type = 'button'; remove.textContent = '×';
        remove.setAttribute('aria-label', file.name + ' ' + t('삭제')); remove.disabled = state.locked;
        remove.addEventListener('click', () => { if (!state.locked) setFiles(files.filter((_, i) => i !== index)); });
        card.append(remove); list.append(card);
      });
      picked.append(list);
      if (!files.length && receiptMode) receiptMode.value = '0';
      if (files.length && receiptMode?.value === '1') {
        const label = document.createElement('div'); label.className = 'chat-upload-quality';
        label.textContent = t('영수증 접수 · AI 분석 → ERP 초안 → 담당자 확인');
        const cancel = document.createElement('button'); cancel.type = 'button'; cancel.textContent = t('일반 첨부로 변경'); cancel.disabled = state.locked;
        cancel.addEventListener('click', () => { if (!state.locked) { receiptMode.value = '0'; render(); } });
        label.append(cancel); picked.append(label);
      }
      if (files.length && picked.dataset.archiveFolder) {
        const destination = document.createElement('div'); destination.className = 'chat-upload-quality';
        destination.textContent = '☁ ' + picked.dataset.archiveFolder + ' · ' + t('공용 보관'); picked.append(destination);
      }
      if (files.some(file => /^image\//.test(file.type))) {
        const label = document.createElement('label'); label.className = 'chat-upload-quality';
        const select = document.createElement('select'); select.disabled = state.locked; select.setAttribute('data-photo-quality', '');
        [['auto', '자동 · 일반 사진 / 글씨 사진'], ['document', '고화질 · 영수증 / 라벨'], ['original', '원본으로 보내기']].forEach(([value, text]) => {
          const option = document.createElement('option'); option.value = value; option.textContent = t(text); select.append(option);
        });
        select.value = state.quality;
        select.addEventListener('change', () => { if (!state.locked) { state.quality = select.value; render(); } });
        label.append(document.createTextNode(t('사진 화질')), select); picked.append(label);
        const hint = document.createElement('small'); hint.className = 'chat-upload-hint';
        hint.textContent = t('글씨를 감지하면 고화질로 준비합니다. 중요한 작은 글씨는 고화질 또는 원본을 선택하세요.'); picked.append(hint);
      }
    }
    function setFiles(files) {
      const transfer = new DataTransfer(); files.forEach(file => transfer.items.add(file)); input.files = transfer.files; render();
    }
    function add(files) {
      if (state.locked) return false;
      const next = Array.from(input.files);
      Array.from(files).forEach(file => { if (!next.some(old => old.name === file.name && old.size === file.size && old.lastModified === file.lastModified)) next.push(file); });
      if (next.length > 10) { root.alert(t('파일은 한 번에 10개까지 보낼 수 있습니다.')); return false; }
      setFiles(next);
      return true;
    }
    input.addEventListener('change', () => {
      const selected = Array.from(input.files), previous = state.files;
      setFiles(previous); add(selected);
    });
    // Camera captures join the same queue as files, paste and drop: one preview,
    // compression cache and retry path, without replacing existing attachments.
    const camera = form.querySelector('[data-chat-camera-input]');
    const cameraButton = form.querySelector('[data-chat-camera]');
    if (camera && cameraButton) {
      cameraButton.addEventListener('click', () => { if (!state.locked) camera.click(); });
      camera.addEventListener('change', () => { add(camera.files); camera.value = ''; });
    }
    const receiptMode = form.querySelector('[data-receipt-mode]');
    if (receiptMode) {
      ['camera', 'files'].forEach(kind => {
        const picker = form.querySelector('[data-receipt-' + kind + '-input]');
        form.querySelector('[data-receipt-' + kind + ']').addEventListener('click', () => { if (!state.locked) picker.click(); });
        picker.addEventListener('change', () => {
          const previous = receiptMode.value;
          if (picker.files.length) receiptMode.value = '1';
          if (picker.files.length && add(picker.files)) {
            const menu = form.querySelector('[data-compose-menu]') || form.querySelector('[data-receipt-menu]');
            if (menu) menu.open = false;
            render();
          } else receiptMode.value = previous;
          picker.value = '';
        });
      });
    }
    textInput.addEventListener('paste', event => {
      const files = Array.from(event.clipboardData?.files || []);
      if (files.length) { event.preventDefault(); add(files); }
    });
    form.addEventListener('dragover', event => { if (Array.from(event.dataTransfer?.types || []).includes('Files')) event.preventDefault(); });
    form.addEventListener('drop', event => {
      if (event.dataTransfer?.files.length) { event.preventDefault(); add(event.dataTransfer.files); }
    });
    state.clear = () => { input.value = ''; if (receiptMode) receiptMode.value = '0'; render(); };
    state.lock = locked => { state.locked = locked; picked.querySelectorAll('button,input,select').forEach(el => { el.disabled = locked; }); };
    return state;
  }
  async function preparePayload(payload, quality = 'auto') {
    const requested = quality === true ? 'original' : ['auto', 'document', 'original'].includes(quality) ? quality : 'auto';
    const mode = requested === 'original' ? 'original' : payload.get?.('receipt_intake') === '1' ? 'document' : requested;
    const files = payload.getAll('files[]').filter(file => file && file.name);
    payload.delete('files[]');
    let before = 0, after = 0;
    // Sequential decoding bounds mobile memory, with already prepared selections reused.
    for (const file of files) {
      const ready = await photo(file, mode);
      payload.append('files[]', ready, ready.name); before += file.size; after += ready.size;
    }
    return { before, after };
  }
  async function send(form, payload, token, status) {
    const state = states.get(form);
    state?.lock(true);
    const show = text => { if (status) { status.textContent = text; status.hidden = false; } };
    try {
      show(t('사진 준비 중…'));
      const sizes = await preparePayload(payload, state?.quality);
      const saving = sizes.before > sizes.after ? ' · ' + bytes(sizes.before) + ' → ' + bytes(sizes.after) : '';
      return await new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest(); xhr.open('POST', form.action); xhr.withCredentials = true; xhr.timeout = 180000;
        xhr.setRequestHeader('Accept', 'application/json'); xhr.setRequestHeader('X-CSRF-TOKEN', token);
        xhr.upload.onprogress = event => {
          if (event.lengthComputable) show(t('전송') + ' ' + Math.round(event.loaded / event.total * 100) + '%' + saving);
        };
        xhr.upload.onload = () => show(t('저장 확인 중…') + saving);
        xhr.onerror = xhr.ontimeout = () => reject(new Error(t('전송을 확인하지 못했습니다. 연결 후 다시 전송해 주세요.')));
        xhr.onabort = () => reject(new Error(t('전송이 취소되었습니다.')));
        xhr.onload = () => {
          let data = {}; try { data = JSON.parse(xhr.responseText); } catch (_) {}
          if (xhr.status >= 200 && xhr.status < 300 && data.success === true && Number.isInteger(data.id) && data.id > 0) resolve(data);
          else reject(new Error(data.message || (xhr.status === 413 ? t('첨부파일의 전체 용량이 큽니다. 나누어 전송해 주세요.') : xhr.status === 419 ? t('접속이 만료되었습니다. 작성 내용을 복사한 뒤 다시 로그인해 주세요.') : t('전송을 확인하지 못했습니다. 다시 전송해 주세요.'))));
        };
        xhr.send(payload);
      });
    } finally { state?.lock(false); }
  }
  root.ChatUploads = { bind, send, preparePayload, clear: form => states.get(form)?.clear(), original: form => states.get(form)?.quality === 'original', quality: form => states.get(form)?.quality || 'auto' };
  document.addEventListener('click', async event => {
    const button = event.target.closest('[data-file-retry]');
    if (!button || button.disabled || !/^\/attendance-app\/messages\/\d+\/files\/\d+\/retry$/.test(button.dataset.fileRetry)) return;
    button.disabled = true;
    try {
      const response = await fetch(button.dataset.fileRetry, {method:'POST', headers:{Accept:'application/json', 'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content}});
      const data = await response.json(); if (!response.ok || !data.success) throw new Error(data.message || t('다시 시도하지 못했습니다.'));
      button.textContent = t('처리 대기');
    } catch (error) { root.alert(error.message); button.disabled = false; }
  });
})(window);
