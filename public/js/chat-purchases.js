(function(global){
  'use strict';
  const dialog=document.getElementById('chat-purchase-dialog'),frame=document.getElementById('chat-purchase-frame');
  function open(id){
    if(!dialog||!frame)return false;
    const room=Number(dialog.dataset.roomId);if(!Number.isSafeInteger(room)||room<1)return false;
    const url='/attendance-app/purchase-requests?room_id='+room+'&embedded=1'+(id?'&request='+id:'');
    if(frame.getAttribute('src')!==url)frame.setAttribute('src',url);
    dialog.showModal();return true;
  }
  if(dialog){
    document.getElementById('chat-purchase-new')?.addEventListener('click',()=>open(null));
    document.getElementById('chat-purchase-close').addEventListener('click',()=>dialog.close());
    document.addEventListener('click',event=>{
      const link=event.target.closest('[data-purchase-request]');if(!link)return;
      const id=Number(link.dataset.purchaseRequest);if(Number.isSafeInteger(id)&&id>0&&open(id))event.preventDefault();
    });
  }
  function card(message,esc){
    const c=message.purchaseCard;
    if(!Number.isSafeInteger(c?.id)||c.id<1)return '';
    const mobile=typeof c.url==='string'&&/^\/attendance-app\/purchase-requests\?room_id=\d+&request=\d+$/.test(c.url);
    const valid=mobile||(typeof c.url==='string'&&/^\/\?view=purchase-requests&request=\d+$/.test(c.url));
    const print=typeof c.print_url==='string'&&/^\/purchase-requests\/\d+\/print$/.test(c.print_url);
    return '<article class="chat-purchase-card" id="message-'+Number(message.id)+'"><div class="chat-purchase-card-head"><strong>'+esc(c.number)+'</strong><span>'+esc(c.status)+'</span></div><b>'+esc(c.title)+(c.count>1?' 외 '+esc(c.count-1)+'종':'')+'</b><p>'+(message.sender?esc(message.sender)+' · ':'')+esc(c.quantity??'수량 미확인')+' '+esc(c.unit||'')+' · 필요일 '+esc(c.need_by||'미정')+'</p><div class="chat-purchase-card-actions">'+(valid?'<a href="'+esc(c.url)+'"'+(mobile?' data-purchase-request="'+c.id+'"':' target="_blank" rel="noopener"')+'>신청서 · 진행상태</a>':'<small>요청자·구매 담당자가 상세 내용을 확인합니다.</small>')+(print?'<a href="'+esc(c.print_url)+'" target="_blank" rel="noopener">인쇄 ↗</a>':'')+'</div></article>';
  }
  global.ChatPurchases={card};
})(window);
