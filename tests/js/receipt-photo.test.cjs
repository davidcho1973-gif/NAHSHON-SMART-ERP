const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
function setup(width = 4000, height = 3000, options = {}) {
  let closed = false, decoded = 0, encoded;
  const window = {createImageBitmap: async () => {decoded++;if(options.decodeError) throw Error('decode');return {width,height,close(){closed=true;}};}};
  if(options.noDecoder) delete window.createImageBitmap;
  const document = {createElement(){const canvas={width:0,height:0,getContext(){return {fillRect(){},drawImage(){},getImageData(){if(options.pixelError)throw Error('pixels');return options.pixels || image(canvas.width,canvas.height,230);}};},toBlob(cb,type,quality){encoded={width:canvas.width,height:canvas.height,type,quality};cb(options.nullBlob?null:{size:options.bytes ?? 100000});}};return canvas;}};
  class File {constructor(parts,name,options){this.size=parts[0].size;this.name=name;Object.assign(this,options);}}
  vm.runInNewContext(fs.readFileSync('public/js/receipt-photo.js','utf8'),{window,document,File});
  return {...window.ReceiptPhoto,encoded:()=>encoded,closed:()=>closed,decoded:()=>decoded};
}
const photo=(name='IMG_1234.jpg')=>({type:'image/jpeg',size:4000000,name,lastModified:42});
function image(width,height,value=255){const data=new Uint8ClampedArray(width*height*4);for(let i=0;i<data.length;i+=4){data[i]=data[i+1]=data[i+2]=value;data[i+3]=255;}return {width,height,data};}
function ink(im,x,y,w,h,value=0){for(let yy=y;yy<y+h;yy++)for(let xx=x;xx<x+w;xx++){const p=(yy*im.width+xx)*4;im.data[p]=im.data[p+1]=im.data[p+2]=value;}}
function documentPixels(inverted=false){const im=image(384,256,inverted?20:245);for(let row=0;row<6;row++)for(let col=0;col<20;col++){const x=20+col*15,y=20+row*32,c=inverted?245:20;ink(im,x,y,2,13,c);ink(im,x,y,8,2,c);ink(im,x,y+6,6,2,c);ink(im,x,y+11,8,2,c);}return im;}

test('standard camera photo uses longest edge 2560 and JPEG quality 90',async()=>{
  for(const [w,h] of [[4032,3024],[3024,4032],[8000,2000]]){
    const s=setup(w,h),result=await s.prepare(photo(),{mode:'standard'});
    assert.equal(result.size,100000);assert.equal(Math.max(s.encoded().width,s.encoded().height),2560);
    assert.equal(s.encoded().quality,.90);assert.equal(s.closed(),true);assert.equal(s.getInfo(result).mode,'standard');
  }
});

test('existing receipt callers default to high quality, with no enlargement',async()=>{
  const s=setup(), result=await s.prepare(photo('receipt.jpg'));
  assert.equal(s.encoded().width,3840);assert.equal(s.encoded().height,2880);assert.equal(s.encoded().quality,.94);
  assert.equal(s.getInfo(result).mode,'document');assert.equal(result.lastModified,42);
  const small=setup(1000,700);await small.prepare(photo(),{mode:'document'});
  assert.equal(small.encoded().width,1000);assert.equal(small.encoded().height,700);
});

test('long receipt retains readable short edge and extreme dimensions stay bounded',async()=>{
  const s=setup(2000,7000);await s.prepare(photo());
  assert.equal(s.encoded().width,1600);assert.equal(s.encoded().height,5600);
  for(const [w,h] of [[3000,30000],[30000,3000],[16000,16000]]){
    const size=s.targetSize(w,h,'document');assert.ok(Math.max(size.width,size.height)<=8192);assert.ok(size.width*size.height<=3840*3840);
  }
});

test('original selection is byte-identical and never decodes or encodes',async()=>{
  const s=setup(),file=photo();assert.equal(await s.prepare(file,{mode:'original'}),file);assert.equal(s.decoded(),0);assert.equal(s.encoded(),undefined);
  assert.equal(s.getInfo(file).reason,'requested');
});

test('extremely long receipts preserve the original before allocating a text-damaging canvas',async()=>{
  for(const [width,height] of [[2000,20000],[20000,2000],[1000,12000]]){
    const s=setup(width,height),file=photo();
    assert.equal(await s.prepare(file,{mode:'document'}),file);
    assert.equal(s.getInfo(file).reason,'long-document-original');
    assert.equal(s.encoded(),undefined);assert.equal(s.closed(),true);
  }
});

test('unsupported, small, failed and larger encodings preserve the source',async()=>{
  for(const file of [{type:'application/pdf',size:4000000},{type:'image/heic',size:4000000},{type:'image/jpeg',size:1000}]){
    const s=setup();assert.equal(await s.prepare(file),file);assert.equal(s.decoded(),0);
  }
  for(const opts of [{bytes:5000000},{nullBlob:true},{decodeError:true},{noDecoder:true}]){
    const s=setup(4000,3000,opts),file=photo();assert.equal(await s.prepare(file),file);
    if(!opts.decodeError&&!opts.noDecoder)assert.equal(s.closed(),true);
  }
});

test('automatic mode protects receipt/label names, long images and unreadable detector inputs',async()=>{
  for(const name of ['receipt-1.jpg','제품 라벨.jpg','factura.jpg','serial-number.png']){
    const s=setup(),out=await s.prepare(photo(name),{mode:'auto'});assert.equal(s.getInfo(out).mode,'document');assert.equal(s.encoded().quality,.94);
  }
  const long=setup(2000,7000),out=await long.prepare(photo(),{mode:'auto'});assert.equal(long.getInfo(out).reason,'long-image');
  const unavailable=setup(4000,3000,{pixelError:true}),kept=await unavailable.prepare(photo(),{mode:'auto'});assert.equal(unavailable.getInfo(kept).mode,'document');assert.equal(unavailable.getInfo(kept).reason,'analysis-unavailable');
});

test('local pixel classifier finds text without filename hints, including light letters',()=>{
  const s=setup();assert.equal(s.classifyPixels(documentPixels()),'document');assert.equal(s.classifyPixels(documentPixels(true)),'document');
  const source=documentPixels(),rotated=image(source.height,source.width);
  for(let y=0;y<source.height;y++)for(let x=0;x<source.width;x++){
    const p=(y*source.width+x)*4,q=(x*rotated.width+source.height-y-1)*4;
    rotated.data.set(source.data.subarray(p,p+4),q);
  }
  assert.equal(s.classifyPixels(rotated),'document');
  assert.equal(s.classifyPixels(image(384,256,210)),'standard');assert.equal(s.classifyPixels({width:5000,height:5000}),'unknown');
});

test('automatic ordinary scene uses standard while text-like label uses high quality',async()=>{
  const normal=setup(),ordinary=await normal.prepare(photo(),{mode:'auto'});assert.equal(normal.getInfo(ordinary).mode,'standard');assert.equal(normal.encoded().width,2560);
  const label=setup(4000,3000,{pixels:documentPixels()}),output=await label.prepare(photo(),{mode:'auto'});assert.equal(label.getInfo(output).reason,'text-like');assert.equal(label.encoded().width,3840);
});

test('smooth colored photo and disconnected fine noise do not become a text document',()=>{
  const s=setup(),scene=image(384,256);let seed=123;
  for(let y=0;y<scene.height;y++)for(let x=0;x<scene.width;x++){seed=(1664525*seed+1013904223)>>>0;const p=(y*scene.width+x)*4;scene.data[p]=30+Math.floor(x/3)+(seed%11);scene.data[p+1]=80+Math.floor(y/3);scene.data[p+2]=120+Math.floor(x/5);}
  assert.equal(s.classifyPixels(scene),'standard');
  const noise=image(384,256);for(let y=0;y<256;y+=3)for(let x=0;x<384;x+=3)ink(noise,x,y,1,1,0);
  assert.equal(s.classifyPixels(noise),'standard');
});

test('ambiguous dense texture stops component grouping and conservatively retains high quality',async()=>{
  const pixels=image(768,768);
  for(let y=0;y<760;y+=10)for(let x=0;x<760;x+=6)ink(pixels,x,y,2,6,0);
  const s=setup(4000,3000,{pixels});assert.equal(s.classifyPixels(pixels),'unknown');
  const output=await s.prepare(photo(),{mode:'auto'});
  assert.equal(s.getInfo(output).mode,'document');assert.equal(s.encoded().quality,.94);
});
