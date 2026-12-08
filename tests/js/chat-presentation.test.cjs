const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const show = fs.readFileSync('resources/views/communication/show.blade.php', 'utf8');
const source = show.slice(show.indexOf('    function folded(m)'), show.indexOf('    function render(m)'));

function renderer(unifiedAi = false) {
    const context = {
        unifiedAi, t: value => value, EVERYONE: [], REACTIONS: [], pickingId: null, byId: {},
        document: { createElement() { return {
            textContent: '',
            get innerHTML() { return String(this.textContent).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); },
        }; } },
    };
    vm.createContext(context);
    vm.runInContext(source, context);
    return context;
}

test('AI replies are collapsed by default while their full answer and evidence remain available', () => {
    const render = renderer();
    render.byId[1] = { sender: '동료', body: '원래 질문 <script>bad()</script>' };
    const html = render.htmlFor({ id: 2, kind: 'system', title: '🤖 AI 도우미', body: '답변 본문', parentId: 1 });
    assert.match(html, /<details class="ai-answer" data-chat-details="answer"><summary>/);
    assert.match(html, /ai-answer-closed">AI 답변 보기/);
    assert.match(html, /ai-answer-open">AI 답변 접기/);
    assert.match(html, /<div class="message-body">답변 본문<\/div>/);
    assert.match(html, /<details class="message-context" data-chat-details="question"><summary>질문 보기<\/summary>/);
    assert.match(html, /원래 질문 &lt;script&gt;bad\(\)&lt;\/script&gt;/);
    assert.doesNotMatch(html, /AI 도우미|<script>|<details[^>]*\bopen\b/);
});

test('photo captions share a column with files and file-only messages have no empty bubble', () => {
    const render = renderer();
    const message = {id: 88, mine: true, body: 'Receipt photo', files: [{name:'receipt.jpg',isImage:true,url:'/photo',receipt:{label:'ERP 초안 등록',reviewUrl:'/mobile-expense/1/edit'}}]};
    const html = render.bubbleHtml(message);
    assert.match(html, /message-content.*bubble.*Receipt photo.*class="files"/);
    assert.match(html, /ERP 초안 등록/);
    assert.doesNotMatch(render.bubbleHtml({...message,body:''}), /class="bubble"/);
    assert.doesNotMatch(render.bubbleHtml({...message,removed:true}), /receipt.jpg/);
});

test('message actions remain available and keep the server permission boundaries', () => {
    const render = renderer();
    const restricted = render.toolsHtml({ id: 3 });
    assert.match(restricted, /<summary aria-label="메시지 메뉴"/);
    assert.match(restricted, /Chat\.reply\(3\)/);
    assert.match(restricted, /Chat\.pick\(3\)/);
    assert.doesNotMatch(restricted, /Chat\.(edit|remove|pin)\(/);
    const allowed = render.toolsHtml({ id: 3, canEdit: true, canRemove: true, canPin: true });
    for (const action of ['edit', 'remove', 'pin']) assert.ok(allowed.includes(`Chat.${action}(3)`));
    assert.equal(render.toolsHtml({ id: 3, removed: true, canRemove: true }), '');
});

test('four photos in one send render one album with four originals and independent receipt states', () => {
    const render = renderer();
    const photos = Array.from({length:4}, (_, i) => ({name:`photo-${i}.jpg`,isImage:true,url:`/photos/${i}`,
        receipt:{label:`Receipt ${i}`,reviewUrl:`/mobile-expense/${i+1}/edit`}}));
    const html = render.bubbleHtml({id:90,mine:true,body:'Site photos',files:photos});
    assert.equal((html.match(/class="files photo-album"/g)||[]).length,1);
    assert.equal((html.match(/class="photo-album-image"/g)||[]).length,4);
    assert.match(html,/aria-label="사진 묶음 \(4\)"/);
    photos.forEach((photo,i)=>{assert.ok(html.includes(`href="${photo.url}"`));assert.ok(html.includes(`Receipt ${i}`));});
    assert.doesNotMatch(render.filesHtml([photos[0]]),/class="files photo-album"/);
    assert.doesNotMatch(render.bubbleHtml({id:90,removed:true,files:photos}),/photo-album/);
    const mixed = render.filesHtml([...photos,{name:'invoice.pdf',url:'/invoice',size:'1 KB'}]);
    assert.match(mixed,/class="filecard" href="\/invoice"/);
    assert.equal((mixed.match(/class="photo-album-item"/g)||[]).length,4);
});

test('important notice labels, urgency and human reply context are preserved', () => {
    const render = renderer();
    render.byId[1] = { sender: '현장 담당자', body: '작업 중지' };
    const html = render.htmlFor({ id: 2, kind: 'announcement', title: '안전 공지', priority: 'urgent', parentId: 1, body: '현장을 확인하세요.' });
    assert.match(html, /안전 공지/);
    assert.match(html, /urgent-tag/);
    assert.match(html, /<div class="quote">↩ 현장 담당자: 작업 중지<\/div>/);
    assert.doesNotMatch(html, /class="message-context"/);
    assert.match(render.htmlFor({ id: 3, kind: 'system', title: '🤖 처리 결과', body: '완료' }), /ai-answer-closed">처리 결과/);
});

test('an open source list survives a message refresh without opening other details', () => {
    const render = renderer();
    const oldSource = { closest: () => ({ id: 'message-2' }), getAttribute: () => 'sources' };
    const states = render.openDetails({ querySelectorAll: () => [oldSource] });
    const sources = { open: false, getAttribute: () => 'sources' };
    const actions = { open: false, getAttribute: () => 'actions' };
    render.document.getElementById = id => id === 'message-2' ? { querySelectorAll: () => [sources, actions] } : null;
    render.restoreDetails(states);
    assert.equal(sources.open, true);
    assert.equal(actions.open, false);
    render.document.getElementById = () => null;
    assert.doesNotThrow(() => render.restoreDetails(states));
});


test('employee rooms hide legacy AI cards while unified questions show readable answers', () => {
    const answer = {id: 9, kind: 'system', assistantAnswer: true, body: '검토 결과 <script>unsafe</script>', parentId: 8};
    const chat = renderer();
    assert.equal(chat.htmlFor(answer), '');
    assert.equal(chat.folded(answer), true);
    const ai = renderer(true);
    assert.equal(ai.folded(answer), false);
    assert.match(ai.htmlFor(answer), /class="unified-answer"/);
    assert.match(ai.htmlFor(answer), /검토 결과 &lt;script&gt;/);
    assert.doesNotMatch(ai.htmlFor(answer), /<script>|ai-answer-closed|Chat.reply|Chat.pick/);
    assert.equal(ai.repliesHtml({replyCount: 1}), '');
    assert.equal(ai.toolsHtml({id:8,canEdit:true,canRemove:true}), '');
    assert.match(chat.htmlFor({id:10,kind:'attendance_alert',body:'출근 공지'}), /출근 공지/);
});

test('live ERP status is visible while prose stays folded and file-only quotes have a name',()=>{
    const r=renderer();
    const html=r.htmlFor({id:4,kind:'system',body:'Full detail',parentId:3,parentContext:{sender:'David',body:'',fileNames:['receipt.pdf']},recordStatus:'ERP 승인 완료',recordAudit:'담당자 처리: David'});
    assert.ok(html.indexOf('ERP 승인 완료')<html.indexOf('<details class="ai-answer"'));
    assert.match(html,/David: receipt.pdf/);
    assert.match(html,/담당자 처리: David/);
    const removed=r.htmlFor({id:4,kind:'system',removed:true,body:'원문 삭제됨',parentId:3,parentContext:{body:'secret'}});
    assert.match(removed,/bubble gone/);assert.doesNotMatch(removed,/secret|ai-answer/);
});
