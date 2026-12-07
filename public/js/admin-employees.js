/**
 * 직원 등록 · 수정 — Filament EmployeeResource 를 SPA 로 옮긴 것.
 *
 * 폼 순서를 다시 짰다. 예전 폼은 필드 23개가 구역 없이 한 줄로 늘어서 있었고
 * 순서가 사번 → NFC → 배지사진 → 배지번호 → 이름 이었다. 사람을 등록하는데
 * 배지부터 물어보니 불편할 수밖에 없었다.
 *
 * 지금은 실제로 묻는 순서다: 누구인가 → 어디 소속인가 → 출입증 → QR → 자격 만료.
 * 사번은 비워도 자동으로 발급되고, 이름도 성·이름만 넣으면 합쳐진다.
 */
(function (global) {
  'use strict';

  var A = null;
  // pushReady 는 «아직 모른다» 를 true 로 둔다 — 서버 답을 받기 전에 경고를 띄우면
  // 열쇠가 멀쩡한 배포에서도 화면이 깜빡이며 겁을 준다.
  var state = { rows: [], options: null, canManage: false, pushReady: true, filters: { status: 'active', siteId: '', employmentType: '' } };

  function ui() { if (!A) A = global.AdminUI; return A; }

  function hasPersonalApp(r) {
    // The account role is authoritative; a job title or purchase flag does not grant app access.
    return !!r.hasAccount && r.accountStatus === 'active' && r.status === 'active' &&
      ['super_admin', 'admin', 'hr_manager', 'site_manager', 'safety_manager', 'payroll', 'foreman'].indexOf(r.accountRole) >= 0;
  }

  function call(method, args) {
    return global.gsRun(method, args || [], null).then(function (res) {
      if (!res) throw new Error('서버 응답이 없습니다.');
      return res;
    });
  }

  function filterBar() {
    var u = ui();
    var o = state.options || {};
    var f = state.filters;
    var sel = function (id, label, opts, val, blank) {
      return '<div><label for="' + id + '" style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:4px">' +
        u.esc(label) + '</label><select id="' + id + '" onchange="window.AdminEmployees.applyFilters()" ' +
        'style="padding:7px 10px;border-radius:8px;border:1px solid var(--border-default);background:var(--bg-base);' +
        'color:var(--text-primary);font-size:13px;min-width:140px">' +
        '<option value="">' + u.esc(blank) + '</option>' +
        (opts || []).map(function (x) {
          return '<option value="' + u.esc(x.value) + '"' + (String(x.value) === String(val) ? ' selected' : '') + '>' + u.esc(x.label) + '</option>';
        }).join('') + '</select></div>';
    };
    return '<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px;padding:12px;background:var(--bg-surface);' +
      'border:1px solid var(--border-default);border-radius:12px">' +
      sel('em-status', '재직 상태', o.statuses, f.status, '전체') +
      sel('em-type', '고용 형태', o.employmentTypes, f.employmentType, '전체') +
      sel('em-site', '현장', o.sites, f.siteId, '전체') +
      '</div>';
  }

  function expiryCell(r) {
    var u = ui();
    if (!r.expiring || !r.expiring.length) return '';
    return r.expiring.map(function (x) {
      var kind = x.state === 'expired' ? 'danger' : 'warn';
      return u.badge(x.label + (x.state === 'expired' ? ' 만료' : ' ' + x.date), kind);
    }).join(' ');
  }

  function render() {
    var u = ui();
    var rows = state.rows;
    var expired = rows.filter(function (r) {
      return (r.expiring || []).some(function (x) { return x.state === 'expired'; });
    }).length;
    var noBadge = rows.filter(function (r) { return !r.badgeNumber; }).length;
    var noW9 = rows.filter(function (r) { return !r.w9OnFile; }).length;

    // 알림을 켤 수 있는 사람(계정이 있는 사람) 중 아직 안 켠 사람 — 쫓아갈 대상이다.
    var noPush = rows.filter(function (r) { return r.hasAccount && !r.pushDevices; }).length;

    var notes = [rows.length + '명'];
    if (expired) notes.push(expired + '명 자격 만료');
    notes.push(rows.filter(function(r){ return r.hrReviewPending; }).length + '명 인사 확인 필요');
    if (noW9) notes.push(noW9 + '명 W-9 미제출');
    notes.push(rows.filter(function(r){ return r.todayAttendance && r.todayAttendance.open; }).length + '명 근무 중');

    // 열쇠가 없으면 모두가 «꺼짐» 으로 보인다. 그건 사람들이 안 켠 게 아니라 서버가
    // 못 보내는 것이다 — 이 한 줄이 없으면 소장이 애먼 사람들을 쫓아다니게 된다.
    var pushWarning = state.pushReady === false
      ? u.notice('이 서버에는 알림 열쇠(VAPID)가 설정돼 있지 않아, 아래 «알림» 칸은 모두 꺼짐으로 보입니다. ' +
          '출근·퇴근·보고 알림이 지금 한 통도 나가지 않습니다. 관리자가 환경변수를 넣어야 켜집니다.', 'warn')
      : '';

    return u.pageHeader(
      '직원 등록 · 관리',
      '현장 QR 하나로 등록·출퇴근합니다. 신규 직원을 확인하고 서류 링크를 전달하세요. — ' + notes.join(' · '),
      state.canManage ? u.primaryButton('직원 등록', 'window.AdminEmployees.openForm()', 'user-plus') : ''
    ) + filterBar() + u.table({
      id: 'em-tbl',
      searchPlaceholder: '이름 · 사번 · NFC · 직종 검색',
      emptyText: '조건에 맞는 직원이 없습니다.',
      columns: [
        {
          key: 'name', label: '이름', width: '180px',
          render: function (r) {
            return '<div style="font-weight:600">' + u.esc(r.name) + '</div>' +
              '<div style="font-size:11px;color:var(--text-tertiary)">' + u.esc(r.employeeNumber || '') +
              (r.languageLabel ? ' · ' + u.esc(r.languageLabel) : '') + '</div>';
          },
        },
        { key: 'company', label: '회사', width: '130px' },
        { key: 'site', label: '현장', width: '100px' },
        { key: 'role', label: '직종', width: '110px', render: function (r) { return u.esc(r.roleLabel || r.role || ''); } },
        {
          key: 'employmentTypeLabel', label: '고용 형태', width: '130px',
          render: function (r) {
            var kind = r.employmentType === 'direct' ? 'ok' : r.employmentType === 'indirect' ? 'warn' : 'muted';
            return u.badge(r.employmentTypeLabel, kind);
          },
        },
        // 팀(작업반)은 현장 + 직종에서 따라 나온다 — 목록에는 사람이 정하는 부서를 보인다.
        { key: 'department', label: '부서', width: '110px' },
        { key: 'todayAttendance', label: '오늘 출퇴근', width: '150px', render: function(r) {
          var a = r.todayAttendance;
          return a ? u.badge(a.open ? '근무 중' : '퇴근', a.open ? 'ok' : 'muted') + '<div>' + u.esc(a.in || '') + ' → ' + u.esc(a.out || '—') + '</div>' : u.badge('기록 없음', 'muted');
        } },        {
          key: 'w9OnFile', label: 'W-9', width: '90px',
          render: function (r) {
            // W-9 가 없으면 1099 지급 전 24% backup withholding 대상이 된다.
            return r.w9OnFile
              ? u.badge('제출 완료', 'ok')
              : '<span style="font-size:11px;color:var(--status-warning)">미제출</span>';
          },
        },
        {
          key: 'statusLabel', label: '상태', width: '150px',
          render: function (r) {
            var kind = r.status === 'active' ? 'ok' : r.status === 'terminated' ? 'danger' : 'warn';
            var out = u.badge(r.statusLabel, kind);
            if (r.hrReviewPending) out += ' ' + u.badge('QR 신규 · 확인 필요', 'warn');
            var exp = expiryCell(r);
            return exp ? out + ' ' + exp : out;
          },
        },
        {
          key: 'act', label: '', align: 'right', width: '200px',
          render: function (r) {
            if (!state.canManage) return '';
            var html = '';
            // 현장 QR 로 들어온 사람은 «확인» 이 첫 단추다 — 회사·팀·(자사면) 시급 셋만 정하면
            // 딱지가 사라지고 급여 계산에 들어간다. 20칸짜리 폼을 열 이유가 없다.
            if (r.hrReviewPending) {
              html += u.rowButton('확인', 'window.AdminEmployees.confirmRegistration(' + r.id + ')') + ' ';
            }
            // 일반 작업자는 현장 QR을 쓴다. 계정 생성만으로 개인앱 로그인이 완료되지는 않는다.
            if (!r.hasAccount && !r.canQuickConnect && state.options && state.options.canGrantAccount) {
              html += u.rowButton('계정 만들기', 'window.AdminEmployees.grantAccount(' + r.id + ')') + ' ';
            }
            if (r.siteQrUrl) html += u.rowButton('현장 공용 QR', "window.open('" + u.esc(r.siteQrUrl) + "','_blank')") + ' ';
            if (hasPersonalApp(r)) {
              html += u.rowButton('앱 설치 카드', "window.open('/attendance-app/employee/" + r.id + "/install-card','_blank')") + ' ';
              html += u.rowButton('앱 링크 공유', "window.open('/attendance-app/employee/" + r.id + "/share','_blank')") + ' ';
              html += u.rowButton('개인앱 보기', "window.open('/attendance-app?as=" + r.id + "','_blank')") + ' ';
            } else if (r.hasAccount && !r.accountRole) {
              // Older responses may omit accountRole; let the server choose the correct guidance.
              html += u.rowButton('접속 안내', "window.open('/attendance-app/employee/" + r.id + "/share','_blank')") + ' ';
            } else if (!r.hasAccount || r.accountRole === 'worker') {
              html += u.badge('현장 QR 출퇴근', 'muted') + ' ';
            }
            if (r.onboardingRequestUrl) {
              html += u.rowButton('추가정보·W-9 링크', 'window.AdminEmployees.copyOnboardingLink(' + r.id + ')') + ' ';
            }
            // W-9 는 1099 지급의 전제조건이라 급여 담당이 수시로 찾는다. 제출 전이면
            // 아는 칸이 채워진 종이가, 제출 후면 보관용 사본이 나온다.
            html += u.rowButton('W-9 출력', "window.open('/w9/" + r.id + "/print','_blank')") + ' ';
            html += u.rowButton('수정', 'window.AdminEmployees.openForm(' + r.id + ')') + ' ' +
              u.rowButton('삭제', 'window.AdminEmployees.remove(' + r.id + ')', 'danger');
            return html;
          },
        },
      ],
      rows: rows,
    });
  }

  function paint(html) {
    var host = document.getElementById('page-container');
    if (host) host.innerHTML = html;
  }

  function reload() {
    return call('api_getEmployeeAdminList', [state.filters]).then(function (res) {
      if (res.success === false) {
        paint('<div style="padding:40px;text-align:center;color:var(--text-secondary)">' +
          ui().esc(res.error || '직원 목록을 불러오지 못했습니다.') + '</div>');
        return;
      }
      state.rows = res.rows || [];
      state.canManage = !!res.canManage;
      state.pushReady = res.pushReady !== false;
      paint(render());
      ui().bindSearch('em-tbl');
    });
  }

  function copyOnboardingLink(id) {
    var row = state.rows.filter(function (x) { return x.id === id; })[0];
    if (!row || !row.onboardingRequestUrl) {
      alert('이 직원의 추가정보 링크를 만들 수 없습니다. 등록 기록을 확인해 주세요.');
      return;
    }
    var message = row.name + ' 님, 아래 개인 보안 링크에서 추가 인사정보를 입력한 뒤 W-9을 작성해 주세요.\n' + row.onboardingRequestUrl;
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(message).then(function () {
        alert('전송할 안내문과 링크를 복사했습니다. 문자에 붙여 넣어 보내세요. 링크는 14일 동안 유효합니다.');
      }).catch(function () { global.prompt('아래 내용을 복사해 보내세요.', message); });
      return;
    }
    global.prompt('아래 내용을 복사해 보내세요.', message);
  }

  function loadOptions() {
    return call('api_getEmployeeAdminOptions').then(function (res) {
      if (res.success === false) throw new Error(res.error || '선택지를 불러오지 못했습니다.');
      state.options = res;
      return res;
    });
  }

  function applyFilters() {
    var g = function (id) { var el = document.getElementById(id); return el ? el.value : ''; };
    state.filters = { status: g('em-status'), employmentType: g('em-type'), siteId: g('em-site') };
    reload();
  }

  /** 이 사람이 실제로 로그인하는 주소. 직원 이메일과 다르면 그 사실을 알린다. */
  function loginHint(r) {
    if (!r || !r.hasAccount) return '로그인 계정을 만들 때 기본값으로 쓰입니다. Gmail이 아니어도 됩니다.';
    if (!r.loginEmail) return '';
    var same = String(r.loginEmail).toLowerCase() === String(r.email || '').toLowerCase();
    if (same) return '로그인 계정도 이 주소입니다.';
    return '⚠ 로그인 계정은 ' + r.loginEmail + ' 입니다 — 이 주소와 다릅니다. '
      + '저장할 때 계정도 옮길지 물어봅니다.';
  }

  /** 서류에서 AI 가 채운 칸이면 «서류에서 읽음» 을 알려 준다 — 근거가 보여야 사람이 믿는다. */
  function autofillHint(r, column, base) {
    var m = r && r.autofilled && r.autofilled[column];
    if (!m) return base || '';
    var src = m.kind === 'prefill' ? '등록할 때 서류에서 미리 채움' : '서류에서 읽음' + (m.file ? ' — ' + m.file : '');
    return (base ? base + ' · ' : '') + '🤖 ' + src;
  }

  // 서류 값 ↔ 폼 칸 — 서버 PersonnelAutofill::FIELDS 와 같은 칸이다.
  var FACT_FIELDS = {
    nationality: 'nationality', last_name: 'lastName', first_name: 'firstName', visa_type: 'visaType',
    visa_expires_on: 'visaExpiresOn', arrived_on: 'arrivedOn', departure_planned_on: 'departurePlannedOn',
    arrival_flight: 'arrivalFlight', departure_flight: 'departureFlight',
  };

  function openForm(id) {
    var u = ui();
    var r = id ? state.rows.filter(function (x) { return x.id === id; })[0] : null;
    // 이름을 쳐서 서류 값으로 채운 칸 — 저장할 때 사람이 안 건드렸으면 출처를 남긴다.
    var prefilled = {};
    var prefillSources = [];

    loadOptions().then(function (o) {
      var trades = o.trades || [];
      if (r && r.role && !trades.some(function (t) { return t.value === r.role; })) {
        trades = trades.concat([{ value: r.role, label: r.role + ' (기존 표기)' }]);
      }
      u.formModal({
        title: r ? '직원 수정 — ' + r.name : '직원 등록',
        onReady: function (form) {
          var company = form.querySelector('[name="companyId"]');
          var dept = form.querySelector('[name="departmentId"]');
          function refreshDepartments() {
            var selected = dept.value;
            var list = (o.departments || []).filter(function (d) { return String(d.companyId) === company.value; });
            // 새 직원은 현장운영부가 기본 — 사무·안전·공무는 사람이 고른다.
            if (!selected && !r) {
              var ops = list.filter(function (d) { return d.code === 'OPERATIONS'; })[0];
              selected = ops ? String(ops.value) : '';
            }
            dept.innerHTML = '<option value="">' + (list.length ? '— 부서 없음 (대표 직속) —' : '— 이 회사는 부서 없음 —') + '</option>' +
              list.map(function (d) {
                return '<option value="' + u.esc(d.value) + '"' + (String(d.value) === String(selected) ? ' selected' : '') + '>' + u.esc(d.label) + '</option>';
              }).join('');
          }
          company.addEventListener('change', refreshDepartments);
          refreshDepartments();

          // 이름을 치면 이미 들어온 여권·비자·I-94·항공권에서 읽은 값을 찾아 빈칸만 채운다.
          var note = document.createElement('div');
          note.style.cssText = 'display:none;margin:10px 0 0;padding:10px 12px;border-radius:8px;font-size:12px;line-height:1.6;' +
            'background:var(--bg-surface);border:1px solid var(--border-default);color:var(--text-secondary)';
          var nameEl = form.querySelector('[name="name"]');
          if (nameEl && nameEl.parentNode) nameEl.parentNode.appendChild(note);
          var timer = null;
          function lookup() {
            var g = function (n) { var el = form.querySelector('[name="' + n + '"]'); return el ? el.value : ''; };
            call('api_lookupPersonnelFacts', [{ name: g('name'), firstName: g('firstName'), lastName: g('lastName'), companyId: g('companyId') }])
              .then(function (res) {
                if (!res || res.success === false || !res.found) return;
                var filledLabels = [];
                Object.keys(res.values || {}).forEach(function (col) {
                  var field = FACT_FIELDS[col];
                  var el = field && form.querySelector('[name="' + field + '"]');
                  if (!el || String(el.value || '').trim() !== '') return;
                  el.value = res.values[col];
                  prefilled[field] = res.values[col];
                  filledLabels.push(el.closest('div').querySelector('label').textContent.replace('*', '').trim());
                });
                prefillSources = (res.sources || []).map(function (s) { return s.documentId; });
                if (!filledLabels.length) return;
                note.innerHTML = '🤖 <b>서류에서 채웠습니다</b> — ' + u.esc(filledLabels.join(', ')) + '<br>근거: ' +
                  u.esc((res.sources || []).map(function (s) { return s.kind + (s.file ? ' (' + s.file + ')' : ''); }).join(', ')) +
                  (res.ambiguous ? '<br><span style="color:var(--status-warning)">⚠ 서류 속 이름이 둘 이상과 맞습니다. 값을 확인해 주세요.</span>' : '');
                note.style.display = 'block';
              }).catch(function () { /* 미리 채우기는 거들 뿐 — 실패해도 등록은 된다. */ });
          }
          ['name', 'firstName', 'lastName'].forEach(function (n) {
            var el = form.querySelector('[name="' + n + '"]');
            if (el) el.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(lookup, 600); });
          });
          if (!r) setTimeout(lookup, 0);
        },
        subtitle: r
          ? '사번 ' + (r.employeeNumber || '') + (r.hasBadgePhoto ? ' · 배지 사진 있음' : '')
          : '이름과 소속 회사만 있으면 등록됩니다. 이름을 치면 이미 들어온 여권·비자·항공권에서 나머지를 채웁니다.',
        saveLabel: r ? '수정' : '등록',
        fields: [
          // 1. 누구인가 — 사람을 등록하는데 배지부터 묻지 않는다.
          { name: 'name', label: '이름', required: true, group: '① 누구인가', value: r ? r.name : '', colSpan: 2,
            hint: '여권·신분증 표기와 맞추면 서류에서 비자·입출국을 자동으로 찾아 채웁니다.' },
          { name: 'firstName', label: '영문 이름 (First)', group: '① 누구인가', value: r ? r.firstName : '',
            hint: autofillHint(r, 'first_name') },
          { name: 'lastName', label: '영문 성 (Last)', group: '① 누구인가', value: r ? r.lastName : '',
            hint: autofillHint(r, 'last_name') },
          { name: 'email', label: '이메일', type: 'email', group: '① 누구인가', value: r ? r.email : '',
            // 로그인 계정은 이 칸과 다른 값이다. 다르면 여기서 말해 주지 않는 한
            // 아무도 모른다 — 보내기 화면은 계정 쪽을, 이 폼은 직원 쪽을 보여 준다.
            hint: loginHint(r) },
          // 앱 링크를 문자·왓츠앱으로 바로 보낼 때 쓴다. 간편등록은 이미 받고 있다.
          { name: 'phone', label: '전화번호', type: 'tel', group: '① 누구인가', value: r ? r.phone : '', placeholder: '480-555-0100' },
          { name: 'nationality', label: '국적', group: '① 누구인가', value: r ? r.nationality : '',
            hint: autofillHint(r, 'nationality') },
          { name: 'language', label: '사용 언어', type: 'select', group: '① 누구인가',
            options: o.languages, value: r ? r.language : 'ko', colSpan: 2,
            hint: '출퇴근 화면과 안내문이 이 언어로 나옵니다.' },

          // 2. 어디 소속인가 — 팀은 고르지 않는다. 현장 + 직종에서 작업반이 따라 나온다.
          { name: 'companyId', label: '소속 회사', type: 'select', required: true, group: '② 어디 소속인가',
            options: o.companies, value: r ? r.companyId : (o.defaultCompanyId || '') },
          { name: 'employmentType', label: '고용 형태', type: 'select', required: true, group: '② 어디 소속인가',
            options: o.employmentTypes, value: r ? r.employmentType : 'direct',
            hint: '직접고용은 시급 정산, 간접고용은 출역 인원으로 집계됩니다.' },
          { name: 'departmentId', label: '부서', type: 'select', group: '② 어디 소속인가',
            options: [], value: r ? r.departmentId : '',
            hint: '경영지원 · 공무 · 안전 · 현장운영. 현장에 배치돼도 부서는 그대로입니다.' },
          { name: 'role', label: '직종', type: 'select', group: '② 어디 소속인가',
            options: trades, value: r ? r.role : '',
            hint: '현장 + 직종으로 작업반이 자동으로 정해집니다.' + (r && r.team ? ' 지금 작업반: ' + r.team : '') },
          { name: 'siteId', label: '현장', type: 'select', group: '② 어디 소속인가',
            options: o.sites, value: r ? r.siteId : '' },
          { name: 'startDate', label: '입사일', type: 'date', group: '② 어디 소속인가', value: r ? r.startDate : '' },
          { name: 'status', label: '재직 상태', type: 'select', required: true, group: '② 어디 소속인가',
            options: o.statuses, value: r ? r.status : 'active', colSpan: 2 },

          // 3. 출입증
          { name: 'employeeNumber', label: '사번', group: '③ 출입증 · 배지', value: r ? r.employeeNumber : '',
            hint: '비우면 자동으로 발급됩니다.' },
          { name: 'badgeNumber', label: 'NFC ID', group: '③ 출입증 · 배지', value: r ? r.badgeNumber : '',
            hint: '게이트에서 태그를 찍는 번호입니다. 겹치면 남의 출퇴근이 찍힙니다.' },
          { name: 'badgePrintedNumber', label: '배지 인쇄번호', group: '③ 출입증 · 배지', value: r ? r.badgePrintedNumber : '' },
          { name: 'badgeCompanyName', label: '배지 회사명', group: '③ 출입증 · 배지', value: r ? r.badgeCompanyName : '' },
          { name: 'badgeIssuedOn', label: '배지 발급일', type: 'date', group: '③ 출입증 · 배지',
            value: r ? r.badgeIssuedOn : '', colSpan: 2,
            hint: '입사일을 비워두면 이 날짜를 입사일로 씁니다.' },

          // 4. QR 출퇴근
          { name: 'qrRole', label: 'QR 역할', type: 'select', group: '④ QR 출퇴근',
            options: o.qrRoles, value: r ? r.qrRole : 'worker' },
          { name: 'qrScope', label: 'QR 범위', type: 'select', group: '④ QR 출퇴근',
            options: o.qrScopes, value: r ? r.qrScope : 'self',
            hint: '작업자 역할은 본인만 찍을 수 있습니다.' },

          // 5. 비자 · 입출국 — 공무부가 여권·비자·I-94·항공권을 채팅방·OneDrive 에 올리면 AI 가 채운다.
          { name: 'visaType', label: '비자 종류', group: '⑤ 비자 · 입출국', value: r ? r.visaType : '',
            placeholder: 'E-2 · L-1 · B-1 · ESTA', hint: autofillHint(r, 'visa_type') },
          { name: 'visaExpiresOn', label: '비자 만료일', type: 'date', group: '⑤ 비자 · 입출국',
            value: r ? r.visaExpiresOn : '', hint: autofillHint(r, 'visa_expires_on', 'I-94 Admit Until 날짜도 여기에') },
          { name: 'arrivedOn', label: '입국일', type: 'date', group: '⑤ 비자 · 입출국',
            value: r ? r.arrivedOn : '', hint: autofillHint(r, 'arrived_on') },
          { name: 'departurePlannedOn', label: '출국 예정일', type: 'date', group: '⑤ 비자 · 입출국',
            value: r ? r.departurePlannedOn : '', hint: autofillHint(r, 'departure_planned_on') },
          { name: 'arrivalFlight', label: '입국 항공편', group: '⑤ 비자 · 입출국',
            value: r ? r.arrivalFlight : '', placeholder: 'KE035', hint: autofillHint(r, 'arrival_flight') },
          { name: 'departureFlight', label: '출국 항공편', group: '⑤ 비자 · 입출국',
            value: r ? r.departureFlight : '', placeholder: 'KE036', hint: autofillHint(r, 'departure_flight') },

          // 6. 안전교육 — 끊기면 현장에 못 들어간다.
          { name: 'safetyExpiresOn', label: '안전교육 만료일', type: 'date', group: '⑥ 안전교육',
            value: r ? r.safetyExpiresOn : '', colSpan: 2,
            hint: '만료 30일 전부터 목록에 표시됩니다.' },
        ],
        onSave: function (v) {
          v.id = id || 0;
          // 서류 값으로 채운 뒤 사람이 손대지 않은 칸만 «서류 출처» 로 남긴다.
          v.prefilledFromDocuments = Object.keys(prefilled).filter(function (k) { return String(v[k] || '') === String(prefilled[k]); })
            .map(function (k) { return Object.keys(FACT_FIELDS).filter(function (c) { return FACT_FIELDS[c] === k; })[0]; });
          v.prefillSourceDocumentIds = prefillSources;
          // 로그인 주소를 바꾸는 것은 "이 사람이 누구인가" 를 바꾸는 일이다. 잘못
          // 바꾸면 그 사람은 앱에 못 들어온다. 그래서 조용히 옮기지 않고 물어본다.
          // 다만 묻지 않으면 두 값이 계속 어긋난 채로 남으므로, 물어보기는 한다.
          var typed = String(v.email || '').trim().toLowerCase();
          if (r && r.hasAccount && r.loginEmail && typed && typed !== String(r.loginEmail).toLowerCase()) {
            v.syncAccountEmail = window.confirm(
              '로그인 계정 이메일도 ' + typed + ' 로 바꿀까요?\n\n'
              + '지금 로그인 계정: ' + r.loginEmail + '\n\n'
              + '바꾸면 이 사람은 새 주소로만 로그인할 수 있습니다.\n'
              + '취소하면 직원 정보만 바뀌고 로그인은 그대로입니다.'
            );
          }
          return call('api_saveEmployeeAdmin', [v]).then(function (res) {
            if (res.success === false) return res;
            u.toast(res.accountEmailChanged
              ? '직원 정보와 로그인 계정을 모두 수정했습니다.'
              : (r ? '직원 정보를 수정했습니다.'
                   : '등록했습니다. 사번 ' + (res.employeeNumber || '') + ' 이(가) 발급되었습니다.'));
            return reload().then(function () { return { success: true }; });
          });
        },
      });
    }).catch(function (e) { u.toast(e.message || '선택지를 불러오지 못했습니다.', 'error'); });
  }

  /**
   * 현장 QR 로 들어온 사람 확인 — 사람이 정할 것은 셋뿐이다.
   *
   * 예전에는 한 명마다 여덟 가지를 세 화면에서 했다(회사·고용형태·공정·팀·계정·
   * 추가정보 링크·임금률·20칸 폼 저장). 그중 사람만 아는 것은 소속 회사, 팀,
   * 그리고 자사일 때의 시급뿐이다. 고용형태는 회사에서 따라 나오고 계정은 등록이
   * 이미 만든다. 그래서 묻는 것도 셋으로 줄인다.
   */
  function confirmRegistration(id) {
    var u = ui();
    var r = state.rows.filter(function (x) { return x.id === id; })[0];
    if (!r) return;

    loadOptions().then(function (o) {
      u.formModal({
        title: '확인 — ' + r.name,
        saveLabel: '확인',
        subtitle: '현장 QR 로 스스로 등록한 사람입니다. 소속 회사를 고르면 고용 형태가 따라 정해지고, '
          + '현장 + 직종으로 작업반이 자동으로 정해집니다. 확인 전까지 이 사람은 인원으로만 집계됩니다.',
        onReady: function (form) {
          var company = form.querySelector('[name="companyId"]');
          var rateBox = form.querySelector('[name="baseRate"]');
          function refresh() {
            var picked = (o.companies || []).filter(function (c) { return String(c.value) === String(company.value); })[0];
            // 시급은 자사 직영일 때만 뜻이 있다 — 협력사 인원의 임금은 그 회사가 준다.
            var direct = picked && picked.employmentType === 'direct';
            if (rateBox) {
              rateBox.closest('div').style.display = direct ? '' : 'none';
            }
          }
          company.addEventListener('change', refresh);
          refresh();
        },
        fields: [
          { name: 'companyId', label: '소속 회사', type: 'select', required: true,
            options: o.companies, value: r.companyId || '',
            hint: '이 한 가지가 급여 방식을 정합니다. 자사면 시급 정산, 협력사면 출역 인원 집계입니다.' },
          { name: 'role', label: '직종', type: 'select', value: r.role || '',
            options: (o.trades || []).concat(r.role && !(o.trades || []).some(function (t) { return t.value === r.role; })
              ? [{ value: r.role, label: r.role + ' (본인이 적은 표기)' }] : []),
            hint: '목록에서 고르면 표기가 갈리지 않아 공종별 인원·작업반이 하나로 모입니다.' },
          { name: 'baseRate', label: '시급 ($)', type: 'number',
            hint: '자사 직영만 해당합니다. 비워 두면 임금 프로필에서 나중에 넣을 수 있습니다.' },
        ],
        onSave: function (v) {
          return call('api_confirmSelfRegistration', [id, v]).then(function (res) {
            if (res.success === false) return res;
            u.toast(res.notice || '확인했습니다. 이제 급여 계산에 들어갑니다.');
            return reload().then(function () { return { success: true }; });
          });
        },
      });
    }).catch(function (e) { u.toast(e.message || '선택지를 불러오지 못했습니다.', 'error'); });
  }


  function grantAccount(id) {
    var u = ui();
    var r = state.rows.filter(function (x) { return x.id === id; })[0];
    if (!r) return;

    loadOptions().then(function (o) {
      u.formModal({
        title: '로그인 계정 만들기',
        subtitle: r.name + ' 님의 직원 정보에 계정을 연결합니다. 관리직원·반장은 계정 · 권한 관리 → 관리자로 초대를 먼저 이용하세요.',
        saveLabel: '만들기',
        fields: [
          { name: 'email', label: '이메일 (일반 작업자는 선택)', colSpan: 2, value: r.email || '',
            hint: '직접 만든 관리직원·반장 계정은 이 이메일과 같은 Google 계정으로 처음 로그인합니다. 사용할 비밀번호는 이 화면에서 설정되지 않습니다.' },
          { name: 'role', label: '역할', type: 'select', required: true,
            options: o.accountRoles, value: 'worker',
            hint: '기존 작업자는 역할·이메일을 바꾸기 전에 초대하세요. 일반 작업자는 앱 설치 없이 현장 QR로 출퇴근합니다.' },
          { name: 'scope', label: '볼 수 있는 범위', type: 'select', required: true,
            options: o.accountScopes, value: 'self',
            hint: '"본인"은 본인 기록만 볼 수 있는 범위입니다. 현장·팀은 직원 정보의 소속을 따라갑니다.' },
        ],
        onSave: function (v) {
          return call('api_grantEmployeeAccount', [id, v]).then(function (res) {
            if (res.success === false) return res;
            u.toast(r.name + ' 님의 계정을 만들었습니다.');
            return reload().then(function () { return { success: true }; });
          });
        },
      });
    }).catch(function (e) { u.toast(e.message || '선택지를 불러오지 못했습니다.', 'error'); });
  }

  function remove(id) {
    var u = ui();
    var r = state.rows.filter(function (x) { return x.id === id; })[0];
    u.confirmDanger({
      title: '직원을 삭제할까요?',
      body: (r ? r.name + '(' + (r.employeeNumber || '') + ')' : '이 직원') + ' 을(를) 삭제합니다. 되돌릴 수 없습니다. ' +
        '퇴사한 사람은 삭제 대신 상태를 "퇴사" 로 두세요 — 과거 근무 기록이 남습니다.',
      confirmLabel: '삭제',
    }).then(function (ok) {
      if (!ok) return;
      return call('api_deleteEmployeeAdmin', [id]).then(function (res) {
        if (res.success === false) { u.toast(res.error || '삭제하지 못했습니다.', 'error'); return; }
        // 근무 기록까지 지워졌으면 그 사실을 그냥 넘기지 않는다 — 되돌릴 수 없는 일이다.
        u.toast(res.removedLogs
          ? '직원을 삭제했습니다. 출퇴근 기록 ' + res.removedLogs + '건도 함께 지워졌습니다.'
          : '직원을 삭제했습니다.');
        return reload();
      });
    }).catch(function (e) { u.toast(e.message || '오류가 발생했습니다.', 'error'); });
  }

  function renderScreen() {
    paint('<div style="padding:40px;text-align:center;color:var(--text-tertiary)">불러오는 중…</div>');
    loadOptions().then(reload).catch(function (e) {
      paint('<div style="padding:40px;text-align:center;color:var(--status-danger)">' +
        ui().esc(e.message || '직원 목록을 불러오지 못했습니다.') + '</div>');
    });
    return '';
  }

  global.AdminEmployees = {
    render: renderScreen,
    applyFilters: applyFilters,
    openForm: openForm,
    grantAccount: grantAccount,
    copyOnboardingLink: copyOnboardingLink,
    confirmRegistration: confirmRegistration,
    remove: remove,
    _state: state,
  };
})(window);
