const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('public/js/mail-intake.js', 'utf8');
class Element {
    constructor(tag) { this.tag = tag; this.children = []; this.text = ''; }
    set textContent(value) { this.text = String(value); this.children = []; }
    get textContent() { return this.text + this.children.map(c => c.textContent).join(''); }
    append(...children) { this.children.push(...children); }
    all(tag) { return this.children.flatMap(c => [...(c.tag === tag ? [c] : []), ...c.all(tag)]); }
}
const context = {document: {createElement: tag => new Element(tag), createTextNode: value => {const e = new Element('#text'); e.textContent = value; return e;}}};
vm.runInNewContext(source.slice(source.indexOf('    function findingText('), source.indexOf('    const field =')), context);
function render(values, actions = false) { const root = new Element('div'); context.renderFindings(root, 'Facts', values, actions); return root; }
test('keeps decimals, source references, exclusions and uncertainty without changing quantities', () => {
    const root = render(['N06 한 면 107.44 LF다. 양면 214.88 LF를 215 LF로 반올림했다. 근거는 A01-01 TYPE N 상세다. 승인 기록은 없다.']);
    assert.equal(root.all('article').length, 1);
    assert.equal(root.all('p').find(p => p.className === 'mail-finding-lead').textContent, 'N06 한 면 107.44 LF다.');
    assert.match(root.all('div').find(d => d.className === 'mail-finding-caution').textContent, /승인 기록은 없다/);
    assert.ok(!root.all('details')[0].textContent.includes('승인 기록은 없다'));
    assert.match(root.all('details')[0].textContent, /214\.88 LF를 215 LF/);
    assert.match(root.textContent, /A01-01 TYPE N/);
});
test('renders malicious mail/model content as text and does not truncate long facts', () => {
    const text = '<img src=x onerror=alert(1)> ' + '자료 '.repeat(300) + '통화 표기는 확인되지 않는다.';
    const root = render([text]);
    assert.equal(root.all('img').length, 0);
    assert.ok(root.textContent.includes(text));
});
test('handles structured actions, empty and legacy keyed facts', () => {
    assert.equal(render(null).children.length, 0);
    const root = render([{title:'수량 확인', details:'215 LF와 FT2 대조.', source_excerpt:'47행 320 → 215', due_on:'2026-12-03'}], true);
    for (const expected of ['수량 확인', '215 LF와 FT2 대조.', '47행 320 → 215', '2026-12-03']) assert.ok(root.textContent.includes(expected));
    assert.equal(render({one:'첫 번째 사실', two:'두 번째 사실'}).all('article').length, 2);
});
