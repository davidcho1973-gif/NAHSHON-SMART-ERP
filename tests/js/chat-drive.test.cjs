const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

test('folder lookup and activation lock the account until the request settles', async () => {
  const makeNode = () => ({value:'7', events:{}, children:[], disabled:false,
    addEventListener(name, action) { this.events[name] = action; },
    replaceChildren() { this.children=[]; }, append(child) { this.children.push(child); }});
  const nodes = Object.fromEntries(['connection','status','folders','save','back','root','current'].map(name => ['drive-'+name,makeNode()]));
  const requests=[];
  const document={getElementById:id=>nodes[id],createElement:makeNode,querySelector:()=>({content:'csrf'})};
  vm.runInNewContext(fs.readFileSync('public/js/chat-drive.js','utf8'), {window:{},document,URLSearchParams,
    fetch:(url,options)=>new Promise(resolve=>requests.push({url,options,resolve}))});
  const lookup=nodes['drive-root'].events.click();
  assert.equal(nodes['drive-connection'].disabled,true);
  requests[0].resolve({ok:true,json:async()=>({current:{id:'root',drive_id:'d',name:'Root'},folders:[{id:'shared',drive_id:'d',name:'Company'}]})});
  await lookup;
  assert.equal(nodes['drive-connection'].disabled,false);
  const child=nodes['drive-folders'].children[0].events.click();
  requests[1].resolve({ok:true,json:async()=>({current:{id:'shared',drive_id:'d',name:'Company'},folders:[]})});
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
