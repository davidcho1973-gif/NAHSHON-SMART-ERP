// Canvas-only PDF preview: no native plug-in, PDF actions, annotation links or XFA.
const MAX_PIXELS = 8_000_000;
const MAX_SIDE = 4096;

export function canvasSize(width, height, pixelRatio = 1) {
    if (!(width > 0) || !(height > 0) || !Number.isFinite(width + height)) throw new Error('Invalid page size');
    const ratio = Math.min(Math.max(1, pixelRatio || 1), 2, MAX_SIDE / width, MAX_SIDE / height, Math.sqrt(MAX_PIXELS / (width * height)));
    return { width: Math.max(1, Math.floor(width * ratio)), height: Math.max(1, Math.floor(height * ratio)), ratio };
}

export function createPdfPreview(root, dependencies = {}) {
    const win = dependencies.window || window;
    const request = dependencies.fetch || win.fetch.bind(win);
    const makeCanvas = dependencies.createCanvas || (() => document.createElement('canvas'));
    const loadLibrary = dependencies.loadLibrary || (() => import('/vendor/pdfjs/pdf.min.js'));
    const stage = root.querySelector('[data-stage]');
    const pageHost = root.querySelector('[data-page]');
    const status = root.querySelector('[data-status]');
    const pageCount = root.querySelector('[data-page-count]');
    const zoomLabel = root.querySelector('[data-zoom]');
    const buttons = Object.fromEntries(['previous', 'next', 'zoom-out', 'zoom-in', 'fit'].map(name => [name, root.querySelector(`[data-action="${name}"]`)]));
    const abort = new AbortController();
    let pdf, library, loadingTask, renderTask, observer, resizeTimer;
    let pageNumber = 1, zoom = 1, version = 0, destroyed = false;

    function say(key, error = false) {
        status.textContent = root.dataset[key] || root.dataset.pdfError;
        status.dataset.error = String(error);
    }
    function controls() {
        const ready = !!pdf && !destroyed;
        pageCount.textContent = ready ? `${pageNumber} / ${pdf.numPages}` : '— / —';
        zoomLabel.textContent = `${Math.round(zoom * 100)}%`;
        buttons.previous.disabled = !ready || pageNumber <= 1;
        buttons.next.disabled = !ready || pageNumber >= pdf.numPages;
        buttons['zoom-out'].disabled = !ready || zoom <= 0.5;
        buttons['zoom-in'].disabled = !ready || zoom >= 3;
        buttons.fit.disabled = !ready;
    }
    async function render() {
        if (!pdf || destroyed) return;
        const revision = ++version;
        renderTask?.cancel();
        renderTask = null;
        pageHost.replaceChildren();
        controls();
        say('rendering');
        stage.setAttribute('aria-busy', 'true');
        let task;
        try {
            const page = await pdf.getPage(pageNumber);
            if (revision !== version || destroyed) return;
            const original = page.getViewport({ scale: 1 });
            const availableWidth = Math.max(200, stage.clientWidth - 32);
            const viewport = page.getViewport({ scale: availableWidth / original.width * zoom });
            const size = canvasSize(viewport.width, viewport.height, win.devicePixelRatio);
            // Each revision gets a detached canvas; a cancelled old task cannot paint over the current page.
            const canvas = makeCanvas();
            canvas.width = size.width;
            canvas.height = size.height;
            canvas.style.width = `${viewport.width}px`;
            canvas.style.height = `${viewport.height}px`;
            canvas.setAttribute('role', 'img');
            canvas.setAttribute('aria-label', `${root.dataset.ready} · ${pageNumber} / ${pdf.numPages}`);
            // Preserve visible highlights and drawing markups as pixels only; no interactive annotation layer.
            task = page.render({ canvasContext: canvas.getContext('2d'), viewport,
                transform: [size.ratio, 0, 0, size.ratio, 0, 0],
                annotationMode: library.AnnotationMode.ENABLE, background: '#ffffff' });
            renderTask = task;
            await task.promise;
            if (revision !== version || destroyed) return;
            pageHost.replaceChildren(canvas);
            say('ready');
        } catch (error) {
            if (revision === version && !destroyed && error?.name !== 'RenderingCancelledException') {
                say('pdfError', true);
            }
        } finally {
            if (renderTask === task) renderTask = null;
            if (revision === version && !destroyed) stage.setAttribute('aria-busy', 'false');
        }
    }
    function act(action) {
        if (!pdf || destroyed) return;
        if (action === 'previous') pageNumber = Math.max(1, pageNumber - 1);
        if (action === 'next') pageNumber = Math.min(pdf.numPages, pageNumber + 1);
        if (action === 'zoom-out') zoom = Math.max(0.5, Math.round((zoom - 0.25) * 100) / 100);
        if (action === 'zoom-in') zoom = Math.min(3, Math.round((zoom + 0.25) * 100) / 100);
        if (action === 'fit') zoom = 1;
        return render();
    }
    for (const [name, button] of Object.entries(buttons)) button.addEventListener('click', () => act(name));

    async function start() {
        say('loading');
        try {
            const url = new URL(root.dataset.contentUrl, win.location.href);
            if (url.origin !== win.location.origin) throw new Error('Invalid file origin');
            const response = await request(url.href, { credentials: 'same-origin', redirect: 'manual', signal: abort.signal });
            if (response.type === 'opaqueredirect' || response.status === 401 || response.status === 419) {
                say('loginError', true); return;
            }
            if ([403, 404, 410].includes(response.status)) { say('accessError', true); return; }
            if (!response.ok) { say('networkError', true); return; }
            const type = response.headers.get('content-type') || '';
            if (!/^application\/pdf(?:\s*;|$)/i.test(type)) { say('pdfError', true); return; }
            const data = new Uint8Array(await response.arrayBuffer());
            if (destroyed) return;
            if (!new TextDecoder('ascii').decode(data.subarray(0, 1024)).includes('%PDF-')) { say('pdfError', true); return; }
            library = await loadLibrary();
            if (destroyed) return;
            library.GlobalWorkerOptions.workerSrc = '/vendor/pdfjs/pdf.worker.min.js';
            loadingTask = library.getDocument({ data, isEvalSupported: false, enableXfa: false,
                standardFontDataUrl: '/vendor/pdfjs/standard_fonts/',
                cMapUrl: '/vendor/pdfjs/cmaps/', cMapPacked: true,
                // Fonts and Korean/CJK character maps are served by this app, never a CDN.
                useWorkerFetch: false });
            pdf = await loadingTask.promise;
            if (destroyed) return;
            await render();
            if (win.ResizeObserver) {
                let observedWidth = stage.clientWidth;
                observer = new win.ResizeObserver(() => {
                    // Rendering changes page height; only a new available width needs another fit.
                    // The observer's initial notification also has the already-rendered width.
                    const width = stage.clientWidth;
                    if (destroyed || width === observedWidth) return;
                    observedWidth = width;
                    win.clearTimeout(resizeTimer);
                    resizeTimer = win.setTimeout(() => render(), 150);
                });
                observer.observe(stage);
            }
        } catch (error) {
            if (destroyed || error?.name === 'AbortError') return;
            say(error?.name === 'PasswordException' ? 'passwordError' : library ? 'pdfError' : 'networkError', true);
        } finally {
            if (!destroyed) { stage.setAttribute('aria-busy', 'false'); controls(); }
        }
    }
    function destroy() {
        destroyed = true;
        version++;
        abort.abort();
        observer?.disconnect();
        win.clearTimeout(resizeTimer);
        renderTask?.cancel();
        Promise.resolve(loadingTask?.destroy()).catch(() => {});
    }
    win.addEventListener('pagehide', event => { if (!event.persisted) destroy(); });
    return { start, act, destroy };
}

if (typeof document !== 'undefined') {
    const root = document.getElementById('chat-file-preview');
    if (root) createPdfPreview(root).start();
}
