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
