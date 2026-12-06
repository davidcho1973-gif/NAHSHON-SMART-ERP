/**
 * 현장 손익 — 원청 계약 줄마다 받을 돈(계약·인정 기성·청구) 대 들어간 돈(송장 자재·노무).
 * 두 번째 표는 BOQ 줄을 계약 줄에 매다는 곳이다. 후보는 이름이 닮은 줄이고, 고르는 것은 사람이다.
 * 계산은 서버(SiteCostLedger)가 매번 원장에서 다시 한다 — 이 화면은 숫자를 저장하지 않는다.
 */
(function (global) {
  'use strict';
  var state = { contracts: [], contractId: null, report: null, links: null, tab: 'report' };

  function u() { return global.AdminUI; }
  function paint(html) { var el = document.getElementById('page-container'); if (el) el.innerHTML = html; }
  function money(v) {
    if (v === null || v === undefined) return '<span style="color:var(--text-tertiary)">—</span>';
    var n = Number(v);
    return (n < 0 ? '<span style="color:#dc2626">−$' : '$') + Math.abs(n).toLocaleString('en-US', { maximumFractionDigits: 0 }) + (n < 0 ? '</span>' : '');
  }

  function load() {
    return global.gsRun('api_getBillingContracts', [{}], { success: false, rows: [] }).then(function (r) {
      if (!r || r.success === false) throw new Error((r && r.error) || '계약을 불러오지 못했습니다.');
      state.contracts = r.rows || [];
      if (!state.contractId && state.contracts.length) state.contractId = state.contracts[0].id;
      return refresh();
    });
  }

  function refresh() {
    if (!state.contractId) { draw(); return Promise.resolve(); }
    return Promise.all([
      global.gsRun('api_getSiteCostReport', [state.contractId], null),
      global.gsRun('api_getSiteCostLinks', [state.contractId], null),
    ]).then(function (res) {
      state.report = res[0]; state.links = res[1]; draw();
    });
  }

  function picker() {
    return '<select onchange="AdminSiteCost.pick(this.value)" style="padding:8px 10px;border-radius:8px;border:1px solid var(--border-default);font-size:13px">' +
      state.contracts.map(function (c) {
        return '<option value="' + c.id + '"' + (Number(c.id) === Number(state.contractId) ? ' selected' : '') + '>' +
          u().esc((c.site ? c.site + ' · ' : '') + c.title) + '</option>';
      }).join('') + '</select>';
  }

  function tabs() {
    function t(key, label) {
      var on = state.tab === key;
      return '<button type="button" onclick="AdminSiteCost.tab(\'' + key + '\')" style="padding:8px 14px;border-radius:8px;border:1px solid ' +
        (on ? 'var(--brand-primary)' : 'var(--border-default)') + ';background:' + (on ? 'var(--brand-primary)' : 'transparent') +
        ';color:' + (on ? '#fff' : 'inherit') + ';font-size:13px;cursor:pointer">' + label + '</button>';
    }
    var s = state.links && state.links.summary;
    return '<div style="display:flex;gap:8px;margin:0 0 14px">' + t('report', '계약 줄별 손익') +
      t('links', 'BOQ ↔ 계약 줄 연결' + (s ? ' (' + s.linkedCount + '/' + s.boqCount + ')' : '')) + '</div>';
  }

  function drawReport() {
    var r = state.report;
    if (!r || r.success === false) return u().notice((r && r.error) || '손익표를 불러오지 못했습니다.', 'danger');
    var g = r.gaps, t = r.totals, html = '';
    if (!r.rows.length) html += u().notice('이 계약에는 아직 계약 줄이 없습니다. 원청 계약 기성표(continuation sheet)를 기성 근거 대장에 올리면 줄이 생깁니다.', 'warn');
    if (g.boqUnlinkedCount) html += u().notice('계약 줄에 연결되지 않은 BOQ ' + g.boqUnlinkedCount + '줄(' + '$' + Math.round(g.boqUnlinkedAmount).toLocaleString('en-US') + ')은 우리 견적에 포함되지 않았습니다. «BOQ ↔ 계약 줄 연결» 에서 연결하세요.', 'warn');
    if (!g.laborVisible) html += u().notice(g.laborNote, 'warn');
    else if (g.laborUnassigned > 0) html += u().notice('공정에 BOQ 연결이 없어 계약 줄로 나누지 못한 노무비 $' + Math.round(g.laborUnassigned).toLocaleString('en-US') + ' 가 있습니다(손익 합계에서 빠짐). BOQ 줄에 공정 코드를 넣으면 나뉩니다.', 'warn');
    html += '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-bottom:14px">' +
      [['계약', t.contract], ['인정 기성', t.earned], ['청구', t.billed], ['우리 견적', t.estimate], ['실투입 자재', t.material], ['실투입 노무', g.laborVisible ? t.labor : null], ['손익 (인정 − 실투입)', t.margin]]
        .map(function (k) {
          return '<div style="border:1px solid var(--border-default);border-radius:12px;padding:12px 14px"><div style="font-size:11.5px;color:var(--text-tertiary)">' +
            k[0] + '</div><div style="font-size:18px;font-weight:700;margin-top:4px">' + money(k[1]) + '</div></div>';
        }).join('') + '</div>';
    html += u().table({ id: 'site-cost-rows', emptyText: '계약 줄이 없습니다.', searchPlaceholder: '줄 번호·품목 검색', rows: r.rows, columns: [
      { key: 'lineNo', label: '줄', width: '56px' },
      { key: 'description', label: '품목', render: function (x) { return u().esc(x.description) + '<div style="font-size:11px;color:var(--text-tertiary)">' + u().esc(x.contractQty + ' ' + (x.unit || '')) + (x.boqCount ? ' · BOQ ' + x.boqCount + '줄' : '') + '</div>'; } },
      { key: 'contract', label: '계약', align: 'right', render: function (x) { return money(x.contract); } },
      { key: 'earned', label: '인정 기성', align: 'right', render: function (x) { return money(x.earned); } },
      { key: 'billed', label: '청구', align: 'right', render: function (x) { return money(x.billed); } },
      { key: 'estimate', label: '우리 견적', align: 'right', render: function (x) { return money(x.estimate); } },
      { key: 'material', label: '자재', align: 'right', render: function (x) { return money(x.material); } },
      { key: 'labor', label: '노무', align: 'right', render: function (x) { return money(x.labor); } },
      { key: 'margin', label: '손익', align: 'right', render: function (x) { return money(x.margin); } },
      { key: 'flags', label: '확인', render: function (x) { return x.flags.map(function (f) { return u().badge(f, 'warn'); }).join(' '); } },
    ] });
    return html;
  }

  function drawLinks() {
    var l = state.links;
    if (!l || l.success === false) return u().notice((l && l.error) || '연결 목록을 불러오지 못했습니다.', 'danger');
    var lineLabel = {};
    l.lines.forEach(function (x) { lineLabel[x.id] = x.lineNo + ' · ' + x.description + ' (' + (x.unit || '') + ')'; });
    var html = u().notice('BOQ 줄마다 원청 계약의 어느 줄에 해당하는지 고르세요. 여러 BOQ 줄이 한 계약 줄에 붙을 수 있습니다. 「후보」는 이름이 닮은 줄일 뿐이니 확인 후 고르세요.', 'ok');
    html += u().table({ id: 'site-cost-links', emptyText: '이 현장에 BOQ 줄이 없습니다.', searchPlaceholder: 'BOQ 품목 검색', rows: l.rows, columns: [
      { key: 'seq', label: '#', width: '48px' },
      { key: 'name', label: 'BOQ 품목', render: function (b) { return u().esc(b.name) + '<div style="font-size:11px;color:var(--text-tertiary)">' + u().esc((b.discipline || '') + ' · ' + b.qty + ' ' + (b.unit || '') + (b.wbsActivityId ? ' · 공정 ' + b.wbsActivityId : ' · 공정 미지정')) + '</div>'; } },
      { key: 'amount', label: '견적 금액', align: 'right', render: function (b) { return money(b.amount); } },
      { key: 'linkedLineId', label: '계약 줄', render: function (b) {
        if (!l.canManage) return u().esc(b.linkedLineId ? lineLabel[b.linkedLineId] || '' : '미연결');
        var opts = '<option value="">— 미연결 —</option>' + l.lines.map(function (x) {
          return '<option value="' + x.id + '"' + (Number(b.linkedLineId) === Number(x.id) ? ' selected' : '') + '>' + u().esc(lineLabel[x.id]) + '</option>';
        }).join('');
        return '<select onchange="AdminSiteCost.link(' + b.id + ',this.value)" style="max-width:340px;padding:6px 8px;border-radius:6px;border:1px solid var(--border-default);font-size:12px">' + opts + '</select>';
      } },
      { key: 'candidates', label: '후보 (이름이 닮은 줄)', render: function (b) {
        if (b.linkedLineId || !b.candidates.length) return '';
        return b.candidates.map(function (c) {
          return l.canManage
            ? u().rowButton(c.lineNo + ' ' + c.description.slice(0, 28) + ' · ' + Math.round(c.score * 100) + '%', 'AdminSiteCost.link(' + b.id + ',' + c.lineId + ')')
            : u().esc(c.lineNo + ' ' + c.description);
        }).join(' ');
      } },
    ] });
    return html;
  }

  function draw() {
    var html = u().pageHeader('현장 손익', '원청 계약 줄마다 받을 돈(계약·인정 기성·청구)과 들어간 돈(송장 자재·노무)을 나란히 봅니다. 숫자는 매번 원장에서 다시 계산합니다.', state.contracts.length ? picker() : '');
    if (!state.contracts.length) { paint(html + u().notice('접근할 수 있는 수주 계약이 없습니다.', 'warn')); return; }
    html += tabs() + (state.tab === 'report' ? drawReport() : drawLinks());
    paint(html);
    u().bindSearch(state.tab === 'report' ? 'site-cost-rows' : 'site-cost-links');
  }

  global.AdminSiteCost = {
    render: function () { paint('불러오는 중…'); load().catch(function (e) { paint(u().esc(e.message)); }); return ''; },
    pick: function (id) { state.contractId = Number(id); paint('불러오는 중…'); refresh(); },
    tab: function (t) { state.tab = t; draw(); },
    link: function (boqItemId, lineId) {
      return global.gsRun('api_linkBoqToContractLine', [{ boqItemId: boqItemId, contractLineId: lineId ? Number(lineId) : null }], null).then(function (r) {
        if (!r || r.success === false) { u().toast((r && r.error) || '연결하지 못했습니다.', 'error'); return; }
        u().toast(lineId ? '계약 줄에 연결했습니다.' : '연결을 풀었습니다.');
        return refresh();
      });
    },
  };
})(window);
