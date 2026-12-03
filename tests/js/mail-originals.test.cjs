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

test('attachments render inline, preserve mounted viewers, and disappear when access is removed', () => {
    const {render,pane}=setup();
    const docs=['pdf','office','image',null].map((kind,i)=>({id:20+i,title:'File '+i,previewKind:kind,previewUrl:'/document-hub/documents/'+(20+i)+'/preview',downloadUrl:'/document-hub/documents/'+(20+i)+'/download'}));
    const thread={id:3,messages:[original],documents:docs};
    render(pane,thread);
    const frames=pane.all('iframe');
    assert.equal(frames.length,3);
    assert.equal(frames[1].attrs.sandbox,undefined,'native PDF viewer remains supported');
    assert.ok(!frames[2].attrs.sandbox.includes('allow-scripts'));
    assert.equal(pane.all('img').length,1);
    assert.ok(pane.all('p').some(p=>p.textContent.includes('지원하지')));
    render(pane,{...thread,documents:docs.map(d=>({...d,status:'ready'}))});
    assert.equal(pane.all('iframe')[2],frames[2]);
    render(pane,{...thread,documents:[]});
    assert.equal(pane.all('iframe').length,1);
    assert.equal(pane.all('img').length,0);
});
test('external attachment URLs never embed or become links',()=>{
    const {render,pane}=setup();
    render(pane,{id:4,documents:[{id:9,previewKind:'pdf',previewUrl:'https://outside.test/file',downloadUrl:'https://outside.test/file'}]});
    assert.equal(pane.all('iframe').length,0);
    assert.equal(pane.all('a').length,0);
});
