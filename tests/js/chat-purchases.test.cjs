const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const source=fs.readFileSync(path.join(__dirname,'../../public/js/chat-purchases.js'),'utf8');
const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
function harness(){
  const handlers={},frame={src:null,getAttribute(){return this.src;},setAttribute(_,v){this.src=v;this.loads=(this.loads||0)+1;}},dialog={dataset:{roomId:'7'},showModal(){this.open=true;},close(){this.open=false;}};
  const document={getElementById:id=>id==='chat-purchase-dialog'?dialog:id==='chat-purchase-frame'?frame:{addEventListener:(kind,fn)=>{handlers[id]=fn;}},addEventListener:(kind,fn)=>{handlers[kind]=fn;}};
  const window={};vm.runInNewContext(source,{window,document});return {C:window.ChatPurchases,handlers,frame,dialog};
}
test('room purchase panel retains its draft when closed and reopened',()=>{
  const {handlers,frame,dialog}=harness();handlers['chat-purchase-new']();
  assert.equal(frame.src,'/attendance-app/purchase-requests?room_id=7&embedded=1');
  handlers['chat-purchase-close']();assert.equal(dialog.open,false);
  handlers['chat-purchase-new']();assert.equal(frame.loads,1);assert.equal(dialog.open,true);
});
test('purchase cards remain compact, escape product text and only link to permitted local request routes',()=>{
  const {C}=harness();
  const c={id:12,number:'PR-000012',title:'<script>bad</script>',quantity:10,unit:'EA',count:2,status:'요청됨',url:'javascript:alert(1)',print_url:'https://evil.test/print'};
  const html=C.card({id:30,sender:'요청자 <img>',purchaseCard:c},esc);
  assert.ok(html.includes('요청자 &lt;img&gt;'));assert.ok(!html.includes('<img>'));
  assert.ok(html.includes('&lt;script&gt;'));assert.ok(!html.includes('<script>'));assert.ok(!html.includes('<a '));assert.ok(!html.includes('ai-answer'));
  const linked=C.card({id:30,purchaseCard:{...c,url:'/attendance-app/purchase-requests?room_id=7&request=12',print_url:'/purchase-requests/12/print'}},esc);
  assert.ok(linked.includes('data-purchase-request="12"'));assert.ok(linked.includes('/purchase-requests/12/print'));
});

test('explicit source opens its own request and cards show specification and provenance',()=>{
  const {C,frame}=harness();C.openSource(42);
  assert.equal(frame.src,'/attendance-app/purchase-requests?room_id=7&embedded=1&source_message_id=42');
  const html=C.card({id:4,purchaseCard:{id:3,title:'Reducer',specification:'1-1/2 × 3/4',quantity:1,origin:{url:'/attendance-app/messages/7?focus=42'}}},esc);
  assert.match(html,/1-1\/2 × 3\/4/);assert.match(html,/요청 원문 보기/);
  assert.match(C.card({id:4,purchaseCard:{id:3}},esc),/별도 작성 신청서 · 연결된 원문 없음/);
});
