/**
 * 오늘 작업 기록 — 아침 계획과 저녁 결과를 같은 날짜의 한 기록에서 이어 쓴다.
 *
 * 이 화면의 유일한 설계 원칙: <b>빈 종이를 주지 않는다.</b>
 * 열면 ERP 가 아는 것(안전 작업카드·장비 대장·전날 마감·출역 인원)이 이미 채워져 있고,
 * 현장소장은 작업 내용·위험요인·특이사항만 손보면 된다. 빈 양식을 주면 아무도 안 쓴다.
 *
 * 자동으로 채운 칸은 초록 점으로 표시한다 — 사람이 쓴 것과 기계가 채운 것을 눈으로
 * 가릴 수 있어야 나중에 "이 숫자 누가 넣었냐" 를 따질 수 있다.
 *
 * 위험요인(PTP/JHA)만은 자동으로 채우지 않는다. 그날 그 작업을 보고 사람이 판단해야
 * 하는 것이고, 기계가 채운 위험요인은 아무도 읽지 않는다.
 */
(function (global) {
  'use strict';

  var A = null;
  function ui() { if (!A) A = global.AdminUI; return A; }

  var state = {
    date: null,
    plan: null,           // api_getDailyPlan 응답
    closing: null,        // api_getDailyClosing 응답
    dispatches: null,
    dirty: false,
    pollTimer: null,
    pollAttempts: 0,
  };

  function clearClosingCache(reportId) {
    if (!global.apiCache) return;
    delete global.apiCache['api_getDailyClosings[]'];
    if (reportId) {
      delete global.apiCache['api_getDailyClosing' + JSON.stringify([reportId])];
    }
    Object.keys(global.apiCache).forEach(function (k) {
      if (k.indexOf('api_getDailyClosing') === 0) delete global.apiCache[k];
    });
  }

  function stopPoll() {
    if (state.pollTimer) {
      global.clearTimeout(state.pollTimer);
      state.pollTimer = null;
    }
  }

  function isMounted() {
    return !!(global.document && global.document.getElementById('dr-page-root'));
  }

  function call(method, args) {
    return global.gsRun(method, args || [], null).then(function (res) {
      if (!res) throw new Error('서버 응답이 없습니다.');
      if (res.success === false) throw new Error(res.error || '요청이 거부되었습니다.');
      return res;
    });
  }

  function paint(html) { document.getElementById('page-container').innerHTML = html; }

  function today() {
    var d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }

  /* ══════════════════════ 진입 ══════════════════════ */

  function render() {
    stopPoll();
    if (!state.date) state.date = today();
    paint('<div id="dr-page-root" style="padding:60px;text-align:center;color:var(--text-tertiary)">일일 보고를 불러오는 중…</div>');
    load().then(draw).catch(function (e) {
      paint('<div id="dr-page-root" style="padding:60px;text-align:center;color:var(--status-danger,#dc2626)">' + ui().esc(e.message) + '</div>');
    });
  }

  function load() {
    return Promise.all([
      call('api_getDailyPlan', [state.date]),
      call('api_getReportDispatches', [state.date]),
    ]).then(function (r) {
      state.plan = r[0];
      state.dispatches = r[1];
      state.dirty = false;
      return loadClosing();
    });
  }

  function setDate(v) {
    if (!v) return;
    if (state.dirty && !global.confirm('저장하지 않은 내용이 있습니다. 날짜를 바꾸면 사라집니다. 계속할까요?')) {
      draw();
      return;
    }
    stopPoll();
    state.date = v;
    state.closing = null;
    state.pollAttempts = 0;
    render();
  }

  /* ══════════════════════ 그리기 ══════════════════════ */

  function draw() {
    var u = ui();
    var p = state.plan || {};
    var mailNote = (state.dispatches && state.dispatches.mailReady === false)
      ? state.dispatches.mailNote : null;

    var head = u.pageHeader(
      '오늘 작업 기록',
      (p.site && p.site.name ? p.site.name + ' · ' : '') + '아침 계획부터 현장 실행, 마감 결과와 내일 계획까지 한 기록으로 이어집니다.',
      u.rowButton('수신처 관리', 'AdminDailyReport.openRecipients()') +
      u.rowButton('발송 이력', 'AdminDailyReport.openHistory()')
    );

    var bar =
      '<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:16px">' +
        '<input type="date" value="' + u.esc(state.date) + '" onchange="AdminDailyReport.setDate(this.value)" ' +
          'style="padding:8px 11px;border-radius:8px;border:1px solid var(--border-default);' +
          'background:var(--bg-base);color:var(--text-primary);font-size:13px;font-family:inherit">' +
        '<span style="font-size:12px;color:var(--text-tertiary)">날짜를 선택하면 그날의 계획과 결과가 함께 열립니다.</span>' +
      '</div>';

    var note = mailNote
      ? '<div style="padding:10px 14px;margin-bottom:14px;border-radius:8px;background:var(--bg-panel);' +
        'border:1px solid var(--status-warning);color:var(--text-secondary);font-size:12px;line-height:1.6">' +
        '<b style="color:var(--status-warning)">메일 서버 미설정</b> — ' + u.esc(mailNote) +
        ' 지금은 [발송] 을 누르면 메일앱이 열리고 내용이 채워집니다.</div>'
      : '';

    paint(
      '<div id="dr-page-root">' +
        head + bar + note +
        '<div id="dr-flow-host">' + dayFlow() + '</div>' +
        planBody() +
        '<div id="dr-closing-host">' + closingBody() + '</div>' +
      '</div>'
    );
    bindDirty();
    syncClosingPoll();
  }

  function redrawClosingOnly() {
    var flowEl = document.getElementById('dr-flow-host');
    var closingEl = document.getElementById('dr-closing-host');
    if (flowEl && closingEl) {
      flowEl.innerHTML = dayFlow();
      closingEl.innerHTML = closingBody();
      syncClosingPoll();
      return;
    }
    draw();
  }

  /** 같은 날의 진행 상태를 한 줄로 보여 준다. 계획과 마감이 서로 다른 문서처럼 보이지 않게 한다. */
  function dayFlow() {
    var p = state.plan || {};
    var c = state.closing || {};
    var planDone = p.status === 'submitted';
    var closingDone = c.status === 'done';
    var closingWriting = c.status === 'writing';
    var closingFailed = c.status === 'failed';
    var live = !closingDone && !closingWriting && (planDone || (c.metrics && c.metrics.ops && c.metrics.ops.batches > 0));

    function step(no, title, detail, done, active) {
      var color = done ? 'var(--status-success,#16a34a)' : (active ? 'var(--brand-primary)' : 'var(--text-tertiary)');
      return '<div style="flex:1;min-width:190px;padding:13px 15px;border:1px solid ' +
        (done || active ? color : 'var(--border-default)') + ';border-radius:10px;background:var(--bg-surface)">' +
        '<div style="display:flex;align-items:center;gap:8px;margin-bottom:4px">' +
        '<span style="display:inline-grid;place-items:center;width:22px;height:22px;border-radius:50%;background:' + color +
        ';color:#fff;font-size:11px;font-weight:800">' + (done ? '✓' : no) + '</span>' +
        '<b style="font-size:13px;color:var(--text-primary)">' + title + '</b></div>' +
        '<div style="font-size:11px;line-height:1.5;color:var(--text-tertiary);padding-left:30px">' + detail + '</div></div>';
    }

    var closingDetail = closingDone
      ? '마감 및 ERP 반영 완료'
      : (closingWriting
        ? '백그라운드에서 보고서 작성 중…'
        : (closingFailed ? '마감 실패 — 다시 마감 필요' : '결과 확인 후 한 번에 마감'));

    return '<section style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px">' +
      step('1', '작업 시작 전', planDone ? '계획 확정 완료' : '계획 확인·확정 필요', planDone, !planDone) +
      step('2', '현장 실행', closingDone ? '당일 기록 수집 완료' : '사진·진척·인력·요청을 계속 수집', closingDone, live) +
      step('3', '작업 마감', closingDetail, closingDone, closingWriting || closingFailed) +
      '</section>';
  }

  /* ══════════════════════ 작업계획서 ══════════════════════ */

  function planBody() {
    var u = ui();
    var p = state.plan || {};
    var d = p.plan || {};
    var submitted = p.status === 'submitted';

    var status = submitted
      ? u.badge('제출 완료 ' + (p.submittedAt || ''), 'ok')
      : u.badge('작성 중 (초안)', 'warn');

    var fillable = p.fillableFromSuggested || [];
    var missing = (!submitted && p.missing) ? p.missing : [];

    var actions =
      '<div style="display:flex;gap:8px;flex-wrap:wrap;margin:18px 0 8px">' +
        u.primaryButton(submitted ? '작업 시작 다시 확정' : '작업 시작 확정', 'AdminDailyReport.savePlan(true)', 'check-circle') +
        u.rowButton('임시저장', 'AdminDailyReport.savePlan(false)') +
        (fillable.length ? u.rowButton('비어 있는 칸 자동 채우기', 'AdminDailyReport.fillMissingFromSuggested()') : '') +
        u.rowButton('계획서 미리보기', 'AdminDailyReport.preview(\'plan\')') +
        u.rowButton('원청 계획서 발송', 'AdminDailyReport.send(\'plan\')') +
      '</div>';

    var helperText = p.isNew
      ? 'ERP 가 아는 내용으로 초안을 채웠습니다 — 확인한 뒤 [작업 시작 확정]을 누르면 제출 완료로 바뀝니다.'
      : (!submitted
        ? '임시저장 상태(작성 중)입니다. 오늘 작업을 확정하려면 [작업 시작 확정]을 눌러 주세요.'
        : '');

    var missingBanner = missing.length
      ? '<section style="background:rgba(245,158,11,.08);border:1px solid rgba(245,158,11,.35);' +
        'border-radius:12px;padding:12px 16px;margin-bottom:14px">' +
        '<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:6px">' +
        '<b style="font-size:12px;color:var(--status-warning,#b45309)">확인·입력이 필요한 항목 (' + missing.length + '건)</b>' +
        (fillable.length ? u.rowButton('비어 있는 칸 자동 채우기', 'AdminDailyReport.fillMissingFromSuggested()') : '') +
        '</div>' +
        '<ul style="margin:0;padding-left:18px;font-size:12px;line-height:1.6;color:var(--text-primary)">' +
        missing.map(function (m) {
          return '<li><b>' + u.esc(m.label || '') + '</b> — ' + u.esc(m.question || '') + '</li>';
        }).join('') +
        '</ul></section>'
      : (fillable.length
        ? '<div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;' +
          'background:rgba(22,163,74,.07);border:1px solid rgba(22,163,74,.25);border-radius:10px;padding:10px 14px;margin-bottom:14px">' +
          '<span style="font-size:12px;color:var(--text-primary)">임시저장 이후 ERP/AI 가 새로 준비한 초안이 있습니다.</span>' +
          u.rowButton('비어 있는 칸 자동 채우기', 'AdminDailyReport.fillMissingFromSuggested()') + '</div>'
        : '');

    return '<div style="display:flex;align-items:end;justify-content:space-between;gap:12px;flex-wrap:wrap;margin:8px 0 14px">' +
      '<div><div style="font-size:11px;font-weight:800;color:var(--brand-primary);letter-spacing:.06em">STEP 1 · 작업 시작 전</div>' +
      '<h2 style="margin:4px 0 0;font-size:18px;color:var(--text-primary)">오늘 작업 계획</h2></div>' + status + '</div>' +
      (helperText
        ? '<div style="display:flex;align-items:center;gap:10px;margin-bottom:14px">' +
          '<span style="font-size:12px;color:var(--text-tertiary)">' + u.esc(helperText) + '</span></div>'
        : '') +
      missingBanner +

      card('기본 정보',
        grid([
          field('weather', '날씨', d.weather, 'text', '맑음 / 흐림 / 비'),
          field('temperature', '기온', d.temperature, 'text', '18~26°C'),
          field('tbmTime', 'TBM 시각', d.tbmTime, 'time', ''),
          field('tbmLeader', 'TBM 진행자', d.tbmLeader, 'text', '이름'),
          field('tbmHeadcount', 'TBM 참석(명)', d.tbmHeadcount, 'number', '', true),
        ])
      ) +

      card('금일 작업 개요',
        textarea('workScope', d.workScope, 4, '오늘 무엇을 어디까지 하는지. 전날 마감의 «내일 할 일» 을 가져와 채웠습니다.'),
        p.suggested && p.suggested.workScope ? true : false
      ) +

      card('공종별 투입 인원',
        editTable('crews', d.crews || []),
        (p.suggested && (p.suggested.crews || []).length) ? true : false
      ) +

      card('위험요인 및 대책 (PTP / JHA)',
        editTable('hazards', d.hazards || []) +
        '<p style="margin:8px 0 0;font-size:11px;color:var(--text-tertiary);line-height:1.6">' +
        '금일 작업 내용과 안전 카드를 바탕으로 AI 가 위험요인 초안을 제안합니다 — ' +
        '현장 상황을 직접 확인해 수정·확정해 주세요.</p>',
        (p.suggested && (p.suggested.hazards || []).length) ? true : false
      ) +

      card('작업허가서 (PTW)',
        editTable('permits', d.permits || []),
        (p.suggested && (p.suggested.permits || []).length) ? true : false
      ) +

      card('금일 사용 장비',
        editTable('equipment', d.equipment || []),
        (p.suggested && (p.suggested.equipment || []).length) ? true : false
      ) +

      card('특이사항 · 원청 요청', textarea('notes', d.notes, 3, '자재 반입, 협조 요청, 예정된 검사 등')) +

      actions;
  }

  /** 자동으로 채워진 구역에 초록 점을 단다 — 사람이 쓴 것과 구분되어야 한다. */
  function card(title, inner, autofilled) {
    var u = ui();
    return '<section style="background:var(--bg-surface);border:1px solid var(--border-default);' +
      'border-radius:12px;padding:16px 18px;margin-bottom:14px">' +
      '<h3 style="margin:0 0 12px;font-size:13px;font-weight:700;color:var(--text-primary);' +
      'display:flex;align-items:center;gap:7px">' +
      (autofilled ? '<span title="ERP 가 채운 칸입니다" style="width:7px;height:7px;border-radius:50%;' +
        'background:var(--status-success,#16a34a);display:inline-block"></span>' : '') +
      u.esc(title) + '</h3>' + inner + '</section>';
  }

  function grid(cells) {
    return '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px">' +
      cells.join('') + '</div>';
  }

  function field(name, label, value, type, placeholder) {
    var u = ui();
    return '<div><label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:5px">' +
      u.esc(label) + '</label>' +
      '<input type="' + (type || 'text') + '" data-dr="' + u.esc(name) + '" value="' + u.esc(value == null ? '' : value) + '" ' +
      'placeholder="' + u.esc(placeholder || '') + '" ' +
      'style="width:100%;padding:8px 11px;border-radius:8px;border:1px solid var(--border-default);' +
      'background:var(--bg-base);color:var(--text-primary);font-size:13px;font-family:inherit"></div>';
  }

  function textarea(name, value, rows, placeholder) {
    var u = ui();
    return '<textarea data-dr="' + u.esc(name) + '" rows="' + (rows || 3) + '" placeholder="' + u.esc(placeholder || '') + '" ' +
      'style="width:100%;padding:10px 12px;border-radius:8px;border:1px solid var(--border-default);' +
      'background:var(--bg-base);color:var(--text-primary);font-size:13px;font-family:inherit;line-height:1.6;' +
      'resize:vertical">' + u.esc(value == null ? '' : value) + '</textarea>';
  }

  /**
   * 줄을 더하고 지울 수 있는 표.
   *
   * 화면에서 값을 읽을 때 DOM 을 훑는다(상태를 이중으로 들고 있지 않는다). 입력 도중
   * 다시 그리지 않으므로 커서가 튀지 않고, 저장 순간의 화면이 곧 저장되는 내용이다.
   */
  function editTable(key, rows) {
    var u = ui();
    var cols = COLS[key];
    var widths = cols.map(function (c) { return c[2]; }).join(' ') + ' 34px';

    var header = '<div style="display:grid;grid-template-columns:' + widths + ';gap:6px;margin-bottom:5px">' +
      cols.map(function (c) {
        return '<div style="font-size:10px;letter-spacing:.04em;text-transform:uppercase;' +
          'color:var(--text-tertiary);font-weight:600">' + u.esc(c[1]) + '</div>';
      }).join('') + '<div></div></div>';

    var body = (rows || []).map(function (r) { return rowHtml(key, r); }).join('');

    return header +
      '<div id="dr-rows-' + key + '">' + body + '</div>' +
      '<button type="button" onclick="AdminDailyReport.addRow(\'' + key + '\')" ' +
      'style="margin-top:8px;padding:6px 12px;border-radius:6px;border:1px dashed var(--border-default);' +
      'background:transparent;color:var(--text-secondary);font-size:12px;cursor:pointer;font-family:inherit">' +
      '+ 줄 추가</button>';
  }

  function rowHtml(key, r) {
    var u = ui();
    var cols = COLS[key];
    var widths = cols.map(function (c) { return c[2]; }).join(' ') + ' 34px';
    return '<div class="dr-row" data-grp="' + key + '" style="display:grid;grid-template-columns:' + widths +
      ';gap:6px;margin-bottom:5px">' +
      cols.map(function (c) {
        var v = r && r[c[0]] != null ? r[c[0]] : '';
        return '<input data-col="' + u.esc(c[0]) + '" value="' + u.esc(v) + '" ' +
          'style="padding:7px 9px;border-radius:6px;border:1px solid var(--border-default);' +
          'background:var(--bg-base);color:var(--text-primary);font-size:12px;font-family:inherit;min-width:0">';
      }).join('') +
      '<button type="button" onclick="this.parentNode.remove()" title="이 줄 삭제" ' +
      'style="border:1px solid var(--border-default);background:transparent;color:var(--text-tertiary);' +
      'border-radius:6px;cursor:pointer;font-size:14px;line-height:1">×</button></div>';
  }

  var COLS = {
    crews: [['company', '업체', '1.4fr'], ['trade', '공종', '1fr'], ['headcount', '인원', '70px'],
            ['location', '작업 위치', '1.2fr'], ['work', '작업 내용', '1.6fr']],
    hazards: [['hazard', '위험요인', '1fr'], ['control', '안전 대책', '1.4fr']],
    permits: [['no', '번호', '140px'], ['type', '종류', '140px'], ['title', '작업', '1fr']],
    equipment: [['name', '장비', '1.2fr'], ['code', '번호', '150px'], ['use', '용도', '1.4fr']],
  };

  function addRow(key) {
    var host = document.getElementById('dr-rows-' + key);
    if (!host) return;
    host.insertAdjacentHTML('beforeend', rowHtml(key, {}));
    state.dirty = true;
  }

  // page-container 는 다시 그려도 요소 자체는 그대로라, 그릴 때마다 붙이면 리스너가
  // 쌓인다. 한 번만 붙이고 그 뒤로는 위임으로 받는다.
  var dirtyBound = false;
  function bindDirty() {
    if (dirtyBound) return;
    var host = document.getElementById('page-container');
    if (!host) return;
    host.addEventListener('input', function () { state.dirty = true; });
    dirtyBound = true;
  }

  /** 화면에서 값을 걷는다 — 저장 순간에 보이는 것이 그대로 저장된다. */
  function collectPlan() {
    var out = {};
    document.querySelectorAll('[data-dr]').forEach(function (el) {
      out[el.getAttribute('data-dr')] = el.value;
    });

    Object.keys(COLS).forEach(function (key) {
      var rows = [];
      var host = document.getElementById('dr-rows-' + key);
      if (host) {
        host.querySelectorAll('.dr-row').forEach(function (row) {
          var o = {};
          row.querySelectorAll('[data-col]').forEach(function (i) { o[i.getAttribute('data-col')] = i.value; });
          rows.push(o);
        });
      }
      out[key] = rows;
    });

    return out;
  }

  function savePlan(submit) {
    var u = ui();
    var payload = collectPlan();

    return call('api_saveDailyPlan', [payload, state.date, !!submit]).then(function (res) {
      state.dirty = false;
      u.toast(res.message || '저장했습니다.');
      return load().then(draw);
    }).catch(function (e) { u.toast(e.message, 'error'); });
  }

  /**
   * 임시저장된 계획서에서 비어 있는 칸만 최신 ERP/AI 초안으로 채운다.
   * 사람이 이미 적어 둔 내용은 절대 덮어쓰지 않는다.
   */
  function fillMissingFromSuggested() {
    var u = ui();
    if (!state.plan || !state.plan.suggested) return;
    var cur = collectPlan();
    var sug = state.plan.suggested;
    var filled = 0;

    ['workScope', 'weather', 'temperature', 'notes'].forEach(function (k) {
      if (!String(cur[k] || '').trim() && String(sug[k] || '').trim()) {
        cur[k] = sug[k];
        filled++;
      }
    });
    ['crews', 'hazards', 'permits', 'equipment'].forEach(function (k) {
      if ((!cur[k] || !cur[k].length) && sug[k] && sug[k].length) {
        cur[k] = sug[k].map(function (r) { return Object.assign({}, r); });
        filled++;
      }
    });
    if ((!cur.tbmHeadcount || Number(cur.tbmHeadcount) === 0) && cur.crews && cur.crews.length) {
      cur.tbmHeadcount = cur.crews.reduce(function (sum, c) { return sum + (Number(c.headcount) || 0); }, 0);
    }

    state.plan.plan = cur;
    state.plan.fillableFromSuggested = [];
    state.dirty = true;
    draw();
    u.toast(filled > 0 ? '비어 있던 ' + filled + '개 구역을 자동 초안으로 채웠습니다. 확인 후 저장해 주세요.' : '채울 빈 항목이 없습니다.');
  }

  /* ══════════════════════ 마감보고서 ══════════════════════ */

  function loadClosing(knownId) {
    clearClosingCache(knownId);
    if (knownId) {
      return call('api_getDailyClosing', [knownId]).then(function (full) {
        state.closing = full;
      }).catch(function () {
        if (!state.closing) state.closing = { missing: true };
      });
    }
    return call('api_getDailyClosings', []).then(function (res) {
      var row = (res.reports || []).filter(function (r) { return r.date === state.date; })[0];
      if (!row) { state.closing = { missing: true }; return; }
      clearClosingCache(row.id);
      return call('api_getDailyClosing', [row.id]).then(function (full) { state.closing = full; });
    }).catch(function () { state.closing = { missing: true }; });
  }

  function elapsedSeconds(c) {
    var iso = c && (c.closedAtIso || c.updatedAtIso);
    if (!iso) return null;
    var started = Date.parse(iso);
    if (isNaN(started)) return null;
    return Math.max(0, Math.floor((Date.now() - started) / 1000));
  }

  function formatElapsed(sec) {
    if (sec == null) return '';
    if (sec < 60) return sec + '초 경과';
    var m = Math.floor(sec / 60);
    var s = sec % 60;
    return m + '분 ' + (s < 10 ? '0' : '') + s + '초 경과';
  }

  function syncClosingPoll() {
    stopPoll();
    if (!state.closing || state.closing.status !== 'writing') {
      state.pollAttempts = 0;
      return;
    }
    if (!isMounted()) return;

    var delay = Math.min(3000 + state.pollAttempts * 500, 5000);
    var targetDate = state.date;
    var targetId = state.closing.id || null;
    state.pollTimer = global.setTimeout(function () {
      state.pollTimer = null;
      if (!isMounted() || state.date !== targetDate || !state.closing || state.closing.status !== 'writing') {
        return;
      }
      state.pollAttempts += 1;
      loadClosing(targetId).then(function () {
        if (!isMounted() || state.date !== targetDate) return;
        redrawClosingOnly();
      });
    }, delay);
  }

  function closingBody() {
    var u = ui();
    var c = state.closing;

    var sectionHead = '<div style="margin:30px 0 14px;padding-top:22px;border-top:1px solid var(--border-default)">' +
      '<div style="font-size:11px;font-weight:800;color:var(--brand-primary);letter-spacing:.06em">STEP 2–3 · 현장 실행과 마감</div>' +
      '<h2 style="margin:4px 0 0;font-size:18px;color:var(--text-primary)">오늘 작업 결과</h2>' +
      '<p style="margin:5px 0 0;font-size:12px;line-height:1.6;color:var(--text-tertiary)">현장 기록·출퇴근·공정·자재 요청·문제점이 모입니다. 마감하면 내일 계획까지 같은 기록에 확정됩니다.</p></div>';

    if (!c || c.missing || c.status === 'open') {
      return sectionHead + '<section style="background:var(--bg-surface);border:1px solid var(--border-default);' +
        'border-radius:12px;padding:44px 18px;text-align:center">' +
        '<p style="margin:0 0 6px;font-size:14px;color:var(--text-primary);font-weight:600">' +
        u.esc(state.date) + ' 마감이 아직 실행되지 않았습니다.</p>' +
        '<p style="margin:0 0 18px;font-size:12px;color:var(--text-tertiary);line-height:1.7">' +
        '마감을 실행하면 그날 출역 인원 · 공정 · 자재 · 안전 · 사진을 모아 보고서를 만듭니다.<br>' +
        '숫자는 시스템이 세고, 문장은 AI 가 그 숫자를 근거로 씁니다.</p>' +
        u.primaryButton('오늘 작업 마감', 'AdminDailyReport.runClosing()', 'play') + '</section>';
    }

    if (c.status === 'writing') {
      var sec = elapsedSeconds(c);
      var elapsedText = formatElapsed(sec);
      var slowNote = sec != null && sec >= 180
        ? '<p style="margin:8px 0 0;font-size:12px;color:var(--status-warning)">예상보다 오래 걸리고 있습니다. 아래 [다시 마감]을 눌러 다시 시도할 수 있습니다.</p>'
        : '';
      return sectionHead + '<section style="background:var(--bg-surface);border:1px solid var(--border-default);' +
        'border-radius:12px;padding:38px 18px;text-align:center;color:var(--text-secondary);font-size:13px">' +
        '<div style="font-size:14px;font-weight:600;color:var(--text-primary)">보고서를 작성하는 중입니다…' +
        (elapsedText ? ' <span style="font-weight:500;color:var(--text-tertiary)">(' + u.esc(elapsedText) + ')</span>' : '') + '</div>' +
        '<p style="margin:8px 0 0;font-size:12px;color:var(--text-tertiary);line-height:1.6">' +
        '전용 백그라운드 작업으로 집계와 요약을 만들고 있습니다. 보통 10~60초 걸리며 완료되면 자동으로 열립니다.</p>' +
        slowNote +
        '<div style="margin-top:16px;display:flex;gap:8px;justify-content:center;flex-wrap:wrap">' +
        u.rowButton('새로고침', 'AdminDailyReport.refreshClosing()') +
        u.rowButton('다시 마감', 'AdminDailyReport.runClosing()') +
        '</div></section>';
    }

    if (c.status === 'failed') {
      return sectionHead + '<section style="background:var(--bg-surface);border:1px solid var(--status-danger,#dc2626);' +
        'border-radius:12px;padding:34px 18px;text-align:center">' +
        '<p style="margin:0 0 8px;font-size:14px;color:var(--status-danger,#dc2626);font-weight:700">' +
        u.esc(state.date) + ' 마감 보고서 작성에 실패했습니다.</p>' +
        '<p style="margin:0 0 18px;font-size:12px;color:var(--text-secondary);line-height:1.6;max-width:540px;margin-left:auto;margin-right:auto">' +
        u.esc(c.error || '서버 작업이 중단되었습니다. 다시 마감을 실행해 주세요.') + '</p>' +
        u.primaryButton('다시 마감', 'AdminDailyReport.runClosing()', 'play') + '</section>';
    }

    var n = c.narrative || {};
    var m = c.metrics || {};
    var labor = m.labor || {};
    var f = c.field || {};

    var actions = '<div style="display:flex;gap:8px;flex-wrap:wrap;margin:18px 0 8px">' +
      u.primaryButton('원청 마감보고서 발송', 'AdminDailyReport.send(\'closing\')', 'paper-plane-tilt') +
      u.rowButton('마감보고서 미리보기', 'AdminDailyReport.preview(\'closing\')') +
      u.rowButton('다시 마감', 'AdminDailyReport.runClosing()') + '</div>';

    var planned = (state.plan && state.plan.plan) || {};

    return sectionHead + renderClosingCards(c, planned) + actions;
  }

  function uniqueLines(items) {
    var out = [];
    var seen = {};
    (items || []).forEach(function (x) {
      if (x == null) return;
      var s = String(x).trim();
      if (!s) return;
      var k = s.replace(/\s+/g, ' ').toLowerCase();
      if (seen[k]) return;
      seen[k] = true;
      out.push(s);
    });
    return out;
  }

  /**
   * 마감 보고서 카드 본문 — 일일보고서 화면과 현장 상황실(opsroom)이 단 하나의 렌더러를 공유한다.
   */
  function renderClosingCards(c, planned) {
    var u = ui();
    var n = (c && c.narrative) || {};
    var m = (c && c.metrics) || {};
    var labor = m.labor || {};
    var f = (c && c.field) || m.field || {};
    planned = planned || {};

    var out = c && c.archiveUrl
      ? '<p style="color:#0f766e">문서함 · 일일 보고서에 저장되었습니다. <a target="_blank" rel="noopener" href="' + u.esc(c.archiveUrl) + '">저장된 보고서 열기</a></p>'
      : '';

    if (n.headline) {
      out += '<div style="padding:14px 16px;margin-bottom:14px;border-radius:10px;background:var(--bg-panel);' +
        'border-left:3px solid var(--brand-primary);font-size:14px;font-weight:600;color:var(--text-primary);' +
        'line-height:1.6">' + u.esc(n.headline) + '</div>';
    }

    var plannedCrew = (planned.crews || []).reduce(function (sum, row) {
      return sum + (parseInt(row.headcount, 10) || 0);
    }, 0);
    if (planned.workScope || plannedCrew > 0 || f.workToday || (n.done || []).length) {
      out += card('계획과 결과 연결',
        '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:10px">' +
        compareCell('아침 계획', planned.workScope || '확정된 작업계획이 없습니다.') +
        compareCell('실제 작업', f.workToday || (n.done || []).join('\n') || '현장 결과가 아직 입력되지 않았습니다.') +
        compareCell('계획 인원', plannedCrew ? plannedCrew + '명' : '계획 인원 없음') +
        compareCell('실제 인원', (labor.final || 0) + '명') +
        '</div>' +
        '<p style="margin:10px 0 0;font-size:11px;line-height:1.6;color:var(--text-tertiary)">' +
        '계획과 결과가 다르면 잘못된 것으로 덮어쓰지 않고 차이를 그대로 남깁니다. 차이는 다음 날 계획과 공정 조정의 근거가 됩니다.</p>');
    }

    var laborStats = [
      stat('최종 확정', (labor.final || 0) + '명'),
      stat('현장 보고', (labor.reported || 0) + '명'),
      stat('QR 실적', (labor.actualQr || 0) + '명'),
      stat('차이', (labor.gap === 0 ? '없음' : (labor.gap > 0 ? '+' : '') + (labor.gap || 0) + '명'),
        labor.gap !== 0),
    ];
    if ((labor.todayHours || 0) > 0 || (labor.cumulativeHours || 0) > 0) {
      laborStats.push(stat('금일 공수', Number(labor.todayHours || 0).toFixed(1) + 'h'));
      laborStats.push(stat('누적 공수', Number(labor.cumulativeHours || 0).toFixed(1) + 'h'));
    }
    var w = m.weather || {};
    var wText = [w.weather || f.weather || '', w.temperature || f.temperature || ''].filter(Boolean).join(' ');
    if (wText) {
      laborStats.push(stat('날씨 · 기온', wText));
    }
    out += card('출역 인원 · 공수', grid(laborStats), true);

    var eq = m.equipment || {};
    var sf = m.safety || {};
    var ph = m.photos || {};
    var sc = m.schedule || {};
    var opsStats = [
      stat('가동 장비', (eq.count || 0) + ' / ' + (eq.onSite || 0) + '대'),
      stat('TBM', (sf.tbmDone || 0) + ' / ' + (sf.cards || 0) + '건'),
      stat('작업허가서', (sf.permits || 0) + '건'),
      stat('미해결 지적', (sf.issues || 0) + '건', (sf.issues || 0) > 0),
      stat('첨부 사진', (ph.count || 0) + '장'),
      stat('현장 진도율', (f.progressRate || 0) + '%'),
    ];
    if (sc.rate != null) {
      opsStats.push(stat('공정표 기준', sc.rate + '% (' + (sc.done || 0) + '/' + (sc.tasks || 0) + ')'));
    }
    out += card('장비 · 안전 · 사진 · 진도', grid(opsStats), true);

    var tr = m.tradeReports || {};
    if ((tr.rows || []).length) {
      var trWarn = (tr.missingTrades || []).length
        ? '<p style="margin:0 0 10px;font-size:12px;color:var(--status-warning)">미제출: ' + u.esc(tr.missingTrades.join(', ')) + '</p>'
        : '';
      out += card(
        '공종 · 부서별 보고 (' + (tr.submitted || 0) + '/' + (tr.total || 0) + ' 제출)',
        trWarn + miniTable(
          ['공종/부서', '상태', '인원', '보고자', '요약'],
          tr.rows.map(function (r) {
            var stLabel = r.submitted
              ? ('제출 ' + (r.submittedAt || ''))
              : ((r.entries || 0) > 0 ? ('제출 대기 (' + r.entries + '건 접수)') : '미제출');
            return [
              r.trade || '',
              stLabel,
              (r.headcount || 0) + '명',
              r.submittedBy || '—',
              (r.highlights || []).slice(0, 3).join(' · ') || (r.note || '—'),
            ];
          })
        ),
        true
      );
    }

    var mat = m.materials || {};
    if (mat.hasActivity) {
      var matHtml = '';
      if ((mat.receipts || []).length) {
        matHtml += miniTable(
          ['구분', '공급업체', 'PO / 납품번호', '입고 품목', '상태'],
          mat.receipts.map(function (r) {
            return [
              '입고',
              r.vendor || '',
              [r.poNo, r.deliveryNo].filter(Boolean).join(' / ') || '—',
              (r.items || []).join(', '),
              r.statusLabel || '',
            ];
          })
        ) + '<p style="margin:4px 0 10px;font-size:11px;color:var(--text-tertiary)">※ 자재 입고는 반입 기록이며 시공 완료를 뜻하지 않습니다.</p>';
      }
      if ((mat.movements || []).length) {
        matHtml += miniTable(
          ['수불', '품목', '수량', '공정', '비고'],
          mat.movements.map(function (mv) {
            return [
              mv.kindLabel || '',
              mv.itemName || '',
              ((mv.quantity || '') + ' ' + (mv.unit || '')).trim(),
              mv.wbsCode || '—',
              mv.note || '',
            ];
          })
        );
      }
      var prRows = [];
      (mat.requests || []).forEach(function (pr) {
        prRows.push(['구매요청', pr.code || '', pr.summary || '', pr.statusLabel || '']);
      });
      (mat.orders || []).forEach(function (ord) {
        prRows.push(['발주', ord.orderNumber || '', ord.vendor || '', ord.amount != null ? ((ord.currency || 'USD') + ' ' + ord.amount) : '발주 완료']);
      });
      if (prRows.length) {
        matHtml += miniTable(['구분', '번호', '내용 / 업체', '상태'], prRows);
      }
      out += card('자재 · 구매 · 입고 · 수불', matHtml, true);
    }

    var off = m.office || {};
    var lg = m.ledgers || {};
    if ((off.items || []).length || lg.hasActivity) {
      var offHtml = '';
      if ((off.items || []).length) {
        offHtml += miniTable(
          ['구분', '사무 보고 내용', '대상', '상태'],
          off.items.map(function (o) {
            return [o.label || '', o.summary || '', o.target || '—', o.state || ''];
          })
        );
      }
      if ((lg.submittals || []).length) {
        offHtml += miniTable(
          ['CSI', '제출물 (원장)', '상태', '일정'],
          lg.submittals.map(function (s) {
            return [
              s.csi || '—',
              (s.gate ? '[필수] ' : '') + (s.title || ''),
              s.status || '',
              (s.overdue ? '지연 · ' : '') + (s.approvedOn || s.submittedOn || s.plannedOn || '—'),
            ];
          })
        );
      }
      if ((lg.claims || []).length) {
        offHtml += miniTable(
          ['기성 계약', '회차', '상태', '참조'],
          lg.claims.map(function (cl) {
            return [cl.contractTitle || '', 'Rev.' + (cl.revision || 1), cl.status || '', cl.reference || cl.sentAt || '—'];
          })
        );
      }
      if ((lg.followups || []).length) {
        offHtml += miniTable(
          ['후속 추적 업무', '상태', '다음 조치', '기한'],
          lg.followups.map(function (wf) {
            return [wf.title || '', wf.overdue ? '기한 초과' : (wf.status || ''), wf.nextAction || '', wf.dueAt || '—'];
          })
        );
      }
      out += card('사무 · 공식 원장 현황', offHtml, true);
    }

    var expenses = m.expenses || [];
    if (expenses.length) {
      out += card(
        '지출 · 영수증',
        miniTable(
          ['내용', '금액', '상태'],
          expenses.map(function (ex) {
            return [
              ex.summary || '',
              (ex.amount || 0) > 0 ? ('$' + Number(ex.amount).toFixed(2)) : '—',
              ex.status === 'applied' ? '재무 반영' : '확인 대기',
            ];
          })
        ),
        true
      );
    }

    var dbAct = m.actions || {};
    var dbAttention = [].concat(dbAct.blockers || [], dbAct.overdue || []).map(function (a) {
      return '[' + (a.isBlocker ? '막힘' : '지연') + '] ' + (a.title || '') + (a.dueOn ? ' (기한 ' + a.dueOn + ')' : '');
    });
    var dbDone = n.aiFailed ? (dbAct.doneToday || []).map(function (a) { return '[' + (a.kind || '조치') + '] ' + (a.title || ''); }) : [];
    var dbTomorrow = n.aiFailed ? [].concat(dbAct.tomorrow || [], dbAct.undated || []).map(function (a) { return '[' + (a.kind || '예정') + '] ' + (a.title || ''); }) : [];

    [['done', '금일 작업 실적'], ['issues', '이슈 · 지연'], ['attention', '오늘 확인 필요'], ['tomorrow', '내일 계획']]
      .forEach(function (pair) {
        var raw = (n[pair[0]] || []).slice();
        if (pair[0] === 'done') {
          if (f.workToday) raw.unshift(f.workToday);
          raw = raw.concat(dbDone);
        }
        if (pair[0] === 'tomorrow') {
          if (f.workTomorrow) raw.unshift(f.workTomorrow);
          raw = raw.concat(dbTomorrow);
        }
        if (pair[0] === 'attention' && dbAttention.length && (!raw.length || n.aiFailed)) {
          raw = dbAttention.concat(raw);
        }
        var list = uniqueLines(raw);
        if (!list.length) return;
        out += card(pair[1], '<ul style="margin:0;padding-left:18px;font-size:13px;line-height:1.8;' +
          'color:var(--text-primary)">' +
          list.map(function (x) { return '<li>' + u.esc(x) + '</li>'; }).join('') + '</ul>');
      });

    if (n.summary) {
      out += card('종합 의견', '<p style="margin:0;font-size:13px;line-height:1.8;color:var(--text-primary)">' +
        u.esc(n.summary) + '</p>');
    }

    return out;
  }

  function miniTable(headers, rows) {
    var u = ui();
    if (!rows || !rows.length) return '';
    return '<div style="overflow-x:auto;margin-bottom:8px"><table style="width:100%;border-collapse:collapse;font-size:12px">' +
      '<thead><tr>' + headers.map(function (h) {
        return '<th style="text-align:left;padding:6px 8px;border-bottom:1px solid var(--border-default);' +
          'color:var(--text-tertiary);font-weight:600;white-space:nowrap">' + u.esc(h) + '</th>';
      }).join('') + '</tr></thead><tbody>' +
      rows.map(function (row) {
        return '<tr>' + row.map(function (cell) {
          return '<td style="padding:6px 8px;border-bottom:1px solid var(--border-default);' +
            'color:var(--text-primary);vertical-align:top">' + u.esc(cell) + '</td>';
        }).join('') + '</tr>';
      }).join('') + '</tbody></table></div>';
  }

  function stat(label, value, warn) {
    var u = ui();
    return '<div style="padding:11px 13px;border:1px solid var(--border-default);border-radius:9px;background:var(--bg-base)">' +
      '<div style="font-size:10px;color:var(--text-tertiary);margin-bottom:3px;letter-spacing:.03em">' + u.esc(label) + '</div>' +
      '<div style="font-size:17px;font-weight:700;color:' + (warn ? 'var(--status-warning)' : 'var(--text-primary)') + '">' +
      u.esc(value) + '</div></div>';
  }

  function compareCell(label, value) {
    var u = ui();
    return '<div style="padding:11px 13px;border:1px solid var(--border-default);border-radius:9px;background:var(--bg-base)">' +
      '<div style="font-size:10px;color:var(--text-tertiary);margin-bottom:5px;letter-spacing:.03em">' + u.esc(label) + '</div>' +
      '<div style="white-space:pre-line;font-size:12px;line-height:1.6;color:var(--text-primary)">' + u.esc(value) + '</div></div>';
  }

  function runClosing() {
    var u = ui();
    stopPoll();
    u.toast('마감을 시작했습니다. 완료되면 자동으로 표시됩니다…');
    // 마감 직전에 계획을 고쳤어도 별도 저장 버튼을 다시 누르게 하지 않는다.
    // 화면에 보이는 계획을 먼저 같은 일일 기록에 저장한 뒤, 그 한 줄을 마감한다.
    var beforeClosing = state.dirty
      ? call('api_saveDailyPlan', [collectPlan(), state.date, false]).then(function () { state.dirty = false; })
      : Promise.resolve();

    return beforeClosing.then(function () {
      return call('api_startDailyClosing', [state.date]);
    }).then(function (res) {
      clearClosingCache(res && res.reportId);
      state.pollAttempts = 0;
      state.closing = {
        id: res && res.reportId ? res.reportId : null,
        status: (res && res.status) || 'writing',
        date: (res && res.date) || state.date,
        closedAtIso: (res && res.closedAtIso) || new Date().toISOString(),
      };
      redrawClosingOnly();
    }).catch(function (e) { u.toast(e.message, 'error'); });
  }

  function refreshClosing() {
    stopPoll();
    var knownId = state.closing && state.closing.id ? state.closing.id : null;
    return loadClosing(knownId).then(redrawClosingOnly);
  }

  /* ══════════════════════ 미리보기 · 발송 ══════════════════════ */

  function preview(kind) {
    var u = ui();
    call('api_getDailyReportPreview', [kind, state.date]).then(function (res) {
      var wrap = document.createElement('div');
      wrap.style.cssText = 'position:fixed;inset:0;z-index:10000;background:rgba(0,0,0,.55);display:flex;' +
        'align-items:center;justify-content:center;padding:20px';

      var to = (res.recipients || []).length
        ? '받는 사람: ' + res.recipients.join(', ')
        : '수신처가 아직 없습니다 — [수신처 관리] 에서 등록하세요.';

      wrap.innerHTML = '<div style="background:var(--bg-surface);border:1px solid var(--border-default);' +
        'border-radius:14px;width:min(880px,96vw);height:min(90vh,940px);display:flex;flex-direction:column;overflow:hidden">' +
        '<div style="padding:14px 18px;border-bottom:1px solid var(--border-default);flex-shrink:0">' +
        '<div style="font-size:13px;font-weight:600;color:var(--text-primary)">' + u.esc(res.subject) + '</div>' +
        '<div style="font-size:11px;color:var(--text-tertiary);margin-top:3px">' + u.esc(to) + '</div></div>' +
        '<iframe id="dr-preview" style="flex:1;border:0;background:#fff"></iframe>' +
        '<div style="padding:12px 18px;border-top:1px solid var(--border-default);display:flex;gap:8px;' +
        'justify-content:flex-end;flex-shrink:0">' +
        '<button type="button" id="dr-print" style="padding:8px 14px;border-radius:8px;border:1px solid var(--border-default);' +
        'background:transparent;color:var(--text-secondary);font-size:13px;cursor:pointer">인쇄</button>' +
        '<button type="button" id="dr-close" style="padding:8px 14px;border-radius:8px;border:none;' +
        'background:var(--brand-primary);color:#fff;font-size:13px;font-weight:600;cursor:pointer">닫기</button>' +
        '</div></div>';

      document.body.appendChild(wrap);

      // srcdoc 으로 넣는다 — 메일이 받을 HTML 을 그대로 보여 주기 위해서다.
      var frame = wrap.querySelector('#dr-preview');
      frame.srcdoc = '<!doctype html><meta charset="utf-8"><body style="margin:0">' + res.html + '</body>';

      wrap.querySelector('#dr-print').onclick = function () {
        frame.contentWindow.focus();
        frame.contentWindow.print();
      };
      wrap.querySelector('#dr-close').onclick = function () { wrap.remove(); };
      wrap.onclick = function (e) { if (e.target === wrap) wrap.remove(); };
    }).catch(function (e) { u.toast(e.message, 'error'); });
  }

  function send(kind) {
    var u = ui();
    var label = kind === 'plan' ? '작업계획서' : '마감보고서';

    if (state.dirty && kind === 'plan') {
      u.toast('저장하지 않은 내용이 있습니다. 먼저 저장해 주세요.', 'error');
      return;
    }
    if (!global.confirm(state.date + ' ' + label + '를 등록된 수신처로 발송할까요?')) return;

    call('api_sendDailyReport', [kind, state.date]).then(function (res) {
      if (res.mailto) {
        // 메일 서버가 없다. 보낸 척하지 않고 사장님 메일앱을 연다.
        u.toast(res.message);
        global.location.href = res.mailto;
      } else {
        u.toast(res.message || '발송했습니다.');
      }
      return call('api_getReportDispatches', [state.date]).then(function (h) {
        state.dispatches = h;
      });
    }).catch(function (e) {
      u.toast(e.message, 'error');
      if (String(e.message).indexOf('수신처') >= 0) openRecipients();
    });
  }

  /* ══════════════════════ 수신처 ══════════════════════ */

  function openRecipients() {
    var u = ui();
    call('api_getReportRecipients', []).then(function (res) {
      var wrap = document.createElement('div');
      wrap.id = 'dr-recip';
      wrap.style.cssText = 'position:fixed;inset:0;z-index:10000;background:rgba(0,0,0,.55);display:flex;' +
        'align-items:center;justify-content:center;padding:20px';

      var rows = (res.rows || []).map(function (r) {
        var what = (r.receives || []).map(function (x) { return x === 'plan' ? '계획서' : '보고서'; }).join(' · ');
        return '<tr style="border-bottom:1px solid var(--border-default)">' +
          '<td style="padding:9px 10px;font-size:13px;color:var(--text-primary)">' + u.esc(r.name) +
          (r.isCc ? ' <span style="font-size:10px;color:var(--text-tertiary)">(참조)</span>' : '') +
          '<div style="font-size:11px;color:var(--text-tertiary)">' + u.esc(r.email) + '</div></td>' +
          '<td style="padding:9px 10px;font-size:12px;color:var(--text-secondary)">' + u.esc(r.org || '—') +
          '<div style="font-size:11px;color:var(--text-tertiary)">' + u.esc(r.roleLabel) + '</div></td>' +
          '<td style="padding:9px 10px;font-size:12px;color:var(--text-secondary)">' + u.esc(r.siteName || '전 현장') + '</td>' +
          '<td style="padding:9px 10px;font-size:12px;color:var(--text-secondary)">' + u.esc(what) + '</td>' +
          '<td style="padding:9px 10px;text-align:right;white-space:nowrap">' +
          u.rowButton('수정', 'AdminDailyReport.editRecipient(' + r.id + ')') + ' ' +
          u.rowButton('삭제', 'AdminDailyReport.deleteRecipient(' + r.id + ')', 'danger') + '</td></tr>';
      }).join('');

      wrap.innerHTML = '<div style="background:var(--bg-surface);border:1px solid var(--border-default);' +
        'border-radius:14px;width:min(880px,96vw);max-height:90vh;display:flex;flex-direction:column;overflow:hidden">' +
        '<div style="padding:16px 18px;border-bottom:1px solid var(--border-default)">' +
        '<div style="font-size:15px;font-weight:700;color:var(--text-primary)">일일 보고 수신처</div>' +
        '<div style="font-size:12px;color:var(--text-tertiary);margin-top:4px;line-height:1.6">' +
        '원청·감리·본사는 받는 문서가 다릅니다. 사람마다 받을 것을 골라 두면 발송 버튼만 누르면 됩니다.<br>' +
        '현장을 «전 현장» 으로 두면 모든 현장의 보고를 받습니다(본사 공사부장 등).</div></div>' +
        '<div style="flex:1;overflow:auto"><table style="width:100%;border-collapse:collapse">' +
        (rows || '<tr><td style="padding:40px;text-align:center;color:var(--text-tertiary);font-size:13px">' +
          '등록된 수신처가 없습니다. 먼저 받는 사람을 추가하세요.</td></tr>') +
        '</table></div>' +
        '<div style="padding:12px 18px;border-top:1px solid var(--border-default);display:flex;gap:8px;justify-content:space-between">' +
        u.primaryButton('수신처 추가', 'AdminDailyReport.editRecipient(0)', 'plus') +
        '<button type="button" onclick="document.getElementById(\'dr-recip\').remove()" ' +
        'style="padding:8px 14px;border-radius:8px;border:1px solid var(--border-default);background:transparent;' +
        'color:var(--text-secondary);font-size:13px;cursor:pointer">닫기</button></div></div>';

      var old = document.getElementById('dr-recip');
      if (old) old.remove();
      document.body.appendChild(wrap);
      state._recipients = res;
    }).catch(function (e) { u.toast(e.message, 'error'); });
  }

  function editRecipient(id) {
    var u = ui();
    var res = state._recipients || { rows: [], sites: [], roles: {} };
    var row = (res.rows || []).filter(function (r) { return r.id === id; })[0] || {};

    var siteOptions = [{ value: '', label: '전 현장 (모든 현장의 보고를 받음)' }].concat(
      (res.sites || []).map(function (s) { return { value: s.id, label: s.name }; }));

    var roleOptions = Object.keys(res.roles || {}).map(function (k) {
      return { value: k, label: res.roles[k] };
    });

    u.formModal({
      title: id ? '수신처 수정' : '수신처 추가',
      subtitle: '여기 등록된 주소로 일일 보고가 나갑니다.',
      saveLabel: '저장',
      fields: [
        { name: 'name', label: '이름', required: true, group: '받는 사람', value: row.name || '' },
        { name: 'email', label: '이메일', required: true, group: '받는 사람', value: row.email || '' },
        { name: 'org', label: '회사 · 부서', group: '받는 사람', value: row.org || '' },
        { name: 'role', label: '구분', type: 'select', group: '받는 사람',
          options: roleOptions, value: row.role || 'owner' },
        { name: 'siteId', label: '현장', type: 'select', group: '받는 범위',
          options: siteOptions, value: row.siteId || '' },
        { name: 'wantPlan', label: '아침 작업계획서', type: 'checkbox', group: '받는 범위',
          checkboxLabel: '받는다', value: row.receives ? row.receives.indexOf('plan') >= 0 : true },
        { name: 'wantClosing', label: '저녁 마감보고서', type: 'checkbox', group: '받는 범위',
          checkboxLabel: '받는다', value: row.receives ? row.receives.indexOf('closing') >= 0 : true },
        { name: 'isCc', label: '참조(CC)', type: 'checkbox', group: '받는 범위',
          checkboxLabel: '참조로 받는다', value: !!row.isCc,
          hint: '참조는 한 통에 함께 실립니다 — 같은 메일을 여러 번 받지 않습니다.' },
      ],
      onSave: function (v) {
        var receives = [];
        if (v.wantPlan) receives.push('plan');
        if (v.wantClosing) receives.push('closing');

        return call('api_saveReportRecipient', [{
          id: id || null, name: v.name, email: v.email, org: v.org, role: v.role,
          siteId: v.siteId ? parseInt(v.siteId, 10) : null,
          receives: receives, isCc: !!v.isCc, active: true,
        }]).then(function (r) {
          u.toast(r.message || '저장했습니다.');
          openRecipients();
          return { success: true };
        }).catch(function (e) { return { success: false, error: e.message }; });
      },
    });
  }

  function deleteRecipient(id) {
    var u = ui();
    if (!global.confirm('이 수신처를 삭제할까요? 앞으로 이 사람에게는 보고가 가지 않습니다.')) return;
    call('api_deleteReportRecipient', [id]).then(function (r) {
      u.toast(r.message || '삭제했습니다.');
      openRecipients();
    }).catch(function (e) { u.toast(e.message, 'error'); });
  }

  /* ══════════════════════ 발송 이력 ══════════════════════ */

  function openHistory() {
    var u = ui();
    call('api_getReportDispatches', [state.date]).then(function (res) {
      var rows = (res.rows || []).map(function (r) {
        var tone = r.status === 'sent' ? 'ok' : (r.status === 'failed' ? 'danger' : 'warn');
        var word = r.status === 'sent' ? '발송' : (r.status === 'failed' ? '실패' : '메일앱');
        return '<tr style="border-bottom:1px solid var(--border-default)">' +
          '<td style="padding:9px 10px;font-size:12px;color:var(--text-secondary)">' + u.esc(r.sentAt || '') + '</td>' +
          '<td style="padding:9px 10px;font-size:12px;color:var(--text-primary)">' + u.esc(r.kind) + '</td>' +
          '<td style="padding:9px 10px;font-size:12px;color:var(--text-secondary)">' + u.esc(r.to) + '</td>' +
          '<td style="padding:9px 10px">' + u.badge(word, tone) +
          (r.error ? '<div style="font-size:11px;color:var(--text-tertiary);margin-top:3px">' +
            u.esc(String(r.error).slice(0, 90)) + '</div>' : '') + '</td></tr>';
      }).join('');

      var wrap = document.createElement('div');
      wrap.id = 'dr-hist';
      wrap.style.cssText = 'position:fixed;inset:0;z-index:10000;background:rgba(0,0,0,.55);display:flex;' +
        'align-items:center;justify-content:center;padding:20px';
      wrap.innerHTML = '<div style="background:var(--bg-surface);border:1px solid var(--border-default);' +
        'border-radius:14px;width:min(760px,96vw);max-height:86vh;display:flex;flex-direction:column;overflow:hidden">' +
        '<div style="padding:16px 18px;border-bottom:1px solid var(--border-default)">' +
        '<div style="font-size:15px;font-weight:700;color:var(--text-primary)">' + u.esc(state.date) + ' 발송 이력</div>' +
        '<div style="font-size:12px;color:var(--text-tertiary);margin-top:4px">' +
        '누구에게 언제 나갔는지가 남아야 나중에 «못 받았다» 는 말에 답할 수 있습니다.</div></div>' +
        '<div style="flex:1;overflow:auto"><table style="width:100%;border-collapse:collapse">' +
        (rows || '<tr><td style="padding:40px;text-align:center;color:var(--text-tertiary);font-size:13px">' +
          '이 날짜에 발송한 기록이 없습니다.</td></tr>') + '</table></div>' +
        '<div style="padding:12px 18px;border-top:1px solid var(--border-default);text-align:right">' +
        '<button type="button" onclick="document.getElementById(\'dr-hist\').remove()" ' +
        'style="padding:8px 14px;border-radius:8px;border:none;background:var(--brand-primary);color:#fff;' +
        'font-size:13px;font-weight:600;cursor:pointer">닫기</button></div></div>';

      var old = document.getElementById('dr-hist');
      if (old) old.remove();
      document.body.appendChild(wrap);
      wrap.onclick = function (e) { if (e.target === wrap) wrap.remove(); };
    }).catch(function (e) { u.toast(e.message, 'error'); });
  }

  global.AdminDailyReport = {
    render: render,
    renderClosingCards: renderClosingCards,
    setDate: setDate,
    addRow: addRow,
    savePlan: savePlan,
    fillMissingFromSuggested: fillMissingFromSuggested,
    runClosing: runClosing,
    refreshClosing: refreshClosing,
    preview: preview,
    send: send,
    openRecipients: openRecipients,
    editRecipient: editRecipient,
    deleteRecipient: deleteRecipient,
    openHistory: openHistory,
    _state: state,
  };
})(window);
