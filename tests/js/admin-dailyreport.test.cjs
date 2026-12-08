const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../public/js/admin-dailyreport.js'), 'utf8');
const settle = () => new Promise(resolve => setImmediate(resolve));

function createHarness(handlers) {
  let html = '';
  let flowHtml = '';
  let closingHtml = '';
  let mounted = true;
  const timers = [];
  const cleared = [];
  const toasts = [];
  const calls = [];
  let nextTimerId = 1;

  const pageContainer = {
    get innerHTML() { return html; },
    set innerHTML(v) {
      html = String(v);
      mounted = html.includes('id="dr-page-root"');
    },
    addEventListener: () => {},
  };

  const flowHost = {
    get innerHTML() { return flowHtml; },
    set innerHTML(v) { flowHtml = String(v); },
  };

  const closingHost = {
    get innerHTML() { return closingHtml; },
    set innerHTML(v) { closingHtml = String(v); },
  };

  const document = {
    getElementById(id) {
      if (id === 'page-container') return pageContainer;
      if (id === 'dr-page-root') return mounted ? { id } : null;
      if (id === 'dr-flow-host') return mounted ? flowHost : null;
      if (id === 'dr-closing-host') return mounted ? closingHost : null;
      return null;
    },
    querySelectorAll: () => [],
  };

  const esc = s => String(s == null ? '' : s)
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

  const window = {
    document,
    apiCache: {},
    setTimeout(fn, delay) {
      const id = nextTimerId++;
      timers.push({ id, fn, delay, active: true });
      return id;
    },
    clearTimeout(id) {
      cleared.push(id);
      const t = timers.find(x => x.id === id);
      if (t) t.active = false;
    },
    confirm: () => true,
    AdminUI: {
      esc,
      pageHeader: (title, sub, btns) => `<header>${esc(title)} ${esc(sub)} ${btns || ''}</header>`,
      primaryButton: (label, onclick) => `<button data-primary="1" onclick="${onclick}">${esc(label)}</button>`,
      rowButton: (label, onclick) => `<button data-row="1" onclick="${onclick}">${esc(label)}</button>`,
      badge: (label, tone) => `<span data-badge="${tone}">${esc(label)}</span>`,
      toast: (msg, tone) => toasts.push({ msg, tone: tone || 'info' }),
    },
    gsRun(method, args) {
      calls.push({ method, args });
      const cacheKey = method + JSON.stringify(args || []);
      // Mirror erp-app.js 60-second read cache to prove cache busting works.
      if (method.startsWith('api_get') && window.apiCache[cacheKey]) {
        return Promise.resolve(JSON.parse(JSON.stringify(window.apiCache[cacheKey].data)));
      }
      const res = handlers(method, args || []);
      if (method.startsWith('api_get') && res && res.success !== false) {
        window.apiCache[cacheKey] = { data: JSON.parse(JSON.stringify(res)), timestamp: Date.now() };
      }
      return Promise.resolve(res);
    },
  };

  vm.runInNewContext(source, { window, document, Date, Math, Object, Array, Promise, parseInt, isNaN }, { filename: 'admin-dailyreport.js' });

  return {
    app: window.AdminDailyReport,
    window,
    calls,
    toasts,
    timers,
    cleared,
    getHtml: () => closingHtml || html,
    getFullHtml: () => html,
    unmount() { mounted = false; },
    async fireNextTimer() {
      const next = timers.find(t => t.active);
      assert.ok(next, 'expected an active poll timer');
      next.active = false;
      next.fn();
      await settle();
      await settle();
    },
    activeTimerCount: () => timers.filter(t => t.active).length,
  };
}

test('open closing status shows the unclosed call-to-action and STEP 1 highlights confirm as primary', async () => {
  const h = createHarness(method => {
    if (method === 'api_getDailyPlan') {
      return { success: true, date: '2026-12-06', status: 'draft', isNew: false, plan: {}, suggested: {} };
    }
    if (method === 'api_getReportDispatches') {
      return { success: true, rows: [], mailReady: true };
    }
    if (method === 'api_getDailyClosings') {
      return { success: true, reports: [{ id: 10, date: '2026-12-06', status: 'open' }] };
    }
    if (method === 'api_getDailyClosing') {
      return { success: true, id: 10, date: '2026-12-06', status: 'open', metrics: {}, narrative: {} };
    }
    throw new Error('Unexpected: ' + method);
  });

  h.app._state.date = '2026-12-06';
  h.app.render();
  await settle();
  await settle();

  const full = h.getFullHtml();
  assert.match(full, /data-primary="1"[^>]*AdminDailyReport\.savePlan\(true\)[^>]*>작업 시작 확정</);
  assert.match(full, /임시저장 상태\(작성 중\)입니다/);
  assert.match(full, /2026-12-06 마감이 아직 실행되지 않았습니다/);
  assert.match(full, /AdminDailyReport\.runClosing\(\)[^>]*>오늘 작업 마감</);
  assert.equal(h.activeTimerCount(), 0);
});

test('writing status busts apiCache, auto-polls to completion, and provides a retry button while writing', async () => {
  let closingCalls = 0;
  const h = createHarness(method => {
    if (method === 'api_getDailyPlan') {
      return { success: true, date: '2026-12-06', status: 'submitted', submittedAt: '2026-12-06 07:10', plan: {}, suggested: {} };
    }
    if (method === 'api_getReportDispatches') {
      return { success: true, rows: [], mailReady: true };
    }
    if (method === 'api_getDailyClosings') {
      return { success: true, reports: [] };
    }
    if (method === 'api_startDailyClosing') {
      return { success: true, reportId: 77, status: 'writing', date: '2026-12-06', closedAtIso: new Date(Date.now() - 25_000).toISOString() };
    }
    if (method === 'api_getDailyClosing') {
      closingCalls += 1;
      if (closingCalls === 1) {
        return { success: true, id: 77, date: '2026-12-06', status: 'writing', closedAtIso: new Date(Date.now() - 28_000).toISOString() };
      }
      return {
        success: true,
        id: 77,
        date: '2026-12-06',
        status: 'done',
        metrics: { labor: { final: 8, reported: 8, actualQr: 8, gap: 0 } },
        narrative: { headline: '배관 5명·전기 3명 정상 마감' },
      };
    }
    throw new Error('Unexpected: ' + method);
  });

  h.app._state.date = '2026-12-06';
  h.app.render();
  await settle();
  await settle();

  await h.app.runClosing();
  await settle();

  assert.match(h.getHtml(), /보고서를 작성하는 중입니다/);
  assert.match(h.getHtml(), /초 경과/);
  assert.match(h.getHtml(), /다시 마감/);
  assert.equal(h.activeTimerCount(), 1);

  // First poll returns writing (which populates apiCache in gsRun).
  await h.fireNextTimer();
  assert.equal(closingCalls, 1);
  assert.match(h.getHtml(), /보고서를 작성하는 중입니다/);
  assert.equal(h.activeTimerCount(), 1);

  // Second poll MUST bust apiCache and receive done from server, then stop polling.
  await h.fireNextTimer();
  assert.equal(closingCalls, 2);
  assert.match(h.getHtml(), /배관 5명·전기 3명 정상 마감/);
  assert.equal(h.activeTimerCount(), 0);
});

test('failed closing status displays the error message and retry button instead of an empty report', async () => {
  const h = createHarness(method => {
    if (method === 'api_getDailyPlan') {
      return { success: true, date: '2026-12-06', status: 'submitted', plan: {}, suggested: {} };
    }
    if (method === 'api_getReportDispatches') {
      return { success: true, rows: [], mailReady: true };
    }
    if (method === 'api_getDailyClosings') {
      return { success: true, reports: [{ id: 12, date: '2026-12-06', status: 'failed' }] };
    }
    if (method === 'api_getDailyClosing') {
      return { success: true, id: 12, date: '2026-12-06', status: 'failed', error: '마감 보고서 작성 요청 뒤 15분 넘게 완료되지 않아 중단했습니다.' };
    }
    throw new Error('Unexpected: ' + method);
  });

  h.app._state.date = '2026-12-06';
  h.app.render();
  await settle();
  await settle();

  assert.match(h.getFullHtml(), /마감 보고서 작성에 실패했습니다/);
  assert.match(h.getFullHtml(), /15분 넘게 완료되지 않아 중단했습니다/);
  assert.match(h.getFullHtml(), /AdminDailyReport\.runClosing\(\)[^>]*>다시 마감</);
  assert.equal(h.activeTimerCount(), 0);
});

test('auto-polling stops cleanly if the user navigates away from the daily report page', async () => {
  let pollCount = 0;
  const h = createHarness(method => {
    if (method === 'api_getDailyPlan') {
      return { success: true, date: '2026-12-06', status: 'submitted', plan: {}, suggested: {} };
    }
    if (method === 'api_getReportDispatches') {
      return { success: true, rows: [], mailReady: true };
    }
    if (method === 'api_getDailyClosings') {
      return { success: true, reports: [{ id: 15, date: '2026-12-06', status: 'writing' }] };
    }
    if (method === 'api_getDailyClosing') {
      pollCount += 1;
      return { success: true, id: 15, date: '2026-12-06', status: 'writing', closedAtIso: new Date().toISOString() };
    }
    throw new Error('Unexpected: ' + method);
  });

  h.app._state.date = '2026-12-06';
  h.app.render();
  await settle();
  await settle();

  assert.equal(pollCount, 1);
  assert.equal(h.activeTimerCount(), 1);

  h.unmount();
  await h.fireNextTimer();
  assert.equal(pollCount, 1, 'must not call API after page unmount');
  assert.equal(h.activeTimerCount(), 0);
});

test('completed closing view renders man-hours, schedule, trade reports, materials, ledgers, and escapes HTML', async () => {
  const h = createHarness(method => {
    if (method === 'api_getDailyPlan') {
      return { success: true, date: '2026-12-06', status: 'submitted', plan: { workScope: '3층 배관', crews: [{ headcount: 6 }] }, suggested: {} };
    }
    if (method === 'api_getReportDispatches') {
      return { success: true, rows: [], mailReady: true };
    }
    if (method === 'api_getDailyClosings') {
      return { success: true, reports: [{ id: 20, date: '2026-12-06', status: 'done' }] };
    }
    if (method === 'api_getDailyClosing') {
      return {
        success: true,
        id: 20,
        date: '2026-12-06',
        status: 'done',
        narrative: { headline: '정상 마감' },
        metrics: {
          labor: { final: 6, reported: 6, actualQr: 6, gap: 0, todayHours: 48.0, cumulativeHours: 320.5 },
          schedule: { rate: 58, tasks: 12, done: 7 },
          tradeReports: {
            total: 2, submitted: 1, missing: 1, missingTrades: ['전기'],
            rows: [
              { trade: '배관', submitted: true, submittedAt: '17:10', headcount: 6, submittedBy: '이반장', highlights: ['3층 입상 완료'] },
              { trade: '전기', submitted: false, headcount: 3, submittedBy: null, highlights: [] },
            ],
          },
          materials: {
            hasActivity: true,
            receipts: [{ vendor: '<img src=x onerror=alert(1)>Ferguson', poNo: 'PO-1', deliveryNo: 'D-1', items: ['동관 40 EA'], statusLabel: '입고 확정' }],
            movements: [{ kindLabel: '사용', itemName: '동관', quantity: '12', unit: 'EA', wbsCode: 'M-101', note: '3층' }],
            requests: [{ code: 'PR-000001', summary: '밸브 세트', statusLabel: '구매완료' }],
            orders: [{ orderNumber: 'ORD-88', vendor: 'Valve Co', amount: 1250, currency: 'USD' }],
          },
          office: { total: 1, items: [{ label: '제출물', summary: '후드 도면 발송', target: '23 05 00', state: '반영' }] },
          ledgers: {
            hasActivity: true,
            submittals: [{ csi: '23 05 00', title: '주방 후드 샵드로잉', gate: true, status: '작성중', overdue: true, plannedOn: '2026-12-05' }],
            claims: [{ contractTitle: '703K 본계약', revision: 1, status: 'sent', reference: 'CLM-1' }],
            followups: [{ title: '리프트 반납 확인', status: 'attention', overdue: true, nextAction: '증빙 확인', dueAt: '2026-12-05' }],
          },
        },
      };
    }
    throw new Error('Unexpected: ' + method);
  });

  h.app._state.date = '2026-12-06';
  h.app.render();
  await settle();
  await settle();

  const full = h.getFullHtml();
  assert.match(full, /48\.0h/);
  assert.match(full, /320\.5h/);
  assert.match(full, /58% \(7\/12\)/);
  assert.match(full, /공종 · 부서별 보고 \(1\/2 제출\)/);
  assert.match(full, /미제출: 전기/);
  assert.match(full, /자재 · 구매 · 입고 · 수불/);
  assert.match(full, /시공 완료를 뜻하지 않습니다/);
  assert.match(full, /ORD-88/);
  assert.match(full, /사무 · 공식 원장 현황/);
  assert.match(full, /\[필수\] 주방 후드 샵드로잉/);
  assert.match(full, /703K 본계약/);
  assert.match(full, /리프트 반납 확인/);
  assert.doesNotMatch(full, /<img src=x/);
  assert.match(full, /&lt;img src=x/);
});

test('renderClosingCards deduplicates field work, renders weather/expenses/waiting trades/DB actions on aiFailed, and STEP 1 shows AI hazard hint', async () => {
  const h = createHarness(method => {
    if (method === 'api_getDailyPlan') {
      return {
        success: true,
        date: '2026-12-07',
        status: 'draft',
        plan: { workScope: '3층 주배관', crews: [{ headcount: 5 }], hazards: [{ hazard: '용접 불티', control: '소화기 배치' }] },
        suggested: { hazards: [{ hazard: '용접 불티', control: '소화기 배치' }] },
      };
    }
    if (method === 'api_getReportDispatches') {
      return { success: true, rows: [], mailReady: true };
    }
    if (method === 'api_getDailyClosings') {
      return { success: true, reports: [{ id: 31, date: '2026-12-07', status: 'done' }] };
    }
    if (method === 'api_getDailyClosing') {
      return {
        success: true,
        id: 31,
        date: '2026-12-07',
        status: 'done',
        field: { workToday: '3층 주배관 75% 완료', workTomorrow: '3층 수압시험 준비', progressRate: 62 },
        narrative: {
          headline: '자동 요약을 생성하지 못했습니다(집계는 정상).',
          done: ['3층 주배관 75% 완료'],
          tomorrow: ['3층 수압시험 준비'],
          attention: [],
          aiFailed: true,
        },
        metrics: {
          weather: { weather: '맑음', temperature: '14~22°C' },
          labor: { final: 5, reported: 5, actualQr: 5, gap: 0, todayHours: 40, cumulativeHours: 200 },
          tradeReports: {
            total: 2, submitted: 1, missing: 1, missingTrades: ['전기'],
            rows: [
              { trade: '배관', submitted: true, submittedAt: '16:30', headcount: 5, submittedBy: '박배관', entries: 1, highlights: ['배관 마감'] },
              { trade: '전기', submitted: false, headcount: 3, submittedBy: null, entries: 2, highlights: ['트레이 포설'] },
            ],
          },
          expenses: [{ summary: 'Home Depot 자재', amount: 120.5, status: 'pending' }],
          actions: {
            blockers: [{ title: '화기작업 승인', isBlocker: true, dueOn: '2026-12-08' }],
            doneToday: [{ kind: '승인', title: '고소작업 허가 완료' }],
            tomorrow: [{ kind: '준비', title: '보안경 확보' }],
          },
        },
      };
    }
    throw new Error('Unexpected: ' + method);
  });

  h.app._state.date = '2026-12-07';
  h.app.render();
  await settle();
  await settle();

  const full = h.getFullHtml();
  assert.match(full, /AI 가 위험요인 초안을 제안합니다/);
  assert.doesNotMatch(full, /이 칸만은 자동으로 채우지 않습니다/);
  assert.match(full, /날씨 · 기온/);
  assert.match(full, /맑음 14~22°C/);
  assert.match(full, /제출 대기 \(2건 접수\)/);
  assert.match(full, /지출 · 영수증/);
  assert.match(full, /\$120\.50/);
  assert.match(full, /\[막힘\] 화기작업 승인/);
  assert.match(full, /\[승인\] 고소작업 허가 완료/);
  assert.match(full, /\[준비\] 보안경 확보/);

  // Deduplication check: inside <li> elements, workToday and workTomorrow each appear once.
  const cardsHtml = h.app.renderClosingCards({
    field: { workToday: '3층 주배관 75% 완료', workTomorrow: '3층 수압시험 준비' },
    narrative: { done: ['3층 주배관 75% 완료'], tomorrow: ['3층 수압시험 준비'] },
    metrics: { labor: { final: 5, reported: 5, actualQr: 5, gap: 0 } },
  }, {});
  assert.equal((cardsHtml.match(/<li>3층 주배관 75% 완료<\/li>/g) || []).length, 1);
  assert.equal((cardsHtml.match(/<li>3층 수압시험 준비<\/li>/g) || []).length, 1);
});

test('STEP 1 renders missing-items banner and fillMissingFromSuggested fills only blank sections without overwriting user text', async () => {
  const h = createHarness((method) => {
    if (method === 'api_getDailyPlan') {
      return {
        success: true,
        date: '2026-12-08',
        status: 'draft',
        isNew: false,
        plan: {
          weather: '',
          temperature: '',
          tbmTime: '07:00',
          tbmLeader: '',
          tbmHeadcount: 0,
          workScope: '소장이 직접 적은 작업 개요',
          crews: [],
          hazards: [],
          permits: [],
          equipment: [],
          notes: '',
        },
        suggested: {
          weather: '맑음',
          temperature: '10~18°C',
          tbmTime: '07:00',
          tbmLeader: '',
          tbmHeadcount: 5,
          workScope: 'AI 기본 개요',
          crews: [{ company: '대한설비', trade: '배관', headcount: 5, location: '3층', work: '주배관 용접' }],
          hazards: [{ hazard: '화재 위험', control: '소화기 비치 및 화기감시자 배치' }],
          permits: [{ no: '', type: '화기작업 허가서', title: '필요 — 아직 발행되지 않음(AI 판단)', status: '미발행' }],
          equipment: [],
          notes: '',
        },
        missing: [
          { key: 'crews', label: '공종별 투입 인원', question: '오늘 투입되는 공종별 인원(업체·공종·인원수)을 입력해 주세요.' },
          { key: 'hazards', label: '위험요인 및 대책', question: '금일 작업의 주요 위험요인과 안전 대책을 확인·입력해 주세요.' },
        ],
        fillableFromSuggested: ['weather', 'temperature', 'crews', 'hazards', 'permits'],
      };
    }
    return { reports: [] };
  });

  h.app.render('2026-12-08');
  await settle();

  const before = h.getFullHtml();
  assert.match(before, /확인·입력이 필요한 항목 \(2건\)/);
  assert.match(before, /비어 있는 칸 자동 채우기/);

  h.window.document.querySelectorAll = (sel) => {
    if (sel === '[data-dr]') {
      return [
        { getAttribute: () => 'workScope', value: '소장이 직접 적은 작업 개요' },
        { getAttribute: () => 'weather', value: '' },
        { getAttribute: () => 'temperature', value: '' },
        { getAttribute: () => 'tbmTime', value: '07:00' },
        { getAttribute: () => 'tbmLeader', value: '' },
        { getAttribute: () => 'tbmHeadcount', value: '0' },
        { getAttribute: () => 'notes', value: '' },
      ];
    }
    return [];
  };

  h.app.fillMissingFromSuggested();
  await settle();

  assert.equal(h.app._state.plan.plan.workScope, '소장이 직접 적은 작업 개요');
  assert.equal(h.app._state.plan.plan.weather, '맑음');
  assert.equal(h.app._state.plan.plan.crews.length, 1);
  assert.equal(h.app._state.plan.plan.hazards[0].hazard, '화재 위험');
  assert.equal(h.app._state.plan.plan.permits[0].type, '화기작업 허가서');
  assert.equal(h.app._state.plan.plan.tbmHeadcount, 5);
  assert.equal(h.app._state.plan.fillableFromSuggested.length, 0);
});
