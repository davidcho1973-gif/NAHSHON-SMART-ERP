const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict'),{test}=require('node:test');
const source=fs.readFileSync('resources/views/document-intelligence/index.blade.php','utf8');
const code=source.slice(source.indexOf('const VIEWER_IMAGES='),source.indexOf('const VIEWER_INLINE='));
function node(tag){const classes=new Set();return {tag,children:[],attributes:{},classList:{toggle(c){if(classes.has(c)){classes.delete(c);return false;}classes.add(c);return true;}},appendChild(c){this.children.push(c)},replaceChildren(){this.children=[]},setAttribute(k,v){this.attributes[k]=v}};}
test('receipt previews fit initially and toggle original size with mouse and keyboard',()=>{
 const context={document:{createElement:node}};vm.createContext(context);vm.runInContext(code,context);
 const host=node('div');context.mountDocumentPreview(host,{extension:'JPG',previewUrl:'/authorized/receipt',fileName:'Receipt'});
 const stage=host.children[0],image=stage.children[0];assert.equal(image.tag,'img');assert.equal(image.src,'/authorized/receipt');assert.equal(image.attributes['aria-pressed'],'false');
 image.onclick();assert.equal(image.attributes['aria-pressed'],'true');let prevented=false;image.onkeydown({key:'Enter',preventDefault(){prevented=true}});assert.ok(prevented);assert.equal(image.attributes['aria-pressed'],'false');
 context.mountDocumentPreview(host,{extension:'pdf',previewUrl:'/authorized/pdf'});assert.equal(host.children.length,1);assert.equal(host.children[0].tag,'iframe');
});
