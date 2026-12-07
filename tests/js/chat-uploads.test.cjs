const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

class Payload {
  constructor(files) { this.files = files; this.clientId = 'stable-retry-id'; }
  getAll() { return this.files; }
  get(key) { return key === 'receipt_intake' ? this.receiptIntake : null; }
  delete() { this.files = []; }
  append(key, file) { this.files.push(file); }
}
function setup(prepare) {
  const requests = [];
  class XHR {
    constructor() { this.upload = {}; requests.push(this); }
    open(method, url) { this.url = url; } setRequestHeader() {}
    send(payload) { this.payload = payload; }
  }
  const window = {ReceiptPhoto:{prepare}};
  vm.runInNewContext(fs.readFileSync('public/js/chat-uploads.js','utf8'), {window, document:{addEventListener(){}}, XMLHttpRequest:XHR});
  return {uploads:window.ChatUploads, requests};
}
test('prepared photos shrink payload and are reused unchanged on network retry', async () => {
  let calls = 0;
  const compressed = {name:'photo.jpg',size:400000};
  const s = setup(async file => { calls++; return compressed; });
  const original = {name:'photo.jpg',size:4000000};
  for (let attempt=0;attempt<2;attempt++) {
    const payload = new Payload([original]);
    const sizes = await s.uploads.preparePayload(payload, false);
    assert.equal(sizes.before,4000000); assert.equal(sizes.after,400000);
    assert.equal(payload.files[0],compressed); assert.equal(payload.clientId,'stable-retry-id');
  }
  assert.equal(calls,1);
});
test('original mode and decoding failure retain exact source files', async () => {
  let calls=0; const s=setup(async()=>{calls++;throw Error('unsupported decoder');});
  const original={name:'camera.heic',size:2000000};
  const a=new Payload([original]); await s.uploads.preparePayload(a,true);
  assert.equal(a.files[0],original);assert.equal(calls,0);
  const b=new Payload([original]);await s.uploads.preparePayload(b,false);assert.equal(b.files[0],original);
});

test('four selected photos are sent in one request with one stable message identity', async () => {
  const s=setup(async file=>file);
  const files=Array.from({length:4},(_,i)=>({name:`photo-${i}.jpg`,size:100}));
  const payload=new Payload(files);
  const pending=s.uploads.send({action:'/messages/25'},payload,'csrf',{});
  await new Promise(r=>setImmediate(r));
  assert.equal(s.requests.length,1);
  assert.equal(s.requests[0].payload.files.length,4);
  assert.equal(s.requests[0].payload.clientId,'stable-retry-id');
  s.requests[0].status=200;s.requests[0].responseText='{"success":true,"id":90}';s.requests[0].onload();
  assert.equal((await pending).id,90);
});

test('high quality never reuses an automatic compressed copy and retries reuse the chosen quality', async () => {
  const calls=[];
  const s=setup(async(file,{mode})=>{calls.push(mode);return {name:file.name,size:mode==='document'?900000:400000};});
  const source={name:'IMG_123.jpg',type:'image/jpeg',size:4000000};
  const auto=new Payload([source]);await s.uploads.preparePayload(auto,'auto');
  const high=new Payload([source]);await s.uploads.preparePayload(high,'document');
  const retry=new Payload([source]);await s.uploads.preparePayload(retry,'document');
  const original=new Payload([source]);await s.uploads.preparePayload(original,'original');
  assert.deepEqual(calls,['auto','document']);assert.equal(auto.files[0].size,400000);
  assert.equal(high.files[0].size,900000);assert.equal(retry.files[0],high.files[0]);assert.equal(original.files[0],source);
});

test('receipt intake forces high quality even for anonymous camera files, unless original is selected', async () => {
  const calls=[];const s=setup(async(file,{mode})=>{calls.push(mode);return {...file,size:500000};});
  const source={name:'IMG_123.jpg',type:'image/jpeg',size:4000000};
  const receipt=new Payload([source]);receipt.receiptIntake='1';await s.uploads.preparePayload(receipt,'auto');
  assert.deepEqual(calls,['document']);
  const original=new Payload([source]);original.receiptIntake='1';await s.uploads.preparePayload(original,'original');
  assert.equal(original.files[0],source);assert.equal(calls.length,1);
});
test('decoding multiple large photos is bounded to one at a time', async () => {
  let running=0,peak=0;
  const s=setup(async file=>{running++;peak=Math.max(peak,running);await new Promise(r=>setImmediate(r));running--;return file;});
  await Promise.all([s.uploads.preparePayload(new Payload([{name:'a',size:10}]),false),s.uploads.preparePayload(new Payload([{name:'b',size:10}]),false)]);
  assert.equal(peak,1);
});
test('upload progress is visible, and HTTP errors never become a saved message', async () => {
  const s=setup(async file=>file), status={};
  const result=s.uploads.send({action:'/messages/1'},new Payload([]),'csrf',status);
  await new Promise(r=>setImmediate(r));
  const xhr=s.requests[0];xhr.upload.onprogress({lengthComputable:true,loaded:5,total:10});
  assert.match(status.textContent,/50%/);assert.equal(status.hidden,false);
  xhr.status=413;xhr.responseText='';xhr.onload();
  await assert.rejects(result,/전체 용량/);
});

test('camera capture appends to existing files, cancellation preserves queue, and upload lock blocks additions', () => {
  const element = () => ({children:[],style:{},dataset:{},files:[],value:'',
    addEventListener(name,fn){this[name]=fn;},setAttribute(){},append(...items){this.children.push(...items);},
    replaceChildren(){this.children=[];},querySelectorAll(){return [];},click(){this.clicked=true;}});
  const input=element(),camera=element(),button=element(),picked=element(),textInput=element(),form=element();
  const receiptMode=element(),receiptCamera=element(),receiptFiles=element(),receiptMenu=element();receiptMode.value='0';
  const controls={'[data-chat-camera-input]':camera,'[data-chat-camera]':button,'[data-receipt-mode]':receiptMode,
    '[data-receipt-camera-input]':receiptCamera,'[data-receipt-files-input]':receiptFiles,
    '[data-receipt-camera]':element(),'[data-receipt-files]':element(),'[data-compose-menu]':receiptMenu};
  form.querySelector=selector=>controls[selector]||null;
  class DataTransfer {constructor(){this.files=[];this.items={add:file=>this.files.push(file)};}}
  const window={ReceiptPhoto:{prepare:async f=>f},alert(){}};
  const document={createElement:element,createTextNode:text=>text,addEventListener(){}};
  vm.runInNewContext(fs.readFileSync('public/js/chat-uploads.js','utf8'),{window,document,DataTransfer,URL:{createObjectURL:()=> 'blob:test',revokeObjectURL(){}}});
  const state=window.ChatUploads.bind(form,input,picked,textInput);
  const file={name:'drawing.pdf',size:10,type:'application/pdf',lastModified:1};
  const photo={name:'capture.jpg',size:100,type:'image/jpeg',lastModified:2};
  input.files=[file];input.change();button.click();assert.equal(camera.clicked,true);
  camera.files=[photo];camera.change();assert.equal(input.files.length,2);assert.equal(input.files[0],file);assert.equal(camera.value,'');
  camera.files=[];camera.change();assert.equal(input.files.length,2);
  state.lock(true);camera.files=[{...photo,name:'second.jpg'}];camera.change();assert.equal(input.files.length,2);
  state.lock(false);receiptFiles.files=[];receiptFiles.change();assert.equal(receiptMode.value,'0');
  receiptMenu.open=true;
  receiptFiles.files=[{...photo,name:'receipt.jpg'}];receiptFiles.change();assert.equal(receiptMode.value,'1');assert.equal(input.files.length,3);assert.equal(receiptMenu.open,false);
  state.clear();assert.equal(receiptMode.value,'0');
});
