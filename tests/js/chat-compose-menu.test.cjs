const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');

function setup({draft='', files=[], ok=true}={}) {
    const handlers={}, calls=[], status={}, button={disabled:false};
    const form={dataset:{url:'/rooms/1/about',unsent:'Keep draft',error:'Save failed'},
        querySelector:s=>s==='[role=status]'?status:s==='button'?button:{value:'operations'},
        addEventListener:(name,fn)=>handlers[name]=fn};
    const menu={open:true,contains:target=>target.inside,querySelector:()=>({focus:()=>menu.focused=true})};
    let reloads=0;
    const document={addEventListener:(name,fn)=>handlers[name]=fn,querySelectorAll:()=>[menu],
        querySelector:s=>s==='[data-purpose-form]'?form:{content:'test-csrf'},
        getElementById:id=>id==='files'?{files}:{value:draft}};
    vm.runInNewContext(fs.readFileSync('public/js/chat-compose-menu.js','utf8'),{document,
        fetch:async(url,options)=>{calls.push({url,options});return {ok};},location:{reload:()=>reloads++}});
    return {handlers,menu,calls,status,button,submit:()=>handlers.submit({preventDefault(){},currentTarget:form}),reloads:()=>reloads};
}
test('menus close on outside/action clicks and Escape restores summary focus',()=>{
    const h=setup();
    h.handlers.click({target:{inside:true,closest:()=>null}});assert.equal(h.menu.open,true);
    h.handlers.click({target:{inside:false,closest:()=>null}});assert.equal(h.menu.open,false);
    h.menu.open=true;h.handlers.keydown({key:'Escape'});assert.equal(h.menu.open,false);assert.equal(h.menu.focused,true);
    h.menu.open=true;h.handlers.click({target:{inside:true,closest:()=>({})}});assert.equal(h.menu.open,false);
});
test('purpose changes cannot discard unsent text or attachments',async()=>{
    for(const input of [{draft:'unsent message'},{files:[{name:'receipt.jpg'}]}]) {
        const h=setup(input);await h.submit();assert.equal(h.calls.length,0);assert.equal(h.reloads(),0);assert.equal(h.status.textContent,'Keep draft');
    }
});
test('purpose save reloads only after success; failure leaves an editable form',async()=>{
    const h=setup();await h.submit();assert.equal(h.calls[0].options.method,'PATCH');assert.equal(JSON.parse(h.calls[0].options.body).work_purpose,'operations');assert.equal(h.reloads(),1);
    const failed=setup({ok:false});await failed.submit();assert.equal(failed.reloads(),0);assert.equal(failed.status.textContent,'Save failed');assert.equal(failed.button.disabled,false);
});
