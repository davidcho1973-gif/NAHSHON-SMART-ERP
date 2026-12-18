const { chromium, expect } = require('@playwright/test');
const fs = require('node:fs'), assert = require('node:assert/strict');
(async () => {
    const browser = await chromium.launch({ headless: true, channel: process.env.ERP_TEST_BROWSER_CHANNEL || undefined, args: ['--enable-unsafe-swiftshader'] });
    try {
        const page = await browser.newPage({ viewport: { width: 1500, height: 1000 } }), errors = [], writes = [];
        page.on('pageerror', e => errors.push(e.message));
        const jpeg = await page.evaluate(() => { const c=document.createElement('canvas');c.width=1024;c.height=512;const x=c.getContext('2d');x.fillStyle='#164e63';x.fillRect(0,0,512,512);x.fillStyle='#be123c';x.fillRect(512,0,512,512);x.fillStyle='#fff';x.font='40px sans-serif';x.fillText('SYNTHETIC CAMERA TEST',200,240);return c.toDataURL('image/jpeg').split(',')[1]; });
        const style = {color:'#38bdf8',opacity:.4,width:2,size:1,pattern:'solid',locked:false};
        const pin={...style,id:'camera-mark',kind:'pin',points:[{x:20,y:20}],text:'C-01'}, pipe={...style,id:'pipe-mark',kind:'pen',points:[{x:0,y:0},{x:70,y:0}],text:'P-01'};
        const drawing = { id:9,title:'SYNTHETIC CAPTURE TEST',site_id:1,revision:2,canManage:true,canExport:true,snapshotToken:'a'.repeat(64),dxf:fs.readFileSync('tests/Fixtures/cad-line.dxf','utf8'),markups:[pin,pipe],workspace:{measurement:{unit:'m',metersPerUnit:1,source:'declared'}} };
        const points=[{id:'point-1',markupId:pin.id,title:'C-01',present:true,needsReview:false}];
        const captures=[{id:'photo-1',pointId:'point-1',capturedAt:'2026-12-17T16:00:00Z',capturedLocal:'2026-12-17T11:00',timeZone:'America/New_York',imageUrl:'/panorama.jpg',originalUrl:'/original.jpg',width:1024,height:512},{id:'photo-old',pointId:'point-1',capturedAt:'2026-12-16T16:00:00Z',capturedLocal:'2026-12-16T11:00',timeZone:'America/New_York',imageUrl:'/panorama.jpg',originalUrl:'/original.jpg',width:1024,height:512}];
        let seg={id:'segment-1',markupId:pipe.id,title:'P-01',present:true,needsReview:false,status:'unknown',version:1,captureId:null,yaw:null,pitch:null,note:null,observedOn:null,confirmedBy:null,confirmedAt:null};
        const history=[]; let rejectNext=false;
        const assets=['polygon-clipping','pannellum','cad-core','cad-fidelity','cad-reference','cad-markup','cad-markup-geometry','cad-markup-workbench','cad-recovery','cad-print','cad-review','cad-review-workbench','cad-workflow','cad-capture','cad-packets','cad-markup-tools','cad-editor'];
        const html=fs.readFileSync('resources/views/cad/index.blade.php','utf8').replace(/<script[^>]*>[\s\S]*?<\/script>/g,'').replace(/<link[^>]*>/g,'').replaceAll('{{ csrf_token() }}','synthetic').replaceAll('{{ auth()->id() }}','synthetic-capture').replace('</head>','<link rel="stylesheet" href="/cad-editor.css"><link rel="stylesheet" href="/cad-capture.css"><link rel="stylesheet" href="/pannellum.css"></head>').replace('</body>',assets.map(n=>`<script src="/${n}.js"></script>`).join('')+'</body>');
        await page.route('https://synthetic.test/**', async route => {
            const req=route.request(), p=new URL(req.url()).pathname, method=req.method(), base='/admin-api/cad/9/capture';let data;
            if(p==='/cad')return route.fulfill({contentType:'text/html',body:html});
            if(p.endsWith('.css'))return route.fulfill({contentType:'text/css',body:fs.readFileSync(p==='/pannellum.css'?'public/vendor/pannellum/pannellum.css':'public/css'+p,'utf8')});
            if(p==='/polygon-clipping.js'||p==='/pannellum.js')return route.fulfill({contentType:'text/javascript',body:fs.readFileSync('public/vendor/'+p.slice(1,-3)+p,'utf8')});
            if(/^\/cad-[a-z-]+\.js$/.test(p))return route.fulfill({contentType:'text/javascript',body:fs.readFileSync('public/js'+p,'utf8')});
            if(p==='/panorama.jpg'||p==='/original.jpg')return route.fulfill({contentType:'image/jpeg',body:Buffer.from(jpeg,'base64')});
            if(p==='/admin-api/cad/capabilities')data={dwgRead:false,dwgWrite:false};
            else if(p==='/admin-api/cad')data={sites:[{id:1,name:'SYNTHETIC'}],drawings:[drawing],canManage:true};
            else if(p==='/admin-api/cad/9')data=drawing;
            else if(p===base)data={points,captures,segments:[seg],canManage:true,revision:drawing.revision};
            else if(p===base+'/photos' && method==='POST'){
                const body=req.postDataBuffer().toString('latin1');assert.ok(body.includes('America/New_York'));assert.ok(body.includes('2026-12-18T09:30'));assert.ok(body.includes('point-1'));
                data={...captures[0],id:'photo-uploaded',capturedAt:'2026-12-18T14:30:00Z',capturedLocal:'2026-12-18T09:30'};captures.push(data);
            }else if(p===base+'/segments/segment-1' && method==='PUT'){
                const b=req.postDataJSON();if(rejectNext){rejectNext=false;return route.fulfill({status:409,contentType:'application/json',body:JSON.stringify({message:'다른 담당자가 변경했습니다. 상태를 새로고침하세요.'})});}writes.push(b);assert.equal(b.version,seg.version);assert.equal(b.captureId,'photo-1');assert.equal(b.observedOn,'2026-12-17');assert.equal(b.reviewed,true);assert.ok(Number.isFinite(b.yaw));assert.ok(Number.isFinite(b.pitch));
                seg={...seg,...b,version:seg.version+1,confirmedBy:'QA',confirmedAt:'2026-12-18T12:00:00Z'};history.unshift({...seg});data=seg;
            }else if(p===base+'/segments/segment-1/history')data={items:history};
            else return route.fulfill({status:404,contentType:'application/json',body:JSON.stringify({message:'Unhandled synthetic path '+p})});
            return route.fulfill({contentType:'application/json',body:JSON.stringify(data)});
        });
        await page.goto('https://synthetic.test/cad?drawing_id=9');
        await expect(page.locator('#cc-open')).toBeEnabled(); await page.locator('#cc-open').click();
        await expect(page.locator('#cc-point option')).toHaveCount(2);
        // Click the painted camera point itself: captured photo must open without moving the pin.
        const cameraPixel=await page.locator('#canvas').evaluate(c=>{const d=c.getContext('2d').getImageData(0,0,c.width,c.height).data;let x=0,y=0,n=0;for(let i=0;i<d.length;i+=4)if(d[i]===8&&d[i+1]===145&&d[i+2]===178){x+=(i/4)%c.width;y+=Math.floor(i/4/c.width);n++;}return {x:x/n*c.clientWidth/c.width,y:y/n*c.clientHeight/c.height};});
        assert.ok(Number.isFinite(cameraPixel.x)); await page.locator('#canvas').click({position:cameraPixel});
        await expect(page.locator('#cc-point')).toHaveValue('point-1');await expect(page.locator('#dirty')).not.toContainText('저장 안 됨');
        await expect(page.locator('#cc-viewer-message')).toContainText('드래그');
        await page.locator('#cc-segment').selectOption('segment-1');
        await expect(page.locator('#cc-observed')).toHaveValue('2026-12-17');
        await page.locator('#cc-reviewed').check();
        await page.locator('#cc-point').selectOption('');await expect(page.locator('#cc-reviewed')).not.toBeChecked();
        await page.locator('#cc-point').selectOption('point-1');await expect(page.locator('#cc-viewer-message')).toContainText('드래그');
        await page.locator('#cc-status').selectOption('installed'); await page.locator('#cc-note').fill('SYNTHETIC field installation confirmed'); await page.locator('#cc-reviewed').check(); await page.locator('#cc-save').click();
        await expect(page.locator('#cc-message')).toContainText('저장했습니다');
        assert.equal(writes.length,1);assert.equal(seg.status,'installed');
        await page.locator('#cc-history').click();await expect(page.locator('#cc-history-list')).toContainText('SYNTHETIC field installation confirmed');
        // An earlier photo retains its own date; it never rewrites the latest pipe observation.
        await page.locator('#cc-photo').selectOption('photo-old');await expect(page.locator('#cc-photo-meta')).toContainText('2026-12-16');await expect(page.locator('#cc-segment-meta')).toContainText('2026-12-17');assert.equal(writes.length,1);
        await page.reload();await page.locator('#cc-open').click();await page.locator('#cc-segment').selectOption('segment-1');await expect(page.locator('#cc-segment-meta')).toContainText('설치 완료');await expect(page.locator('#cc-viewer-message')).toContainText('드래그');
        // Confirm the status is painted on actual CAD canvas pixels, not just a form badge.
        const green = await page.locator('#canvas').evaluate(c=>{const x=c.getContext('2d'),d=x.getImageData(0,0,c.width,c.height).data;let n=0;for(let i=0;i<d.length;i+=4)if(Math.abs(d[i]-52)<4&&Math.abs(d[i+1]-211)<4&&Math.abs(d[i+2]-153)<4)n++;return n;});
        assert.ok(green>20,'Installed pipe must paint green on drawing canvas');
        await page.locator('#cc-status').selectOption('not_installed');await page.locator('#cc-note').fill('SYNTHETIC correction after site review');await page.locator('#cc-reviewed').check();await page.locator('#cc-save').click();await expect(page.locator('#cc-segment-meta')).toContainText('미설치');assert.equal(writes.length,2);
        await page.locator('#cc-history').click();await expect(page.locator('#cc-history-list article')).toHaveCount(2);
        await page.getByText('이 지점에 360° 사진 올리기',{exact:true}).click();await page.locator('#cc-file').setInputFiles({name:'synthetic-panorama.jpg',mimeType:'image/jpeg',buffer:Buffer.from(jpeg,'base64')});await page.locator('#cc-captured').fill('2026-12-18T09:30');await page.locator('#cc-zone').fill('America/New_York');await page.locator('#cc-upload').click();await expect(page.locator('#cc-photo')).toHaveValue('photo-uploaded');await expect(page.locator('#cc-photo-meta')).toContainText('2026-12-18');await expect(page.locator('#cc-viewer-message')).toContainText('드래그');
        await page.locator('#cc-photo').selectOption('photo-1');await expect(page.locator('#cc-viewer-message')).toContainText('드래그');await page.locator('#cc-note').fill('SYNTHETIC stale update');await page.locator('#cc-reviewed').check();rejectNext=true;await page.locator('#cc-save').click();await expect(page.locator('#cc-message')).toContainText('상태를 새로고침');assert.equal(writes.length,2);
        seg.needsReview=true;await page.locator('#cc-refresh').click();await expect(page.locator('#cc-segment-meta')).toContainText('형상이 변경');await expect(page.locator('#cc-save')).toBeDisabled();
        await page.setViewportSize({width:390,height:844});
        await expect(page.locator('#cad-capture-panel')).toBeVisible();
        assert.ok(await page.locator('#cad-capture-panel').evaluate(e=>e.getBoundingClientRect().right<=innerWidth+1));
        fs.mkdirSync('test-results/assistant-browser',{recursive:true});await page.screenshot({path:'test-results/assistant-browser/SYNTHETIC-cad-capture-mobile.png',fullPage:true});
        assert.deepEqual(errors,[]);console.log(JSON.stringify({panorama:'real Pannellum WebGL with synthetic JPEG',writes:writes.length,greenPixels:green,history:history.length,mobile:true,errors}));
    } finally { await browser.close(); }
})().catch(e=>{console.error(e);process.exit(1);});
