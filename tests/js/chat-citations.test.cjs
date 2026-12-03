const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const show = fs.readFileSync('resources/views/communication/show.blade.php', 'utf8');
const source = show.slice(show.indexOf('    function esc(t) {'), show.indexOf('    function urgentTag(m) {'));

function render(message) {
    const context = {
        EVERYONE: [],
        t: text => text,
        document: { createElement() { return {
            textContent: '',
            get innerHTML() { return String(this.textContent).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); },
        }; } },
    };
    vm.createContext(context);
    vm.runInContext(source, context);
    return context.bodyHtml(message);
}

test('AI evidence remains available in a closed disclosure and escapes provider text and source titles', () => {
    const html = render({ body: '<script>bad()</script> [doc:1]', sources: [{
        id: 'doc:1', title: '<img src=x onerror="bad()"> & specification', url: '/document-hub/documents/1/preview',
    }] });
    assert.match(html, /class="ai-sources"/);
    assert.match(html, /<details class="ai-evidence" data-chat-details="sources"><summary>출처 <span>1<\/span><\/summary>/);
    assert.doesNotMatch(html, /<details[^>]*\bopen\b/);
    assert.match(html, /href="\/document-hub\/documents\/1\/preview"/);
    assert.match(html, /rel="noopener"/);
    assert.match(html, /&lt;script&gt;bad\(\)&lt;\/script&gt;/);
    assert.match(html, /&lt;img src=x onerror="bad\(\)"&gt; &amp; specification/);
    assert.doesNotMatch(html, /<script|<img/);
});

test('citation renderer permits only internal evidence routes and never external or injected links', () => {
    const accepted = ['/document-hub/documents/2/preview', '/attendance-app/messages/2/files/3',
        '/attendance-app/messages/2?focus=4', '/attendance-app/messages/2'];
    const denied = ['https://outside.example/steal', '//outside.example/steal', 'javascript:alert(1)',
        '/logout', '/document-hub/documents/2/preview?redirect=https://outside.example',
        '/attendance-app/messages/2" onclick="bad()', '/attendance-app/messages/2/../3', null];
    for (const url of accepted) {
        assert.match(render({ body: '근거', sources: [{ id: 'doc:2', title: 'Document', url }] }), /<a class="ai-source"/);
    }
    for (const url of denied) {
        const html = render({ body: '근거', sources: [{ id: 'doc:2', title: 'Document', url }] });
        assert.doesNotMatch(html, /<a\b|href=|onclick=/);
        assert.match(html, /<span class="ai-source">\[doc:2\] Document<\/span>/);
    }
});

test('removed answers never render their old evidence even when stale source data remains in the browser', () => {
    const html = render({ body: '삭제된 메시지입니다.', removed: true, sources: [{
        id: 'file:3', title: 'HIDDEN-EVIDENCE', url: '/attendance-app/messages/2/files/3',
    }] });
    assert.equal(html, '삭제된 메시지입니다.');
    assert.doesNotMatch(html, /HIDDEN-EVIDENCE|ai-source|href=/);
});
