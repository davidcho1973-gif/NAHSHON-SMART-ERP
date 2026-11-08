/**
 * 마감 공정 보드 — "이 날까지 공종별로 끝낸다" 를 매일 확인하는 화면.
 *
 * ── 이 화면이 답해야 하는 것은 셋뿐이다 ────────────────────────────────
 *   ① 공종마다 지금 몇 % 인가
 *   ② 이 속도로 마감일에 끝나는가 — «하루에 필요한 %» 와 «최근 하루 평균 %» 를 나란히
 *   ③ 오늘 보고를 안 한 공종, 막혀 있는 일은 무엇인가
 *
 * ── 담당자는 공종 % 를 직접 적지 않는다 ─────────────────────────────────
 * 공종 전체를 «80%» 라고 적게 하면 근거 없는 숫자가 되고 마감 직전에 90% 에서 멈춘다.
 * 관리자가 남은 일을 항목으로 쪼개 넣고, 담당자는 항목마다 % 를 적는다. 공종 % 는
 * 서버가 비중으로 계산한다(App\Services\Closeout\CloseoutService).
 *
 * 숫자가 그대로여도 «오늘 보고 저장» 을 누르면 보고로 남는다 — 그래야 «미보고» 가
 * 실제로 안 한 사람만 가리킨다.
 */
(function (global) {
  'use strict';

  var A = null;
  function ui() { if (!A) A = global.AdminUI; return A; }

  var state = { data: null, planId: null, openTradeId: null };

  var STATUS = {
    done: { label: '완료', kind: 'ok', color: '#059669' },
    on_track: { label: '마감 안에 끝남', kind: 'ok', color: '#059669' },
    behind: { label: '지연 예상', kind: 'danger', color: '#dc2626' },
    stalled: { label: '최근 7일 진척 없음', kind: 'danger', color: '#dc2626' },
    late: { label: '마감일 지남', kind: 'danger', color: '#dc2626' },
    empty: { label: '항목 없음', kind: '', color: '#94a3b8' },
  };

  function call(method, args) {
    return global.gsRun(method, args || [], null).then(function (res) {
      if (!res) throw new Error('서버 응답이 없습니다.');
      if (res.success === false) throw new Error(res.error || '요청이 거부되었습니다.');
      return res;
    });
  }

  function paint(html) { document.getElementById('page-container').innerHTML = html; }

  function clearCache() {
    if (!global.apiCache) return;
    Object.keys(global.apiCache).forEach(function (k) {
      if (k.indexOf('api_getCloseout') === 0) delete global.apiCache[k];
    });
  }

  function render() {
    paint('<div style="padding:60px;text-align:center;color:var(--text-tertiary)">마감 공정 보드를 불러오는 중…</div>');
    return reload();
  }

  function reload() {
    clearCache();
    return call('api_getCloseoutBoard', [state.planId]).then(function (r) {
      state.data = r;
      if (r.plan) state.planId = r.plan.id;
      draw();
    }).catch(function (e) {
      paint('<div style="padding:60px;text-align:center;color:#dc2626">' + ui().esc(e.message) + '</div>');
    });
  }

  function num(v, digits) {
    if (v === null || v === undefined) return '—';
    var n = Number(v);
    return (Math.round(n * Math.pow(10, digits || 0)) / Math.pow(10, digits || 0)).toString();
  }

  function shortDate(iso) {
    if (!iso) return '—';
    var p = String(iso).slice(0, 10).split('-');
    return Number(p[1]) + '/' + Number(p[2]);
  }

  function bar(pct, color, height) {
    var w = Math.max(0, Math.min(100, Number(pct) || 0));
    return '<div style="height:' + (height || 8) + 'px;background:var(--bg-base);border-radius:999px;overflow:hidden">' +
      '<div style="height:100%;width:' + w + '%;background:' + color + ';border-radius:999px"></div></div>';
  }

  /* ══════════════════════ 그리기 ══════════════════════ */

  function draw() {
    var u = ui();
    var d = state.data || {};
    var plan = d.plan;

    var actions = '';
    if (d.canManage) {
      actions += u.primaryButton('새 마감 계획', 'AdminCloseout.newPlan()', 'plus');
      if (plan) actions += u.rowButton('계획 수정', 'AdminCloseout.editPlan()');
    }
    if (plan) actions += u.rowButton('새로고침', 'AdminCloseout.reload()');

    var html = u.pageHeader(
      '마감 공정 보드',
      '공종별 남은 일을 항목으로 나눠 두고, 각 공종 책임자가 매일 항목별 진척률을 적습니다. 공종 진척률과 필요한 속도는 자동으로 계산됩니다.',
      actions
    );

    if (!plan) {
      html += '<div style="padding:48px 20px;text-align:center;border:1px dashed var(--border-default);border-radius:12px;color:var(--text-secondary)">' +
        '<div style="font-size:16px;font-weight:700;margin-bottom:6px">아직 마감 계획이 없습니다</div>' +
        (d.canManage
          ? '<div style="font-size:13px;margin-bottom:16px">마감일을 정해 계획을 만들면 건축·토목·전기·배관·덕트 다섯 공종이 함께 만들어집니다.</div>' +
            '<button type="button" class="btn btn-primary" onclick="AdminCloseout.newPlan()">마감 계획 만들기</button>'
          : '<div style="font-size:13px">현장 관리자가 마감 계획을 만들면 여기에 보입니다.</div>') +
        '</div>';
      paint(html);
      return;
    }

    if ((d.plans || []).length > 1) {
      html += '<div style="margin-bottom:14px"><select onchange="AdminCloseout.selectPlan(this.value)" style="padding:8px 12px;border-radius:8px;border:1px solid var(--border-default);background:var(--bg-base);color:var(--text-primary)">' +
        d.plans.map(function (p) {
          return '<option value="' + p.id + '"' + (p.id === plan.id ? ' selected' : '') + '>' +
            u.esc(p.title) + ' · ' + u.esc(p.site || '') + ' · ' + shortDate(p.deadline) + ' 마감</option>';
        }).join('') + '</select></div>';
    }

    html += drawSummary(plan);
    html += drawTradeCards(plan);

    var open = (plan.trades || []).filter(function (t) { return t.id === state.openTradeId; })[0];
    if (open) html += drawTradeDetail(open, plan);

    paint(html);
  }

  function drawSummary(plan) {
    var u = ui();
    var dLeft = plan.calendarDaysLeft;
    var dLabel = dLeft > 0 ? 'D-' + dLeft : dLeft === 0 ? 'D-DAY' : 'D+' + Math.abs(dLeft);
    var behind = (plan.trades || []).filter(function (t) { return ['behind', 'stalled', 'late'].indexOf(t.status) !== -1; });
    var blockers = 0;
    (plan.trades || []).forEach(function (t) { blockers += (t.blockers || []).length; });

    var html = '<section style="background:var(--bg-surface);border:1px solid var(--border-default);border-radius:14px;padding:18px;margin-bottom:16px">' +
      '<div style="display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;align-items:flex-end">' +
      '<div><div style="font-size:13px;color:var(--text-secondary)">' + u.esc(plan.title) + ' · ' + u.esc(plan.site.name || '') + '</div>' +
      '<div style="font-size:30px;font-weight:800;color:var(--text-primary);line-height:1.2">' + num(plan.overall, 1) + '%' +
      '<span style="font-size:14px;font-weight:600;color:var(--text-tertiary);margin-left:8px">전체(공종 평균)</span></div></div>' +
      '<div style="text-align:right"><div style="font-size:26px;font-weight:800;color:' + (dLeft < 0 ? '#dc2626' : '#2563eb') + '">' + dLabel + '</div>' +
      '<div style="font-size:12.5px;color:var(--text-secondary)">' + shortDate(plan.deadline) + ' 마감 · 남은 근무일 <b>' + plan.workdaysLeft + '일</b></div></div>' +
      '</div>' +
      '<div style="margin-top:12px">' + bar(plan.overall, 'linear-gradient(90deg,#2563eb,#7c3aed)', 10) + '</div>' +
      '<div style="margin-top:10px;font-size:13px;color:var(--text-secondary)">마감까지 하루 평균 <b style="color:var(--text-primary)">' +
      (plan.requiredPerDay === null ? '—' : num(plan.requiredPerDay, 1) + '%p') + '</b> 씩 올라야 합니다.</div>' +
      '</section>';

    if ((plan.notReportedToday || []).length) {
      html += u.notice('오늘 아직 보고하지 않은 공종: ' + plan.notReportedToday.join(', ') + ' — 숫자가 그대로여도 «오늘 보고 저장» 을 눌러야 보고로 남습니다.', 'warn');
    }
    if (behind.length) {
      html += u.notice('이대로면 마감을 못 맞추는 공종: ' + behind.map(function (t) { return t.label + '(' + STATUS[t.status].label + ')'; }).join(', '), 'danger');
    }
    if (blockers) {
      html += u.notice('막혀 있는 항목 ' + blockers + '건 — 공종 카드를 눌러 이유를 확인하세요.', 'warn');
    }
    return html;
  }

  function drawTradeCards(plan) {
    var u = ui();
    return '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:12px;margin-bottom:18px">' +
      (plan.trades || []).map(function (t) {
        var st = STATUS[t.status] || STATUS.empty;
        var open = t.id === state.openTradeId;
        var report = t.itemCount === 0 || t.status === 'done' ? '' : t.reportedToday
          ? '<span style="color:#059669">✓ 오늘 보고함</span>'
          : '<span style="color:#d97706">● 오늘 미보고</span>';
        return '<button type="button" onclick="AdminCloseout.toggleTrade(' + t.id + ')" style="text-align:left;cursor:pointer;background:var(--bg-surface);' +
          'border:' + (open ? '2px solid var(--brand-primary)' : '1px solid var(--border-default)') + ';border-radius:14px;padding:14px;color:var(--text-primary);font-family:inherit">' +
          '<div style="display:flex;justify-content:space-between;align-items:center;gap:8px">' +
          '<span style="font-size:16px;font-weight:800">' + u.esc(t.label) + (t.mine ? ' <span style="font-size:11px;color:var(--brand-primary)">내 공종</span>' : '') + '</span>' +
          u.badge(st.label, st.kind) + '</div>' +
          '<div style="font-size:12px;color:var(--text-secondary);margin-top:2px">책임자 ' + u.esc(t.ownerName || '미지정') + '</div>' +
          '<div style="font-size:28px;font-weight:800;margin:8px 0 6px;color:' + st.color + '">' + num(t.progress, 1) + '%</div>' +
          bar(t.progress, st.color) +
          '<div style="display:grid;grid-template-columns:1fr 1fr;gap:4px 10px;margin-top:10px;font-size:12px;color:var(--text-secondary)">' +
          '<span>필요 속도</span><b style="text-align:right;color:var(--text-primary)">' + (t.requiredPerDay === null ? '—' : num(t.requiredPerDay, 1) + '%p/일') + '</b>' +
          '<span>최근 속도</span><b style="text-align:right;color:var(--text-primary)">' + num(t.pacePerDay, 1) + '%p/일</b>' +
          '<span>예상 완료</span><b style="text-align:right;color:' + (t.status === 'behind' ? '#dc2626' : 'var(--text-primary)') + '">' + (t.status === 'done' ? '완료' : shortDate(t.projectedFinish)) + '</b>' +
          '<span>항목</span><b style="text-align:right;color:var(--text-primary)">' + t.doneCount + ' / ' + t.itemCount + ' 완료</b>' +
          '</div>' +
          '<div style="display:flex;justify-content:space-between;margin-top:10px;font-size:12px;font-weight:600">' + report +
          ((t.blockers || []).length ? '<span style="color:#dc2626">막힘 ' + t.blockers.length + '</span>' : '<span></span>') + '</div>' +
          '</button>';
      }).join('') + '</div>';
  }

  function drawTradeDetail(t, plan) {
    var u = ui();
    var d = state.data || {};
    var html = '<section id="closeout-detail" style="background:var(--bg-surface);border:1px solid var(--border-default);border-radius:14px;padding:16px">' +
      '<div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px">' +
      '<div><div style="font-size:18px;font-weight:800;color:var(--text-primary)">' + u.esc(t.label) + ' — 남은 일</div>' +
      '<div style="font-size:12.5px;color:var(--text-secondary)">책임자 ' + u.esc(t.ownerName || '미지정') +
      (t.lastReportAt ? ' · 마지막 보고 ' + u.esc(t.lastReportAt.slice(5, 16)) : ' · 아직 보고 없음') + '</div></div>' +
      '<div style="display:flex;gap:8px;flex-wrap:wrap">' +
      (d.canManage ? u.rowButton('책임자 지정', 'AdminCloseout.assignOwner(' + t.id + ')') + u.rowButton('항목 추가', 'AdminCloseout.addItems(' + t.id + ')') : '') +
      '</div></div>';

    if (!t.items.length) {
      html += '<div style="padding:30px;text-align:center;color:var(--text-tertiary);font-size:13px">' +
        (d.canManage ? '«항목 추가» 로 이 공종의 남은 일을 한 줄에 하나씩 넣어 주세요. 예: 2층 천장 마감 | 2F | 3' : '관리자가 아직 항목을 넣지 않았습니다.') +
        '</div></section>';
      return html;
    }

    if (!t.canReport) {
      html += u.notice('이 공종은 책임자(' + (t.ownerName || '미지정') + ')나 현장 관리자만 진척을 적을 수 있습니다. 지금은 보기만 가능합니다.', 'warn');
    }

    html += t.items.map(function (it) {
      var color = it.progress >= 100 ? '#059669' : it.blocker ? '#dc2626' : '#2563eb';
      var input = t.canReport
        ? '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:8px;margin-top:10px">' +
          '<label style="font-size:11px;color:var(--text-tertiary)">진척률 %<input type="number" min="0" max="100" step="5" inputmode="numeric" data-co-progress="' + it.id + '" data-co-was="' + it.progress + '" value="' + it.progress + '" ' +
          'style="width:100%;margin-top:3px;padding:8px;border-radius:8px;border:1px solid var(--border-default);background:var(--bg-base);color:var(--text-primary);font-size:15px;font-weight:700"></label>' +
          '<label style="font-size:11px;color:var(--text-tertiary)">막힌 이유 (없으면 비움)<input type="text" maxlength="500" data-co-blocker="' + it.id + '" value="' + u.esc(it.blocker || '') + '" placeholder="예: 자재 미입고, 검측 대기" ' +
          'style="width:100%;margin-top:3px;padding:8px;border-radius:8px;border:1px solid var(--border-default);background:var(--bg-base);color:var(--text-primary);font-size:13px"></label>' +
          '<label style="font-size:11px;color:var(--text-tertiary)">오늘 메모 (선택)<input type="text" maxlength="1000" data-co-note="' + it.id + '" placeholder="한 일 · 내일 계획" ' +
          'style="width:100%;margin-top:3px;padding:8px;border-radius:8px;border:1px solid var(--border-default);background:var(--bg-base);color:var(--text-primary);font-size:13px"></label>' +
          '</div>'
        : (it.blocker ? '<div style="margin-top:6px;font-size:12.5px;color:#dc2626">막힘: ' + u.esc(it.blocker) + '</div>' : '');

      return '<div style="border:1px solid var(--border-default);border-radius:12px;padding:12px;margin-bottom:10px">' +
        '<div style="display:flex;justify-content:space-between;gap:10px;align-items:flex-start">' +
        '<div style="min-width:0"><div style="font-size:14px;font-weight:700;color:var(--text-primary)">' + u.esc(it.name) + '</div>' +
        '<div style="font-size:12px;color:var(--text-tertiary)">' + (it.location ? u.esc(it.location) + ' · ' : '') + '비중 ' + num(it.weight, 2) +
        (it.updatedAt ? ' · ' + u.esc(it.updatedAt.slice(5, 16)) + ' ' + u.esc(it.updatedBy || '') : ' · 보고 없음') +
        (it.reportedToday ? ' <span style="color:#059669">✓ 오늘</span>' : '') + '</div></div>' +
        '<div style="display:flex;gap:6px;align-items:center;flex:none">' +
        '<b style="font-size:18px;color:' + color + '">' + it.progress + '%</b>' +
        u.rowButton('이력', 'AdminCloseout.history(' + it.id + ')') +
        (d.canManage ? u.rowButton('수정', 'AdminCloseout.editItem(' + t.id + ',' + it.id + ')') + u.rowButton('삭제', 'AdminCloseout.deleteItem(' + it.id + ')', 'danger') : '') +
        '</div></div>' +
        '<div style="margin-top:8px">' + bar(it.progress, color, 6) + '</div>' +
        input +
        '</div>';
    }).join('');

    if (t.canReport) {
      html += '<div style="position:sticky;bottom:0;padding:12px 0 2px;background:var(--bg-surface);display:flex;justify-content:flex-end">' +
        '<button type="button" class="btn btn-primary" style="padding:12px 22px;font-size:15px" onclick="AdminCloseout.saveReport(' + t.id + ')">' +
        '오늘 보고 저장 (' + t.items.length + '개 항목)</button></div>';
    }
    html += '</section>';
    return html;
  }

  /* ══════════════════════ 동작 ══════════════════════ */

  function currentPlan() { return state.data && state.data.plan; }

  function findTrade(id) {
    var p = currentPlan();
    return p ? (p.trades || []).filter(function (t) { return t.id === id; })[0] : null;
  }

  function toggleTrade(id) {
    state.openTradeId = state.openTradeId === id ? null : id;
    draw();
    var el = document.getElementById('closeout-detail');
    if (el && el.scrollIntoView) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  function selectPlan(id) { state.planId = Number(id) || null; state.openTradeId = null; render(); }

  function newPlan() {
    var d = state.data || {};
    var sites = d.sites || [];
    var current = global.currentSiteId && global.currentSiteId !== 'ALL' ? global.currentSiteId : '';
    var preset = sites.filter(function (s) { return s.code === current; })[0] || (sites.length === 1 ? sites[0] : null);
    var year = new Date().getFullYear();
    return ui().formModal({
      title: '새 마감 계획',
      subtitle: '만들면 건축 · 토목 · 전기 · 배관 · 덕트 다섯 공종이 함께 생깁니다.',
      fields: [
        { name: 'site', label: '현장', type: 'select', required: true, colSpan: 2, value: preset ? preset.code : '',
          options: sites.map(function (s) { return { value: s.code, label: s.name + ' (' + s.code + ')' }; }) },
        { name: 'title', label: '계획 이름', required: true, value: '11/25 공사 마감' },
        { name: 'deadline', label: '마감일', type: 'date', required: true, value: year + '-11-25' },
      ],
      saveLabel: '만들기',
      onSave: function (v) {
        return call('api_saveCloseoutPlan', [v]).then(function (r) { state.planId = r.id; return r; })
          .catch(function (e) { return { success: false, error: e.message }; });
      },
    }).then(function (r) { if (r) render(); });
  }

  function editPlan() {
    var p = currentPlan();
    if (!p) return;
    return ui().formModal({
      title: '마감 계획 수정',
      fields: [
        { name: 'title', label: '계획 이름', required: true, value: p.title },
        { name: 'deadline', label: '마감일', type: 'date', required: true, value: p.deadline },
      ],
      onSave: function (v) {
        v.id = p.id;
        return call('api_saveCloseoutPlan', [v]).catch(function (e) { return { success: false, error: e.message }; });
      },
    }).then(function (r) { if (r) render(); });
  }

  function assignOwner(tradeId) {
    var t = findTrade(tradeId);
    var owners = (state.data && state.data.owners) || [];
    if (!t) return;
    return ui().formModal({
      title: t.label + ' 책임자 지정',
      subtitle: 'ERP 계정이 있는 사람을 고르면 그 사람이 직접 진척을 적습니다. 계정이 없으면 이름만 적어 두고 관리자가 대신 적습니다.',
      fields: [
        { name: 'owner_user_id', label: '책임자 (ERP 계정)', type: 'select', colSpan: 2, value: t.owner ? t.owner.id : '',
          options: owners.map(function (o) { return { value: o.id, label: o.name + ' (' + o.role + ')' }; }) },
        { name: 'owner_name', label: '이름만 적기 (계정 없는 협력사 담당자)', colSpan: 2, value: t.owner ? '' : (t.ownerName || '') },
      ],
      onSave: function (v) {
        return call('api_saveCloseoutTrade', [tradeId, v]).catch(function (e) { return { success: false, error: e.message }; });
      },
    }).then(function (r) { if (r) render(); });
  }

  function addItems(tradeId) {
    var t = findTrade(tradeId);
    if (!t) return;
    return ui().formModal({
      title: t.label + ' — 항목 추가',
      subtitle: '한 줄에 항목 하나. «이름 | 위치 | 비중» 순서이고 위치·비중은 빼도 됩니다. 엑셀에서 세 칸을 복사해 붙여 넣어도 됩니다. 비중은 큰 일일수록 크게(예: 공수·물량).',
      fields: [
        { name: 'lines', label: '항목', type: 'textarea', rows: 10, required: true, colSpan: 2,
          hint: '예) 1층 천장 마감 | 1F | 3   /   외부 계단 난간 설치 | 외부 | 1' },
      ],
      saveLabel: '추가',
      onSave: function (v) {
        return call('api_addCloseoutItems', [tradeId, v.lines]).catch(function (e) { return { success: false, error: e.message }; });
      },
    }).then(function (r) { if (r) { state.openTradeId = tradeId; render(); } });
  }

  function editItem(tradeId, itemId) {
    var t = findTrade(tradeId);
    var it = t && t.items.filter(function (x) { return x.id === itemId; })[0];
    if (!it) return;
    return ui().formModal({
      title: '항목 수정',
      fields: [
        { name: 'name', label: '이름', required: true, colSpan: 2, value: it.name },
        { name: 'location', label: '위치', value: it.location || '' },
        { name: 'weight', label: '비중', type: 'number', value: it.weight, hint: '큰 일일수록 크게. 공종 진척률은 이 비중으로 계산합니다.' },
      ],
      onSave: function (v) {
        v.id = itemId;
        return call('api_saveCloseoutItem', [v]).catch(function (e) { return { success: false, error: e.message }; });
      },
    }).then(function (r) { if (r) render(); });
  }

  function deleteItem(itemId) {
    return ui().confirmDanger({
      title: '항목을 지울까요?',
      body: '이 항목과 보고 이력이 함께 지워지고 공종 진척률이 다시 계산됩니다.',
      confirmLabel: '삭제',
    }).then(function (ok) {
      if (!ok) return;
      return call('api_deleteCloseoutItem', [itemId]).then(function () { ui().toast('지웠습니다.'); render(); })
        .catch(function (e) { ui().toast(e.message, 'error'); });
    });
  }

  /**
   * 공종의 모든 항목을 한 번에 보고한다. 바뀌지 않은 항목도 «오늘 확인» 으로 남긴다.
   * 앞 항목이 실패하면 거기서 멈추고 무엇이 막혔는지 알린다 — 일부만 저장된 채
   * «저장됨» 이 뜨면 담당자는 전부 저장된 줄 안다.
   */
  function saveReport(tradeId) {
    var t = findTrade(tradeId);
    if (!t) return;
    var root = document.getElementById('closeout-detail');
    var jobs = t.items.map(function (it) {
      var p = root.querySelector('[data-co-progress="' + it.id + '"]');
      var b = root.querySelector('[data-co-blocker="' + it.id + '"]');
      var n = root.querySelector('[data-co-note="' + it.id + '"]');
      return { item: it, progress: p ? p.value : it.progress, blocker: b ? b.value : it.blocker, note: n ? n.value : '' };
    });

    var bad = jobs.filter(function (j) { var v = Number(j.progress); return j.progress === '' || isNaN(v) || v < 0 || v > 100; })[0];
    if (bad) { ui().toast('«' + bad.item.name + '» 진척률은 0~100 사이로 적어 주세요.', 'error'); return; }
    var down = jobs.filter(function (j) { return Number(j.progress) < j.item.progress && !String(j.note).trim(); })[0];
    if (down) { ui().toast('«' + down.item.name + '» 진척률이 내려갑니다. 오늘 메모에 이유를 적어 주세요.', 'error'); return; }

    var btn = root.querySelector('.btn-primary');
    if (btn) { btn.disabled = true; btn.textContent = '저장 중…'; }

    var done = 0;
    var chain = Promise.resolve();
    jobs.forEach(function (j) {
      chain = chain.then(function () {
        return call('api_reportCloseoutProgress', [j.item.id, { progress: Number(j.progress), blocker: j.blocker, note: j.note }])
          .then(function () { done++; })
          .catch(function (e) { throw new Error('«' + j.item.name + '» 에서 멈췄습니다 (' + done + '/' + jobs.length + ' 저장됨): ' + e.message); });
      });
    });
    return chain.then(function () {
      ui().toast(t.label + ' 오늘 보고를 저장했습니다.', 'success');
      return reload();
    }).catch(function (e) {
      ui().toast(e.message, 'error');
      return reload();
    });
  }

  function history(itemId) {
    var u = ui();
    clearCache();
    return call('api_getCloseoutHistory', [itemId]).then(function (r) {
      var rows = r.logs || [];
      u.modal({
        title: r.item + ' — 보고 이력',
        width: 640,
        body: rows.length
          ? '<table style="width:100%;border-collapse:collapse;font-size:13px">' +
            '<thead><tr style="color:var(--text-tertiary);font-size:11px;text-align:left"><th style="padding:6px">시각</th><th>진척</th><th>보고자</th><th>메모</th></tr></thead><tbody>' +
            rows.map(function (l) {
              var delta = l.to - l.from;
              var dColor = delta > 0 ? '#059669' : delta < 0 ? '#dc2626' : 'var(--text-tertiary)';
              return '<tr style="border-top:1px solid var(--border-default)">' +
                '<td style="padding:7px 6px;white-space:nowrap">' + u.esc((l.at || '').slice(5, 16)) + '</td>' +
                '<td style="white-space:nowrap">' + l.from + '→<b>' + l.to + '%</b> <span style="color:' + dColor + '">(' + (delta > 0 ? '+' : '') + delta + ')</span></td>' +
                '<td>' + u.esc(l.by || '') + '</td><td>' + u.esc(l.note || '') + '</td></tr>';
            }).join('') + '</tbody></table>'
          : '<div style="padding:30px;text-align:center;color:var(--text-tertiary)">아직 보고가 없습니다.</div>',
      });
    }).catch(function (e) { u.toast(e.message, 'error'); });
  }

  global.AdminCloseout = {
    render: render,
    reload: reload,
    toggleTrade: toggleTrade,
    selectPlan: selectPlan,
    newPlan: newPlan,
    editPlan: editPlan,
    assignOwner: assignOwner,
    addItems: addItems,
    editItem: editItem,
    deleteItem: deleteItem,
    saveReport: saveReport,
    history: history,
  };
})(window);
