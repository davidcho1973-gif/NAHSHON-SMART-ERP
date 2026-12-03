const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

class Payload {
  constructor(files) { this.files = files; this.clientId = 'stable-retry-id'; }
  getAll() { return this.files; }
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
