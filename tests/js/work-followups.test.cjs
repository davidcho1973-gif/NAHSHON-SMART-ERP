const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const sandbox={module:{exports:{}}};
vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../../public/js/work-followups.js'),'utf8'),sandbox);
const UI=sandbox.module.exports;

test('a completion claim remains active with its next verification, not a completed badge',()=>{
  const row={id:1,title:'리프트 반납',status:'verification',next_action:'반납 인수증 확인',next_check_at:'2026-12-06T14:00:00Z'};
  const html=UI.cardHtml(row);
  assert.match(html,/완료 근거 확인 중/);
  assert.match(html,/반납 인수증 확인/);
  assert.match(html,/다음 확인/);
  assert.doesNotMatch(html,/추적을 종료했습니다/);
  assert.equal(JSON.stringify(UI.counts([row])),JSON.stringify({active:1,attention:1,completed:0}));
  assert.equal(UI.filtered([row],'active').length,1);
});

test('verified completion stops displaying a next reminder or update form',()=>{
  const row={id:2,title:'자재 입고',status:'completed',next_check_at:'2026-12-06T14:00:00Z',events:[{kind:'verified',message:'입고 수량 대조',evidence_ref:'receipt:5',created_at:'2026-12-05T14:00:00Z'}]};
  const html=UI.cardHtml(row);
  assert.match(html,/완료 근거 확인을 마쳐 추적을 종료했습니다/);
  assert.match(html,/receipt:5/);
  assert.doesNotMatch(html,/다음 확인 ·/);
  assert.doesNotMatch(html,/wf-observation/);
  assert.equal(UI.filtered([row],'active').length,0);
});

test('source and AI text cannot inject markup, event handlers, or external source links',()=>{
  const malicious='<img src=x onerror="alert(1)">';
  const row={id:'1" onclick="evil()',title:malicious,status:'waiting',next_action:malicious,source_url:'javascript:alert(1)',events:[{message:malicious,evidence_ref:malicious}]};
  const html=UI.cardHtml(row);
  assert.doesNotMatch(html,/<img/);
  assert.doesNotMatch(html,/href="javascript/);
  assert.match(html,/&lt;img/);
  assert.equal(UI.safeLink('//evil.example'),'');
  assert.equal(UI.safeLink('/\\evil.example'),'');
  assert.equal(UI.safeLink('https://evil.example'),'');
  assert.equal(UI.safeLink('/purchase-requests/2'),'/purchase-requests/2');
});

test('sample results distinguish simulated time and do not invent completion when missing',()=>{
  const empty=UI.demoHtml({});
  assert.match(empty,/완료 여부를 확인할 수 없습니다/);
  const html=UI.demoHtml({steps:[{scenario:'구매',stage:'무응답',status:'attention',next_action:'책임자 확인',next_check_at:'2026-12-06T14:00:00Z'},{scenario:'장비',stage:'반납 보고',status:'verification',next_action:'회수 증빙 확인'}],ai_results:{text:'<script>evil()</script>'}});
  assert.match(html,/시뮬레이션 시간/);
  assert.match(html,/책임자 확인/);
  assert.match(html,/완료 근거 확인 중/);
  assert.doesNotMatch(html,/<script>/);
});

test('only a responsible person can explicitly confirm eligible work after a claim',()=>{
  sandbox.workFollowupConfig={userId:7};
  const row={id:3,status:'verification',source_type:'manual',owner_id:7,title:'확인'};
  assert.match(UI.cardHtml(row),/option value="confirm_completion"/);
  assert.match(UI.cardHtml(row),/직접 확인한 완료 근거/);
  assert.doesNotMatch(UI.cardHtml({...row,source_type:'purchase_request'}),/option value="confirm_completion"/);
  assert.doesNotMatch(UI.cardHtml({...row,owner_id:8}),/option value="confirm_completion"/);
  assert.doesNotMatch(UI.cardHtml({...row,status:'waiting'}),/option value="confirm_completion"/);
  delete sandbox.workFollowupConfig;
});


test('material quantities stay per product and receipt costs are not presented as installed progress', () => {
  const html = UI.materialsHtml({available:true,groups:[{label:'<img src=x>',lines:[{request_id:2,form_number:'PR-000002',name:'리듀서',requested:10,ordered:10,received:6,remaining:4,unit:'개',receipts:[{receipt_id:1,quantity:6,known_line_amount:30,currency:null,finance_status:'pending'}]}]}]});
  assert.ok(html.includes('요청 10 / 발주 10 / 입고 6 / 미확보 4 개'));
  assert.ok(html.includes('재무 검토 대기'));
  assert.ok(html.includes('통화 확인 필요'));
  assert.ok(html.includes('입고 수량은 시공 완료율이 아닙니다'));
  assert.ok(!html.includes('<img'));
});

test('finance reconciliation is exposed only for authorized purchase reconciliation cards',()=>{
  const row={id:8,status:'verification',stage:'finance_reconciliation',source_type:'purchase_request',can_reconcile_finance:true};
  assert.match(UI.cardHtml(row),/wf-finance-open/);
  for(const change of [{can_reconcile_finance:false},{can_reconcile_finance:'true'},{source_type:'manual'},{stage:'finance_review'},{status:'completed'}]) assert.doesNotMatch(UI.cardHtml({...row,...change}),/wf-finance-open/);
});

test('finance candidates are not preselected and denied or mismatched evidence cannot be submitted',()=>{
  const receipt={id:3,amount:30,currency:'USD',candidates:[{id:7,eligible:false,reason:'금액 불일치',preview_token:'a'.repeat(64)}]};
  const html=UI.financeHtml({can_reconcile:true,receipts:[receipt]});
  assert.match(html,/금액 불일치/);
  assert.match(html,/required disabled/);
  assert.match(html,/type="submit" disabled/);
  assert.doesNotMatch(html,/ checked/);
  assert.throws(()=>UI.financePayload(receipt,receipt.candidates[0],'송장 수량과 금액 대조',true));
  assert.doesNotMatch(UI.financeHtml({can_reconcile:false,receipts:[receipt]}),/경비 #7/);
});

test('finance confirmation requires a current preview token, explicit attestation and concrete note',()=>{
  const receipt={id:3},candidate={id:7,eligible:true,preview_token:'a'.repeat(64)};
  assert.throws(()=>UI.financePayload(receipt,candidate,'송장 수량과 금액 대조',false));
  assert.throws(()=>UI.financePayload(receipt,candidate,'확인',true));
  assert.throws(()=>UI.financePayload(receipt,{...candidate,preview_token:''},'송장 수량과 금액 대조',true));
  assert.equal(JSON.stringify(UI.financePayload(receipt,candidate,' 송장 A-1, 리듀서 6개 및 $30 대조 ',true)),JSON.stringify({receipt_id:3,expense_id:7,preview_token:'a'.repeat(64),note:'송장 A-1, 리듀서 6개 및 $30 대조',currency_confirmed:'USD'}));
});

test('finance receipt and candidate evidence is escaped and unknown currency is explicit',()=>{
  const html=UI.financeHtml({can_reconcile:true,receipts:[{id:3,vendor:'<img src=x onerror=alert(1)>',amount:null,currency:null,candidates:[{id:7,eligible:false,project_name:'<script>x</script>',reason:'<b>unsafe</b>'}]}]});
  assert.doesNotMatch(html,/<img|<script|<b>unsafe/);
  assert.match(html,/통화 미확인/);
  assert.match(html,/&lt;img/);
  assert.match(UI.financeHtml({can_reconcile:true,receipts:[{id:3}]}),/후보가 없습니다/);
});

test('finance comparison shows actual item quantities and only safe internal evidence links',()=>{
  const html=UI.financeHtml({can_reconcile:true,receipts:[{id:3,lines:[{name:'Reducer <1>',quantity:6,unit:'EA'}],source_url:'/receipts/3',candidates:[{id:7,eligible:false,source_url:'javascript:alert(1)',lines:[{name:'Reducer',quantity:4,unit:'EA'}]}]}]});
  assert.match(html,/Reducer &lt;1&gt; · 6 EA/);
  assert.match(html,/Reducer · 4 EA/);
  assert.match(html,/href="\/receipts\/3"/);
  assert.doesNotMatch(html,/href="javascript/);
});


test('USD attestation is explicit while receipt currency stays unknown and candidate currency is canonical',()=>{
  const html=UI.financeHtml({can_reconcile:true,receipts:[{id:3,amount:30,currency:null,candidates:[{id:7,amount:30,currency:'USD',description:'원본 <송장> 확인',eligible:true,preview_token:'a'.repeat(64)}]}]});
  assert.match(html,/입고 금액 30 \(통화 미확인\)/);
  assert.match(html,/경비 #7 · 30 USD/);
  assert.match(html,/동일 거래이며 모두 USD임/);
  assert.match(html,/원본 &lt;송장&gt; 확인/);
});

test('operational check failures are visible and untrusted detail is escaped',()=>{
  const html=UI.operationalChecksHtml({material_return:{at:'2026-12-05T14:00:00Z',visited:2,failed:1,message:'<img src=x onerror=alert(1)>'},unknown:{message:'secret'}});
  assert.match(html,/자재 반품·정산/);
  assert.match(html,/확인 필요 1건/);
  assert.match(html,/&lt;img/);
  assert.doesNotMatch(html,/<img|secret/);
});

test('canonical operational records never offer manual completion override',()=>{
  sandbox.workFollowupConfig={userId:1};
  for (const source_type of ['material_return','labor_allocation','receipt_inbox']) {
    assert.doesNotMatch(UI.cardHtml({id:1,owner_id:1,status:'verification',source_type,events:[]}),/value="confirm_completion"/);
  }
});
