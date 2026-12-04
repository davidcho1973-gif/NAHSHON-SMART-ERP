const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
function harness(result){
 const nodes=new Map(),calls=[];let edited=[];
 const node=id=>{if(!nodes.has(id))nodes.set(id,{id,value:'',hidden:false,disabled:false,children:[],classList:{toggle(){}},append(x){this.children.push(x)},replaceChildren(){this.children=[]},setAttribute(k,v){this[k]=v},scrollIntoView(){},focus(){},querySelectorAll(){return this.id==='pr-candidates'?[this.choice||(this.choice={dataset:{candidate:'0'}})]:[]}});return nodes.get(id)};
 const P={esc:String,uuid:()=> 'key',safeUrl:u=>/^https?:\/\//.test(u||'')?u:'',editLinesHtml:ls=>{edited=ls;return ''},readEditedLines:()=>edited,candidateLine:c=>({name:c.product,model_number:c.model_number,product_url:c.url,quantity:null,product_confirmed:false}),api:async(path,method,body)=>{calls.push({path,method,body});return path==='/analyze'?{result}: {sites:[{id:3,name:'Test site'}],can_request:true,rows:[]}}};
 vm.runInNewContext(fs.readFileSync('public/js/purchase-requests-mobile.js','utf8'),{window:{PurchaseRequests:P,purchaseRequestConfig:{userId:1},addEventListener(){}},document:{getElementById:node,createElement:t=>({...node('new-'+Math.random()),tag:t})},URLSearchParams,FormData,localStorage:{getItem(){return null}},navigator:{},Date,setTimeout,clearTimeout});
 return {node,calls,get lines(){return edited}};
}
test('Gemini link reading sends link mode and keeps selected product editable and unconfirmed',async()=>{
 const h=harness({engine:'gemini',candidates:[{product:'Coupling',model_number:'ABC',url:'https://example.com/product'}],sources:[{url:'https://example.com/product',title:'Maker'}],search_entry_html:'<div>Google</div>'});
 await new Promise(setImmediate);h.node('pr-product-link').value='https://example.com/product';
 await h.node('pr-link-read').onclick();
 const req=h.calls.find(c=>c.path==='/analyze');assert.equal(req.body.get('mode'),'link');assert.equal(req.body.get('product_url'),'https://example.com/product');
 h.node('pr-candidates').choice.onclick();assert.equal(h.lines[0].model_number,'ABC');assert.equal(h.lines[0].product_confirmed,false);assert.equal(h.lines[0].quantity,null);
 const frame=h.node('pr-research-sources').children.find(c=>c.tag==='iframe');assert.ok(frame);assert.ok(!frame.sandbox.includes('allow-scripts'));assert.ok(!frame.sandbox.includes('allow-same-origin'));assert.ok(frame.srcdoc.includes('default-src'));
 assert.equal(h.calls.filter(c=>c.method==='POST').length,1);
});
test('direct link attachment works without AI and rejects script URLs',async()=>{
 const h=harness({});await new Promise(setImmediate);
 h.node('pr-product-link').value='javascript:alert(1)';h.node('pr-link-add').onclick();assert.equal(h.lines.length,0);
 h.node('pr-product-link').value='https://example.com/prior-purchase';h.node('pr-link-add').onclick();assert.equal(h.lines[0].product_url,'https://example.com/prior-purchase');assert.equal(h.lines[0].product_confirmed,false);assert.equal(h.calls.filter(c=>c.method==='POST').length,0);
});
test('refining search preserves previously selected product lines',async()=>{
 const h=harness({candidates:[],sources:[]});await new Promise(setImmediate);h.node('pr-product-link').value='https://example.com/p';h.node('pr-link-add').onclick();h.node('pr-input').value='reducer';h.node('pr-search-followup').value='black iron only';h.node('pr-search-again').onclick();await new Promise(setImmediate);
 const req=h.calls.find(c=>c.path==='/analyze');assert.equal(req.body.get('mode'),'search');assert.ok(req.body.get('text').includes('black iron only'));assert.equal(h.lines.length,1);
});

