/* One foreground notification channel for the field app and messenger. */
(function () {
    'use strict';
    const configNode = document.getElementById('chat-foreground-config');
    if (!configNode || window.top !== window.self || window.ChatForeground) return;
    const config = JSON.parse(configNode.textContent);
    window.ChatForeground = true;
    const key = 'chat-foreground:' + config.user;
    function read(storage, name, fallback) { try { return JSON.parse(storage.getItem(name)) ?? fallback; } catch (_) { return fallback; } }
    function write(storage, name, value) { try { storage.setItem(name, JSON.stringify(value)); } catch (_) {} }
    let on = true;
    try { on = localStorage.getItem('chat-sound') !== 'off'; } catch (_) {}
    let context, buffer, notice, dismissTimer, timer, busy = false, stopped = false;
    // Decode the exact preview approved by the owner. No speech synthesis or substitute tone.
    const soundBytes = fetch(config.sound).then(r => r.ok ? r.arrayBuffer() : null).catch(() => null);
    async function unlock() {
        try {
            context ||= new (window.AudioContext || window.webkitAudioContext)();
            if (context.state === 'suspended') await context.resume();
            if (!buffer) { const bytes = await soundBytes; if (bytes) buffer = await context.decodeAudioData(bytes.slice(0)); }
        } catch (_) {}
    }
    ['pointerdown', 'keydown'].forEach(event => document.addEventListener(event, unlock, {passive: true}));
    function paintSound() {
        document.querySelectorAll('#btn-sound,[data-notice-sound]').forEach(button => {
            button.textContent = on ? '🔔' : '🔕';
            button.title = on ? config.soundOn : config.soundOff;
            button.setAttribute('aria-label', button.title);
            button.setAttribute('aria-pressed', String(on));
        });
    }
    function ring() {
        if (!on || !buffer || context?.state !== 'running' || document.hidden) return;
        const source = context.createBufferSource(); source.buffer = buffer;
        source.connect(context.destination); source.start();
    }
    window.ChatChime = {ring};
    async function toggleSound() {
        on = !on;
        try { localStorage.setItem('chat-sound', on ? 'on' : 'off'); } catch (_) {}
        paintSound();
        if (on) { await unlock(); ring(); }
    }
    document.getElementById('btn-sound')?.addEventListener('click', toggleSound);
    window.addEventListener('storage', event => {
        if (event.key === 'chat-sound') { on = event.newValue !== 'off'; paintSound(); }
    });
    paintSound();
    function show(item) {
        notice?.remove(); clearTimeout(dismissTimer);
        notice = document.createElement('div'); notice.className = 'chat-foreground-notice';
        notice.setAttribute('role', 'status'); notice.setAttribute('aria-live', 'polite');
        const link = document.createElement('a'); link.href = item.url;
        const title = document.createElement('strong'); title.textContent = item.title;
        const body = document.createElement('span'); body.textContent = item.body;
        link.append(title, body);
        const sound = document.createElement('button'); sound.type = 'button'; sound.dataset.noticeSound = '';
        sound.addEventListener('click', toggleSound);
        const close = document.createElement('button'); close.type = 'button'; close.textContent = '×';
        close.setAttribute('aria-label', config.close); close.addEventListener('click', () => notice?.remove());
        notice.append(link, sound, close); document.body.append(notice); paintSound();
        dismissTimer = setTimeout(() => { if (!notice?.contains(document.activeElement)) notice?.remove(); }, 10000);
    }
    async function deliver(items) {
        const claim = () => {
            if (document.hidden) return;
            const seen = read(localStorage, key + ':seen', []);
            const fresh = items.filter(item => !seen.includes(item.id));
            if (!fresh.length) return;
            write(localStorage, key + ':seen', seen.concat(fresh.map(item => item.id)).slice(-200));
            // Prefer an invitation when a burst includes both message and invitation events.
            show(fresh.find(item => item.type === 'invite') || fresh[fresh.length - 1]); ring();
        };
        if (navigator.locks) await navigator.locks.request(key, claim); else claim();
    }
    let cursor = read(sessionStorage, key + ':cursor', null);
    if (!cursor || Date.now() - cursor.at > 1800000) cursor = null;
    async function poll() {
        clearTimeout(timer);
        if (busy || stopped || document.hidden) return;
        busy = true;
        try {
            const url = new URL(config.url, location.origin);
            if (cursor) { url.searchParams.set('message', cursor.message); url.searchParams.set('invite', cursor.invite); }
            const response = await fetch(url, {credentials: 'same-origin', headers: {Accept: 'application/json'}, cache: 'no-store'});
            if ([401, 403, 419].includes(response.status)) { stopped = true; return; }
            if (!response.ok) return;
            const data = await response.json();
            if (document.hidden) return; // Preserve the cursor until the app becomes visible again.
            if (cursor) await deliver(data.items || []);
            cursor = {message: data.messageCursor, invite: data.inviteCursor, at: Date.now()};
            write(sessionStorage, key + ':cursor', cursor);
        } catch (_) { /* Keep the cursor: network recovery must not lose or duplicate events. */ }
        finally { busy = false; if (!stopped && !document.hidden) timer = setTimeout(poll, 5000); }
    }
    document.addEventListener('visibilitychange', () => { if (document.hidden) clearTimeout(timer); else poll(); });
    window.addEventListener('online', poll);
    poll();
})();
