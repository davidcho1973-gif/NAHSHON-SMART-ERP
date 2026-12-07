// Synthetic, network-free browser regression. Run from repository root with
// PLAYWRIGHT_MODULE pointing to an installed Playwright package if necessary.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

const output = path.resolve(process.env.CHAT_PHOTO_ARTIFACTS || 'test-results/chat-photos');
fs.mkdirSync(output, { recursive: true });
const source = fs.readFileSync('resources/views/communication/show.blade.php', 'utf8');
const renderer = source.slice(source.indexOf('    function filesHtml(files)'), source.indexOf('    /** 글 아래 손잡이'));
assert.ok(renderer.includes('photo-album'), 'Exercise the actual chat album renderer.');

(async () => {
    const browser = await chromium.launch({ headless: true, ...(process.env.CHAT_PHOTO_CHROME_CHANNEL ? { channel: process.env.CHAT_PHOTO_CHROME_CHANNEL } : {}) });
    const page = await browser.newPage({ viewport: { width: 390, height: 844 } });
    const network = [], errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => { network.push(route.request().url()); return route.abort(); });
    try {
        await page.setContent(`<!doctype html><html><head><meta charset="utf-8"><style>
            body{margin:0;background:#f6f8fc;font:14px Arial;color:#18304b}.test-compose{padding:12px;box-sizing:border-box;max-width:100%}
            .row{display:flex;padding:12px;justify-content:flex-end}.files{display:flex;flex-wrap:wrap;gap:6px}.files img{max-width:230px;display:block;border-radius:12px}
            ${fs.readFileSync('public/css/chat-messenger.css', 'utf8')}
            </style></head><body class="chat-messenger"><section id="album" aria-label="Sent photo fixture"></section>
            <form id="compose" class="test-compose" action="http://127.0.0.1/messages/25">
              <input id="files" name="files[]" type="file" multiple hidden><input data-chat-camera-input type="file" hidden><button data-chat-camera type="button" hidden>Camera</button>
              <input data-receipt-mode name="receipt_intake" value="0" type="hidden">
              <input data-receipt-camera-input type="file" hidden><input data-receipt-files-input type="file" multiple hidden>
              <button data-receipt-camera type="button" hidden>Receipt camera</button><button data-receipt-files type="button" hidden>Receipt files</button>
              <input name="client_message_id" value="d6a093fe-1991-4d0c-9b24-9b61404bc2f3" type="hidden">
              <textarea id="body" name="body" hidden></textarea><div id="picked"></div><button id="send">Send</button><div id="status" role="status"></div>
            </form></body></html>`);
        await page.addScriptTag({ content: fs.readFileSync('public/js/receipt-photo.js', 'utf8') });
        await page.addScriptTag({ content: fs.readFileSync('public/js/chat-uploads.js', 'utf8') });
        await page.addScriptTag({ content: `const t = value => value; const esc = value => String(value || '').replaceAll('&','&amp;').replaceAll('"','&quot;').replaceAll('<','&lt;'); ${renderer}` });
        const fixture = await page.evaluate(async () => {
            window.requests = []; window.preparations = [];
            const prepare = ReceiptPhoto.prepare;
            ReceiptPhoto.prepare = async (file, options) => {
                const result = await prepare(file, options);
                preparations.push({ name: file.name, requested: options?.mode, info: ReceiptPhoto.getInfo(result), bytes: result.size });
                return result;
            };
            window.XMLHttpRequest = class {
                constructor() { this.upload = {}; }
                open(method, url) { this.method = method; this.url = url; }
                setRequestHeader() {}
                send(payload) {
                    requests.push({ method: this.method, url: this.url, payload });
                    queueMicrotask(() => { this.status = 200; this.responseText = '{"success":true,"id":900}'; this.onload(); });
                }
            };
            const make = async (name, width, height, text) => {
                const canvas = document.createElement('canvas'); canvas.width = width; canvas.height = height;
                const ctx = canvas.getContext('2d'); const pixels = ctx.createImageData(width, height);
                let seed = 123456;
                for (let y = 0; y < height; y++) for (let x = 0; x < width; x++) {
                    seed = (Math.imul(seed, 1664525) + 1013904223) >>> 0;
                    const noise = (seed >>> 28) - 8, i = (y * width + x) * 4;
                    // Smooth colored photographic gradient with sensor-like noise;
                    // unlike a flat PNG it genuinely needs compression (>300 KB).
                    pixels.data[i] = 90 + Math.round(x / width * 90) + noise;
                    pixels.data[i + 1] = 120 + Math.round(y / height * 70) + noise;
                    pixels.data[i + 2] = 160 + noise; pixels.data[i + 3] = 255;
                }
                ctx.putImageData(pixels, 0, 0);
                if (text) {
                    ctx.fillStyle = '#fff'; ctx.fillRect(width * .12, height * .15, width * .76, height * .6);
                    ctx.fillStyle = '#111'; ctx.font = `${Math.round(width * .035)}px Arial`;
                    text.forEach((line, i) => ctx.fillText(line, width * .18, height * .28 + i * width * .07));
                }
                const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/png'));
                canvas.width = 1; canvas.height = 1;
                return new File([blob], name, { type: 'image/png', lastModified: 1796660000000 + width + height + name.length });
            };
            window.fixtures = [
                await make('IMG_1001.png', 4000, 3000),
                await make('IMG_1002.png', 4000, 3000, ['MODEL ABC 123456', 'SERIAL 2026120701', 'VOLTAGE 220V 60HZ']),
                await make('IMG_1003.png', 2000, 7000, ['STORE 12345678', 'TOTAL 123.45']),
                await make('IMG_1004.png', 4000, 3000),
            ];
            const form = document.getElementById('compose');
            window.uploadState = ChatUploads.bind(form, document.getElementById('files'), document.getElementById('picked'), document.getElementById('body'));
            form.addEventListener('submit', event => {
                event.preventDefault(); window.lastSend = ChatUploads.send(form, new FormData(form), 'synthetic-csrf', document.getElementById('status'));
            });
            window.choose = (selector, files) => {
                const input = document.querySelector(selector), transfer = new DataTransfer();
                files.forEach(file => transfer.items.add(file)); input.files = transfer.files; input.dispatchEvent(new Event('change', { bubbles: true }));
            };
            choose('#files', fixtures.slice(0, 2));
            choose('[data-chat-camera-input]', [fixtures[2]]);
            choose('[data-chat-camera-input]', [fixtures[3]]);
            return { originalBytes: fixtures.map(file => file.size), queued: document.getElementById('files').files.length };
        });
        assert.equal(fixture.queued, 4, 'Camera captures append to the two selected photos.');
        assert.ok(fixture.originalBytes.every(bytes => bytes > 300 * 1024), 'Every fixture exercises real encoding.');
        await page.locator('#send').click();
        await page.evaluate(() => lastSend);
        const sent = await page.evaluate(async () => {
            const request = requests[0], files = request.payload.getAll('files[]'), dimensions = [];
            for (const file of files) {
                const bitmap = await createImageBitmap(file);
                dimensions.push({ width: bitmap.width, height: bitmap.height, bytes: file.size, type: file.type }); bitmap.close();
            }
            const photos = files.map(file => ({ isImage: true, name: file.name, url: URL.createObjectURL(file) }));
            document.getElementById('album').innerHTML = '<div class="row mine"><div class="message-content">' + filesHtml(photos) + '</div></div>';
            return { requests: requests.length, method: request.method, count: files.length, id: request.payload.get('client_message_id'), dimensions, preparations };
        });
        assert.equal(sent.requests, 1); assert.equal(sent.method, 'POST'); assert.equal(sent.count, 4);
        assert.equal(sent.id, 'd6a093fe-1991-4d0c-9b24-9b61404bc2f3');
        assert.deepEqual(sent.dimensions.map(({width,height}) => [width,height]), [[2560,1920],[3840,2880],[1600,5600],[2560,1920]]);
        assert.equal(sent.preparations.find(item => item.name === 'IMG_1001.png').info.quality, .90);
        assert.equal(sent.preparations.find(item => item.name === 'IMG_1002.png').info.reason, 'text-like');
        assert.equal(sent.preparations.find(item => item.name === 'IMG_1002.png').info.quality, .94);
        assert.ok(sent.dimensions.every((image,i) => image.bytes < fixture.originalBytes[i]));
        for (const width of [390, 1440]) {
            await page.setViewportSize({ width, height: 844 });
            const cells = await page.locator('#album .photo-album-image').evaluateAll(nodes => nodes.map(node => {
                const box = node.getBoundingClientRect(); return { x:box.x, y:box.y, width:box.width, height:box.height };
            }));
            assert.equal(cells.length,4); assert.equal(cells[0].y,cells[1].y); assert.equal(cells[2].y,cells[3].y);
            assert.equal(cells[0].x,cells[2].x); assert.ok(cells[2].y > cells[0].y);
            assert.ok(cells.every(cell => Math.abs(cell.width-cell.height) < 1));
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'No horizontal page overflow.');
            await page.screenshot({ path: path.join(output, `album-${width}.png`) });
        }
        // A receipt selected through the dedicated picker forces high quality even
        // when its pixels look like a general photo; no smaller cache may leak in.
        await page.evaluate(() => { ChatUploads.clear(document.getElementById('compose')); choose('[data-receipt-files-input]', [fixtures[0]]); });
        await page.locator('#send').click(); await page.evaluate(() => lastSend);
        const receipt = await page.evaluate(async () => {
            const request = requests.at(-1), file = request.payload.getAll('files[]')[0], bitmap = await createImageBitmap(file);
            const result = { mode: request.payload.get('receipt_intake'), width:bitmap.width, height:bitmap.height }; bitmap.close(); return result;
        });
        assert.deepEqual(receipt, {mode:'1',width:3840,height:2880});
        await page.locator('[data-photo-quality]').selectOption('original');
        await page.locator('#send').click(); await page.evaluate(() => lastSend);
        const original = await page.evaluate(async () => {
            const file = requests.at(-1).payload.getAll('files[]')[0], expected = new Uint8Array(await fixtures[0].arrayBuffer()), actual = new Uint8Array(await file.arrayBuffer());
            return { same: actual.length === expected.length && actual.every((byte,i) => byte === expected[i]), type:file.type, selected:ChatUploads.quality(document.getElementById('compose')) };
        });
        assert.deepEqual(original, {same:true,type:'image/png',selected:'original'});
        assert.deepEqual(network, [], 'All processing stays in the synthetic browser, with no external upload.');
        assert.deepEqual(errors, []);
        const report = { passed:true, checks:['four selected/captured photos → one POST/message identity','normal 2560px / quality .90','neutral-name label automatically high quality / .94','long receipt short edge 1600px','receipt picker overrides cached normal version','original choice keeps exact bytes','four-photo 2×2 album at 390px and 1440px without overflow','no external network'], originalBytes:fixture.originalBytes, uploaded:sent.dimensions };
        fs.writeFileSync(path.join(output,'results.json'),JSON.stringify(report,null,2)+'\n');
        console.log(JSON.stringify(report,null,2));
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
