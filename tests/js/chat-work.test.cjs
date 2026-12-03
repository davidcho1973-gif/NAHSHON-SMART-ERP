const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../../public/js/chat-work.js'), 'utf8');

function harness(data, ok = true) {
    const elements = {}, docHandlers = {};
    function element(id) {
        return elements[id] ||= {dataset:{}, style:{}, handlers:{}, children:[], textContent:'', html:'',
            addEventListener(type, fn){this.handlers[type]=fn;},
            querySelector(){return element(id+'-child');},
            showModal(){this.open=true;}, close(){this.open=false;this.handlers.close?.();},
            replaceChildren(){this.children=[];this.html='';},
            insertAdjacentHTML(_, html){this.html+=html;if(html)this.children.push(html);},
            getAttribute(){return this.src;}, click(){this.handlers.click?.();}};
    }
    element('chat-work').dataset.url = '/attendance-app/messages/7/work';
    element('chat-work-config').textContent = JSON.stringify({receipt:{title:'Receipt',url:'/expense-app',context:'Private'}});
    const document = {hidden:false,getElementById:element,addEventListener(type,fn){docHandlers[type]=fn;},querySelector(){return {value:'test'};}};
    const calls=[];
    vm.runInNewContext(source,{document,fetch:async(url,options)=>{calls.push({url,options});return {ok,json:async()=>data};},setInterval(){},clearInterval(){},FormData:class{}});
    return {element,docHandlers,calls,flush:()=>new Promise(resolve=>setImmediate(resolve))};
}
test('work panel escapes source text, rejects external URLs and distinguishes archive failure from analysis success', async()=>{
    const h=harness({items:[{id:1,name:'<img src=x>',sender:'<script>',size:'2 KB',state:'ready',state_label:'분석 완료',summary:'<svg onload=x>',actions:[],archive_state:'failed',source_url:'javascript:alert(1)',file_url:'//evil.test/x',preview_url:'/document-hub/documents/1/preview'}],next_before:null,shared_intake:true});
    h.element('chat-work-open').click();await h.flush();
    const html=h.element('work-items').html;
    assert.ok(html.includes('&lt;img'));assert.ok(!html.includes('<svg'));assert.ok(!html.includes('javascript:'));assert.ok(!html.includes('//evil'));
    assert.ok(html.includes('분석 완료'));assert.ok(html.includes('보관 실패'));assert.ok(html.includes('/document-hub/documents/1/preview'));
});
test('API failure remains visibly failed instead of becoming an empty successful collection',async()=>{
    const h=harness({},false);h.element('chat-work-open').click();await h.flush();
    assert.match(h.element('work-status').textContent,/불러오지 못했습니다/);
    assert.equal(h.element('work-items').html,'');
});
test('private receipt tool does not post to chat and preserves its frame on reopen',()=>{
    const h=harness({});const event={target:{closest(){return {dataset:{workScreen:'receipt'}};}}};
    h.docHandlers.click(event);const frame=h.element('work-screen-frame');assert.equal(frame.src,'/expense-app');
    assert.equal(frame.style.visibility,'hidden');frame.onload();assert.equal(frame.style.visibility,'visible');
    frame.draft='unsent receipt';h.element('work-screen-close').click();h.docHandlers.click(event);
    assert.equal(frame.draft,'unsent receipt');assert.equal(h.calls.length,0);
});
