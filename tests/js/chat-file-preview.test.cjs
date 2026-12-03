const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const { pathToFileURL } = require('node:url');

const modulePromise = import(pathToFileURL(path.resolve('public/js/chat-file-preview.js')).href);
const deferred = () => { let resolve, reject; const promise = new Promise((a, b) => { resolve = a; reject = b; }); return { promise, resolve, reject }; };
const tick = () => new Promise(resolve => setImmediate(resolve));
function element() {
    return { dataset: {}, style: {}, attrs: {}, children: [], disabled: false, textContent: '', listeners: {},
        addEventListener(name, fn) { this.listeners[name] = fn; },
        setAttribute(name, value) { this.attrs[name] = value; },
        replaceChildren(...children) { this.children = children; }, getContext() { return {}; } };
}
async function harness(options = {}) {
    const { createPdfPreview } = await modulePromise;
    const nodes = Object.fromEntries(['stage', 'page', 'status', 'page-count', 'zoom'].map(key => [`[data-${key}]`, element()]));
    for (const action of ['previous', 'next', 'zoom-out', 'zoom-in', 'fit']) nodes[`[data-action="${action}"]`] = element();
    nodes['[data-stage]'].clientWidth = 432;
    const root = { dataset: { contentUrl: '/attendance-app/messages/23/files/1?raw=1', loading: 'loading', rendering: 'rendering',
        ready: 'ready', loginError: 'login', accessError: 'access', pdfError: 'pdf', passwordError: 'password', networkError: 'network' },
    querySelector: selector => nodes[selector] };
    const requests = [], renders = [], canvases = [], loads = [];
    const pdf = { numPages: 3, getPage: options.getPage || (async number => ({
        getViewport: ({ scale }) => ({ width: 600 * scale, height: 800 * scale }),
        render(config) { renders.push({ number, config }); return { promise: Promise.resolve(), cancel() {} }; },
    })) };
    const library = { GlobalWorkerOptions: {}, AnnotationMode: { DISABLE: 0, ENABLE: 1 },
        getDocument(config) { loads.push(config); return { promise: options.loadError ? Promise.reject(options.loadError) : Promise.resolve(pdf), destroy() {} }; } };
    const response = options.response || { status: 200, ok: true, headers: { get: () => 'application/pdf' },
        arrayBuffer: async () => new TextEncoder().encode('%PDF-1.7\nfixture').buffer };
    const win = { location: { href: 'https://erp.test/attendance-app/messages/23/files/1', origin: 'https://erp.test' },
        devicePixelRatio: 2, addEventListener() {}, setTimeout, clearTimeout, ...options.window };
    const viewer = createPdfPreview(root, { window: win, fetch: async (url, settings) => { requests.push({ url, settings }); return response; },
        loadLibrary: async () => library, createCanvas: () => { const canvas = element(); canvases.push(canvas); return canvas; } });
    return { viewer, nodes, requests, renders, canvases, loads, library, root };
}

test('preview fetches private bytes once and renders locally without PDF actions or native plug-in', async () => {
    const h = await harness();
    await h.viewer.start();
    assert.equal(h.requests.length, 1);
    assert.equal(h.requests[0].settings.credentials, 'same-origin');
    assert.equal(h.requests[0].settings.redirect, 'manual');
    assert.equal(h.loads[0].isEvalSupported, false);
    assert.equal(h.loads[0].enableXfa, false);
    assert.equal(h.loads[0].standardFontDataUrl, '/vendor/pdfjs/standard_fonts/');
    assert.equal(h.loads[0].cMapUrl, '/vendor/pdfjs/cmaps/');
    assert.equal(h.loads[0].cMapPacked, true);
    for (const name of ['Adobe-Korea1-UCS2.bcmap', 'UniKS-UCS2-H.bcmap', 'UniKS-UTF16-H.bcmap']) {
        assert.ok(fs.statSync(path.join('public', h.loads[0].cMapUrl, name)).size > 10000, `${name} must ship with the viewer`);
    }
    assert.match(fs.readFileSync('public/vendor/pdfjs/cmaps/LICENSE', 'utf8'), /Adobe/);
    assert.equal(h.library.GlobalWorkerOptions.workerSrc, '/vendor/pdfjs/pdf.worker.min.js');
    assert.equal(h.renders[0].config.annotationMode, h.library.AnnotationMode.ENABLE,
        'Existing highlights and drawing markups must remain visible in the static canvas');
    assert.equal(h.renders[0].config.annotationCanvasMap, undefined, 'No interactive annotation canvases are installed');
    assert.equal(h.nodes['[data-page]'].children[0], h.canvases[0]);
    assert.equal(h.nodes['[data-status]'].textContent, 'ready');
    await h.viewer.act('next');
    await h.viewer.act('previous');
    for (let i = 0; i < 12; i++) await h.viewer.act('zoom-in');
    assert.equal(h.nodes['[data-zoom]'].textContent, '300%');
    assert.equal(h.nodes['[data-action="zoom-in"]'].disabled, true);
    for (let i = 0; i < 12; i++) await h.viewer.act('zoom-out');
    assert.equal(h.nodes['[data-zoom]'].textContent, '50%');
    await h.viewer.act('fit');
    assert.equal(h.nodes['[data-zoom]'].textContent, '100%');
    assert.equal(h.requests.length, 1, 'Page and zoom changes must not refetch the private file');
    h.viewer.destroy();
});

test('out-of-order page loading and cancelled rendering cannot overwrite the latest selected page', async () => {
    const delayedPage = deferred(), secondPaint = deferred();
    let cancelled = 0;
    const makePage = number => ({ getViewport: ({ scale }) => ({ width: 600 * scale, height: 800 * scale }),
        render() { return number === 2 ? { promise: secondPaint.promise, cancel() { cancelled++; } }
            : { promise: Promise.resolve(), cancel() {} }; } });
    let calls = 0;
    const h = await harness({ getPage: async number => (++calls === 2 ? delayedPage.promise : makePage(number)) });
    await h.viewer.start();
    const stale = h.viewer.act('next'); // Page 2 not loaded yet.
    await h.viewer.act('next'); // Page 3 wins.
    delayedPage.resolve(makePage(2));
    await stale;
    assert.equal(h.nodes['[data-page-count]'].textContent, '3 / 3');
    assert.match(h.nodes['[data-page]'].children[0].attrs['aria-label'], /3 \/ 3$/);
    const stalePaint = h.viewer.act('previous');
    await tick(); // Page 2 is now rendering.
    await h.viewer.act('next');
    assert.equal(cancelled, 1);
    const latestCanvas = h.nodes['[data-page]'].children[0];
    secondPaint.resolve();
    await stalePaint;
    assert.equal(h.nodes['[data-page]'].children[0], latestCanvas);
    assert.match(latestCanvas.attrs['aria-label'], /3 \/ 3$/);
    h.viewer.destroy();
});

test('expired login, revoked access, non-PDF and password protection produce useful safe errors', async () => {
    for (const [response, expected] of [
        [{ status: 0, type: 'opaqueredirect' }, 'login'], [{ status: 401 }, 'login'],
        [{ status: 403 }, 'access'], [{ status: 404 }, 'access'],
        [{ status: 200, ok: true, headers: { get: () => 'text/html' } }, 'pdf'],
    ]) {
        const h = await harness({ response });
        await h.viewer.start();
        assert.equal(h.nodes['[data-status]'].textContent, expected);
        assert.equal(h.loads.length, 0);
        assert.equal(h.nodes['[data-stage]'].attrs['aria-busy'], 'false');
        h.viewer.destroy();
    }
    const h = await harness({ loadError: { name: 'PasswordException' } });
    await h.viewer.start();
    assert.equal(h.nodes['[data-status]'].textContent, 'password');
    h.viewer.destroy();
});

test('large drawing raster stays inside canvas pixel and dimension limits', async () => {
    const { canvasSize } = await modulePromise;
    for (const [width, height] of [[100000, 50000], [100, 1000000], [4000, 4000], [400, 600]]) {
        const result = canvasSize(width, height, 3);
        assert.ok(result.width <= 4096 && result.height <= 4096);
        assert.ok(result.width * result.height <= 8_000_000);
        assert.ok(result.width > 0 && result.height > 0);
    }
    assert.throws(() => canvasSize(Infinity, 100));
});

test('page-height changes and the initial resize notification do not start a render loop', async () => {
    let notify, scheduled = null, timers = 0;
    const h = await harness({ window: {
        ResizeObserver: class {
            constructor(callback) { notify = callback; }
            observe() { notify(); }
            disconnect() {}
        },
        setTimeout(callback) { scheduled = callback; return ++timers; },
        clearTimeout() { scheduled = null; },
    } });
    await h.viewer.start();
    assert.equal(h.renders.length, 1);
    assert.equal(timers, 0, 'The initial observation must not repaint the loaded page');
    for (const height of [0, 800, 100, 1600]) {
        h.nodes['[data-stage]'].clientHeight = height;
        notify();
    }
    assert.equal(timers, 0, 'Clearing and inserting the canvas only changes height');
    assert.equal(h.renders.length, 1);
    h.nodes['[data-stage]'].clientWidth = 640;
    notify();
    assert.equal(timers, 1);
    await scheduled();
    assert.equal(h.renders.length, 2, 'A real width change should fit the page once');
    notify();
    assert.equal(timers, 1);
    h.viewer.destroy();
});
