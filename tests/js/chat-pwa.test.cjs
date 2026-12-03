const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function worker(windows = []) {
    const handlers = {}, opened = [], notifications = [], deleted = [];
    const self = {
        location: { origin: 'https://erp.example' },
        addEventListener: (event, action) => { handlers[event] = action; },
        clients: { matchAll: async () => windows, openWindow: async url => { opened.push(url); }, claim: async () => {} },
        registration: { showNotification: async (title, options) => notifications.push({ title, options }) },
    };
    vm.runInNewContext(fs.readFileSync('public/sw.js', 'utf8'), {
        self, URL, Promise,
        caches: { keys: async () => ['dasol-shell-v1', 'dasol-shell-v2-chat', 'unrelated-cache'], delete: async key => deleted.push(key) },
    });
    async function click(url) {
        let pending;
        handlers.notificationclick({ notification: { data: { url }, close() {} }, waitUntil: promise => { pending = promise; } });
        await pending;
    }
    return { handlers, click, opened, notifications, deleted };
}

test('notification navigates the existing chat to exact room instead of matching room number prefix', async () => {
    let focused = 0, destination;
    const tab = { url: 'https://erp.example/attendance-app/messages/123', focus: async () => { focused++; }, navigate: async url => { destination = url; return tab; } };
    const run = worker([tab]);
    await run.click('/attendance-app/messages/12');
    assert.equal(destination, 'https://erp.example/attendance-app/messages/12');
    assert.equal(focused, 1);
    assert.equal(run.opened.length, 0);
});

test('notification does not replace an ERP form or open a foreign origin', async () => {
    const run = worker([{ url: 'https://erp.example/?view=finance', focus() { throw Error('unrelated form'); }, navigate() { throw Error('unrelated form'); } }]);
    await run.click('https://attacker.example/phishing');
    assert.deepEqual(run.opened, ['https://erp.example/attendance-app/messages']);
});

test('service worker only removes its own old caches and tolerates null push payload', async () => {
    const run = worker();
    let pending;
    run.handlers.activate({ waitUntil: promise => { pending = promise; } }); await pending;
    assert.deepEqual(run.deleted, ['dasol-shell-v1']);
    run.handlers.push({ data: { json: () => null }, waitUntil: promise => { pending = promise; } }); await pending;
    assert.equal(run.notifications.length, 1);
    assert.equal(run.notifications[0].options.body, '');
});

function installer({ ios = false, standalone = false } = {}) {
    const nodes = new Map(), handlers = {};
    function element(id) {
        if (!nodes.has(id)) nodes.set(id, { hidden: true, open: false,
            showModal() { this.open = true; }, close() { this.open = false; },
            addEventListener(name, handler) { this[name] = handler; } });
        return nodes.get(id);
    }
    const navigator = { userAgent: ios ? 'iPhone' : 'Chrome', standalone };
    const window = { matchMedia: () => ({ matches: standalone }), addEventListener: (name, handler) => { handlers[name] = handler; } };
    vm.runInNewContext(fs.readFileSync('public/js/chat-install.js', 'utf8'), {
        document: { getElementById: element }, navigator, window, Promise,
    });
    return { nodes, handlers, app: window.ChatInstall, element };
}

test('chat installation provides iPhone and manual fallback without mistaking dismissal for installation', async () => {
    const ios = installer({ ios: true }); ios.app.show();
    assert.equal(ios.element('chat-install-ios').hidden, false);
    const run = installer(); run.app.show();
    assert.equal(run.element('chat-install-manual').hidden, false);
    run.handlers.beforeinstallprompt({ preventDefault() {}, prompt: async () => {}, userChoice: Promise.resolve({ outcome: 'dismissed' }) });
    assert.equal(run.element('chat-install-native').hidden, false);
    run.element('chat-install-native').click();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(run.element('chat-install-dialog').open, true);
    assert.equal(run.element('chat-install-manual').hidden, false);
    assert.equal(run.app.installed(), false);

    const translated = installer({ standalone: true });
    translated.element('chat-install-dialog').dataset = { installedText: 'Está usando la app.', readyText: 'Instalar app' };
    translated.app.show();
    assert.equal(translated.element('chat-install-summary').textContent, 'Está usando la app.');
});
