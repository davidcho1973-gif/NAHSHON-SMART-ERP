const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
class Element {
    constructor(tag) { this.tag = tag; this.children = []; this.attrs = {}; }
    append(...nodes) { this.children.push(...nodes); }
    replaceChildren(...nodes) { this.children = nodes; }
    setAttribute(key, value) { this.attrs[key] = value; }
    all(tag) { return this.children.flatMap(c => [...(c.tag === tag ? [c] : []), ...c.all(tag)]); }
}
function setup() {
    const window = {};
    vm.runInNewContext(fs.readFileSync('public/js/mail-originals.js', 'utf8'), {window, document:{createElement: tag => new Element(tag)}, location:{origin:'https://erp.test'}, URL});
    return {render:window.renderMailOriginals, pane:new Element('div')};
}
const original = {id:1,documentId:10,sender:'owner@test',preview:'only a short snippet',previewUrl:'/document-hub/documents/10/preview'};
test('loads the full authorized original immediately without a click and preserves it while analysis updates', () => {
    const {render,pane} = setup();
    const thread = {id:1,subject:'Test',messages:[original],documents:[{id:10},{id:11,title:'Attachment',previewUrl:'/document-hub/documents/11/preview',downloadUrl:'/document-hub/documents/11/download'}]};
    render(pane,thread);
    const frame = pane.all('iframe')[0];
    assert.equal(frame.src,'https://erp.test/document-hub/documents/10/preview?embed=1');
    assert.equal(frame.loading,'eager'); assert.ok(!frame.attrs.sandbox.includes('allow-scripts'));
    render(pane,{...thread,documents:thread.documents.map(d=>({...d,status:'ready'}))});
    assert.equal(pane.all('iframe')[0],frame,'polling must preserve the mounted reading position');
    assert.equal(pane.all('a').filter(a=>a.textContent==='다운로드').length,1);
    render(pane,{...thread,messages:[],documents:[]});
    assert.equal(pane.all('iframe').length,0,'revoked or removed originals are removed');
});
test('switching threads removes the prior body and external preview URLs never load', () => {
    const {render,pane}=setup();
    render(pane,{id:1,messages:[original]});
    render(pane,{id:2,messages:[{...original,id:2,previewUrl:'https://outside.test/track'}]});
    assert.equal(pane.all('iframe').length,0);
    assert.ok(pane.all('p').some(p=>p.textContent.includes('미리보기만')));
});
