const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');

test('buyer quantity form preserves confirmed identity and groups each line together',async()=>{
  const calls=[];let modal;
  const row={id:12,version:3,actions:['resolve'],lines:[
    {id:5,name:'Coupling',manufacturer:'Test maker',model_number:'TEST-075',specification:'3/4 inch',product_url:'https://example.com/item',quantity:2,unit:'EA',product_confirmed:true},
    {id:6,name:'Other item',quantity:1,unit:'EA',product_confirmed:false}
  ]};
  const A={formModal:opts=>{modal=opts;},toast:()=>{},pageHeader:()=>'',table:()=>'',rowButton:()=>'',bindSearch:()=>{},notice:()=>''};
  const window={AdminUI:A,PurchaseRequests:{esc:String,uuid:()=> 'test-key',labels:{},api:async(url,method,body)=>{
    calls.push({url,method,body});return method==='POST'?{success:true}:url==='/12'?{request:row}:{rows:[],sites:[]};
  }}};
  vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../../public/js/admin-purchases.js'),'utf8'),{window,document:{getElementById:()=>({})}});
  await window.AdminPurchases.action(12,'resolve');
  assert.ok(!modal.fields.some(f=>['name_5','spec_5','manufacturer_5','model_5','url_5'].includes(f.name)));
  assert.equal(modal.fields.find(f=>f.name==='quantity_5').group,modal.fields.find(f=>f.name==='unit_5').group);
  const result=await modal.onSave({quantity_5:'7',unit_5:'EA',quantity_6:'1',unit_6:'EA',name_6:'Other item',manufacturer_6:'',model_6:'',spec_6:'',url_6:''});
  assert.equal(result.success,true);
  const sent=calls.find(c=>c.method==='POST').body.lines[0];
  assert.equal(sent.id,5);
  assert.equal(sent.quantity,7);
  assert.equal(sent.manufacturer,'Test maker');
  assert.equal(sent.model_number,'TEST-075');
  assert.equal(sent.product_confirmed,true);
});
