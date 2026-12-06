const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const sandbox={module:{exports:{}}};
vm.runInNewContext(fs.readFileSync('public/js/wbs-cost-summary.js','utf8'),sandbox);
const ui=sandbox.module.exports;
test('negative and zero net ledgers remain visible without a planned budget',()=>{
  assert.match(ui.ledgerText({planned:0,actual:-5,pending:-2}),/실적 \$-5.00/);
  assert.match(ui.ledgerText({planned:0,actual:-5,pending:-2}),/승인 대기 \$-2.00/);
  assert.match(ui.ledgerText({planned:0,actual:0,pending:0}),/실적 \$0.00/);
  assert.equal(ui.ledgerText(null),'');
});
test('unknown or untrusted amounts are never presented as zero or HTML',()=>{
  assert.equal(ui.money('<img src=x>'),'확인 필요');
  assert.equal(ui.money(null),'확인 필요');
  assert.equal(ui.money(NaN),'확인 필요');
});

test('labor attribution is separate from ledger totals and keeps missing allocation visible',()=>{
  const data={amount:125,payroll_marked_paid_amount:125,payroll_approved_unpaid_amount:0,verified_allocation_count:1,ledger_linked_allocation_count:1,ledger_unlinked_allocation_count:0,stale_allocation_count:0,site_unallocated_timesheet_count:2,site_stale_timesheet_count:1,complete:false,note:'<img src=x>'};
  const html=ui.laborHtml(data);
  assert.match(html,/배분된 노무원가 · \$125.00/);
  assert.match(html,/현장 미배분 2건/);
  assert.match(html,/현장 근거 정정 1건/);
  assert.match(html,/급여 원장 지급처리/);
  assert.match(html,/&lt;img/);
  assert.doesNotMatch(html,/<img|총원가|합산 원가/);
  assert.equal(ui.laborHtml(undefined),'');
});
