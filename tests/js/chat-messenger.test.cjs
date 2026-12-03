const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const settle = () => new Promise(resolve => setImmediate(resolve));

function node(extra = {}) {
    return { hidden: false, value: '', style: {}, disabled: false, readOnly: false, maxLength: 4000, events: {},
        addEventListener(name, action, capture) { this.events[name] = action; this.capture = capture; },
        setAttribute(name, value) { this[name] = value; }, dispatchEvent() {}, focus() { this.focused = true; },
        ...extra };
}

function dictation({ supported = true } = {}) {
    const text = node({ value: '기존 내용' });
    const mic = node({ dataset: { chatMic: 'body' } });
    const form = node(), ai = node(), status = node();
    const nodes = { body: text, 'composer-form': form, 'btn-ai': ai };
    const instances = [], listeners = {}, windowEvents = {};
    function Recognition() { this.start = () => {}; this.stop = () => { this.stopped = true; }; instances.push(this); }
    const document = { hidden: false, documentElement: { lang: 'ko' }, getElementById: id => nodes[id] || null,
        querySelector: selector => selector === '[data-mic-status]' ? status : null,
        querySelectorAll: selector => selector === '[data-chat-mic]' ? [mic] : selector === '[data-mic-status]' ? [status] : [],
        addEventListener: (name, action) => { listeners[name] = action; } };
    const window = { SpeechRecognition: supported ? Recognition : undefined, addEventListener: (name, action) => { windowEvents[name] = action; } };
    vm.runInNewContext(fs.readFileSync('public/js/chat-messenger.js', 'utf8'), { window, document, location: {}, Event: function Event() {} });
    return { mic, text, form, ai, status, instances, document, listeners, windowEvents };
}

function submitEvent() {
    return { prevented: false, stopped: false, preventDefault() { this.prevented = true; }, stopImmediatePropagation() { this.stopped = true; } };
}

test('microphone produces a reviewable draft and cannot submit while recognition is still running', () => {
    const run = dictation(); run.mic.events.click();
    assert.equal(run.text.readOnly, true);
    const rec = run.instances[0];
    assert.equal(rec.lang, 'ko-KR');
    const result = [{ transcript: ' 추가 작업' }]; result.isFinal = true;
    rec.onresult({ resultIndex: 0, results: [result] });
    assert.equal(run.text.value, '기존 내용  추가 작업');
    const event = submitEvent(); run.form.events.submit(event);
    assert.equal(event.prevented, true); assert.equal(event.stopped, true); assert.equal(rec.stopped, true);
    rec.onend();
    assert.equal(run.text.readOnly, false); assert.equal(run.mic['aria-pressed'], 'false');
    const ready = submitEvent(); run.form.events.submit(ready); assert.equal(ready.prevented, false);
    rec.onresult({ resultIndex: 0, results: [result] });
    assert.equal(run.text.value, '기존 내용  추가 작업', 'late callbacks must not edit a submitted draft');
});

test('AI shortcut cannot overwrite an active voice draft; hiding the page stops microphone without focusing keyboard', () => {
    const run = dictation(); run.mic.events.click();
    const event = submitEvent(); run.ai.events.click(event); assert.equal(event.stopped, true);
    run.document.hidden = true; run.listeners.visibilitychange();
    assert.equal(run.instances[0].stopped, true); run.instances[0].onend();
    assert.equal(run.text.focused, undefined);
});

test('unsupported dictation keeps keyboard usable and permission denial preserves original draft', () => {
    const missing = dictation({ supported: false }); missing.mic.events.click();
    assert.match(missing.status.textContent, /키보드/); assert.equal(missing.text.focused, true);
    const denied = dictation(); denied.mic.events.click(); denied.instances[0].onerror({ error: 'not-allowed' }); denied.instances[0].onend();
    assert.equal(denied.text.value, '기존 내용'); assert.match(denied.status.textContent, /마이크 권한/); assert.equal(denied.text.readOnly, false);
});

const show = fs.readFileSync('resources/views/communication/show.blade.php', 'utf8');
const dateSource = show.slice(show.indexOf('    function dayLabel(iso) {'), show.indexOf('    function filesHtml(files) {'));

test('date dividers use complete locale-aware formatting instead of translating month suffix as Monday', () => {
    const label = language => {
        const context = { document: { documentElement: { lang: language } }, Intl, Date };
        vm.createContext(context); vm.runInContext(dateSource, context);
        return context.dayLabel;
    };
    assert.equal(label('ko')('2026-12-02'), '12월 2일 수요일');
    assert.equal(label('en')('2026-12-02'), 'Wednesday, December 2');
    assert.match(label('es')('2026-12-02'), /miércoles.*2.*diciembre/);
    assert.equal(label('en')('2026-03-08'), 'Sunday, March 8', 'date-only grouping must not shift backwards across a US timezone boundary');
    assert.equal(label('en')('2026-02-30'), '');
    assert.equal(label('en')(null), '');
});

const composerSource = show.slice(show.indexOf("    var form = document.getElementById('composer-form');"), show.indexOf('    // ── 스레드 창의 답글 칸'));
function uploads(context, sent) {
    context.document.addEventListener = () => {};
    context.window = {};
    context.XMLHttpRequest = class {
        constructor() { this.upload = {}; }
        open() {} setRequestHeader() {}
        send(payload) {
            sent(payload, async response => {
                this.status = response.status || 200;
                try { this.responseText = JSON.stringify(await response.json()); } catch (_) { this.responseText = '<html>Login</html>'; }
                this.onload();
            });
        }
    };
    vm.runInNewContext(fs.readFileSync('public/js/chat-uploads.js', 'utf8'), context);
    context.ChatUploads = context.window.ChatUploads;
    return context;
}
function composer() {
    const body = node({ value: '중요한 자재 요청' }), files = node({ files: [{ name: 'drawing.pdf', size: 123, lastModified: 123 }] });
    const form = node({ action: '/attendance-app/messages/7', querySelector: () => null });
    const send = node(), status = node(), picked = node();
    const items = { 'composer-form': form, body, files, 'btn-send': send, 'send-status': status, picked };
    const requests = []; let resolver; let uuid = 0; let polls = 0;
    const context = {
        document: { getElementById: id => items[id] || null }, navigator: { onLine: true },
        wireComposer() {}, sessionStorage: { getItem: () => null, setItem() {}, removeItem() {} },
        crypto: { randomUUID: () => 'client-message-' + ++uuid },
        FormData: function () { this.values = {}; this.set = (key, value) => { this.values[key] = value; }; this.getAll = () => []; this.delete = () => {}; },
        token: 'csrf', poll() { polls++; }, t: text => text, window: {}, Promise,
    };
    vm.runInNewContext(composerSource, uploads(context, (payload, resolve) => { requests.push(payload); resolver = resolve; }));
    return { body, files, form, send, status, requests, resolve: value => resolver(value), polls: () => polls };
}

test('failed send keeps draft and attachment; retry uses same id and double-click does not duplicate', async () => {
    const run = composer(); run.form.events.submit(submitEvent()); run.form.events.submit(submitEvent());
    await settle();
    assert.equal(run.requests.length, 1);
    run.resolve({ ok: false, status: 503, json: async () => ({ message: '서버 응답 지연' }) }); await settle();
    assert.equal(run.body.value, '중요한 자재 요청'); assert.equal(run.files.files.length, 1); assert.equal(run.send.disabled, false);
    run.form.events.submit(submitEvent());
    await settle();
    assert.equal(run.requests[1].values.client_message_id, run.requests[0].values.client_message_id);
    run.resolve({ ok: true, status: 200, json: async () => ({ success: true, id: 1 }) }); await settle();
    assert.equal(run.body.value, ''); assert.equal(run.polls(), 1);
});

test('a login HTML response or unsuccessful JSON must never clear a draft', async () => {
    for (const result of [{ ok: true, status: 200, json: async () => { throw Error('HTML login'); } }, { ok: true, status: 200, json: async () => ({ success: false }) }]) {
        const run = composer(); run.form.events.submit(submitEvent()); await settle(); run.resolve(result); await settle();
        assert.equal(run.body.value, '중요한 자재 요청'); assert.equal(run.status.hidden, false);
    }
});

test('thread reply keeps its draft until the server confirms a saved message id', async () => {
    const source = show.slice(show.indexOf("    var threadForm = document.getElementById('thread-form');"), show.indexOf('    // ── 방 정보'));
    const form = node({ action: '/messages/7' }), input = node({ value: '검토할 답글' }), files = node({ files: [] });
    const items = { 'thread-form': form, 'thread-input': input, 'thread-files': files, 'thread-send': node(), 'thread-broadcast': node({ checked: false }), 'thread-close': node(), 'thread-picked': node(), 'thread-send-status': node() };
    let resolve; let loads = 0;
    const context = {
        document: { getElementById: id => items[id] || null }, wireComposer() {}, openThreadId: 5, token: 'csrf',
        crypto: { randomUUID: () => 'reply-client-id' }, FormData: function () { this.set = () => {}; this.getAll = () => []; this.delete = () => {}; },
        loadThread() { loads++; }, poll() {}, closeSheets() {}, alert() {}, t: text => text,
    };
    vm.runInNewContext(source, uploads(context, (payload, done) => { resolve = done; }));
    form.events.submit(submitEvent()); await settle(); resolve({ ok: true, json: async () => ({ success: false }) }); await settle();
    assert.equal(input.value, '검토할 답글'); assert.equal(items['thread-send'].disabled, false); assert.equal(loads, 0);
    form.events.submit(submitEvent()); await settle(); resolve({ ok: true, json: async () => ({ success: true, id: 3 }) }); await settle();
    assert.equal(input.value, ''); assert.equal(loads, 1);
});

const pollSource = show.slice(show.indexOf('    function poll() {'), show.indexOf('    // ── 입력창'));
const unreadSource = show.slice(show.indexOf('    function paintUnread(count) {'), show.indexOf('    function poll() {'));
test('the selected-room badge follows the delivered stream while retaining unread pages', () => {
    let badge = { textContent: 50, remove() { badge = null; } };
    const selected = { querySelector: () => badge, appendChild: item => { badge = item; } };
    const context = { document: { querySelector: () => selected, createElement: () => ({ remove() { badge = null; } }) } };
    vm.createContext(context); vm.runInContext(unreadSource, context);
    context.paintUnread(30); assert.equal(badge.textContent, 30);
    context.paintUnread(undefined); assert.equal(badge.textContent, 30);
    context.paintUnread(0); assert.equal(badge, null);
    context.paintUnread(120); assert.equal(badge.textContent, 99);
    context.paintUnread(0); assert.equal(badge, null);
});
const scheduleSource = show.match(/    function schedule\(ms\) \{[^\n]+\}/)[0];
test('successful polls round-trip opaque continuation cursors and update the unread badge', async () => {
    let badge = { remove() { badge = null; } };
    const selected = { querySelector: () => badge, appendChild: value => { badge = value; } };
    const requests = [];
    const pages = [
        { messages: [{ id: 2, mine: false }], lastId: 2, cursor: 'v1:opaque+/==', unreadCount: 30 },
        { messages: [{ id: 3, mine: false }], lastId: 3, cursor: '2026-12-02T12:00:00+00:00', unreadCount: 0 },
    ];
    const context = {
        document: { hidden: false, body: { scrollHeight: 100 }, getElementById: () => null,
            addEventListener() {}, querySelector: () => selected, createElement: () => ({ remove() { badge = null; } }) },
        window: { innerHeight: 100, scrollY: 0, scrollTo() {}, addEventListener() {} },
        streamStopped: false, polling: false, timer: null, lastId: 1, focusId: 0, streamUrl: '/stream', cursor: '',
        openThreadId: null, byId: {}, order: [1], clearTimeout() {}, setTimeout() {}, folded: () => false,
        render() {}, paintMembers() {}, loadPins() {},
        fetch: async url => { requests.push(url); return { ok: true, status: 200, json: async () => pages.shift() }; },
    };
    vm.createContext(context); vm.runInContext(unreadSource + scheduleSource + '\n' + pollSource, context);
    context.poll(); await settle();
    assert.equal(context.lastId, 2); assert.equal(badge.textContent, 30);
    context.poll(); await settle();
    assert.equal(new URL(requests[1], 'http://localhost').searchParams.get('changed'), 'v1:opaque+/==');
    assert.equal(context.lastId, 3); assert.equal(badge, null);
});
function poller({ hidden = false, status = 503 } = {}) {
    const events = {}, timers = []; let requests = 0;
    const banner = node();
    const document = { hidden, getElementById: id => id === 'stream-status' ? banner : null, addEventListener: (name, action) => { events[name] = action; } };
    const context = { document, window: { addEventListener() {} }, streamStopped: false, polling: false, timer: null, lastId: 0, focusId: 0, streamUrl: '/stream', cursor: '',
        clearTimeout() {}, setTimeout: (fn, delay) => timers.push({ fn, delay }),
        fetch: async () => { requests++; return { ok: false, status }; },
    };
    vm.createContext(context); vm.runInContext(scheduleSource + '\n' + pollSource, context);
    return { context, events, timers, banner, requests: () => requests };
}

test('hidden chat performs no polling; expiry stops retry and network errors back off', async () => {
    const hidden = poller({ hidden: true }); hidden.context.poll(); await settle(); assert.equal(hidden.requests(), 0); assert.equal(hidden.timers.length, 0);
    const expired = poller({ status: 403 }); expired.context.poll(); await settle(); assert.equal(expired.context.streamStopped, true); assert.equal(expired.timers.length, 0);
    const outage = poller(); outage.context.poll(); outage.context.poll(); await settle();
    assert.equal(outage.requests(), 1); assert.equal(outage.timers[0].delay, 30000);
});
