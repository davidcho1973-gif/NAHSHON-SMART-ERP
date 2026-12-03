const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

test('folder lookup and activation lock the account until the request settles', async () => {
  const makeNode = () => ({value:'7', events:{}, children:[], disabled:false,
    addEventListener(name, action) { this.events[name] = action; },
    replaceChildren() { this.children=[]; }, append(child) { this.children.push(child); }});
  const nodes = Object.fromEntries(['connection','status','folders','save','back','root','current','connect-shared','path','path-open','path-form'].map(name => ['drive-'+name,makeNode()]));
  const requests=[];
  const document={getElementById:id=>nodes[id],createElement:makeNode,querySelector:()=>({content:'csrf'})};
  vm.runInNewContext(fs.readFileSync('public/js/chat-drive.js','utf8'), {window:{},document,URLSearchParams,
    fetch:(url,options)=>new Promise(resolve=>requests.push({url,options,resolve}))});
  const lookup=nodes['drive-root'].events.click();
  assert.equal(nodes['drive-connection'].disabled,true);
  requests[0].resolve({ok:true,json:async()=>({current:{id:'root',drive_id:'d',name:'Root',is_root:true},folders:[{id:'shared',drive_id:'d',name:'Company'}]})});
  await lookup;
  assert.equal(nodes['drive-connection'].disabled,false);
  const child=nodes['drive-folders'].children[0].events.click();
  requests[1].resolve({ok:true,json:async()=>({current:{id:'shared',drive_id:'d',name:'Company',is_root:false},folders:[]})});
  await child;
  const saving=nodes['drive-save'].events.click();
  assert.equal(nodes['drive-connection'].disabled,true);
  assert.deepEqual(JSON.parse(requests[2].options.body),{connection_id:'7',drive_id:'d',folder_id:'shared'});
  requests[2].resolve({ok:false,json:async()=>({message:'Connection expired'})});
  await saving;
  assert.equal(nodes['drive-connection'].disabled,false);
  assert.match(nodes['drive-status'].textContent,/expired/);
  nodes['drive-connection'].events.change();
  assert.equal(nodes['drive-save'].hidden,true);
  assert.equal(nodes['drive-current'].textContent,'');
});

test('path lookup rejects library roots, clears stale selections on failure and binds consent to the selected account', async () => {
  const makeNode = () => ({value:'7', events:{}, children:[], disabled:false,
    addEventListener(name, action) { this.events[name] = action; },
    replaceChildren() { this.children=[]; }, append(child) { this.children.push(child); }});
  const nodes = Object.fromEntries(['connection','status','folders','save','back','root','current','connect-shared','path','path-open','path-form'].map(name => ['drive-'+name,makeNode()]));
  const requests=[], navigations=[];
  const document={getElementById:id=>nodes[id],createElement:makeNode,querySelector:()=>({content:'csrf'})};
  vm.runInNewContext(fs.readFileSync('public/js/chat-drive.js','utf8'), {window:{location:{assign:url=>navigations.push(url)}},document,URLSearchParams,
    fetch:(url,options)=>new Promise(resolve=>requests.push({url,options,resolve}))});
  nodes['drive-path'].value='공용자료';
  const lookup=nodes['drive-path-form'].events.submit({preventDefault(){}});
  assert.equal(new URL(requests[0].url,'https://example.test').searchParams.get('path'),'공용자료');
  nodes['drive-connect-shared'].events.click();
  assert.equal(navigations.length,0);
  requests[0].resolve({ok:true,json:async()=>({current:{id:'library',drive_id:'s',name:'Library',is_root:true},folders:[{id:'chat',drive_id:'s',name:'Chat'}]})});
  await lookup;
  assert.equal(nodes['drive-save'].hidden,true);
  const child=nodes['drive-folders'].children[0].events.click();
  requests[1].resolve({ok:true,json:async()=>({current:{id:'chat',drive_id:'s',name:'Chat',is_root:false},folders:[]})});
  await child;
  assert.equal(nodes['drive-save'].hidden,false);
  const denied=nodes['drive-path-form'].events.submit({preventDefault(){}});
  requests[2].resolve({ok:false,json:async()=>({message:'Access denied'})});
  await denied;
  assert.equal(nodes['drive-save'].hidden,true);
  assert.equal(nodes['drive-current'].textContent,'');
  await nodes['drive-save'].events.click();
  assert.equal(requests.length,3);
  nodes['drive-connect-shared'].events.click();
  assert.equal(navigations[0],'/email-ai/microsoft/connect?shared_drive=1&connection_id=7');
});
