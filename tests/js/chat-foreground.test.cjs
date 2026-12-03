const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('public/js/chat-foreground.js', 'utf8');
const tick = () => new Promise(resolve => setImmediate(resolve));
function harness(shared = new Map()) {
  const events = {}, timers = [], nodes = [], requests = [], replies = [];
  const storage = map => ({getItem: key => map.get(key) ?? null, setItem: (key, value) => map.set(key, value)});
  const element = () => ({dataset:{}, children:[], setAttribute(){}, addEventListener(name, fn){this[name]=fn;}, append(...items){this.children.push(...items);}, remove(){this.removed=true;}, contains(){return false;}});
  const config = {url:'/poll',user:'7',sound:'/audio/nahshon-notification-03.wav',soundOn:'on',soundOff:'off',close:'close'};
  const soundButton = element(); let rings = 0;
  const document = {hidden:false, body:{append:node=>nodes.push(node)}, createElement:element,
    getElementById:id=>id==='chat-foreground-config'?{textContent:JSON.stringify(config)}:soundButton,
    querySelectorAll:()=>[soundButton], addEventListener:(name,fn)=>events[name]=fn};
  class AudioContext { constructor(){this.state='running';} async decodeAudioData(){return {};} createBufferSource(){return {connect(){},start(){rings++;}};} }
  const window = {AudioContext, addEventListener:(name,fn)=>events[name]=fn}; window.top=window; window.self=window;
  vm.runInNewContext(source, {window,document,location:{origin:'https://example.invalid'},navigator:{locks:{request:async(_,fn)=>fn()}},
    localStorage:storage(shared),sessionStorage:storage(new Map()),URL,Date,
    setTimeout:fn=>{timers.push(fn);return timers.length;},clearTimeout(){},
    fetch:async url=>{requests.push(String(url));if(String(url).includes('.wav'))return {ok:true,arrayBuffer:async()=>new ArrayBuffer(8)};
      return replies.shift() || {ok:true,status:200,json:async()=>({messageCursor:10,inviteCursor:3,items:[]})};}});
  return {document,events,timers,nodes,requests,replies,soundButton,rings:()=>rings,
    reply(items){replies.push({ok:true,status:200,json:async()=>({messageCursor:11,inviteCursor:4,items})});},
    async poll(){timers.pop()();await tick();}};
}
const item = {id:'message:11',type:'message',title:'Room',body:'<script>untrusted</script>',url:'/room/1'};
test('baselines silently; delivers new events with approved audio and safe text; retries do not duplicate', async()=>{
  const h=harness();await tick();assert.equal(h.nodes.length,0);assert.equal(h.rings(),0);
  await h.events.pointerdown();h.reply([item]);await h.poll();
  assert.equal(h.nodes.length,1);assert.equal(h.rings(),1);
  assert.equal(h.nodes[0].children[0].children[1].textContent,item.body);
  assert.match(h.requests[0],/nahshon-notification-03.wav/);
  h.reply([item]);await h.poll();assert.equal(h.nodes.length,1);assert.equal(h.rings(),1);
});
test('multiple tabs claim one notice; mute keeps banner and suppresses audio',async()=>{
  const shared=new Map([['chat-sound','off']]);const a=harness(shared),b=harness(shared);await tick();
  await a.events.pointerdown();a.reply([item]);b.reply([item]);await a.poll();await b.poll();
  assert.equal(a.nodes.length+b.nodes.length,1);assert.equal(a.rings()+b.rings(),0);
});
test('hidden app waits until visible, and unauthorized response stops polling',async()=>{
  const h=harness();await tick();const before=h.requests.length;
  h.document.hidden=true;await h.poll();assert.equal(h.requests.length,before);
  h.document.hidden=false;h.reply([item]);h.events.visibilitychange();await tick();assert.equal(h.nodes.length,1);
  h.replies.push({ok:false,status:403});await h.poll();
  const count=h.requests.length;h.events.online();await tick();assert.equal(h.requests.length,count);
});
