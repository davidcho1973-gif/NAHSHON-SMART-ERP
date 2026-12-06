(function () {
  'use strict';
  const P=window.PurchaseRequests,config=window.purchaseRequestConfig || {},$=id=>document.getElementById(id);
  let wbsChoices=[],lines=[],files=[],requestKey=P.uuid(),submittedId=null,recorder=null,stream=null,recordTimer=null,recordingActive=false,busy=false,analysisJobId=null,analyzedFile=null;
  const pendingKey='purchase-analysis-'+config.userId+(config.roomId?'-room-'+config.roomId:'')+(config.siteId?'-site-'+config.siteId:'');
  const e=P.esc;
  function message(id,text,error) { const el=$(id);el.textContent=text || '';el.classList.toggle('pr-error',Boolean(error)); }
  function fileList() { $('pr-file-list').textContent=files.map(f=>f.name).join(' · ')+(files.length>1?' — 첫 파일 분석 · 전체 파일 첨부':''); }
  function invalidateSource() { if($('pr-source-confirm'))$('pr-source-confirm').checked=false; }
  function renderLines() {
    invalidateSource();
    $('pr-draft').hidden=false;
    $('pr-edit-lines').innerHTML=P.editLinesHtml(lines,true,wbsChoices.filter(w=>Number(w.site_id)===Number($('pr-request-site').value)));
  }
  function readLines() { return P.readEditedLines($('pr-edit-lines')); }
  function appendLine(line) { if(lines.length)lines=readLines();lines.push(line || {name:'',quantity:'',unit:'',specification:'',product_url:$('pr-product-link').value});renderLines(); }
  function adopt(result) {
    lines=(result.lines || []).map(l=>({name:l.name || '',manufacturer:l.manufacturer || '',model_number:l.model_number || '',product_confirmed:false,quantity:l.quantity ?? '',unit:l.unit || '',specification:l.specification || '',product_url:l.product_url || ''}));
    if(!lines.length)lines=[{name:$('pr-input').value.trim().slice(0,240) || '첨부 자료의 작업 요청',quantity:'',unit:'',specification:result.note || '',product_url:$('pr-product-link').value}];
    if(result.need_by)$('pr-need-by').value=result.need_by;
    $('pr-note').value=result.note || $('pr-input').value;
    $('pr-questions').innerHTML=(result.questions || []).map(q=>'<p>'+e(q)+'</p>').join('');$('pr-conversation').hidden=!(result.questions || []).length;
    renderLines();message('pr-analysis-message','제품·모델·규격이 원하는 것과 같은지 확인하세요. 불확실한 내용은 미확인으로 보내집니다.');
  }
  function showCandidates(result) {
    const rows=result.candidates || [];const host=$('pr-candidates');host.hidden=false;
    host.innerHTML='<h3>Gemini 제품 후보 · 직접 확인 후 선택</h3>'+(rows.length?rows.map((c,i)=>'<div class="pr-request-card"><strong>'+e(c.product || c.name)+'</strong><p>'+e(c.maker || '제조사 미확인')+' · '+e(c.model_number || '모델 미확인')+'</p><p class="pr-note">'+e(c.specification || '규격 미확인')+'</p><p class="pr-help">'+e(c.why || '')+'</p><div class="pr-actions">'+(P.safeUrl(c.url)?'<a href="'+e(P.safeUrl(c.url))+'" target="_blank" rel="noopener">제품 원문 확인 ↗</a>':'')+'<button type="button" data-candidate="'+i+'">이 제품 선택</button></div></div>').join(''):'<p>확인된 후보가 없습니다. 라벨 사진·모델·제품 링크를 추가해 다시 찾아보세요.</p>');
    renderResearchSources(result);$('pr-search-refine').hidden=false;
    if(result.notice)message('pr-analysis-message',result.notice);
    host.querySelectorAll('[data-candidate]').forEach(b=>b.onclick=()=>{appendLine(P.candidateLine(rows[Number(b.dataset.candidate)]));message('pr-analysis-message','선택한 제품의 규격을 확인하고 수량을 적어주세요.');$('pr-draft').scrollIntoView({behavior:'smooth',block:'start'});});
  }
  function renderResearchSources(result) {
    const host=$('pr-research-sources');host.replaceChildren();host.hidden=false;
    const p=document.createElement('p');p.className='pr-help';p.textContent='Gemini · '+(result.checked_at?new Date(result.checked_at).toLocaleString():'')+' · 가격·재고·납기는 판매처에서 확인하세요.';host.append(p);
    const list=document.createElement('div');list.className='pr-actions';
    (result.sources || []).forEach(source=>{const url=P.safeUrl(source.url);if(!url)return;const a=document.createElement('a');a.href=url;a.target='_blank';a.rel='noopener noreferrer';a.textContent=source.title || '검색 출처';list.append(a);});host.append(list);
    if(result.search_entry_html){const frame=document.createElement('iframe');frame.title='Google Search suggestions';frame.setAttribute('sandbox','allow-popups allow-popups-to-escape-sandbox');frame.referrerPolicy='no-referrer';frame.className='pr-search-suggestions';frame.srcdoc='<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; img-src https: data:; base-uri \'none\'; form-action \'none\'">'+result.search_entry_html;host.append(frame);}
  }
  async function poll(job,mode,site,sourceFile=null) {
    for(let n=0;n<120;n++) {
      await new Promise(resolve=>setTimeout(resolve,2500));
      const r=await P.api('/analysis/'+job);
      if(r.status==='failed'){localStorage.removeItem(pendingKey);throw new Error(r.error || '분석하지 못했습니다. 직접 입력할 수 있습니다.');}
      if(r.done || ['completed','complete','done','succeeded'].includes(r.status)) {
        localStorage.removeItem(pendingKey);if(site)$('pr-request-site').value=String(site);
        analysisJobId=job;analyzedFile=sourceFile;if(['search','link'].includes(mode)){showCandidates(r.result || {});message('pr-analysis-message',r.result?.notice || '후보를 확인하세요.');}else {adopt(r.result || {});}return;
      }
    }
    message('pr-analysis-message','분석이 계속되고 있습니다. 다시 열면 이어서 확인합니다.');
  }
  function researchBusy(disabled) { ['pr-analyze','pr-search','pr-link-read','pr-search-again','pr-link-add','pr-manual'].forEach(id=>$(id).disabled=disabled); }
  async function analyze(mode) {
    if(recordingActive){message('pr-analysis-message','녹음 종료 후 보내주세요.',true);return;}
    if(busy)return;const site=$('pr-request-site').value;if(!site){message('pr-analysis-message','현장을 선택하세요.',true);return;}
    if(mode==='link'&&!/^https?:\/\//i.test($('pr-product-link').value.trim())){message('pr-analysis-message','제품 링크를 먼저 붙여 넣으세요.',true);$('pr-product-link').focus();return;}
    const text=[$('pr-input').value,$('pr-product-link').value].filter(Boolean).join('\n');
    if(!text.trim()&&!files.length){message('pr-analysis-message','내용을 적거나 파일을 선택하세요.',true);return;}
    busy=true;researchBusy(true);message('pr-analysis-message','분석 중…');
    try {
      const fd=new FormData();fd.append('site_id',site);fd.append('mode',mode);fd.append('text',text);fd.append('request_key',P.uuid());if(mode==='link')fd.append('product_url',$('pr-product-link').value.trim());if(files[0])fd.append('file',files[0]);
      const sourceFile=files[0] || null;
      const start=await P.api('/analyze','POST',fd);
      if(start.result){analysisJobId=null;analyzedFile=null;['search','link'].includes(mode)?showCandidates(start.result):adopt(start.result);return;}
      localStorage.setItem(pendingKey,JSON.stringify({job:start.job_id,mode,site}));
      await poll(start.job_id,mode,site,sourceFile);
    }catch(err){message('pr-analysis-message',err.message,true);}finally{busy=false;researchBusy(false);}
  }
  async function load() {
    const params=new URLSearchParams();if(config.roomId)params.set('room_id',config.roomId);if(config.siteId)params.set('site_id',config.siteId);
    const res=await P.api(params.size?'?'+params.toString():'');
    wbsChoices=res.wbs_choices || [];
    if(config.siteId)res.sites=(res.sites || []).filter(s=>Number(s.id)===Number(config.siteId));
    const previous=$('pr-request-site').value;
    $('pr-request-site').innerHTML='<option value="">선택하세요</option>'+(res.sites || []).map(s=>'<option value="'+s.id+'">'+e(s.name || s.code)+'</option>').join('');
    if(previous)$('pr-request-site').value=previous;else if(res.sites?.length===1)$('pr-request-site').value=res.sites[0].id;
    $('pr-fields').disabled=!res.can_request || !res.sites?.length;
    $('pr-my-requests').innerHTML=(res.rows || []).length?(res.rows || []).map(r=>'<div class="pr-request-card"><button type="button" data-open="'+r.id+'"><span><strong>'+e(r.lines?.[0]?.name || '구매 요청')+(r.lines?.length>1?' 외 '+(r.lines.length-1)+'종':'')+'</strong><small>'+e(r.site_name)+' · 필요 '+e(r.need_by || '미정')+'</small><small>도착 '+e(r.eta || '미정')+'</small></span><span class="pr-status">'+e(r.status_label || P.labels[r.status])+'</span></button></div>').join(''):'<p class="pr-help">아직 요청한 품목이 없습니다.</p>';
    $('pr-my-requests').querySelectorAll('[data-open]').forEach(b=>b.onclick=()=>open(Number(b.dataset.open)));
  }
  async function open(id) {
    try {
      const r=(await P.api('/'+id)).request,host=$('pr-mobile-detail');host.hidden=false;
      host.innerHTML='<div class="pr-toolbar"><h2>'+e(r.status_label || P.labels[r.status])+'</h2><button type="button" id="pr-close-detail">닫기</button></div>'+P.details(r)+
        ((r.actions || []).includes('clarify')?'<form id="pr-clarify" class="pr-intake">'+(!(r.orders || []).length?'<div id="pr-clarify-lines">'+P.editLinesHtml(r.lines || [],false,wbsChoices.filter(w=>Number(w.site_id)===Number(r.site_id)))+'</div>':'')+'<label>추가 내용<textarea name="note" placeholder="요청받은 규격 · 수량 등을 적어주세요."></textarea></label><label>사진 · 파일<input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.webp"></label><button type="submit" class="pr-primary">보완해서 보내기</button><p role="status" class="pr-error"></p></form>':'');
      if((r.actions || []).includes('assign_process')) {
        const section=document.createElement('details');section.innerHTML='<summary>공정 지정</summary><form id="pr-process-form" class="pr-intake">'+(r.lines || []).map(line=>'<label>'+e(line.name)+'<select required data-process-line="'+e(line.id)+'"><option value="">사용 공정 선택</option>'+wbsChoices.filter(w=>Number(w.site_id)===Number(r.site_id)).map(w=>'<option value="'+e(w.id)+'"'+(Number(line.wbs_item_id)===Number(w.id)?' selected':'')+'>'+e(w.code+' · '+w.name)+'</option>').join('')+'</select></label>').join('')+'<p class="pr-help">수량과 제품은 유지하고, 사용 공정과 승인 전 비용 귀속을 연결합니다. 재무 확정 후에는 변경할 수 없습니다.</p><button type="submit">공정 연결</button><p role="status"></p></form>';host.append(section);
        section.querySelector('form').onsubmit=async event=>{event.preventDefault();const button=section.querySelector('button');button.disabled=true;try{await P.api('/'+id+'/action','POST',{action:'assign_process',version:r.version,request_key:P.uuid(),process_lines:Array.from(section.querySelectorAll('[data-process-line]')).map(el=>({request_line_id:Number(el.dataset.processLine),wbs_item_id:Number(el.value)}))});await load();await open(id);}catch(error){section.querySelector('[role="status"]').textContent=error.message;button.disabled=false;}};
      }
      $('pr-close-detail').onclick=()=>host.hidden=true;
      const clarifyKey=P.uuid();
      let clarificationPhotoAttached=false;
      let clarificationVersion=r.version;
      if($('pr-clarify-lines'))$('pr-clarify-lines').oninput=P.invalidateProductConfirmation;
      if($('pr-clarify'))$('pr-clarify').onsubmit=async ev=>{
        ev.preventDefault();const form=ev.currentTarget,btn=form.querySelector('button');btn.disabled=true;
        try{let latest=(await P.api('/'+id)).request;if(latest.version!==clarificationVersion)throw new Error('요청이 변경되었습니다. 닫고 다시 열어 확인하세요.');const f=form.elements.file.files[0];if(f){const uploaded=await P.upload(id,f,'request');latest=uploaded.request || (await P.api('/'+id)).request;form.elements.file.value='';clarificationPhotoAttached=true;if(latest.version!==clarificationVersion+1)throw new Error('자료는 첨부되었지만 요청이 변경되었습니다. 닫고 다시 열어 확인하세요.');clarificationVersion=latest.version;}
          const note=form.elements.note.value.trim() || (clarificationPhotoAttached?'자료를 첨부했습니다.':'');
          const edited=$('pr-clarify-lines')?P.readEditedLines($('pr-clarify-lines')):null;if(!note&&!edited)throw new Error('추가 내용이나 파일을 넣어주세요.');
          await P.api('/'+id+'/action','POST',{action:'clarify',version:latest.version,note,...(edited?{lines:edited}:{}),request_key:clarifyKey});await load();await open(id);
        }catch(err){form.querySelector('[role="status"]').textContent=err.message;}finally{btn.disabled=false;}
      };
      host.scrollIntoView({behavior:'smooth',block:'start'});
    }catch(err){message('pr-save-message',err.message,true);}
  }
  async function submit(ev) {
    ev.preventDefault();if(recordingActive){message('pr-save-message','녹음 종료 후 보내주세요.',true);return;}if(busy)return;lines=readLines();if(!lines.length){message('pr-save-message','품목을 추가하세요.',true);return;}
    if(config.source&&!submittedId&&!$('pr-source-confirm')?.checked){message('pr-save-message','원문과 제품·재질·규격·수량을 대조한 뒤 확인해 주세요.',true);return;}
    busy=true;$('pr-fields').disabled=true;message('pr-save-message','보내는 중…');
    try {
      if(!submittedId){const r=await P.api('','POST',{request_key:requestKey,...(config.source?{source_message_id:config.source.id,source_fingerprint:config.source.fingerprint,source_confirmed:true}:{}),analysis_job_id:analysisJobId,...(config.roomId?{communication_room_id:config.roomId}:{}),site_id:Number($('pr-request-site').value),need_by:$('pr-need-by').value || null,note:$('pr-note').value || $('pr-input').value,lines});submittedId=r.request?.id || r.id;if(!submittedId)throw new Error('요청 번호를 받지 못했습니다.');if(analysisJobId&&analyzedFile)files=files.filter(f=>f!==analyzedFile);}
      while(files.length){await P.upload(submittedId,files[0],'request');files.shift();fileList();}
      const id=submittedId;config.source=null;if($('pr-source-context'))$('pr-source-context').hidden=true;if($('pr-source-check'))$('pr-source-check').hidden=true;submittedId=null;requestKey=P.uuid();analysisJobId=null;analyzedFile=null;lines=[];$('pr-request-form').reset();$('pr-input').value='';$('pr-draft').hidden=true;$('pr-candidates').hidden=true;$('pr-research-sources').hidden=true;$('pr-search-refine').hidden=true;fileList();message('pr-analysis-message','');message('pr-save-message','요청을 보냈습니다.');await load();await open(id);
    }catch(err){message('pr-save-message',(submittedId?'요청은 저장되었습니다. 첨부 전송을 완료하려면 다시 보내세요. ':'')+err.message,true);}finally{busy=false;$('pr-fields').disabled=false;}
  }
  function stopTracks() { clearTimeout(recordTimer);recordTimer=null;stream?.getTracks().forEach(t=>t.stop());stream=null; }
  $('pr-record').onclick=async()=>{
    if(recorder?.state==='recording'){recorder.stop();return;}
    if(recordingActive)return;
    if(!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder){message('pr-analysis-message','이 브라우저는 녹음을 지원하지 않습니다. 녹음 파일을 첨부해 주세요.',true);return;}
    try {
      recordingActive=true;
      stream=await navigator.mediaDevices.getUserMedia({audio:true});recorder=new MediaRecorder(stream);const chunks=[];let bytes=0,recordingFailed=false;
      recorder.ondataavailable=ev=>{if(ev.data.size){bytes+=ev.data.size;if(bytes<=15*1024*1024)chunks.push(ev.data);else{recordingFailed=true;if(recorder.state==='recording')recorder.stop();}}};
      recorder.onerror=()=>{recordingFailed=true;recordingActive=false;stopTracks();$('pr-record').textContent='말로 입력';message('pr-analysis-message','녹음하지 못했습니다. 다시 시도해 주세요.',true);if(recorder.state==='recording')recorder.stop();};
      recorder.onstop=()=>{stopTracks();recordingActive=false;$('pr-record').textContent='말로 입력';if(recordingFailed||!bytes){message('pr-analysis-message',bytes>15*1024*1024?'녹음은 15MB까지 가능합니다. 짧게 다시 녹음해 주세요.':'녹음하지 못했습니다. 다시 시도해 주세요.',true);return;}const type=recorder.mimeType || 'audio/webm';files.push(new File(chunks,'voice-request.'+(type.includes('mp4')?'m4a':'webm'),{type}));fileList();message('pr-analysis-message','녹음되었습니다. 정리하기를 눌러주세요.');};
      recorder.start(1000);recordTimer=setTimeout(()=>{if(recorder?.state==='recording')recorder.stop();},5*60*1000);$('pr-record').textContent='녹음 종료';message('pr-analysis-message','녹음 중… 최대 5분');
    }catch(err){recordingActive=false;stopTracks();message('pr-analysis-message','마이크를 사용할 수 없습니다. 브라우저의 마이크 권한을 확인하세요.',true);}
  };
  window.addEventListener('pagehide',()=>{if(recorder?.state==='recording')recorder.stop();stopTracks();});
  $('pr-file-button').onclick=()=>$('pr-source-files').click();
  $('pr-camera-button').onclick=()=>$('pr-camera-file').click();
  $('pr-source-files').onchange=ev=>{const added=Array.from(ev.target.files);files.push(...added);fileList();const photo=added.find(f=>f.type.startsWith('image/'));if(photo)window.PurchaseImageMarker.open(photo,$('pr-image-editor'),marked=>{files.unshift(marked);fileList();message('pr-analysis-message','표시 이미지로 분석합니다. 원본도 함께 첨부됩니다.');});ev.target.value='';};
  $('pr-camera-file').onchange=$('pr-source-files').onchange;
  $('pr-link-read').onclick=()=>analyze('link');
  $('pr-link-add').onclick=()=>{const value=$('pr-product-link').value.trim();if(!/^https?:\/\//i.test(value)||!P.safeUrl(value)){message('pr-analysis-message','공개 제품 페이지의 http/https 주소를 넣어주세요.',true);return;}appendLine({name:'',product_url:value,quantity:null,unit:'',specification:'링크 첨부 · 제품 정보 직접 확인 필요',product_confirmed:false});message('pr-analysis-message','링크를 담았습니다. 제품명과 필요한 수량을 입력하세요.');$('pr-draft').scrollIntoView({behavior:'smooth',block:'start'});};
  $('pr-search-again').onclick=()=>{const value=$('pr-search-followup').value.trim();if(!value)return;$('pr-input').value+='\n추가 검색 조건: '+value;$('pr-search-followup').value='';analyze('search');};
  $('pr-link-button').onclick=()=>{$('pr-link-field').hidden=false;$('pr-product-link').focus();};
  $('pr-answer-send').onclick=()=>{const answer=$('pr-answer').value.trim();if(!answer)return;$('pr-input').value+='\n추가 답변: '+answer;$('pr-answer').value='';analyze('request');};
  $('pr-defer').onclick=()=>{$('pr-note').value+='\n미확인 사항: '+$('pr-questions').textContent;$('pr-conversation').hidden=true;message('pr-analysis-message','미확인 사항을 요청에 남겼습니다. 확인된 제품 정보만 보내세요.');};
  $('pr-analyze').onclick=()=>analyze('request');$('pr-search').onclick=()=>analyze('search');
  $('pr-manual').onclick=()=>{if(!lines.length)appendLine({name:$('pr-input').value.slice(0,240),specification:'',quantity:'',unit:'',product_url:$('pr-product-link').value});else $('pr-draft').hidden=false;};
  $('pr-add-line').onclick=()=>appendLine();
  $('pr-edit-lines').oninput=ev=>{P.invalidateProductConfirmation(ev);invalidateSource();};
  $('pr-edit-lines').onclick=ev=>{const b=ev.target.closest('[data-remove]');if(b){lines=readLines();lines.splice(Number(b.dataset.remove),1);renderLines();}};
  $('pr-request-site').onchange=()=>{if(lines.length){lines=readLines().map(l=>({...l,wbs_item_id:null,wbs_label:null}));renderLines();}};
  $('pr-request-form').onsubmit=submit;
  $('pr-refresh').onclick=()=>load().catch(err=>message('pr-save-message',err.message,true));
  load().then(async()=>{
    let pending=null;try{pending=JSON.parse(localStorage.getItem(pendingKey));}catch(_){}
    if(pending?.job){message('pr-analysis-message','이전 분석을 확인 중…');try{await poll(pending.job,pending.mode,pending.site);}catch(err){message('pr-analysis-message',err.message,true);}}
    if(config.initialId)await open(config.initialId);
  }).catch(err=>{message('pr-save-message',err.message,true);$('pr-fields').disabled=true;});
})();
