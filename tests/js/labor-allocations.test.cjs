const {test}=require('node:test');
const assert=require('node:assert/strict');
const sandbox={module:{exports:{}}};
require('node:vm').runInNewContext(require('node:fs').readFileSync(require('node:path').join(__dirname,'../../public/js/labor-allocations.js'),'utf8'),sandbox);
const ui=sandbox.module.exports;
const row={timesheet_id:1,employee_name:'<img src=x onerror=alert(1)>',date:'2026-12-01',regular_minutes:480,overtime_minutes:120,status:'approved',allocation_status:'unallocated',remaining_regular_minutes:480,remaining_overtime_minutes:120,revisions:[]};
test('untrusted names and WBS options are escaped',()=>{const html=ui.card(row,{wbs:[],can_view_money:false});assert.ok(html.includes('&lt;img'));assert.ok(!html.includes('<img'));assert.ok(ui.lineHtml({},[{id:2,wbs_code:'<b>',name:'" bad'}],false).includes('&lt;b&gt;'));});
test('time manager has no amount input or approval control',()=>{const html=ui.card(row,{wbs:[],can_view_money:false,can_approve:false});assert.ok(!html.includes('name="amount"'));assert.ok(!html.includes('data-approve'));});
test('fixed pay offers explicit amount and approved time basis with payment boundary',()=>{const html=ui.card({...row,payroll:{id:9,pay_type:'salary',currency:'USD',gross_pay:275,allocated_amount:0,unallocated_amount:275,expenses:[]}}, {wbs:[],can_view_money:true,can_edit_money:true});assert.ok(html.includes('name="amount"'));assert.ok(html.includes('approved_time'));assert.ok(html.includes('별도 비용으로 합산하지 않습니다'));});
test('browser initialization loads scoped rows and registers draft/approval handlers',async()=>{
  const elements={};for(const id of ['labor-site','labor-date','labor-list','labor-filter','labor-message'])elements[id]={value:'',innerHTML:'',textContent:'',events:{},addEventListener(name,fn){this.events[name]=fn;}};
  const context={URLSearchParams,location:{search:'?site_id=2&date=2026-12-01'},document:{getElementById:id=>elements[id],querySelector:()=>({content:'token'})},fetch:async()=>({ok:true,json:async()=>({sites:[{id:2,name:'현장'}],site_id:2,rows:[],wbs:[]})})};
  require('node:vm').runInNewContext(require('node:fs').readFileSync(require('node:path').join(__dirname,'../../public/js/labor-allocations.js'),'utf8'),context);
  await new Promise(resolve=>setImmediate(resolve));
  assert.equal(elements['labor-message'].textContent,'확인되었습니다.');
  assert.equal(typeof elements['labor-list'].events.submit,'function');
  assert.equal(typeof elements['labor-list'].events.input,'function');
  assert.ok(elements['labor-list'].innerHTML.includes('근태가 없습니다'));
});
