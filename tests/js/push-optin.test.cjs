const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('resources/views/partials/push-optin.blade.php', 'utf8')
    .match(/<script>([\s\S]*?)<\/script>/)[1]
    .replace(/\{\{ route\('([^']+)'\) \}\}/g, '$1');

async function setup({ permission = 'granted', subscribed = true, storeStatus = 200, unsubscribeResult = true } = {}) {
    const nodes = new Map(), posts = [], alerts = [];
    let subscribeCalls = 0, permissionCalls = 0;
    const element = key => {
        if (!nodes.has(key)) nodes.set(key, { hidden: true, style: {}, textContent: '',
            setAttribute(name, value) { this[name] = value; }, getAttribute: () => 'token', querySelector: element,
            addEventListener(name, handler) { this[name] = handler; } });
        return nodes.get(key);
    };
    const sub = { endpoint: 'https://push.example/device', toJSON: () => ({ endpoint: 'https://push.example/device', keys: { auth: 'auth', p256dh: 'public' } }),
        unsubscribe: async () => { if (unsubscribeResult) subscribed = false; return unsubscribeResult; } };
    const reg = { pushManager: { getSubscription: async () => subscribed ? sub : null, subscribe: async () => { subscribeCalls++; subscribed = true; return sub; } } };
    const navigator = { userAgent: 'Chrome', serviceWorker: { register: async () => reg, ready: Promise.resolve(reg) } };
    const Notification = { permission, requestPermission: async () => { permissionCalls++; Notification.permission = 'granted'; return 'granted'; } };
    const PushManager = { supportedContentEncodings: ['aes128gcm'] };
    const window = { navigator, Notification, PushManager, matchMedia: () => ({ matches: true }), localStorage: { getItem: () => null, setItem() {} } }; window.self = window; window.top = window;
    vm.runInNewContext(source, { window, navigator, Notification, PushManager, Promise, Uint8Array,
        atob: value => Buffer.from(value, 'base64').toString('binary'), setTimeout() {}, alert: text => alerts.push(text),
        document: { getElementById: element, querySelector: element },
        fetch: async (url, options) => {
            if (url === 'push.key') return { ok: true, json: async () => ({ available: true, publicKey: 'AQID' }) };
            posts.push({ url, body: JSON.parse(options.body) });
            return { ok: storeStatus === 200, status: storeStatus, json: async () => ({ success: true }) };
        },
    });
    await new Promise(resolve => setImmediate(resolve));
    return { element, posts, alerts, counts: () => ({ subscribeCalls, permissionCalls }) };
}

test('existing device registration is rebound to current account before displaying enabled', async () => {
    const run = await setup();
    assert.equal(run.posts.length, 1); assert.equal(run.posts[0].url, 'push.subscribe');
    assert.equal(run.element('push-bell')['aria-pressed'], 'true');
    assert.deepEqual(run.counts(), { subscribeCalls: 0, permissionCalls: 0 });
});

test('server error never falsely reports notification subscription success', async () => {
    const run = await setup({ storeStatus: 419 });
    assert.equal(run.element('push-bell')['aria-pressed'], 'false');
    run.element('push-bell').click();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(run.element('push-bell')['aria-pressed'], 'false');
    assert.match(run.alerts[0], /419/);
});

test('permission alone does not recreate an intentionally disabled subscription', async () => {
    const run = await setup({ subscribed: false });
    assert.equal(run.posts.length, 0); assert.equal(run.counts().subscribeCalls, 0);
    assert.equal(run.element('push-bell')['aria-pressed'], 'false');
    run.element('push-strip-go').click();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(run.counts().subscribeCalls, 1);
    assert.equal(run.element('push-bell')['aria-pressed'], 'true');
});

test('failed browser unsubscribe retains enabled status and does not delete server registration', async () => {
    const run = await setup({ unsubscribeResult: false });
    run.element('push-bell').click();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(run.posts.filter(item => item.url === 'push.unsubscribe').length, 0);
    assert.equal(run.element('push-bell')['aria-pressed'], 'true');
    assert.equal(run.alerts.length, 1);
});
