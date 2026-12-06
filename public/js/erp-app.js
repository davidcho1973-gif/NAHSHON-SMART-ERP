// ============================================================
// SMART ERP — SPA 본체 (resources/views/smart-company/index.blade.php 에서 분리)
//
// 원인 (2026-12-03): 이 코드 약 1MB 가 HTML 안에 인라인으로 들어 있었다. HTML 은
// 로그인 사용자별이라 `no-cache, private` 이므로, 화면을 열 때마다 1MB 를 다시 받았다
// (현장 LTE 에서 가장 느린 부분). 파일로 빼면 브라우저가 한 번 받아 두고 재사용한다.
//
// 서버 값은 여기서 Blade 로 찍지 않는다 — index.blade.php 의 window.ERP_BOOT 한 곳에서만
// 넘긴다. 이 파일에 Blade 문법(@json 등)을 다시 넣으면 그대로 문자로 나가 화면이 깨진다
// (SpaBundleTest 가 막는다).
// ============================================================

    // ============================================================
    // GLOBAL PROJECT CONTEXT
    // ============================================================
    window.currentSiteId = window.ERP_BOOT.initialSiteCode;

    window.SITE_NAMES = window.ERP_BOOT.siteNames;
    // 현장 코드 → 데이터베이스 id. ERP 안에 얹혀 열리는 화면(문서함)에 현장을 넘길 때 쓴다.
    window.SITE_DB_IDS = window.ERP_BOOT.siteDbIds;
    window.normalizeErpSite = function(site) {
      var fallback = window.ERP_BOOT.initialSiteCode;
      if (!Object.prototype.hasOwnProperty.call(window.SITE_NAMES, site)) return fallback;
      return site === 'ALL' && window.ERP_BOOT.singleAssignedSite ? fallback : site;
    };

    function _siteId() {
      return (window.currentSiteId && window.currentSiteId !== '') ? window.currentSiteId : 'ALL';
    }

    window.setProjectContext = function(siteId) {
      siteId = window.normalizeErpSite(siteId);
      window.currentSiteId = siteId;
      console.log("Switched Global Context to:", siteId);

      // 1. apiCache flush so stale data does not appear
      if (typeof apiCache !== 'undefined') {
        Object.keys(apiCache).forEach(function(k) { delete apiCache[k]; });
      }

      // 2. Loading toast
      var toast = document.createElement('div');
      toast.style.cssText = 'position:fixed;bottom:24px;left:50%;transform:translateX(-50%);background:#2563eb;color:white;padding:10px 20px;border-radius:8px;font-size:13px;font-weight:600;z-index:9999;box-shadow:0 4px 20px rgba(0,0,0,0.4);transition:opacity 0.3s;';
      toast.textContent = (window.SITE_NAMES[siteId] || siteId) + ' 데이터 로드 중...';
      document.body.appendChild(toast);
      setTimeout(function() { toast.style.opacity = '0'; setTimeout(function() { toast.remove(); }, 300); }, 2500);

      // 3. Re-render current view using loadView
      if (typeof loadView === 'function') {
        loadView(window._currentView || 'hr');
      }
    };

    window.openSetupWizard = async function() {
      // 1. Loading active assets
      var res = await gsRun('api_getSetupWizardAssets', [], { success: false, employees: [], equipments: [] });
      if (!res.success) {
        alert('셋업 자원을 불러오는데 실패했습니다: ' + (res.error || '알 수 없는 오류'));
        return;
      }

      // Create modal container
      var modal = document.createElement('div');
      modal.id = 'setup-wizard-modal';
      modal.style.cssText = 'position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(15,23,42,0.8);backdrop-filter:blur(8px);display:flex;align-items:center;justify-content:center;z-index:10000;font-family:inherit;';

      var employeesOptions = res.employees.map(function(e) {
        return '<option value="' + e.id + '">' + e.name + ' (' + (e.role || '작업자') + ')</option>';
      }).join('');

      var equipmentsList = res.equipments.map(function(eq) {
        return '<label style="display:flex;align-items:center;gap:8px;padding:8px;background:rgba(255,255,255,0.03);border:1px solid rgba(255,255,255,0.08);border-radius:6px;cursor:pointer;font-size:12px;color:#fff;"><input type="checkbox" name="wizard-equipments" value="' + eq.id + '"> ' + eq.name + ' (' + eq.status + ')</label>';
      }).join('');
      if (equipmentsList === '') equipmentsList = '<div style="color:var(--text-tertiary);font-size:12px;">대기 중인 장비가 없습니다.</div>';

      var workersList = res.employees.map(function(e) {
        return '<label style="display:flex;align-items:center;gap:8px;padding:8px;background:rgba(255,255,255,0.03);border:1px solid rgba(255,255,255,0.08);border-radius:6px;cursor:pointer;font-size:12px;color:#fff;"><input type="checkbox" name="wizard-employees" value="' + e.id + '"> ' + e.name + ' (' + (e.role || '작업자') + ')</label>';
      }).join('');

      var currentSiteLabel = window.SITE_NAMES[window.currentSiteId] || window.currentSiteId;

      modal.innerHTML = 
        '<div style="background:#1e293b;border:1px solid rgba(255,255,255,0.1);border-radius:16px;width:550px;max-height:90%;overflow-y:auto;box-shadow:0 20px 25px -5px rgba(0,0,0,0.5);display:flex;flex-direction:column;">' +
        // Header
        '<div style="padding:20px 24px;border-bottom:1px solid rgba(255,255,255,0.08);display:flex;justify-content:space-between;align-items:center;">' +
        '<div>' +
        '<h2 style="font-size:16px;font-weight:700;color:#fff;margin:0 0 4px 0;">🚀 현장 초기 셋업 마법사</h2>' +
        '<p style="font-size:12px;color:var(--text-secondary);margin:0;">프로젝트: <strong style="color:#3b82f6;">' + currentSiteLabel + '</strong></p>' +
        '</div>' +
        '<button onclick="document.getElementById(\'setup-wizard-modal\').remove()" style="background:transparent;border:none;color:var(--text-tertiary);font-size:20px;cursor:pointer;">&times;</button>' +
        '</div>' +
        // Body (Steps)
        '<div style="padding:24px;display:flex;flex-direction:column;gap:20px;">' +
        
        // Step 1: PM
        '<div>' +
        '<label style="display:block;font-size:12px;font-weight:600;color:var(--text-primary);margin-bottom:8px;">1단계. 현장 소장 (Site Manager) 지정</label>' +
        '<select id="wizard-manager-id" style="width:100%;background:#0f172a;border:1px solid rgba(255,255,255,0.15);border-radius:8px;color:#fff;padding:8px 12px;font-size:13px;outline:none;">' +
        '<option value="">소장 지정 안함</option>' +
        employeesOptions +
        '</select>' +
        '</div>' +

        // Step 2: WBS
        '<div style="background:rgba(255,255,255,0.02);border:1px solid rgba(255,255,255,0.05);border-radius:10px;padding:14px;display:flex;justify-content:space-between;align-items:center;">' +
        '<div>' +
        '<div style="font-size:12px;font-weight:600;color:var(--text-primary);margin-bottom:4px;">2단계. 표준 WBS 공정 템플릿 로드</div>' +
        '<div style="font-size:11px;color:var(--text-tertiary);">현장 오픈에 필요한 기본 공정 단계(Stage/Task)를 자동 구축합니다.</div>' +
        '</div>' +
        '<input type="checkbox" id="wizard-load-wbs" checked style="width:18px;height:18px;cursor:pointer;">' +
        '</div>' +

        // Step 3: Equipments
        '<div>' +
        '<label style="display:block;font-size:12px;font-weight:600;color:var(--text-primary);margin-bottom:8px;">3단계. 투입 장비 배정 (대기 중인 자산)</label>' +
        '<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;max-height:120px;overflow-y:auto;background:#0f172a;border:1px solid rgba(255,255,255,0.1);border-radius:8px;padding:10px;">' +
        equipmentsList +
        '</div>' +
        '</div>' +

        // Step 4: Workers
        '<div>' +
        '<label style="display:block;font-size:12px;font-weight:600;color:var(--text-primary);margin-bottom:8px;">4단계. 현장 작업인원 배정</label>' +
        '<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;max-height:120px;overflow-y:auto;background:#0f172a;border:1px solid rgba(255,255,255,0.1);border-radius:8px;padding:10px;">' +
        workersList +
        '</div>' +
        '</div>' +

        '</div>' +
        // Footer (Actions)
        '<div style="padding:16px 24px;border-top:1px solid rgba(255,255,255,0.08);display:flex;justify-content:flex-end;gap:12px;">' +
        '<button onclick="document.getElementById(\'setup-wizard-modal\').remove()" style="background:rgba(255,255,255,0.08);border:none;color:#fff;padding:8px 16px;border-radius:8px;font-size:12px;font-weight:600;cursor:pointer;">취소</button>' +
        '<button id="wizard-submit-btn" style="background:#2563eb;border:none;color:#fff;padding:8px 20px;border-radius:8px;font-size:12px;font-weight:600;cursor:pointer;display:inline-flex;align-items:center;gap:6px;">' +
        '<span>셋업 완료 및 현장 활성화</span>' +
        '</button>' +
        '</div>' +
        '</div>';

      document.body.appendChild(modal);

      // Submit handler
      document.getElementById('wizard-submit-btn').onclick = async function() {
        var btn = this;
        btn.disabled = true;
        btn.innerHTML = '<span>처리 중...</span>';

        var managerId = document.getElementById('wizard-manager-id').value;
        var loadWbs = document.getElementById('wizard-load-wbs').checked;

        var selectedEqs = [];
        document.querySelectorAll('input[name="wizard-equipments"]:checked').forEach(function(el) {
          selectedEqs.push(parseInt(el.value));
        });

        var selectedEmps = [];
        document.querySelectorAll('input[name="wizard-employees"]:checked').forEach(function(el) {
          selectedEmps.push(parseInt(el.value));
        });

        var postData = {
          manager_id: managerId ? parseInt(managerId) : null,
          load_default_wbs: loadWbs,
          equipment_ids: selectedEqs,
          employee_ids: selectedEmps
        };

        var setupRes = await gsRun('api_setupSite', [window.currentSiteId, postData], { success: false });
        if (setupRes.success) {
          alert('현장 초기 셋업이 완료되었습니다!');
          var opt = document.querySelector('#project-context-switcher option[value="' + window.currentSiteId + '"]');
          if (opt) {
            opt.setAttribute('data-setup-pending', 'false');
          }
          modal.remove();
          if (typeof loadView === 'function') {
            loadView(window._currentView || 'dashboard');
          }
        } else {
          alert('셋업 처리 중 오류가 발생했습니다: ' + (setupRes.error || '알 수 없는 오류'));
          btn.disabled = false;
          btn.innerHTML = '<span>셋업 완료 및 현장 활성화</span>';
        }
      };
    };

    // ============================================================
    // 서버 통신 (gsRun → POST /smart-company-api/{method})
    // ============================================================
    window.apiCache = {}; // Global Response Cache (window scope for cross-function access)
    window.sessionExpiryRedirectPending = false;
    const CACHE_TTL = 60000; // 60 seconds

    function redirectToLoginForExpiredSession(status) {
      if (status !== 401 && status !== 419) return false;

      if (!window.sessionExpiryRedirectPending) {
        window.sessionExpiryRedirectPending = true;
        window.apiCache = {};
        window.location.replace('/login?expired=1');
      }

      return true;
    }

    function gsRun(fnName, args, defaultVal) {
      return new Promise(async function (resolve, reject) {
        const cacheKey = fnName + JSON.stringify(args || []);
        const now = Date.now();
        // 조회만 캐시한다. 저장·삭제까지 캐시하면 같은 값으로 두 번째 누를 때
        // 서버에 가지 않고 "성공" 만 돌아온다(활성 → 정지 → 활성 이 대표적).
        const isRead = fnName.indexOf('api_get') === 0;

        if (isRead && window.apiCache[cacheKey] && (now - window.apiCache[cacheKey].timestamp < CACHE_TTL)) {
          console.log('[Cache Hit]', fnName);
          resolve(JSON.parse(JSON.stringify(window.apiCache[cacheKey].data)));
          return;
        }

        try {
          const tokenEl = document.querySelector('meta[name="csrf-token"]');
          const response = await fetch('/smart-company-api/' + encodeURIComponent(fnName), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
              'Accept': 'application/json',
              'Content-Type': 'application/json',
              'X-CSRF-TOKEN': tokenEl ? tokenEl.getAttribute('content') : ''
            },
            body: JSON.stringify({ args: args || [], siteId: _siteId() })
          });

          if (redirectToLoginForExpiredSession(response.status)) {
            resolve(defaultVal);
            return;
          }

          if (!response.ok) throw new Error('HTTP ' + response.status);
          const res = await response.json();
          const isFailed = (res && (res.success === false || res.error));
          if (isRead && !isFailed) {
            window.apiCache[cacheKey] = { data: JSON.parse(JSON.stringify(res)), timestamp: Date.now() };
          }
          // 무언가 바뀌었으면 조회 캐시는 더 이상 믿을 수 없다.
          if (!isRead && !isFailed) window.apiCache = {};
          resolve(res != null ? res : defaultVal);
        } catch (e) {
          console.warn('[API] ' + fnName + ':', e);
          reject(e);
        }
      });
    }


    // 관리자 화면(public/js/admin-*.js)이 같은 호출기를 쓰도록 전역에 노출한다.
    window.gsRun = gsRun;

    // Laravel compatibility shim for legacy google.script.run calls.
    // It keeps the converted SPA stable while the backend moves from GAS to Laravel.
    if (typeof window.google === 'undefined') {
      window.google = { script: {} };
    }
    if (!window.google.script) window.google.script = {};
    window.google.script.run = (function () {
      function makeRunner(successHandler, failureHandler) {
        var runner;
        runner = new Proxy({}, {
          get: function (_, prop) {
            if (prop === 'withSuccessHandler') {
              return function (handler) { return makeRunner(handler, failureHandler); };
            }
            if (prop === 'withFailureHandler') {
              return function (handler) { return makeRunner(successHandler, handler); };
            }
            return function () {
              var args = Array.prototype.slice.call(arguments);
              gsRun(String(prop), args, null)
                .then(function (res) { if (successHandler) successHandler(res); })
                .catch(function (err) { if (failureHandler) failureHandler(err); });
              return runner;
            };
          }
        });
        return runner;
      }
      return makeRunner(null, null);
    })();

    window.API = {
      getHRData: () => gsRun('api_getHRData', [_siteId()], null),
      getDailyTeamMatrix: () => gsRun('api_getDailyTeamMatrix', [_siteId()], { success: false, teams: [], matrix: {}, foremen: {}, subtotals: {}, totals: {} }),
      autoFillTeamDivide: () => gsRun('autoFillTeamDivide', [_siteId()], { success: false }),
      getDailyAttendanceDetail: (date) => gsRun('api_getDailyAttendanceDetail', [_siteId(), date || ''], { success: false, companies: [], teamStats: [], availableDates: [] }),
      // 프론트 호환 어댑터: companies[].teams[].members → .employees + 필드 별칭
      getAttendanceDetailed: function(date) {
        return gsRun('api_getDailyAttendanceDetail', [_siteId(), date || ''], { success: false, companies: [], teamStats: [] })
          .then(function(r) {
            if (!r || !r.success || !r.companies) return r || { success: false, companies: [] };
            r.companies.forEach(function(c) {
              (c.teams || []).forEach(function(t) {
                t.name = t.team;
                t.employees = (t.members || []).map(function(m) {
                  var full = (m.nameEn || m.name || '').trim();
                  var parts = full ? full.split(/\s+/) : [];
                  return Object.assign({}, m, {
                    isWorking: !!m.isOpen,
                    currentRole: m.role,
                    firstName: m.firstName || parts[0] || '',
                    lastName: m.lastName || parts.slice(1).join(' ') || '',
                    inTime: m.inTime || m.todayIn || '',
                    outTime: m.outTime || (m.todayOut && m.todayOut !== '미마감' ? m.todayOut : ''),
                    photoUrl: m.photoUrl || m.photo || ''
                  });
                });
              });
            });
            r.totalCount = r.totalAttended;
            return r;
          });
      },
      // 통계 어댑터: companies/teamStats → byCompany/byTeam 형식
      getCompanyTeamStats: function(date) {
        return gsRun('api_getDailyAttendanceDetail', [_siteId(), date || ''], { success: false })
          .then(function(r) {
            if (!r || !r.success) return { success: false, byCompany: [], byTeam: [] };
            return {
              success: true,
              date: r.date,
              byCompany: (r.companies || []).map(function(c) {
                return {
                  name: c.name,
                  total: c.total,
                  manager: (c.divide && c.divide.manager) || 0,
                  korean:  (c.divide && c.divide.korean)  || 0,
                  local:   (c.divide && c.divide.local)   || 0
                };
              }),
              byTeam: (r.teamStats || []).map(function(t) {
                return { name: t.team, count: t.count };
              })
            };
          });
      },
      uploadEmployeePhoto: (badgeId, base64, mimeType) => gsRun('api_uploadEmployeePhoto', [_siteId(), badgeId, base64, mimeType || 'image/jpeg'], { success: false }),
      setupEmployeePhotosFolder: () => gsRun('setupEmployeePhotosFolder', [_siteId()], { success: false }),
      getPayrollDashboard: (periodStart) => gsRun('api_getPayrollDashboard', [_siteId(), periodStart || ''], { success: false, companies: [], anomalies: [], employees: [], totals: {}, period: {} }),
      getInventoryDashboard: () => gsRun('api_getInventoryDashboard', [], { success: false, totals: {}, matrix: { categories: [], sites: [], cells: {}, categoryMeta: {} }, groups: [], assets: [], recent: [], upcomingInspections: [] }),
      getGlobalHrOverview: (country) => gsRun('api_getGlobalHrOverview', [country || 'ALL'], { success: false, totals: {}, countries: [], matrix: [], recent: [] }),
      getTeamBoard: (siteCode) => gsRun('api_getTeamBoard', [siteCode], { success: false, teams: [], unassigned: [] }),
      assignEmployeeTeam: (empId, teamId) => gsRun('api_assignEmployeeTeam', [empId, teamId], { success: false }),
      getInventoryAssetDetail: (assetId) => gsRun('api_getInventoryAssetDetail', [assetId], { success: false }),
      processInventoryPhotos: () => gsRun('api_processInventoryPhotos', [], { success: false, processed: 0, saved: 0, errors: 0, results: [] }),
      setupInventorySheets: () => gsRun('setupInventorySheets', [], { success: false }),
      setupInventoryFolders: () => gsRun('setupInventoryFolders', [], { success: false }),
      getEmployeeDetail: function(badgeId, date) {
        // 캐시 무력화 — 직원 클릭 시 항상 최신 데이터 가져옴
        // 백엔드는 args[0]을 badgeId로 사용한다(현장은 요청 siteId로 별도 전달).
        const cacheKey = 'api_getEmployeeDetail' + JSON.stringify([badgeId, date || '']);
        if (window.apiCache && window.apiCache[cacheKey]) delete window.apiCache[cacheKey];
        return gsRun('api_getEmployeeDetail', [badgeId, date || ''], { success: false })
          .then(function(r) {
            if (r && r.employee) {
              r.employee.todayInTime  = r.employee.todayIn || '';
              r.employee.todayOutTime = (r.employee.todayOut && r.employee.todayOut !== '미마감') ? r.employee.todayOut : '';
              r.employee.todayWorking = !!r.employee.isOpen;
            }
            return r;
          });
      },
      clockInWithTeamQr: (teamCode, eventType) => gsRun('api_clockInWithTeamQr', [teamCode, eventType || null], { success: false }),
      clockIn: () => { delete window.apiCache['api_clockIn[]']; return gsRun('api_clockIn', [], { success: false }); },
      clockOut: () => { delete window.apiCache['api_clockOut[]']; return gsRun('api_clockOut', [], { success: false }); },
      getHrAttendanceSummary: (start, end) => {
        const empId = (window.authenticatedAccount || {}).employee_id || null;
        const args = [empId, start || null, end || null];
        delete window.apiCache['api_getHrAttendanceSummary' + JSON.stringify(args)];
        return gsRun('api_getHrAttendanceSummary', args, { success: false, kpis: { work_hours: 0, lates: 0, early_outs: 0, absences: 0 }, records: [] });
      },
      getPersonnelList: () => gsRun('api_getPersonnelList', [_siteId()], []),
      getPersonnelStats: () => gsRun('api_getPersonnelStats', [_siteId()], { total: 0, active: 0, onLeave: 0, visaExpiringSoon: 0, safetyExpiring: 0, byCompany: [] }),
      getAttendanceLive: () => {
        if (_siteId() === 'ALL') {
          return gsRun('api_getGlobalAttendance', [], { success: false, mode: 'global', checkedIn: [], notCheckedIn: [], siteStats: {}, totalPresent: 0, totalWorkers: 0 });
        }
        return gsRun('api_getAttendanceLive', [_siteId()], { success: false, checkedIn: [], notCheckedIn: [], teamSummary: [], totalActive: 0, presentCount: 0, absentCount: 0 });
      },
      getGlobalAttendance: () => gsRun('api_getGlobalAttendance', [], { success: false, mode: 'global', checkedIn: [], notCheckedIn: [], siteStats: {}, totalPresent: 0, totalWorkers: 0 }),
      getExpenses: (options) => gsRun('api_getExpenses', options ? [options] : [], []),
      reviewExpense: (expenseId, decision) => gsRun('api_reviewExpense', [expenseId, decision], { success: false, message: '' }),
      // 기성 청구·수금 (billing-admin) — 조회 3 + 쓰기 6. api_get* 접두사가 곧 캐시·읽기전용 게이트다.
      getBillingContracts: (filters) => gsRun('api_getBillingContracts', [filters || {}], { success: false, rows: [] }),
      getBillings: (contractId) => gsRun('api_getBillings', [contractId], { success: false, rows: [] }),
      getBillingOptions: () => gsRun('api_getBillingOptions', [], { success: false }),
      saveBilling: (payload) => gsRun('api_saveBilling', [payload], { success: false }),
      setBillingStatus: (payload) => gsRun('api_setBillingStatus', [payload], { success: false }),
      deleteBilling: (id) => gsRun('api_deleteBilling', [id], { success: false }),
      saveBillingReceipt: (payload) => gsRun('api_saveBillingReceipt', [payload], { success: false }),
      assignBillingReceipt: (payload) => gsRun('api_assignBillingReceipt', [payload], { success: false }),
      deleteBillingReceipt: (id) => gsRun('api_deleteBillingReceipt', [id], { success: false }),
      getFinanceStats: () => gsRun('api_getFinanceStats', [], { mtdTotal: 0, mtdBudget: 50000, pendingApproval: 0, pendingAmount: 0, claimable: 0, byCategory: [] }),
      getEquipmentList: () => gsRun('api_getEquipmentList', [], []),
      getEquipmentStats: () => gsRun('api_getEquipmentStats', [], { total: 0, operable: 0, inoperable: 0, todayInspections: 0 }),
      getToolList: () => gsRun('api_getToolList', [], []),
      getToolStats: () => gsRun('api_getToolStats', [], { total: 0, available: 0, checkedOut: 0, damaged: 0 }),
      getAlerts: () => gsRun('api_getAlerts', [], []),
      getAlerts: (f) => gsRun('api_getAlerts', [f||'all'], []),
      updateAlertStatus: (id, status) => gsRun('api_updateAlertStatus', [id, status], {success:false}),
      getVehicleList: () => gsRun('api_getVehicleList', [], []),
      getVehicleStats: () => gsRun('api_getVehicleStats', [], { total: 0, active: 0, available: 0, maintenance: 0 }),
      processRentalContracts: () => gsRun('api_processRentalContracts', [], { success: false, processed: 0, saved: 0, errors: 0, results: [] }),
      getRentalList: () => gsRun('api_getRentalList', [], []),
      getSiteList: () => gsRun('api_getSiteList', [], []),
      getProjectList: () => gsRun('api_getProjectList', [], []),
      getRentalStats: () => gsRun('api_getRentalStats', [], { total: 0, active: 0, overdue: 0, returned: 0, returningSoon: 0, mtdCost: 0 }),
      createRental: (payload) => gsRun('api_createRental', [payload], { success: false }),
      returnRental: (id, date) => gsRun('api_returnRental', [id, date], { success: false }),
      processEquipmentRentalContracts: () => gsRun('api_processEquipmentRentalContracts', [], { success: false, processed: 0, saved: 0, errors: 0, results: [] }),
      setupRentalSheet: () => gsRun('setupRentalSheet', [], { success: false }),
      generateSampleRentalContracts: () => gsRun('generateSampleRentalContracts', [], { success: false, count: 0, results: [] }),
      cleanEmptyRentalRows: () => gsRun('api_cleanEmptyRentalRows', [], { success: false, deleted: 0 }),
      getHousingList: () => gsRun('api_getHousingList', [], null),
      getHousingStats: () => gsRun('api_getHousingStats', [], null),
      getCommandCenter: (siteId) => gsRun('api_getConstructionCommandCenter', [siteId || _siteId()], null),
      getDailyAlertScan: async () => {
        try {
          const alerts = await window.API.getAlerts();
          const unresolved = alerts.filter(function (a) { return a.status === '미처리' || !a.status; }).length;
          return [
            "일일 통합 점검 스캔 완료",
            "전일 안전이슈: 미처리 건수 (" + unresolved + ")",
            "비자 만료 예정자 데이터 연동 완료"
          ];
        } catch (e) { return ["시스템 정상동작중"]; }
      },
      getOpsDashboard: () => gsRun('api_getOpsDashboard', [], { success: false }),
      getLaborAllocation: () => gsRun('api_getLaborAllocation', [_siteId()], { success: false, items: [], kpi: {} }),
      // WBS 공정관리 APIs
      getProjectWbsTree: (projectId) => gsRun('api_getProjectWbsTree', [projectId], { success: false, stages: [] }),
      updateWbsRow: (wbsId, updates) => gsRun('api_updateWbsRow', [wbsId, updates], { success: false }),
      getProjectProgressSummary: (projectId) => gsRun('api_getProjectProgressSummary', [projectId], { success: false }),
      processWbsManual: (projectId) => gsRun('api_processWbsManual', [projectId], { success: false }),
      markWbsStatus: (wbsId, status) => gsRun('api_markWbsStatus', [wbsId, status], { success: false }),
      createSafetyCardForWbs: (wbsId, date) => gsRun('api_createSafetyCardForWbs', [wbsId, date || null], { success: false }),
      getTodayWbsWork: (projectId) => gsRun('api_getTodayWbsWork', [projectId], { success: false, items: [] }),
      getProcurement: (projectId) => gsRun('api_getProcurement', [projectId], { success: false, items: [] }),
      updateProcurement: (projectId, wbsCode, patch) => gsRun('api_updateProcurement', [projectId, wbsCode, patch || {}], { success: false }),
      getWbsLabor: (wbsId) => gsRun('api_getWbsLabor', [wbsId], { success: false }),
      getWeeklyPlan: (projectId) => gsRun('api_getWeeklyPlan', [projectId], { success: false, weeks: [] }),
      toggleWeekCommit: (wbsId) => gsRun('api_toggleWeekCommit', [wbsId], { success: false }),
      assignSafetySigner: (sigId, employeeId) => gsRun('api_assignSafetySigner', [sigId, employeeId], { success: false }),
      getAssignableEmployees: (date) => gsRun('api_getAssignableEmployees', [date || null], []),
      getToolTransactions: () => gsRun('api_getToolTransactions', [], []),
      getVendorList:      () => gsRun('api_getVendorList',     [], []),
      createVendor:       (data) => gsRun('api_createVendor',  [data], {success:false}).then(function(res) {
        if (res && res.success) {
          // Invalidate stale caches so the new vendor appears immediately and an
          // identical re-registration is not skipped by the 60s response cache.
          delete window.apiCache['api_createVendor' + JSON.stringify([data])];
          delete window.apiCache['api_getVendorList[]'];
        }
        return res;
      }),
      generateVendorEmailPrompt: (prompt, email, name) => gsRun('api_generateVendorEmailPrompt', [prompt, email, name], {success:false}),
      translateToEnglish: (draft) => gsRun('api_translateToEnglish', [draft], {success:false}),
      sendVendorEmail:    (email, subject, body, name) => gsRun('api_sendVendorEmail', [email, subject, body, name], {success:false}),
      getVendorReplies:   (email) => gsRun('api_getVendorReplies', [email], {success:true, replies:[]})
    };

    window.LiveAPI = window.API;

    const SYSTEM_CONFIG = {
      // 사용자는 시스템 셋업 시 출력된 Google Forms/Sheet URL을 여기에 입력하세요.
      forms: {
        expense: 'https://docs.google.com/forms/d/e/1FAIpQLSfHXwLyGZsB0fAtg2grcIA6ew6LObxiRMfvMyj5A9iOaav_jw/viewform', // 비용청구 폼 공유 링크
        equipment: 'https://docs.google.com/forms/d/e/1FAIpQLSe2u46nVxdRZ0_Iom_FCUanVBVG86uqRYa05x43HYCCYt2xHg/viewform', // 장비점검 폼 공유 링크
        hr: 'https://docs.google.com/forms/d/e/1FAIpQLScjmUfYk-4w_97XTZgIF-z0MTULEEqblPXJEY3LrBKyijmWQw/viewform', // 인원등록 폼 공유 링크
        housing: 'https://docs.google.com/forms/d/e/1FAIpQLSfwwgS8RP8Rj3VqlQPHTFqUDeStrxFUOdZkHK9kMiZAVix5ng/viewform' // 숙소차량신고 폼 공유 링크
      },
      sheetUrl: 'https://docs.google.com/spreadsheets/d/1FhIjAaBuk0A2m72ywI5wH3gGmQEYxwozLaWBrWE88ss/edit' // 시트 마스터 (예: https://docs.google.com/spreadsheets/d/ID/edit)
    };

    window.openGoogleForm = function (type) {
      if (SYSTEM_CONFIG.forms[type]) {
        window.open(SYSTEM_CONFIG.forms[type], '_blank');
      } else {
        alert('구글 폼 URL이 설정되지 않았습니다. Setup.gs 실행 후 출력된 링크를 코드의 SYSTEM_CONFIG 구역에 입력해주세요.');
      }
    };
  
  /**
   * 인원 마스터 표에서 그 사람의 작업자 앱 화면을 그대로 열어 보는 칸.
   *
   * 만든 화면을 정작 만든 사람이 못 봤다 — 관리자 계정에는 직원 기록이 안 붙어 있고,
   * 이 표에는 여는 길이 아예 없었다. 권한으로 감추지 않는다. 권한이 없으면 열린 화면이
   * 이유를 말한다(감춘 것과 고장난 것은 화면에서 똑같이 생긴다).
   */
  window.workerScreenCell = function (p) {
    var id = p && (p.employeeDbId || p.employee_db_id);
    if (!id) return '<td><span style="color:var(--text-tertiary)">-</span></td>';
    return '<td><button type="button" class="btn-secondary" style="padding:5px 9px;font-size:11px;white-space:nowrap" ' +
      'onclick="window.open(\'/attendance-app?as=' + id + '\',\'_blank\')">' +
      '<i class="ph ph-device-mobile"></i> 작업자 화면</button></td>';
  };
  window.openMasterSheet = function () {
      if (SYSTEM_CONFIG.sheetUrl) {
        window.open(SYSTEM_CONFIG.sheetUrl, '_blank');
      } else {
        alert('구글 시트 마스터 URL이 설정되지 않았습니다. 코드 내부의 SYSTEM_CONFIG.sheetUrl을 입력해 주세요.');
      }
    };

    // ============================================================
    // ERP SPA APPLICATION
    // ============================================================
    document.addEventListener('DOMContentLoaded', function () {
      const navItems = document.querySelectorAll('.nav-item');
      const pageContainer = document.getElementById('page-container');
      const breadcrumbCurrent = document.getElementById('breadcrumb-current');
      const alertBadge = document.getElementById('alert-badge');
      const accountStorageKey = 'erpAccountProfile';
      const authenticatedAccount = window.ERP_BOOT.authUser;
      // 별도 스크립트 블록(출퇴근 모달 등)에서도 참조할 수 있도록 전역 노출.
      window.authenticatedAccount = authenticatedAccount;
      function jobViewAllowed(view){return (authenticatedAccount.allowed_views || []).includes(view);}
      document.querySelectorAll('[data-view], [data-mobile-view]').forEach(function(el){el.hidden=!jobViewAllowed(el.dataset.view || el.dataset.mobileView);});
      document.querySelectorAll('.nav-sub[data-sub]').forEach(function(list){
        var parent=document.querySelector('[data-group="'+list.dataset.sub+'"]');
        list.classList.toggle('permission-standalone',!!parent && parent.hidden && [...list.querySelectorAll('[data-view]')].some(function(el){return !el.hidden;}));
      });
      document.querySelectorAll('.nav-section').forEach(function(section){section.hidden=![...section.querySelectorAll('[data-view]')].some(function(el){return !el.hidden;});});

      const accountDefaults = {
        company: ORG_NAME,
        name: authenticatedAccount.name || 'ERP User',
        firstName: (authenticatedAccount.name || 'ERP').split(' ')[0] || 'ERP',
        lastName: (authenticatedAccount.name || 'User').split(' ').slice(1).join(' ') || 'User',
        preferredName: '',
        employeeCode: authenticatedAccount.email || 'ERP',
        jobTitle: authenticatedAccount.role || 'ERP User',
        department: 'Operations',
        location: 'HFF-02',
        manager: ORG_NAME,
        email: authenticatedAccount.email || '',
        personalEmail: authenticatedAccount.email || '',
        mobile: '+1 (602) 435-6787',
        direct: '+1 (555) 987-6543',
        timezone: 'America/Phoenix'
      };
      function loadAccountProfileData() {
        try {
          return Object.assign({}, accountDefaults, JSON.parse(localStorage.getItem(accountStorageKey) || '{}'));
        } catch (e) {
          return Object.assign({}, accountDefaults);
        }
      }
      let accountProfile = loadAccountProfileData();
      const themeStorageKey = 'smartCompanyThemePreference';
      function getSystemTheme() {
        if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) return 'dark';
        return 'light';
      }
      function loadThemePreference() {
        return localStorage.getItem(themeStorageKey) || 'auto';
      }
      function applyThemePreference(pref) {
        var effective = pref === 'auto' ? getSystemTheme() : pref;
        document.body.setAttribute('data-theme', effective);
        document.body.dataset.themePreference = pref;
      }
      function setThemePreference(pref) {
        localStorage.setItem(themeStorageKey, pref);
        applyThemePreference(pref);
      }
      applyThemePreference(loadThemePreference());
      if (window.matchMedia) {
        window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function () {
          if (loadThemePreference() === 'auto') applyThemePreference('auto');
        });
      }

      const routes = {
        'dashboard': { title: 'Overview', render: renderDashboard },
        'my-attendance': { title: '내 출퇴근 기록', render: function () { return window.renderMyAttendance(); } },
        'attendance': { title: '출퇴근 현황', render: function () { window._pendingHrTab = 'attendance'; return renderHR(); } },
        'receipts': { title: '재무', render: renderFinance },
        'billing-admin': { title: '기성 청구 · 수금', render: function () { return window.AdminBilling.render(); } },
        'site-cost': { title: '현장 손익', render: function () { return window.AdminSiteCost.render(); } },
        'claim-evidence-admin': { title: '기성 근거 대장', render: function () { return window.AdminClaimEvidence.render(); } },
        'messages': { title: '알림 센터', render: renderUnifiedAlerts },
        'schedule': { title: '공정 관리', render: renderWbs },
        'personnel': { title: '인원관리', render: function () { window._pendingHrTab = 'personnel'; return renderHR(); } },
        'profile': { title: 'My Profile', render: renderAccountProfile },
        'profile-update': { title: 'Update Profile', render: renderAccountUpdateProfile },
        'ui-settings': { title: 'UI Settings', render: renderAccountUiSettings },
        'password': { title: 'Change Password', render: renderAccountPassword },
        'command': { title: 'AI 현장 지휘실', render: renderCommandCenter },
        'alerts': { title: '통합 알림 센터', render: renderUnifiedAlerts },
        'messenger': { title: '메신저', render: function () {
          // 채팅은 현장앱 안에 있었고, 데스크톱에서는 들어가는 길이 아예 없었다
          // (관리 화면에는 방 목록만 있고 "열기" 가 없었다). 문서함과 같은 방식으로
          // ERP 틀 안에 얹는다 — 같은 사이트라 iframe 이 허용된다(SAMEORIGIN).
          pageContainer.innerHTML = '<iframe src="/attendance-app/messages" ' +
            'style="width:100%;height:calc(100vh - 150px);min-height:560px;border:1px solid var(--border-strong);border-radius:12px;background:#f6f7f9"></iframe>';
        } },
        'document-hub': { title: 'AI 통합 문서함', render: function () {
          // 문서함은 별도 페이지지만, 통째로 이동하면 ERP 를 벗어난 느낌이 든다.
          // ERP 틀 안에 iframe 으로 얹는다 — embed=1 이면 문서함이 자기 사이드바를 숨긴다.
          // 상단에서 고른 현장을 함께 실어 보낸다 — 안 보내면 문서함은 전체를 보여 주고,
          // 애리조나를 띄워 놓고도 조지아 문서가 떴다. (현장을 바꾸면 화면이 다시 그려진다.)
          var docSite = window.SITE_DB_IDS && window.SITE_DB_IDS[window.currentSiteId];
          // 알림 링크(/document-hub?document=N)로 들어오면 서버가 이리로 돌려보내며
          // document 번호를 실어 준다 — 첫 렌더 한 번만 그 문서를 자동으로 연다.
          var openDoc = window.__docHubOpenDoc ? '&document=' + encodeURIComponent(window.__docHubOpenDoc) : '';
          window.__docHubOpenDoc = null;
          pageContainer.innerHTML = '<iframe src="/document-hub?embed=1' + (docSite ? '&site_id=' + docSite : '') + openDoc + '" ' +
            'style="width:100%;height:calc(100vh - 150px);min-height:560px;border:1px solid var(--border-strong);border-radius:12px;background:#f3f6fb"></iframe>';
        } },
        'email-ai': { title: '회사 이메일 AI 분석함', render: function () {
          pageContainer.innerHTML = '<iframe src="/email-ai?embed=1" ' +
            'style="width:100%;height:calc(100vh - 150px);min-height:650px;border:1px solid var(--border-strong);border-radius:12px;background:#f4f7fb"></iframe>';
        } },
        'safety': { title: 'AI 작업안전관리', render: renderSafety },
        'hr': { title: '인원관리', render: renderHR },
        'payroll': { title: '급여 / 정산', render: renderPayroll },
        'wbs': { title: '정식 공정표 (원청용)', render: renderWbs },
        'opsroom': { title: '현장 상황실', render: renderOpsRoom },
        'meetings': { title: '공정미팅', render: function () { return window.MeetingDesk.render(); } },
        'daily-report': { title: '일일 보고', render: function () { return window.AdminDailyReport.render(); } },
        'correspondence': { title: '서신 원장', render: function () { return window.AdminCorrespondence.render(); } },
        'access-control': { title: '계정 · 권한 관리', render: function () { return window.AdminAccess.render(); } },
        'attendance-logs': { title: '출퇴근 기록', render: function () { return window.AdminAttendance.render(); } },
        'week-board': { title: '공정 관리 — 이번 주 작업판', render: function () { return window.AdminWeekBoard.render(); } },
        'section-drawings': { title: '공정별 도면', render: function () { return window.AdminSectionDrawings.render(); } },
        'material-receipts': { title: '자재 입고', render: function () { return window.AdminMaterialReceipts.render(); } },
        'purchase-requests': { title: '구매 요청', render: function () { return window.AdminPurchases.render(); } },
        'item-master': { title: '품목 · 분류', render: function () { return window.AdminItems.render(); } },
        'equipment-checks': { title: '장비 사용 점검', render: function () { return window.AdminEquipmentChecks.render(); } },
        'submittals': { title: '제출물 대장', render: function () { return window.AdminRegisters.renderSubmittals(); } },
        'boq': { title: '물량 / BOQ', render: function () { return window.AdminRegisters.renderBoq(); } },
        'employee-admin': { title: '직원 등록 · 관리', render: function () { return window.AdminEmployees.render(); } },
        'contract-admin': { title: '원청 계약 · 서류', render: function () { return window.AdminContracts.render(); } },
        'crew-setup': { title: '회사·팀 등록', render: function () { return window.AdminCrew.render(); } },
        'kakao-reminders': { title: '카카오 업무 알림', render: function () { return window.AdminKakao.render(); } },
        'site-admin': { title: '현장 · 프로젝트', render: function () { return window.AdminSites.render(); } },
        'org-settings': { title: '조직 설정', render: function () { return window.AdminOrg.render(); } },
        'pay-profiles': { title: '임금 프로필', render: function () { return window.AdminPayProfiles.render(); } },
        'messenger-admin': { title: '메신저 관리', render: function () { return window.AdminMessenger.render(); } },
        'applicant-admin': { title: '입사지원 · 온보딩', render: function () { return window.AdminApplicants.render(); } },
        'docs': { title: '문서통합관리', render: renderDocs },
        'finance': { title: '재무 / 비용', render: renderFinance },
        'inventory': { title: '자재 / 장비', render: renderInventory },
        'vehicle': { title: '차량 관리', render: renderVehicle },
        'rental': { title: '자재/장비 — 렌탈 계약', render: renderRental },
        'housing': { title: '숙소 관리', render: renderHousing },
        'vendors': { title: '구매/렌트 관리', render: renderVendors },
    
      };

      const mobileMoreButton = document.getElementById('mobile-more-button');
      const mobileMoreBackdrop = document.getElementById('mobile-more-backdrop');
      const mobilePrimaryButtons = document.querySelectorAll('.mobile-tabbar-item[data-mobile-view]');
      const mobileMoreTiles = document.querySelectorAll('.mobile-more-tile[data-mobile-view]');
      const mobileRouteAliases = {
        hr: 'attendance',
        finance: 'receipts',
        alerts: 'messages',
        wbs: 'schedule',
      };

      function normalizeMobileView(viewKey) {
        return mobileRouteAliases[viewKey] || viewKey;
      }

      function closeMobileMore() {
        if (!mobileMoreButton || !mobileMoreBackdrop) return;
        mobileMoreButton.setAttribute('aria-expanded', 'false');
        mobileMoreBackdrop.hidden = true;
        mobileMoreBackdrop.classList.remove('is-open');
        document.body.classList.remove('mobile-more-open');
      }

      function openMobileMore() {
        if (!mobileMoreButton || !mobileMoreBackdrop) return;
        mobileMoreButton.setAttribute('aria-expanded', 'true');
        mobileMoreBackdrop.hidden = false;
        mobileMoreBackdrop.classList.add('is-open');
        document.body.classList.add('mobile-more-open');
      }

      function syncMobileNavigation(viewKey) {
        var normalizedView = normalizeMobileView(viewKey);
        var primaryActive = false;
        mobilePrimaryButtons.forEach(function (button) {
          var isActive = button.getAttribute('data-mobile-view') === normalizedView;
          button.classList.toggle('active', isActive);
          if (isActive) primaryActive = true;
        });
        mobileMoreTiles.forEach(function (tile) {
          tile.classList.toggle('active', tile.getAttribute('data-mobile-view') === viewKey);
        });
        if (mobileMoreButton) {
          mobileMoreButton.classList.toggle('active', !primaryActive);
        }
      }

      function prepareViewNavigation(view) {
        if (authenticatedAccount.raw_role === 'super_admin' && (view === 'hr' || view === 'attendance' || view === 'personnel') && window.currentSiteId !== 'ALL') {
          var sel = document.getElementById('project-context-switcher');
          if (sel) sel.value = 'ALL';
          window.currentSiteId = 'ALL';
          if (window.apiCache) Object.keys(window.apiCache).forEach(function(k) { delete window.apiCache[k]; });
        }
      }

      if (mobileMoreButton) {
        mobileMoreButton.addEventListener('click', function () {
          if (mobileMoreButton.getAttribute('aria-expanded') === 'true') closeMobileMore();
          else openMobileMore();
        });
      }
      if (mobileMoreBackdrop) {
        mobileMoreBackdrop.addEventListener('click', function (event) {
          if (event.target === mobileMoreBackdrop || event.target.closest('[data-mobile-more-close]')) {
            closeMobileMore();
          }
        });
      }
      document.querySelectorAll('[data-mobile-view]').forEach(function (button) {
        button.addEventListener('click', function () {
          var view = button.getAttribute('data-mobile-view');
          if (!view) return;
          closeMobileMore();
          window.goToView(view);
        });
      });
      document.querySelectorAll('[data-mobile-action="scanner"]').forEach(function (button) {
        button.addEventListener('click', function () {
          closeMobileMore();
          if (typeof window.openUniversalScanner === 'function') window.openUniversalScanner();
        });
      });
      document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') closeMobileMore();
      });

      /**
       * 하위 메뉴는 그 갈래를 볼 때만 펼친다.
       *
       * 메뉴가 26개였다. 한 화면에 다 늘어놓으면 "이 일을 하려면 어디로 가지" 를
       * 매번 판단하게 되는데, 혼자 관리하는 사람에게는 그 판단이 하루에 수십 번이다.
       * 부모를 누르면 그 갈래만 열리고 나머지는 닫힌다 — 한 번에 보이는 것은 열 개 남짓.
       *
       * 화면을 없애지는 않는다. 자리만 접는다 — 없애면 그 화면을 쓰던 사람이
       * 갈 곳을 잃는다.
       */
      function openNavGroupFor(item) {
        if (!item) return;
        var own = item.getAttribute('data-group');
        var parentList = item.parentElement;
        var inside = parentList && parentList.classList.contains('nav-sub')
          ? parentList.getAttribute('data-sub')
          : null;
        var keep = own || inside;

        document.querySelectorAll('.nav-sub').forEach(function (ul) {
          ul.classList.toggle('open', !!keep && ul.getAttribute('data-sub') === keep);
        });
        document.querySelectorAll('.nav-item[data-group]').forEach(function (parent) {
          parent.classList.toggle('sub-open', !!keep && parent.getAttribute('data-group') === keep);
        });
      }
      window.openNavGroupFor = openNavGroupFor;

      navItems.forEach(function (item) {
        item.addEventListener('click', function () {
          navItems.forEach(function (n) { n.classList.remove('active'); });
          item.classList.add('active');
          openNavGroupFor(item);
          var view = item.getAttribute('data-view');
          closeMobileMore();
          loadView(view);
        });
      });

      // 첫 화면에서도 지금 열려 있는 갈래는 펼쳐 둔다.
      openNavGroupFor(document.querySelector('.nav-item.active'));

      var accountButton = document.getElementById('account-menu-button');
      var accountDropdown = document.getElementById('account-dropdown');
      var sidebarUserBlock = document.querySelector('.user-block');
      function closeAccountDropdown() {
        if (!accountButton || !accountDropdown) return;
        accountButton.setAttribute('aria-expanded', 'false');
        accountDropdown.hidden = true;
      }
      function openAccountView(viewKey) {
        navItems.forEach(function (n) { n.classList.remove('active'); });
        closeAccountDropdown();
        window.loadView(viewKey);
      }
      function submitErpLogout() {
        var form = document.createElement('form');
        var token = document.querySelector('meta[name="csrf-token"]');
        var field = document.createElement('input');
        form.method = 'POST';
        form.action = window.ERP_BOOT.logoutUrl;
        field.type = 'hidden';
        field.name = '_token';
        field.value = token ? token.getAttribute('content') : '';
        form.appendChild(field);
        document.body.appendChild(form);
        form.submit();
      }
      if (accountButton && accountDropdown) {
        accountButton.addEventListener('click', function (event) {
          event.stopPropagation();
          var isOpen = accountButton.getAttribute('aria-expanded') === 'true';
          accountButton.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
          accountDropdown.hidden = isOpen;
        });
        accountDropdown.addEventListener('click', function (event) {
          if (event.target.closest('[data-account-logout]')) {
            event.preventDefault();
            event.stopPropagation();
            closeAccountDropdown();
            submitErpLogout();
            return;
          }
          var item = event.target.closest('[data-account-view]');
          if (!item) return;
          openAccountView(item.getAttribute('data-account-view'));
        });
        accountDropdown.querySelectorAll('[data-account-view]').forEach(function (item) {
          item.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();
            openAccountView(item.getAttribute('data-account-view'));
          });
        });
        var logoutButton = accountDropdown.querySelector('[data-account-logout]');
        if (logoutButton) {
          logoutButton.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();
            closeAccountDropdown();
            submitErpLogout();
          });
        }
        document.addEventListener('click', function (event) {
          if (!event.target.closest('.account-menu-wrap')) closeAccountDropdown();
        });
      }
      if (sidebarUserBlock) sidebarUserBlock.addEventListener('click', function () { openAccountView('profile'); });
      var settingsButton = document.getElementById('btn-settings');
      if (settingsButton) settingsButton.addEventListener('click', function () { openAccountView('ui-settings'); });

      var navigationRender = 0, restoreObserver = null, restoreTimer = null;
      function readNavigation() {
        var p = new URLSearchParams(location.search);
        return { view: routes[p.get('view')] ? p.get('view') : 'dashboard',
          site: p.get('site') || window.currentSiteId || 'ALL', document: p.get('document') || null,
          detail:p.get('detail') || null, code:p.get('code') || null };
      }
      function navigationUrl(state) {
        var url = new URL(location.href);
        url.searchParams.set('view', state.view);
        url.searchParams.set('site', state.site || 'ALL');
        url.searchParams.delete('document');
        ['detail','code'].forEach(function(key){url.searchParams.delete(key);if(state[key])url.searchParams.set(key,state[key]);});
        if (state.view === 'document-hub' && state.document) url.searchParams.set('document', state.document);
        return url.pathname + url.search + url.hash;
      }
      function captureNavigation() {
        var controls = {};
        pageContainer.querySelectorAll('input[id],select[id]').forEach(function (el) {
          // Only query controls: never persist edit forms, credentials or uploads in history.
          if (!el.closest('form,dialog,.modal') && /filter|search|query|period/i.test(el.id) &&
              !['password','file','hidden'].includes(el.type)) controls[el.id] = el.value;
        });
        var scroll = [];
        document.querySelectorAll('.main-content,#page-container,#page-container [id]').forEach(function (el) {
          if (el.scrollTop || el.scrollLeft) scroll.push({ id: el.id, main: el.matches('.main-content'), x: el.scrollLeft, y: el.scrollTop });
        });
        var docScroll = null, docFrame = pageContainer.querySelector('iframe');
        if(window._currentView==='document-hub' && docFrame && docFrame.contentWindow){
          docScroll={x:docFrame.contentWindow.scrollX,y:docFrame.contentWindow.scrollY};
        }
        return { controls: controls, scroll: scroll, x: window.scrollX, y: window.scrollY, docScroll:docScroll,
          wbsProject: window.WBS_CURRENT_PROJECT, wbsView: window._wbsViewMode, wbsOps: window._wbsOpsView };
      }
      function restoreNavigation(snapshot, generation) {
        if (!snapshot) { window.scrollTo(0, 0); return; }
        var applied = new Set();
        function restore() {
          if (generation !== navigationRender) return;
          Object.keys(snapshot.controls || {}).forEach(function (id) {
            var el = document.getElementById(id);
            if (!el || applied.has(id) || !pageContainer.contains(el)) return;
            if (el.tagName === 'SELECT' && !Array.from(el.options).some(function(o){return o.value===snapshot.controls[id];})) return;
            applied.add(id);
            if (el.value !== snapshot.controls[id]) {
              el.value = snapshot.controls[id];
              el.dispatchEvent(new Event(el.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
            }
          });
          (snapshot.scroll || []).forEach(function (s) {
            var el = s.main ? document.querySelector('.main-content') : document.getElementById(s.id);
            if (el) { el.scrollTop = s.y; el.scrollLeft = s.x; }
          });
          window.scrollTo(snapshot.x || 0, snapshot.y || 0);
        }
        restore();
        restoreObserver = new MutationObserver(restore);
        restoreObserver.observe(pageContainer, { childList: true, subtree: true });
        restoreTimer = setTimeout(function(){ if(restoreObserver)restoreObserver.disconnect(); }, 8000);
      }
      var erpNavigation = window.ERPHistory.create({
        read: readNavigation, url: navigationUrl, capture: captureNavigation,
        render: function (state, snapshot) {
          state.site = window.normalizeErpSite(state.site || 'ALL');
          if(!jobViewAllowed(state.view))state={view:'dashboard',site:window.currentSiteId||'ALL'};
          if (!routes[state.view]) state = { view: 'dashboard', site: window.currentSiteId || 'ALL' };
          var generation = ++navigationRender;
          if (restoreObserver) restoreObserver.disconnect();
          clearTimeout(restoreTimer);
          // Cancel outstanding WBS generations when leaving it; late replies must not repaint another menu.
          ++_wbsRenderGen;
          if (window.currentSiteId !== state.site && window.apiCache) Object.keys(window.apiCache).forEach(function(k){delete window.apiCache[k];});
          window.currentSiteId = state.site || 'ALL';
          var siteSelect = document.getElementById('project-context-switcher');
          if (siteSelect) siteSelect.value = window.currentSiteId;
          if (snapshot) {
            window.WBS_CURRENT_PROJECT = snapshot.wbsProject;
            window._wbsViewMode = snapshot.wbsView;
            window._wbsOpsView = snapshot.wbsOps;
          }
          var existingFrame = pageContainer.querySelector('iframe');
          var frameSite = existingFrame ? new URL(existingFrame.src,location.href).searchParams.get('site_id') || 'ALL' : null;
          var expectedFrameSite = window.SITE_DB_IDS && window.SITE_DB_IDS[state.site];
          var sameDocumentView = window._currentView === 'document-hub' && state.view === 'document-hub' && frameSite === (expectedFrameSite ? String(expectedFrameSite) : 'ALL');
          window._currentView = state.view;
          syncMobileNavigation(state.view);
          breadcrumbCurrent.textContent = routes[state.view].title;
          navItems.forEach(function(item){item.classList.toggle('active',item.getAttribute('data-view')===state.view);});
          openNavGroupFor(document.querySelector('.nav-item.active'));
          var frame = sameDocumentView && pageContainer.querySelector('iframe');
          if (frame && frame.contentWindow.ERPDocumentNavigation) {
            frame.contentWindow.ERPDocumentNavigation.restore(state.documentState || { document: state.document }).then(function(){
              if(generation===navigationRender && snapshot && snapshot.docScroll)frame.contentWindow.scrollTo(snapshot.docScroll.x,snapshot.docScroll.y);
            });
            restoreNavigation(snapshot, generation); return;
          }
          window.__docHubOpenDoc = state.view === 'document-hub' ? state.document : null;
          pageContainer.innerHTML = '';
          pageContainer.style.opacity = '1';
          var rendering;
          if(state.view==='hr' && ['global-site','team-board'].includes(state.detail) && state.code){
            rendering=window.renderGlobalHr().then(function(){
              if(generation!==navigationRender)return;
              return state.detail==='team-board'?window.openTeamBoard(state.code,false):window.openGlobalSite(state.code,false);
            });
          }else rendering=routes[state.view].render();
          Promise.resolve(rendering).then(function(){
            if (generation === navigationRender) restoreNavigation(snapshot, generation);
          }).catch(function(error){if(generation===navigationRender)renderError(safeHtml(error.message || '화면을 불러오지 못했습니다.'));});
          if (state.view === 'document-hub') {
            var docFrame = pageContainer.querySelector('iframe');
            if (docFrame) docFrame.addEventListener('load',function(){
              if(generation===navigationRender && docFrame.contentWindow.ERPDocumentNavigation && state.documentState)
                docFrame.contentWindow.ERPDocumentNavigation.restore(state.documentState).then(function(){
                  if(generation===navigationRender && snapshot && snapshot.docScroll)docFrame.contentWindow.scrollTo(snapshot.docScroll.x,snapshot.docScroll.y);
                });
            },{once:true});
          }
        }
      });
      window.ERPDocumentNavigate = function (documentState, replace) {
        if (window._currentView !== 'document-hub') return;
        erpNavigation.navigate({ view:'document-hub', site:window.currentSiteId || 'ALL',
          document:documentState.document ? String(documentState.document) : null, documentState:documentState }, { silent:true, replace:!!replace });
      };
      window.ERPDocumentSave = function(){if(window._currentView==='document-hub')erpNavigation.save();};
      window.ERPMeetingNavigate = function(id) {
        erpNavigation.navigate({view:'meetings',site:window.currentSiteId || 'ALL',document:null,detail:id?'meeting':null,code:id?String(id):null});
      };
      window.loadView = function loadView(viewKey) {
        if (!routes[viewKey]) return;
        var site = authenticatedAccount.raw_role === 'super_admin' && ['hr','attendance','personnel'].includes(viewKey) ? 'ALL' : window.currentSiteId || 'ALL';
        erpNavigation.navigate({ view:viewKey, site:site, document:null, detail:null, code:null }, { refresh:window._currentView===viewKey });
      };
      window.erpBack = function(){erpNavigation.back({view:'dashboard',site:window.currentSiteId||'ALL',document:null,detail:null,code:null});};
      // Save before popstate, while the current entry is still active.
      var saveNavigationTimer;
      function scheduleNavigationSave() {
        clearTimeout(saveNavigationTimer);
        saveNavigationTimer=setTimeout(function(){erpNavigation.save();},100);
      }
      document.addEventListener('scroll',scheduleNavigationSave,true);
      ['wheel','touchstart','pointerdown','keydown'].forEach(function(event){
        document.addEventListener(event,function(){if(restoreObserver)restoreObserver.disconnect();clearTimeout(restoreTimer);},{capture:true,passive:true});
      });
      pageContainer.addEventListener('input',scheduleNavigationSave);
      pageContainer.addEventListener('change',scheduleNavigationSave);
      pageContainer.addEventListener('click',scheduleNavigationSave);

      window.goToView = function(viewKey) {
        var target = document.querySelector('.nav-item[data-view="' + viewKey + '"]');
        if (target) {
          navItems.forEach(function(n) { n.classList.remove('active'); });
          target.classList.add('active');
          if (window.openNavGroupFor) window.openNavGroupFor(target);
        }
        window.loadView(viewKey);
      };

      function statusPill(text) {
        var map = {
          '운행가능': 'ok', '완료': 'ok', '보관중': 'ok', '정상': 'ok', '청구완료': 'ok', '처리완료': 'ok', '발권': 'ok',
          '운행불가': 'critical', '긴급': 'critical', '수리필요': 'critical', '손상': 'critical', '미이수': 'critical',
          '점검중': 'warning', '불출중': 'warning', '주의': 'warning', '승인대기': 'warning', '처리중': 'warning', '만료임박': 'warning', '반납예정': 'warning', '정비중': 'warning', '예약완료': 'warning',
          '미처리': 'pending', '미청구': 'pending', '일반': 'pending'
        };
        var cls = map[text] || 'pending';
        return '<span class="status-pill ' + cls + '">' + text + '</span>';
      }

      function fmtUSD(n) {
        return '$' + Number(n).toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 0 });
      }

      function skeleton() {
        return '<div class="skeleton-loader"><div class="sk-line sk-w60"></div><div class="sk-line sk-w80"></div><div class="sk-line sk-w40"></div></div>';
      }

      function renderError(msg) {
        pageContainer.innerHTML = '<div class="empty-state"><i class="ph ph-warning-circle" style="font-size:48px;color:var(--status-danger)"></i><p style="color:var(--status-danger)">' + msg + '</p></div>';
      }

      function safeHtml(value) {
        return String(value == null ? '' : value)
          .replace(/&/g, '&amp;')
          .replace(/</g, '&lt;')
          .replace(/>/g, '&gt;')
          .replace(/"/g, '&quot;')
          .replace(/'/g, '&#39;');
      }

      function toNumber(value) {
        if (typeof value === 'number') return isFinite(value) ? value : 0;
        return Number(String(value || '0').replace(/[^\d.-]/g, '')) || 0;
      }

      function daysUntil(dateText) {
        if (!dateText) return null;
        var d = new Date(String(dateText).replace(/\./g, '-'));
        if (isNaN(d.getTime())) return null;
        return Math.ceil((d.getTime() - Date.now()) / 86400000);
      }

      function currentSiteLabel() {
        var sel = document.getElementById('project-context-switcher');
        if (sel && sel.selectedIndex >= 0) return sel.options[sel.selectedIndex].text;
        return window.currentSiteId || '전체 현장';
      }

      function accountValue(value, fallback) {
        var text = value == null || value === '' ? (fallback || 'Not set') : value;
        return safeHtml(text);
      }

      function accountInfoRows(rows) {
        return '<div class="account-info-grid">' + rows.map(function (row) {
          var badge = row.readonly ? '<span class="readonly-badge">Read-only</span>' : '';
          return '<div class="account-info-row">' +
            '<div class="account-info-label">' + safeHtml(row.label) + badge + '</div>' +
            '<div class="account-info-value">' + accountValue(row.value, row.fallback) + '</div>' +
            '</div>';
        }).join('') + '</div>';
      }

      function accountShell(viewKey, title, subtitle, body) {
        pageContainer.innerHTML =
          '<div class="account-layout" data-account-view="' + safeHtml(viewKey) + '">' +
            '<div class="account-main">' +
              '<div class="account-crumbs"><button class="btn-secondary" type="button" data-account-back="profile"><i class="ph ph-arrow-left"></i> Back to Profile</button><span>Home</span><span>/</span><span class="active">' + safeHtml(title) + '</span></div>' +
              '<section class="account-hero">' +
                '<h1>' + safeHtml(title) + '</h1>' +
                '<p>' + safeHtml(subtitle) + '</p>' +
              '</section>' +
              body +
            '</div>' +
          '</div>';

        pageContainer.querySelectorAll('[data-account-back]').forEach(function (btn) {
          btn.addEventListener('click', function () { window.loadView(btn.getAttribute('data-account-back')); });
        });
      }

      function renderAccountProfile() {
        var body =
          '<section class="account-card">' +
            '<div class="account-card-title"><i class="ph ph-user-circle"></i> Personal Information</div>' +
            accountInfoRows([
              { label: 'Employee Code', value: accountProfile.employeeCode },
              { label: 'First Name', value: accountProfile.firstName },
              { label: 'Last Name', value: accountProfile.lastName },
              { label: 'Preferred Name', value: accountProfile.preferredName, fallback: 'Not set' }
            ]) +
          '</section>' +
          '<section class="account-card">' +
            '<div class="account-card-title"><i class="ph ph-briefcase"></i> Employment Information</div>' +
            accountInfoRows([
              { label: 'Job Title', value: accountProfile.jobTitle, readonly: true },
              { label: 'Department', value: accountProfile.department, readonly: true },
              { label: 'Location', value: accountProfile.location, readonly: true },
              { label: 'Company', value: accountProfile.company, readonly: true },
              { label: 'Manager', value: accountProfile.manager, readonly: true }
            ]) +
          '</section>' +
          '<section class="account-card">' +
            '<div class="account-card-title"><i class="ph ph-address-book"></i> Contact Information</div>' +
            accountInfoRows([
              { label: 'Login Email', value: accountProfile.email, readonly: true },
              { label: 'Personal Email', value: accountProfile.personalEmail },
              { label: 'Mobile Number', value: accountProfile.mobile },
              { label: 'Direct Number', value: accountProfile.direct }
            ]) +
            '<div class="account-actions-row" style="margin-top:16px">' +
              '<button class="btn-primary" type="button" data-account-action="edit"><i class="ph ph-pencil-simple"></i> Update Profile</button>' +
              '<button class="btn-secondary" type="button" data-account-action="settings"><i class="ph ph-sliders-horizontal"></i> UI Settings</button>' +
            '</div>' +
          '</section>';
        accountShell('profile', accountProfile.name, accountProfile.jobTitle + ' • ' + accountProfile.department, body);
        pageContainer.querySelector('[data-account-action="edit"]').addEventListener('click', function () { window.loadView('profile-update'); });
        pageContainer.querySelector('[data-account-action="settings"]').addEventListener('click', function () { window.loadView('ui-settings'); });
      }

      function renderAccountUpdateProfile() {
        var body =
          '<section class="account-card light">' +
            '<div class="account-note"><strong>What you can update:</strong> You can update your preferred name, personal email, mobile number, and direct number.</div>' +
            '<form class="account-form" id="account-profile-form" style="margin-top:24px">' +
              '<div class="account-card-title">Personal Information</div>' +
              '<div class="account-field"><label for="account-preferred-name">Preferred Name</label><input class="account-input" id="account-preferred-name" name="preferredName" value="' + accountValue(accountProfile.preferredName, '') + '" placeholder="Preferred Name"></div>' +
              '<div class="account-card-title" style="margin-top:8px">Contact Information</div>' +
              '<div class="account-field"><label for="account-personal-email">Personal Email</label><input class="account-input" id="account-personal-email" name="personalEmail" value="' + accountValue(accountProfile.personalEmail, '') + '" placeholder="your.email@example.com"></div>' +
              '<div class="account-field"><label for="account-mobile">Mobile Number</label><input class="account-input" id="account-mobile" name="mobile" value="' + accountValue(accountProfile.mobile, '') + '" placeholder="+1 (555) 000-0000"></div>' +
              '<div class="account-field"><label for="account-direct">Direct Number</label><input class="account-input" id="account-direct" name="direct" value="' + accountValue(accountProfile.direct, '') + '" placeholder="+1 (555) 000-0000"></div>' +
              '<div class="account-actions-row"><button class="btn-primary" type="submit"><i class="ph ph-floppy-disk"></i> Save Changes</button><button class="btn-secondary" type="button" data-account-cancel>Cancel</button></div>' +
            '</form>' +
          '</section>';
        accountShell('profile-update', 'Update Profile', 'Update your personal contact information', body);
        var form = document.getElementById('account-profile-form');
        form.addEventListener('submit', function (event) {
          event.preventDefault();
          var data = new FormData(form);
          accountProfile = Object.assign({}, accountProfile, {
            preferredName: String(data.get('preferredName') || '').trim(),
            personalEmail: String(data.get('personalEmail') || '').trim(),
            mobile: String(data.get('mobile') || '').trim(),
            direct: String(data.get('direct') || '').trim()
          });
          localStorage.setItem(accountStorageKey, JSON.stringify(accountProfile));
          window.showToast ? window.showToast('Profile updated.', false) : alert('Profile updated.');
          window.loadView('profile');
        });
        pageContainer.querySelector('[data-account-cancel]').addEventListener('click', function () { window.loadView('profile'); });
      }

      function renderAccountUiSettings() {
        var lang = localStorage.getItem('smartCompanyLanguage') || 'ko';
        var themePreference = loadThemePreference();
        var body =
          '<section class="account-card">' +
            '<div class="account-card-title"><i class="ph ph-monitor"></i> Display Settings</div>' +
            '<div class="settings-row"><div><div class="settings-title">Interface Style <span class="readonly-badge">Beta</span></div><div class="settings-desc">Choose between Classic and the new left sidebar interface.</div></div><select class="account-select"><option>New Interface (Left Sidebar)</option><option>Classic (Top Navbar)</option></select></div>' +
            '<div class="settings-row"><div><div class="settings-title">Theme</div><div class="settings-desc">Choose light, dark, or automatic based on system settings.</div></div><select class="account-select" id="account-theme-select"><option value="auto">Auto (System)</option><option value="dark">Dark</option><option value="light">Light</option></select></div>' +
            '<div class="settings-row"><div><div class="settings-title">Language</div><div class="settings-desc">Select the language displayed in the interface.</div></div><select class="account-select" id="account-language-select" data-no-i18n><option value="ko">한국어</option><option value="en">English</option><option value="es">Español</option></select></div>' +
            '<div class="settings-row"><div><div class="settings-title">Timezone</div><div class="settings-desc">Select the timezone used for displaying dates and times.</div></div><select class="account-select"><option value="America/Phoenix">(UTC-07:00) Arizona Time</option><option value="America/Los_Angeles">(UTC-08:00) Pacific Time</option><option value="America/New_York">(UTC-05:00) Eastern Time</option></select></div>' +
          '</section>' +
          '<section class="account-card">' +
            '<div class="account-card-title"><i class="ph ph-folder"></i> Document/Folder Settings</div>' +
            '<div class="settings-row"><div><div class="settings-title">Default View Mode</div><div class="settings-desc">Select the default view for document and folder lists.</div></div><select class="account-select"><option>Grid</option><option>List</option></select></div>' +
            '<div class="settings-row"><div><div class="settings-title">Default Sort By</div><div class="settings-desc">Select the default sorting criteria for document lists.</div></div><select class="account-select"><option>Upload Date</option><option>Name</option><option>Project</option></select></div>' +
            '<div class="settings-row"><div><div class="settings-title">Default Sort Order</div><div class="settings-desc">Choose ascending or descending order.</div></div><select class="account-select"><option>Descending</option><option>Ascending</option></select></div>' +
          '</section>';
        accountShell('ui-settings', 'UI Settings', 'Configure your user interface defaults', body);
        var langSelect = document.getElementById('account-language-select');
        if (langSelect) {
          langSelect.value = lang;
          langSelect.addEventListener('change', function () {
            localStorage.setItem('smartCompanyLanguage', langSelect.value);
            if (window.smartCompanySetLanguage) window.smartCompanySetLanguage(langSelect.value);
          });
        }
        var themeSelect = document.getElementById('account-theme-select');
        if (themeSelect) {
          themeSelect.value = themePreference;
          themeSelect.addEventListener('change', function () {
            setThemePreference(themeSelect.value);
          });
        }
      }

      function renderAccountPassword() {
        var body =
          '<section class="account-card light">' +
            '<div class="account-warning"><strong>Security Notice:</strong> Choose a strong password that you do not use elsewhere. We recommend using a combination of letters, numbers, and special characters.</div>' +
            '<div class="account-note" style="margin-top:18px"><strong>Password Requirements:</strong><ul style="margin:8px 0 0 18px"><li>At least 8 characters</li><li>At least one uppercase letter</li><li>At least one lowercase letter</li><li>At least one number</li></ul></div>' +
            '<form class="account-form" id="account-password-form" style="margin-top:24px">' +
              '<div class="account-card-title">Password Information</div>' +
              '<div class="account-field"><label for="account-current-password">Current Password</label><input class="account-input" id="account-current-password" type="password" placeholder="Enter your current password"></div>' +
              '<div class="account-field"><label for="account-new-password">New Password</label><input class="account-input" id="account-new-password" type="password" placeholder="Enter your new password"></div>' +
              '<div class="account-field"><label for="account-confirm-password">Confirm New Password</label><input class="account-input" id="account-confirm-password" type="password" placeholder="Re-enter your new password"></div>' +
              '<div class="account-actions-row"><button class="btn-primary" type="submit"><i class="ph ph-lock-key"></i> Change Password</button><button class="btn-secondary" type="button" data-account-cancel>Cancel</button></div>' +
            '</form>' +
          '</section>';
        accountShell('password', 'Change Password', 'Secure your account with a strong password', body);
        var form = document.getElementById('account-password-form');
        form.addEventListener('submit', function (event) {
          event.preventDefault();
          var current = document.getElementById('account-current-password').value;
          var next = document.getElementById('account-new-password').value;
          var confirm = document.getElementById('account-confirm-password').value;
          if (!current || !next || !confirm) {
            window.showToast('Please fill in all password fields.', true);
            return;
          }
          if (next !== confirm) {
            window.showToast('New password and confirmation do not match.', true);
            return;
          }
          if (next.length < 8 || !/[A-Z]/.test(next) || !/[a-z]/.test(next) || !/[0-9]/.test(next)) {
            window.showToast('Password does not meet the requirements.', true);
            return;
          }
          form.reset();
          window.showToast('Password change request is ready for backend connection.', false);
        });
        pageContainer.querySelector('[data-account-cancel]').addEventListener('click', function () { window.loadView('profile'); });
      }

      function levelClass(level) {
        level = String(level || '').toLowerCase();
        if (level === 'critical' || level === '긴급') return 'critical';
        if (level === 'warning' || level === '주의') return 'warning';
        return 'ok';
      }

      function metricCard(label, value, hint, icon, level) {
        return '<div class="command-metric">' +
          '<div class="label">' + safeHtml(label) + '<i class="ph ' + icon + '"></i></div>' +
          '<div class="value ' + (level === 'critical' ? 'text-danger' : level === 'warning' ? 'text-warning' : '') + '">' + value + '</div>' +
          '<div class="hint">' + safeHtml(hint) + '</div>' +
          '</div>';
      }

      function commandChip(label, level) {
        return '<span class="command-chip ' + levelClass(level) + '">' + safeHtml(label) + '</span>';
      }

      // ── AI 현장 지휘실 v2: access-scoped live ERP snapshot + three UI modes ──
      window._commandCenterMode = window._commandCenterMode || localStorage.getItem('smartCommandCenterMode') || 'pulse';
      window._commandCenterSnapshot = window._commandCenterSnapshot || null;

      function commandDateTime(value) {
        if (!value) return '기록 없음';
        var date = new Date(value);
        if (isNaN(date.getTime())) return safeHtml(value);
        return date.toLocaleString('ko-KR', { month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' });
      }

      function commandEmpty(icon, title, detail) {
        return '<div class="command-empty"><div><i class="ph ' + icon + '"></i><strong style="display:block;color:var(--text-primary);margin-bottom:5px">' +
          safeHtml(title) + '</strong><span>' + safeHtml(detail) + '</span></div></div>';
      }

      function commandModeButton(mode, icon, title, detail) {
        var active = window._commandCenterMode === mode ? ' active' : '';
        return '<button type="button" class="command-view-button' + active + '" onclick="window.switchCommandCenterMode(\'' + mode + '\')">' +
          '<i class="ph ' + icon + '"></i><span><strong>' + safeHtml(title) + '</strong><span>' + safeHtml(detail) + '</span></span></button>';
      }

      function commandDecisionCard(decision) {
        var priority = levelClass(decision.priority);
        var url = decision.url || '';
        return '<div class="decision-card">' +
          '<div class="decision-icon"><i class="ph ' + (priority === 'critical' ? 'ph-warning-octagon' : priority === 'warning' ? 'ph-warning-circle' : 'ph-check-circle') + '"></i></div>' +
          '<div><div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:3px">' +
          commandChip(decision.type || '결정', priority) +
          '<div class="decision-title">' + safeHtml(decision.title || '-') + '</div></div>' +
          '<div class="decision-detail">' + safeHtml(decision.detail || '') + '</div>' +
          '<div class="decision-why">' + safeHtml(decision.why || '') + '</div>' +
          '<span class="command-owner"><i class="ph ph-user-circle" style="margin-right:4px"></i>' + safeHtml(decision.owner || '담당자 미지정') +
          ' · ' + safeHtml(decision.source || '') + '</span></div>' +
          '<button type="button" class="btn-secondary" data-view="' + safeHtml(decision.view || 'alerts') + '" data-url="' + safeHtml(url) +
          '" onclick="window.openCommandAction(this.dataset.view,this.dataset.url)"><i class="ph ph-arrow-right"></i>' +
          safeHtml(decision.nextAction || '열기') + '</button></div>';
      }

      function commandProjectRow(project) {
        var endMeta = project.endDate ? project.endDate + (project.daysLeft == null ? '' : ' · D' + (project.daysLeft >= 0 ? '-' : '+') + Math.abs(project.daysLeft)) : '종료일 미등록';
        return '<tr><td><span class="cell-mono">' + safeHtml(project.code || '-') + '</span><div style="font-size:10px;color:var(--text-tertiary);margin-top:3px">' +
          safeHtml(project.site || '-') + '</div></td>' +
          '<td class="cell-primary">' + safeHtml(project.name || '-') + '<div style="font-size:10px;color:var(--text-tertiary);margin-top:3px">PM ' +
          safeHtml(project.manager || '미지정') + ' · WBS ' + toNumber(project.wbsCount) + '개</div></td>' +
          '<td>' + commandChip(project.signal || '정상', project.risk) + '<div style="font-size:10px;color:var(--text-tertiary);margin-top:4px">' + safeHtml(endMeta) + '</div></td>' +
          '<td><div class="progress-wrapper"><div class="progress-bar"><div class="progress-fill" style="width:' + Math.min(100, toNumber(project.progress)) +
          '%;background:' + safeHtml(project.color || '#2563eb') + '"></div></div><div class="progress-text">' + toNumber(project.progress) + '%</div></div></td>' +
          '<td>' + safeHtml(project.nextAction || '-') + '</td></tr>';
      }

      function commandBriefPanel(snapshot) {
        var brief = snapshot.brief || [];
        return '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-brain"></i> 실데이터 운영 브리핑</div>' +
          '<span class="command-chip ok">DB LIVE</span></div><div class="panel-body padded"><div class="brief-list">' +
          brief.map(function(line) {
            return '<div class="brief-row"><i class="ph ph-check-circle"></i><div>' + safeHtml(line) + '</div></div>';
          }).join('') + '</div></div></div>';
      }

      function renderCommandPulse(snapshot) {
        var decisions = snapshot.decisions || [];
        var projects = snapshot.projects || [];
        var workforce = snapshot.workforce || {};
        var billing = snapshot.billing || [];

        return '<div class="command-grid"><div>' +
          '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-lightning"></i> 오늘의 의사결정 큐</div>' +
          '<span class="command-chip ' + (decisions.length ? 'warning' : 'ok') + '">' + decisions.length + '건 · 실제 상태</span></div>' +
          '<div class="panel-body">' + (decisions.length ? decisions.map(commandDecisionCard).join('') :
            commandEmpty('ph-check-circle', '즉시 결정할 운영 항목이 없습니다.', '현재 접근 범위의 미해결 알림·안전·비용·장비·일정 데이터를 확인했습니다.')) +
          '</div></div>' +
          '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-radar"></i> PROJECT Risk Radar</div>' +
          '<button class="btn-secondary" onclick="window.goToView(\'wbs\')"><i class="ph ph-tree-structure"></i> WBS 열기</button></div>' +
          '<div class="panel-body">' + (projects.length ?
            '<table class="data-table"><thead><tr><th>PROJECT</th><th>현장 / 담당</th><th>실제 신호</th><th>진척</th><th>다음 조치</th></tr></thead><tbody>' +
            projects.map(commandProjectRow).join('') + '</tbody></table>' :
            commandEmpty('ph-kanban', '진행 중인 PROJECT가 없습니다.', '현장 / PROJECT 관리에서 수주·착공·진행 프로젝트를 등록하세요.')) +
          '</div></div></div>' +
          '<div class="command-stack">' +
          '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-users-three"></i> 오늘 인원</div><span class="command-chip ok">attendance + close</span></div>' +
          '<div class="panel-body padded"><div class="command-risk-grid" style="grid-template-columns:repeat(2,minmax(0,1fr));margin-bottom:0">' +
          '<div class="command-risk-card"><div class="risk-label">등록 출근<i class="ph ph-identification-card"></i></div><div class="risk-value">' + toNumber(workforce.checkedIn) +
          '명</div><div class="risk-detail">활성 직원 ' + toNumber(workforce.activeEmployees) + '명 · 출근율 ' + toNumber(workforce.attendanceRate) + '%</div></div>' +
          '<div class="command-risk-card ' + (toNumber(workforce.teamsOpen) ? 'warning' : '') + '"><div class="risk-label">최종 현장 인원<i class="ph ph-hard-hat"></i></div><div class="risk-value">' +
          toNumber(workforce.finalHeadcount) + '명</div><div class="risk-detail">외부 ' + toNumber(workforce.externalHeadcount) + '명 · 미마감 팀 ' + toNumber(workforce.teamsOpen) + '개</div></div>' +
          '</div></div></div>' +
          '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-receipt"></i> 비용 승인·정산</div><button class="btn-secondary" onclick="window.goToView(\'finance\')">재무</button></div>' +
          '<div class="panel-body">' + (billing.length ? '<table class="data-table"><tbody>' + billing.map(function(row) {
            return '<tr><td class="cell-primary">' + safeHtml(row.label) + '<div style="font-size:9px;color:var(--text-tertiary)">' + safeHtml(row.source) + '</div></td>' +
              '<td class="cell-mono" style="text-align:right">' + fmtUSD(row.amount || 0) + '</td><td>' + commandChip(row.status, row.count > 0 ? 'warning' : 'ok') + '</td></tr>';
          }).join('') + '</tbody></table>' : commandEmpty('ph-receipt', '비용 데이터가 없습니다.', '영수증 또는 사전승인을 등록하면 이곳에 집계됩니다.')) + '</div></div>' +
          commandBriefPanel(snapshot) + '</div></div>';
      }

      function renderCommandField(snapshot) {
        var workforce = snapshot.workforce || {};
        var teams = workforce.teams || [];
        var work = snapshot.todayWork || [];
        var equipment = snapshot.equipment || {};
        var assetRisks = equipment.riskItems || [];
        var closeRate = teams.length ? Math.round(toNumber(workforce.teamsClosed) / teams.length * 100) : 0;

        var hero = '<div class="field-command-hero"><div class="field-hero-lead"><div class="eyebrow">TODAY · FIELD HEADCOUNT</div>' +
          '<div><div class="field-hero-value">' + toNumber(workforce.finalHeadcount) + '<span style="font-size:15px;margin-left:4px">명</span></div>' +
          '<p>등록 출근 + 팀장이 마감한 외부 인원 기준</p></div></div>' +
          '<div class="field-hero-stat"><div class="eyebrow">등록 출근</div><strong>' + toNumber(workforce.checkedIn) + '명</strong><span>활성 직원 ' +
          toNumber(workforce.activeEmployees) + '명 중 ' + toNumber(workforce.attendanceRate) + '%</span></div>' +
          '<div class="field-hero-stat"><div class="eyebrow">외부 인원</div><strong>' + toNumber(workforce.externalHeadcount) + '명</strong><span>급여 직원과 분리된 일일 마감 인원</span></div>' +
          '<div class="field-hero-stat"><div class="eyebrow">팀 마감률</div><strong>' + closeRate + '%</strong><span>마감 ' + toNumber(workforce.teamsClosed) +
          ' · 미마감 ' + toNumber(workforce.teamsOpen) + '</span></div></div>';

        var teamPanel = '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-hard-hat"></i> 팀별 오늘 운영판</div>' +
          '<span class="command-chip ' + (toNumber(workforce.teamsOpen) ? 'warning' : 'ok') + '">미마감 ' + toNumber(workforce.teamsOpen) + '</span></div><div class="panel-body">' +
          (teams.length ? '<table class="data-table"><thead><tr><th>팀 / 회사</th><th>공종 / 반장</th><th>계획</th><th>등록</th><th>외부</th><th>최종</th><th>마감</th></tr></thead><tbody>' +
            teams.map(function(team) {
              return '<tr><td class="cell-primary">' + safeHtml(team.name || team.code) + '<div style="font-size:10px;color:var(--text-tertiary)">' + safeHtml(team.company) + '</div></td>' +
                '<td>' + safeHtml(team.trade) + '<div style="font-size:10px;color:var(--text-tertiary)">' + safeHtml(team.foreman) + '</div></td>' +
                '<td class="cell-mono">' + toNumber(team.planned) + '</td><td class="cell-mono">' + toNumber(team.registeredPresent) + '</td>' +
                '<td class="cell-mono">' + toNumber(team.external) + '</td><td class="cell-mono cell-primary">' + toNumber(team.actual) + '</td>' +
                '<td>' + commandChip(team.closed ? '마감' : '미마감', team.closed ? 'ok' : 'warning') + '</td></tr>';
            }).join('') + '</tbody></table>' :
            commandEmpty('ph-users-three', '활성 팀이 없습니다.', '현장 관리에서 계약사와 팀 조직을 등록하세요.')) + '</div></div>';

        var workPanel = '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-list-checks"></i> 오늘 WBS 작업 · TBM Gate</div>' +
          '<button class="btn-secondary" onclick="window.goToView(\'wbs\')">WBS</button></div><div class="panel-body">' +
          (work.length ? '<table class="data-table"><thead><tr><th>WBS / 작업</th><th>담당 / 공종</th><th>인원</th><th>진척</th><th>안전 게이트</th></tr></thead><tbody>' +
            work.map(function(item) {
              return '<tr><td class="cell-primary">' + safeHtml(item.name) + '<div class="cell-mono" style="font-size:9px!important;color:var(--text-tertiary)">' +
                safeHtml(item.id) + '</div></td><td>' + safeHtml(item.company) + '<div style="font-size:10px;color:var(--text-tertiary)">' + safeHtml(item.trade) + '</div></td>' +
                '<td class="cell-mono">' + toNumber(item.actualCrew) + ' / ' + toNumber(item.plannedCrew) + '</td>' +
                '<td><div class="progress-wrapper"><div class="progress-bar"><div class="progress-fill" style="width:' + Math.min(100, toNumber(item.progress)) +
                '%;background:' + (item.tbmGated ? '#ef4444' : '#10b981') + '"></div></div><div class="progress-text">' + toNumber(item.progress) + '%</div></div></td>' +
                '<td>' + commandChip(item.safetyStatus, item.tbmGated ? 'critical' : 'ok') + '</td></tr>';
            }).join('') + '</tbody></table>' :
            commandEmpty('ph-calendar-check', '오늘 일정에 걸린 WBS 작업이 없습니다.', '진행중 또는 오늘 계획 구간의 작업만 표시합니다.')) + '</div></div>';

        var assetPanel = '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-forklift"></i> 장비 반납·검사</div>' +
          '<button class="btn-secondary" onclick="window.goToView(\'inventory\')">장비</button></div><div class="panel-body">' +
          (assetRisks.length ? '<div class="command-feed-list">' + assetRisks.map(function(asset) {
            return '<div class="command-feed-row"><span class="command-feed-dot ' + (asset.status === '반납지연' ? 'critical' : 'warning') + '"></span><div><strong>' +
              safeHtml(asset.name) + '</strong><span>' + safeHtml(asset.id) + ' · ' + safeHtml(asset.site || 'Global') + '</span></div>' +
              commandChip(asset.status + ' ' + (asset.dueDate || ''), asset.status === '반납지연' ? 'critical' : 'warning') + '</div>';
          }).join('') + '</div>' :
            commandEmpty('ph-check-circle', '반납·검사 임박 장비가 없습니다.', '장비의 실제 rent_end와 inspection_due_on을 확인했습니다.')) + '</div></div>';

        return hero + '<div class="command-two-column"><div>' + teamPanel + workPanel + '</div><div>' + assetPanel + '</div></div>';
      }

      function commandRiskCard(label, value, detail, icon, level) {
        return '<div class="command-risk-card ' + (level || '') + '"><div class="risk-label">' + safeHtml(label) + '<i class="ph ' + icon + '"></i></div>' +
          '<div class="risk-value">' + value + '</div><div class="risk-detail">' + safeHtml(detail) + '</div></div>';
      }

      function renderCommandRisk(snapshot) {
        var health = snapshot.health || {};
        var finance = snapshot.finance || {};
        var docs = snapshot.documents || {};
        var equipment = snapshot.equipment || {};
        var alerts = (snapshot.alerts || {}).items || [];
        var actions = docs.actions || [];
        var sources = snapshot.sources || [];
        var assetRisk = toNumber(equipment.rentalOverdue) + toNumber(equipment.rentalDueSoon) + toNumber(equipment.inspectionDue);

        var cards = '<div class="command-risk-grid">' +
          commandRiskCard('안전·TBM 블로커', toNumber(health.safetyBlockers) + '건', '안전 이슈와 오늘 작업 게이트', 'ph-shield-warning', toNumber(health.safetyBlockers) ? 'critical' : '') +
          commandRiskCard('일정 위험 PROJECT', toNumber(health.scheduleRisk) + '개', 'WBS 지연·Critical Path·마감 임박', 'ph-calendar-warning', toNumber(health.scheduleRisk) ? 'warning' : '') +
          commandRiskCard('승인 대기 비용', fmtUSD(finance.pendingAmount || 0), toNumber(finance.pendingCount) + '건 · 영수증 + 사전승인', 'ph-currency-dollar', toNumber(finance.pendingCount) ? 'warning' : '') +
          commandRiskCard('문서 후속조치', toNumber(docs.openActions) + '건', '기한초과 ' + toNumber(docs.overdueActions) + ' · 7일 내 ' + toNumber(docs.dueSoonActions), 'ph-files', toNumber(docs.overdueActions) ? 'critical' : '') +
          commandRiskCard('장비 반납·검사', assetRisk + '건', '지연 ' + toNumber(equipment.rentalOverdue) + ' · 검사 ' + toNumber(equipment.inspectionDue), 'ph-forklift', assetRisk ? 'warning' : '') +
          commandRiskCard('통합 미해결 알림', toNumber((snapshot.alerts || {}).open) + '건', 'Critical ' + toNumber((snapshot.alerts || {}).critical) + '건', 'ph-bell-ringing', toNumber((snapshot.alerts || {}).critical) ? 'critical' : '') +
          '</div>';

        var documentPanel = '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-clock-countdown"></i> 문서 기한·후속조치</div>' +
          '<button class="btn-secondary" onclick="window.goToView(\'document-hub\')">AI 문서함</button></div><div class="panel-body">' +
          (actions.length ? '<table class="data-table"><thead><tr><th>조치</th><th>모듈</th><th>기한</th><th>우선순위</th></tr></thead><tbody>' +
            actions.map(function(action) {
              return '<tr><td class="cell-primary">' + safeHtml(action.title) + '<div style="font-size:10px;color:var(--text-tertiary)">' +
                safeHtml(action.recommendedAction || '후속조치 미등록') + '</div></td><td>' + safeHtml(action.module || '-') + '</td>' +
                '<td class="cell-mono">' + safeHtml(action.dueAt ? commandDateTime(action.dueAt) : '기한 없음') + '</td><td>' +
                commandChip(action.severity, action.severity) + '</td></tr>';
            }).join('') + '</tbody></table>' :
            commandEmpty('ph-file-check', '미완료 문서 액션이 없습니다.', 'AI 통합 문서함의 실제 후속조치 상태를 확인했습니다.')) + '</div></div>';

        var alertPanel = '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-bell-ringing"></i> 통합 알림 피드</div>' +
          '<button class="btn-secondary" onclick="window.goToView(\'alerts\')">전체 알림</button></div><div class="panel-body">' +
          (alerts.length ? '<div class="command-feed-list">' + alerts.map(function(alert) {
            return '<div class="command-feed-row"><span class="command-feed-dot ' + levelClass(alert.severity) + '"></span><div><strong>' +
              safeHtml(alert.title) + '</strong><span>' + safeHtml(alert.module || '-') + ' · ' + commandDateTime(alert.occurredAt) + '</span></div>' +
              commandChip(alert.severity, alert.severity) + '</div>';
          }).join('') + '</div>' :
            commandEmpty('ph-bell-slash', '미해결 통합 알림이 없습니다.', '현재 사용자와 현장 범위의 unified_alerts를 확인했습니다.')) + '</div></div>';

        var sourcePanel = '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-database"></i> 데이터 출처·최신성</div>' +
          '<span class="command-chip ok">샘플 0건</span></div><div class="panel-body"><table class="data-table command-source-table"><thead><tr><th>영역</th><th>실제 테이블</th><th>레코드</th><th>최종 변경</th></tr></thead><tbody>' +
          sources.map(function(source) {
            return '<tr><td>' + safeHtml(source.label) + '</td><td><code>' + safeHtml(source.tables) + '</code></td><td class="cell-mono">' +
              toNumber(source.records) + '</td><td class="cell-mono">' + (source.latestAt ? commandDateTime(source.latestAt) : '데이터 없음') + '</td></tr>';
          }).join('') + '</tbody></table></div></div>';

        return cards + '<div class="command-two-column"><div>' + documentPanel + sourcePanel + '</div><div>' + alertPanel +
          commandBriefPanel(snapshot) + '</div></div>';
      }

      function renderCommandCenterSnapshot(snapshot) {
        var health = snapshot.health || {};
        var quality = snapshot.dataQuality || {};
        var modeBody = window._commandCenterMode === 'field'
          ? renderCommandField(snapshot)
          : window._commandCenterMode === 'risk'
            ? renderCommandRisk(snapshot)
            : renderCommandPulse(snapshot);

        pageContainer.innerHTML =
          '<div class="command-console-header"><div><div class="command-console-title-row"><h1 class="page-title">AI 현장 지휘실</h1>' +
          '<span class="live-source-badge">LIVE ERP DATA</span></div><p class="page-subtitle">' +
          safeHtml((snapshot.scope || {}).label || currentSiteLabel()) + ' · 현재 개발된 ERP 운영 데이터를 한 번만 집계한 스냅샷</p></div>' +
          '<div class="action-row"><button class="btn-secondary" onclick="window.refreshCommandCenter()"><i class="ph ph-arrows-clockwise"></i> 새로고침</button></div></div>' +
          '<div class="command-view-switcher">' +
          commandModeButton('pulse', 'ph-gauge', 'UI 1 · 경영 브리핑', '결정·공정·비용 중심') +
          commandModeButton('field', 'ph-hard-hat', 'UI 2 · 현장 운영판', '인원·팀·오늘 작업 중심') +
          commandModeButton('risk', 'ph-shield-warning', 'UI 3 · 리스크 관제', '안전·문서·현금·장비 중심') +
          '</div>' +
          '<div class="command-source-strip"><i class="ph ph-database"></i><span><strong>샘플 데이터 없음.</strong> ' +
          safeHtml(quality.message || '연결된 운영 테이블에서 집계했습니다.') + '</span><span class="source-time">기준 ' +
          safeHtml(snapshot.generatedLabel || commandDateTime(snapshot.generatedAt)) + '</span></div>' +
          '<div class="command-radar">' +
          metricCard('결정 대기', String(toNumber(health.decisionQueue)), 'unified_alerts + 운영 게이트', 'ph-list-checks', toNumber(health.decisionQueue) ? 'warning' : '') +
          metricCard('승인 대기 비용', fmtUSD(health.pendingCost || 0), '영수증 비용 + 사전승인', 'ph-currency-dollar', toNumber(health.pendingCost) ? 'warning' : '') +
          metricCard('안전 블로커', String(toNumber(health.safetyBlockers)), '안전 미조치 + TBM Gate', 'ph-shield-warning', toNumber(health.safetyBlockers) ? 'critical' : '') +
          metricCard('일정 위험 PROJECT', String(toNumber(health.scheduleRisk)), '지연 + Critical Path', 'ph-calendar-warning', toNumber(health.scheduleRisk) ? 'warning' : '') +
          '</div>' + modeBody;
      }

      async function renderCommandCenter() {
        pageContainer.innerHTML = skeleton();
        try {
          var snapshot = await window.API.getCommandCenter(window.currentSiteId || 'ALL');
          if (!snapshot || !snapshot.success || !snapshot.isLive) {
            throw new Error(snapshot && snapshot.error ? snapshot.error : '실제 ERP 스냅샷을 불러오지 못했습니다.');
          }
          window._commandCenterSnapshot = snapshot;
          renderCommandCenterSnapshot(snapshot);
        } catch (error) {
          window._commandCenterSnapshot = null;
          renderError('AI 현장 지휘실 실데이터 로딩 실패: ' + error.message);
          console.error(error);
        }
      }

      window.switchCommandCenterMode = function(mode) {
        if (['pulse', 'field', 'risk'].indexOf(mode) === -1) return;
        window._commandCenterMode = mode;
        localStorage.setItem('smartCommandCenterMode', mode);
        if (window._commandCenterSnapshot) renderCommandCenterSnapshot(window._commandCenterSnapshot);
      };

      window.refreshCommandCenter = function() {
        if (window.apiCache) {
          Object.keys(window.apiCache).forEach(function(key) {
            if (key.indexOf('api_getConstructionCommandCenter') === 0) delete window.apiCache[key];
          });
        }
        renderCommandCenter();
      };

      window.openCommandAction = function(view, url) {
        if (url && url.charAt(0) === '/') {
          window.location.assign(url);
          return;
        }
        window.goToView(view || 'alerts');
      };

      // ── DASHBOARD ──────────────────────────────────────────
      // ── 글로벌 인사·출퇴근 현황 (국가 → 현장 → 원청사 → 팀) ──────────
      window._globalHrCountry = window._globalHrCountry || 'ALL';

      function ghrRateColor(r) { return r >= 90 ? '#10b981' : r >= 75 ? '#f59e0b' : '#ef4444'; }

      window.changeGlobalHrCountry = function (c) { window._globalHrCountry = c; window.renderGlobalHrInto(window._ghrTarget || pageContainer, window._ghrEmbedded); };

      window._globalHrView = window._globalHrView || 'overview';
      window.switchGlobalHrView = function (v) { window._globalHrView = v; window.renderGlobalHrInto(window._ghrTarget || pageContainer, window._ghrEmbedded); };

      // 실시간 출퇴근 피드 (recent 는 글로벌 집계에 이미 포함됨 → 추가 호출 없이 렌더)
      function ghrFeedHtml(res) {
        var ev = res.recent || [];
        if (!ev.length) {
          return '<div class="panel"><div class="panel-body padded"><div style="text-align:center;padding:48px;color:var(--text-tertiary)">오늘 출퇴근 기록이 아직 없습니다.</div></div></div>';
        }
        var srcLabel = function (s) { return s === 'team_qr' ? 'QR 스캔' : s === 'nfc_reader' ? 'NFC 리더' : s === 'mobile_gps' ? 'GPS' : s === 'web_portal' ? '웹 포털' : s === 'offline_gps_sync' ? '오프라인 동기화' : (s || '-'); };
        var rows = ev.map(function (e) {
          var rejected = e.status && e.status !== 'approved';
          var isIn = e.event_type === 'clock_in';
          var color = rejected ? '#ef4444' : isIn ? '#10b981' : '#f59e0b';
          var label = rejected ? '이상' : isIn ? '출근' : '퇴근';
          var icon = rejected ? '!' : isIn ? '↓' : '↑';
          return '<div style="display:grid;grid-template-columns:58px 26px 1fr auto;gap:12px;align-items:center;padding:11px 18px;border-top:1px solid var(--border-subtle)">' +
            '<span class="cell-mono" style="font-weight:700;font-size:13px">' + (e.time || '') + '</span>' +
            '<span style="width:26px;height:26px;border-radius:50%;display:flex;align-items:center;justify-content:center;background:' + color + '22;color:' + color + ';font-weight:700">' + icon + '</span>' +
            '<div><span style="font-weight:700">' + e.name + '</span> <span style="font-size:11px;color:var(--text-secondary)">· ' + e.team + ' · ' + e.company + '</span>' +
            '<div style="font-size:11px;color:var(--text-tertiary)">' + e.flag + ' ' + e.site + ' · ' + srcLabel(e.source) + '</div></div>' +
            '<span style="font-size:10px;font-weight:700;padding:2px 9px;border-radius:20px;background:' + color + '22;color:' + color + '">' + label + '</span></div>';
        }).join('');
        return '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-pulse"></i> 실시간 출퇴근 피드 (오늘 · 최신순)</div></div><div class="panel-body" style="padding:0">' + rows + '</div></div>';
      }

      window.renderGlobalHr = function () { return window.renderGlobalHrInto(pageContainer, false); };
      window.backToGlobalHr = function () { window._pendingHrTab = 'global'; window.goToView('hr'); };

      window.renderGlobalHrInto = async function (target, embedded) {
        target = target || pageContainer;
        window._ghrTarget = target;
        window._ghrEmbedded = embedded;
        target.innerHTML = skeleton();
        try {
          var res = await window.API.getGlobalHrOverview(window._globalHrCountry);
          if (!res || !res.success) { target.innerHTML = '<div style="color:var(--status-danger);text-align:center;padding:32px">글로벌 현황 로딩 실패: ' + (res && res.error ? res.error : '') + '</div>'; return; }
          window._globalHrData = res;
          var t = res.totals || {};
          var cur = window._globalHrCountry;

          var tabDefs = [['ALL', '전체'], ['US', '🇺🇸 USA'], ['KR', '🇰🇷 KOREA'], ['CA', '🇨🇦 CANADA']];
          var tabs = tabDefs.map(function (d) {
            var on = cur === d[0];
            return '<button onclick="window.changeGlobalHrCountry(\'' + d[0] + '\')" style="padding:7px 14px;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;border:1px solid var(--border-default);' +
              (on ? 'background:linear-gradient(135deg,#2563eb,#1d4ed8);color:#fff;border-color:transparent' : 'background:var(--bg-surface);color:var(--text-secondary)') + '">' + d[1] + '</button>';
          }).join('');

          var rate = t.rate || 0;
          var kpis = '<div class="kpi-row" style="grid-template-columns:repeat(5,1fr)">' +
            '<div class="kpi-card"><div class="kpi-label">총 인원</div><div class="kpi-value">' + (t.employees || 0) + '</div><div class="kpi-meta"><span style="color:var(--text-secondary)">활성 직원</span></div></div>' +
            '<div class="kpi-card" style="border-left:3px solid ' + ghrRateColor(rate) + '"><div class="kpi-label">현재 출근</div><div class="kpi-value" style="color:' + ghrRateColor(rate) + '">' + (t.present || 0) + '</div>' +
            '<div style="height:5px;background:var(--bg-base);border-radius:3px;margin-top:5px;overflow:hidden"><div style="height:100%;width:' + rate + '%;background:' + ghrRateColor(rate) + '"></div></div><div class="kpi-meta">출근율 ' + rate + '%</div></div>' +
            '<div class="kpi-card"><div class="kpi-label">결근/미출근</div><div class="kpi-value" style="color:var(--status-warning)">' + (t.absent || 0) + '</div><div class="kpi-meta"><span style="color:var(--text-secondary)">미출근</span></div></div>' +
            '<div class="kpi-card"><div class="kpi-label">활성 현장</div><div class="kpi-value">' + (t.sites || 0) + '</div><div class="kpi-meta"><span style="color:var(--text-secondary)">' + (t.countries || 0) + '개국 · 원청사 ' + (t.companies || 0) + '</span></div></div>' +
            '<div class="kpi-card"><div class="kpi-label">국가</div><div class="kpi-value">' + (t.countries || 0) + '</div><div class="kpi-meta"><span style="color:var(--text-secondary)">글로벌</span></div></div>' +
            '</div>';

          var countriesHtml = '';
          if (!res.countries || res.countries.length === 0) {
            countriesHtml = '<div class="panel"><div class="panel-body padded"><div style="text-align:center;padding:48px;color:var(--text-tertiary)">표시할 현장/인원이 없습니다. (활성 현장·직원 등록 후 표시)</div></div></div>';
          } else {
            countriesHtml = res.countries.map(function (c) {
              var sites = c.sites.map(function (s) {
                var sc = ghrRateColor(s.rate);
                var chips = (s.companies || []).map(function (co) {
                  return '<span style="font-size:10px;padding:2px 8px;border-radius:6px;background:var(--bg-surface-elevated);color:var(--text-secondary);border:1px solid var(--border-subtle)">' + co.company + ' ' + co.total + '</span>';
                }).join(' ');
                return '<div onclick="window.openGlobalSite(\'' + s.code + '\')" style="background:var(--bg-panel);border:1px solid var(--border-default);border-left:3px solid ' + sc + ';border-radius:12px;padding:16px;cursor:pointer;position:relative">' +
                  '<span style="position:absolute;top:14px;right:14px;font-size:11px;color:var(--brand-primary);font-weight:700">상세 →</span>' +
                  '<div style="font-size:11px;color:var(--text-tertiary);font-family:monospace">' + s.code + '</div>' +
                  '<div style="font-size:15px;font-weight:800;margin:2px 0">' + s.name + '</div>' +
                  '<div style="font-size:11px;color:#a78bfa;font-weight:700">🏢 원청사: ' + (s.client || '-') + '</div>' +
                  '<div style="display:flex;justify-content:space-between;align-items:flex-end;margin-top:12px"><div><div style="font-size:24px;font-weight:800">' + s.total + '</div><div style="font-size:11px;color:var(--text-secondary)">출근 ' + s.present + ' / ' + s.total + '</div></div>' +
                  '<div style="font-size:20px;font-weight:800;color:' + sc + '">' + s.rate + '%</div></div>' +
                  '<div style="height:6px;background:var(--bg-base);border-radius:3px;margin-top:8px;overflow:hidden"><div style="height:100%;width:' + s.rate + '%;background:' + sc + '"></div></div>' +
                  '<div style="display:flex;gap:6px;margin-top:10px;flex-wrap:wrap">' + chips + '</div></div>';
              }).join('');
              return '<div style="margin:18px 0 10px;display:flex;align-items:center;gap:10px"><span style="font-size:20px">' + c.flag + '</span><span style="font-size:15px;font-weight:800">' + c.label + '</span>' +
                '<span style="font-size:11px;color:var(--text-secondary);background:var(--bg-surface-elevated);padding:3px 10px;border-radius:20px">' + c.sites.length + ' 현장 · ' + c.employees + '명 · 출근 ' + c.present + '</span></div>' +
                '<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px">' + sites + '</div>';
            }).join('');
          }

          var matrixRows = (res.matrix || []).map(function (m) {
            return '<tr><td class="cell-mono">' + m.site + '</td>' +
              '<td><span style="font-size:10px;font-weight:700;padding:2px 8px;border-radius:6px;background:rgba(167,139,250,.15);color:#a78bfa">' + (m.client || '-') + '</span></td>' +
              '<td style="font-size:11px;color:var(--text-secondary)">' + m.company + '</td><td>' + m.team + '</td>' +
              '<td class="tac cell-mono">' + m.total + '</td><td class="tac cell-mono" style="color:var(--status-success)">' + m.present + '</td><td class="tac" style="font-weight:700">' + m.rate + '%</td></tr>';
          }).join('');

          var view = window._globalHrView;
          var viewTabs = [['overview', '📊 현황'], ['feed', '🟢 실시간 출퇴근']].map(function (d) {
            var on = view === d[0];
            return '<button onclick="window.switchGlobalHrView(\'' + d[0] + '\')" style="padding:7px 14px;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;border:1px solid var(--border-default);' +
              (on ? 'background:var(--bg-surface-elevated);color:var(--text-primary);border-color:var(--brand-primary)' : 'background:var(--bg-surface);color:var(--text-secondary)') + '">' + d[1] + '</button>';
          }).join('');

          var overviewBody =
            '<div class="section-title" style="font-size:13px;font-weight:800;margin:20px 0 4px">📍 국가 → 현장별 인원 현황 <span style="color:var(--text-tertiary);font-weight:400;font-size:11px">(현장 클릭 시 상세)</span></div>' +
            countriesHtml +
            '<div class="panel" style="margin-top:18px"><div class="panel-header"><div class="panel-title"><i class="ph ph-chart-bar"></i> 통합 매트릭스 — 현장 × 원청사 × 소속사 × 팀</div></div>' +
            '<div class="panel-body" style="padding:0;overflow-x:auto"><table class="data-table"><thead><tr><th>현장</th><th>원청사</th><th>소속사</th><th>팀</th><th class="tac">총원</th><th class="tac">출근</th><th class="tac">출근율</th></tr></thead><tbody>' +
            (matrixRows || '<tr><td colspan="7" style="text-align:center;padding:20px;color:var(--text-tertiary)">데이터 없음</td></tr>') + '</tbody></table></div></div>';

          var headerHtml = embedded
            ? '<div class="action-row" style="gap:8px;flex-wrap:wrap;margin-bottom:14px">' + viewTabs + '<span style="width:1px;background:var(--border-default);margin:0 2px"></span>' + tabs + '</div>'
            : '<div class="header-section"><div><h1 class="page-title"><i class="ph ph-globe-hemisphere-west" style="color:#34d399"></i> 글로벌 인원·출퇴근 현황</h1>' +
              '<p class="page-subtitle">' + (t.countries || 0) + '개국 · ' + (t.sites || 0) + '개 현장 · 실시간 출근 현황</p></div>' +
              '<div class="action-row" style="gap:8px;flex-wrap:wrap">' + viewTabs + '<span style="width:1px;background:var(--border-default);margin:0 2px"></span>' + tabs + '</div></div>';

          target.innerHTML = headerHtml + kpis + (view === 'feed' ? ghrFeedHtml(res) : overviewBody);
        } catch (err) { target.innerHTML = '<div style="color:var(--status-danger);text-align:center;padding:32px">글로벌 현황 로딩 실패: ' + err.message + '</div>'; console.error(err); }
      };

      window.openGlobalSite = function (code, remember) {
        if(remember!==false)return erpNavigation.navigate({view:'hr',site:'ALL',document:null,detail:'global-site',code:String(code)});
        var data = window._globalHrData;
        if (!data) { window.backToGlobalHr(); return; }
        var site = null, country = null;
        (data.countries || []).forEach(function (c) { (c.sites || []).forEach(function (s) { if (s.code === code) { site = s; country = c; } }); });
        if (!site) { window.backToGlobalHr(); return; }

        var teamCount = 0;
        var companyBlocks = (site.companies || []).map(function (co) {
          var teamRows = (co.teams || []).map(function (tm) {
            teamCount++;
            var r = tm.total > 0 ? Math.round(tm.present / tm.total * 100) : 0;
            return '<div style="display:grid;grid-template-columns:1.4fr .7fr 1.2fr .8fr;gap:8px;padding:10px 16px;border-top:1px solid var(--border-subtle);align-items:center;font-size:12px">' +
              '<div><b>' + tm.team + '</b></div><div class="tac cell-mono">' + tm.total + '</div>' +
              '<div><span style="display:inline-block;width:90px;height:6px;background:var(--bg-base);border-radius:3px;overflow:hidden;vertical-align:middle"><span style="display:block;height:100%;width:' + r + '%;background:' + ghrRateColor(r) + '"></span></span> <span class="cell-mono">' + tm.present + '/' + tm.total + '</span></div>' +
              '<div class="tac" style="font-weight:700;color:' + ghrRateColor(r) + '">' + r + '%</div></div>';
          }).join('');
          return '<div class="panel" style="margin-bottom:12px;overflow:hidden"><div class="panel-header" style="background:linear-gradient(90deg,rgba(167,139,250,.12),transparent)"><div class="panel-title">🏢 ' + co.company + ' <span style="font-size:10px;font-weight:700;padding:2px 8px;border-radius:6px;background:rgba(59,130,246,.15);color:#60a5fa">소속사</span></div><div style="font-size:12px;color:var(--text-secondary)">총원 ' + co.total + ' · 출근 ' + co.present + '</div></div>' +
            '<div style="display:grid;grid-template-columns:1.4fr .7fr 1.2fr .8fr;gap:8px;padding:9px 16px;background:var(--bg-base);color:var(--text-tertiary);font-size:10px;font-weight:700;text-transform:uppercase">' +
            '<div>팀</div><div class="tac">총원</div><div>출근 현황</div><div class="tac">출근율</div></div>' + teamRows + '</div>';
        }).join('');

        pageContainer.innerHTML =
          '<div style="font-size:12px;color:var(--text-secondary);margin-bottom:6px"><span style="cursor:pointer;color:var(--brand-primary)" onclick="window.backToGlobalHr()">🌐 글로벌</span> › ' + country.flag + ' ' + country.label + ' › <b style="color:var(--text-primary)">' + site.code + ' · ' + site.name + '</b></div>' +
          '<div class="header-section"><div><h1 class="page-title">🏗️ ' + site.name + ' 인원·출퇴근 현황</h1><p class="page-subtitle">원청사 ' + (site.companies || []).length + ' · 팀 ' + teamCount + '</p></div>' +
          '<div class="action-row" style="gap:8px"><button class="btn-secondary" onclick="window.openTeamBoard(\'' + site.code + '\')"><i class="ph ph-puzzle-piece"></i> 팀 편성</button><button class="btn-secondary" onclick="window.backToGlobalHr()"><i class="ph ph-arrow-left"></i> 글로벌로</button></div></div>' +
          '<div class="kpi-row" style="grid-template-columns:repeat(4,1fr)">' +
          '<div class="kpi-card"><div class="kpi-label">현장 총원</div><div class="kpi-value">' + site.total + '</div></div>' +
          '<div class="kpi-card" style="border-left:3px solid ' + ghrRateColor(site.rate) + '"><div class="kpi-label">현재 출근</div><div class="kpi-value" style="color:' + ghrRateColor(site.rate) + '">' + site.present + '</div><div class="kpi-meta">출근율 ' + site.rate + '%</div></div>' +
          '<div class="kpi-card"><div class="kpi-label">미출근</div><div class="kpi-value" style="color:var(--status-warning)">' + (site.total - site.present) + '</div></div>' +
          '<div class="kpi-card"><div class="kpi-label">소속사 / 팀</div><div class="kpi-value">' + (site.companies || []).length + ' / ' + teamCount + '</div></div>' +
          '</div>' +
          '<div style="font-size:12px;color:var(--text-secondary);margin:6px 0 0">원청사(발주처): <b style="color:#a78bfa">' + (site.client || '-') + '</b></div>' +
          '<div class="section-title" style="font-size:13px;font-weight:800;margin:14px 0 10px">👷 소속사별 → 팀별 인원 현황</div>' +
          companyBlocks;
      };

      // ── 팀 편성 드래그 보드 ──────────────────────────────────────
      window.openTeamBoard = async function (siteCode, remember) {
        if(remember!==false)return erpNavigation.navigate({view:'hr',site:'ALL',document:null,detail:'team-board',code:String(siteCode)},{refresh:true});
        pageContainer.innerHTML = skeleton();
        try {
          var res = await window.API.getTeamBoard(siteCode);
          if (!res || !res.success) { renderError('팀 편성 로딩 실패: ' + (res && res.error ? res.error : '')); return; }
          window._teamBoardSite = siteCode;
          var totalAssigned = res.teams.reduce(function (a, t) { return a + t.members.length; }, 0);

          var cardHtml = function (m) {
            return '<div draggable="true" ondragstart="window.ghrDrag(event,' + m.id + ')" style="background:var(--bg-surface-elevated);border:1px solid var(--border-subtle);border-radius:8px;padding:8px 10px;display:flex;align-items:center;gap:8px;cursor:grab">' +
              '<span style="width:26px;height:26px;border-radius:50%;background:linear-gradient(135deg,#2563eb,#7c3aed);display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:800;color:#fff;flex-shrink:0">' + String(m.name || '?').slice(0, 1) + '</span>' +
              '<div><div style="font-size:12px;font-weight:700">' + m.name + '</div><div style="font-size:10px;color:var(--text-secondary)">' + m.role + ' · ' + m.flag + '</div></div></div>';
          };
          var cols = res.teams.map(function (t) {
            var members = t.members.map(cardHtml).join('') || '<div style="font-size:11px;color:var(--text-tertiary);text-align:center;padding:8px">비어있음</div>';
            return '<div ondragover="window.ghrAllow(event)" ondrop="window.ghrDrop(event,' + t.id + ')" style="background:var(--bg-panel);border:1px solid var(--border-default);border-radius:12px;overflow:hidden">' +
              '<div style="padding:11px 14px;font-weight:800;font-size:13px;display:flex;justify-content:space-between;border-bottom:1px solid var(--border-subtle)"><span>' + t.name + '</span><span style="font-size:11px;color:var(--text-tertiary)">' + t.members.length + '명</span></div>' +
              '<div style="padding:10px;display:flex;flex-direction:column;gap:8px;min-height:120px">' + members + '</div></div>';
          }).join('');
          var unassigned = res.unassigned.map(cardHtml).join('') || '<div style="font-size:11px;color:var(--text-tertiary);padding:6px">미배치 인원 없음</div>';

          pageContainer.innerHTML =
            '<div style="font-size:12px;color:var(--text-secondary);margin-bottom:6px"><span style="cursor:pointer;color:var(--brand-primary)" onclick="window.openGlobalSite(\'' + siteCode + '\')">← ' + res.site.name + ' 현황</span></div>' +
            '<div class="header-section"><div><h1 class="page-title">🧩 팀 편성 · 배치 — ' + res.site.name + '</h1><p class="page-subtitle">카드를 드래그해 다른 팀/미배치로 이동 · 배치 ' + totalAssigned + ' · 미배치 ' + res.unassigned.length + '</p></div></div>' +
            '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px">' + cols + '</div>' +
            '<div class="section-title" style="font-size:13px;font-weight:800;margin:18px 0 8px">⚠️ 미배치 인원 (' + res.unassigned.length + ') — 팀으로 드래그</div>' +
            '<div ondragover="window.ghrAllow(event)" ondrop="window.ghrDrop(event,null)" style="background:rgba(245,158,11,.06);border:1px dashed var(--status-warning);border-radius:12px;padding:12px;display:flex;gap:8px;flex-wrap:wrap;min-height:60px">' + unassigned + '</div>';
        } catch (err) { renderError('팀 편성 로딩 실패: ' + err.message); }
      };
      window.ghrDrag = function (ev, empId) { ev.dataTransfer.setData('text/plain', String(empId)); };
      window.ghrAllow = function (ev) { ev.preventDefault(); };
      window.ghrDrop = async function (ev, teamId) {
        ev.preventDefault();
        var empId = parseInt(ev.dataTransfer.getData('text/plain'), 10);
        if (!empId) return;
        try {
          var res = await window.API.assignEmployeeTeam(empId, teamId);
          if (res && res.success) { showToast(res.message || '배치 완료'); window.openTeamBoard(window._teamBoardSite); }
          else { alert(res && res.message ? res.message : '배치 실패'); }
        } catch (e) { alert('오류: ' + e.message); }
      };

      // 현장 운영 대시보드 — 리스크·예외(③) 트리아지 상단 + 현장 일일 운영(②) 하단. 전부 실데이터.
      async function renderDashboard() {
        if(authenticatedAccount.job_role && authenticatedAccount.raw_role!=='super_admin'){
          const reply=await fetch('/attendance-app/workspace',{headers:{Accept:'application/json'}});
          if(!reply.ok)return renderError('담당 업무를 불러오지 못했습니다.');
          const job=await reply.json();
          const e=window.AdminUI.esc;
          pageContainer.innerHTML = '<h1>'+e(job.label)+' · 담당 업무</h1><p>'+e(job.duties.join(' · '))+'</p><p><a href="/attendance-app/workspace">관리업무 · 승인 대기</a></p><div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px">'+Object.entries(job.summary).map(function(s){return '<div class="card" style="padding:20px">'+e(s[0])+'<h2>'+e(String(s[1]))+'</h2></div>';}).join('')+job.links.map(function(l){return '<a class="card" style="padding:20px;color:inherit;text-decoration:none" href="'+e(l.url)+'">'+e(l.label)+'</a>';}).join('')+'</div>';
          return;
        }
        pageContainer.innerHTML = skeleton();
        try {
          var d = await window.API.getOpsDashboard();
          if (!d || !d.success) { renderError('대시보드 데이터를 불러오지 못했습니다'); return; }

          var selectedOpt = document.querySelector('#project-context-switcher option:checked');
          var isSetupPending = selectedOpt ? selectedOpt.getAttribute('data-setup-pending') === 'true' : false;
          var setupBannerHtml = '';
          if (isSetupPending) {
            setupBannerHtml =
              '<div class="setup-wizard-banner" style="background: linear-gradient(135deg, rgba(37, 99, 235, 0.12) 0%, rgba(29, 78, 216, 0.04) 100%); border: 1px solid rgba(37, 99, 235, 0.35); border-radius: 12px; padding: 16px 20px; margin-bottom: 24px; display: flex; justify-content: space-between; align-items: center;">' +
              '<div style="display:flex; align-items:center; gap:16px;">' +
              '<div style="background: rgba(37, 99, 235, 0.2); width: 42px; height: 42px; border-radius: 10px; display: flex; align-items: center; justify-content: center; color: #3b82f6; flex-shrink: 0;"><i class="ph ph-magic-wand" style="font-size:22px;"></i></div>' +
              '<div><h3 style="font-size:14px; font-weight:700; color:var(--text-primary); margin:0 0 4px 0;">⚡ 신설 현장 초기 셋업 마법사</h3>' +
              '<p style="font-size:12px; color:var(--text-secondary); margin:0;">이 프로젝트는 아직 초기 셋업이 완료되지 않았습니다. 셋업을 마쳐야 모듈 연동이 활성화됩니다.</p></div></div>' +
              '<button class="btn-primary" onclick="window.openSetupWizard()" style="padding:8px 16px; font-size:12px; font-weight:600;"><i class="ph ph-rocket"></i> 셋업 시작하기</button></div>';
          }

          pageContainer.innerHTML =
            setupBannerHtml +
            '<div class="header-section"><div>' +
            '<h1 class="page-title"><i class="ph ph-squares-four" style="color:var(--brand-primary)"></i> 현장 운영 대시보드</h1>' +
            '<p class="page-subtitle">' + dashEsc(d.scope.label) + ' · 실시간 운영 현황 · ' + dashEsc(d.date) + '</p>' +
            '</div><div class="action-row">' +
            '<button class="btn-secondary" onclick="window.goToView(\'command\')"><i class="ph ph-command"></i> AI 현장 지휘실</button>' +
            '<button class="btn-primary" onclick="openQuickActions()"><i class="ph ph-lightning"></i> 퀵 액션</button>' +
            '</div></div>' +
            dashRiskBlock(d.risk) +
            dashAiBrief(d.aiBrief, d.risk.counts) +
            dashOpsBlock(d.ops);
        } catch (err) { renderError('대시보드 로딩 실패'); console.error(err); }
      }

      function dashEsc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
      }

      // ③ 리스크·예외 — 즉시조치 / 주의 / 정상 3단 트리아지
      function dashRiskBlock(risk) {
        function col(title, emoji, color, count, items, isNormal) {
          var body = (items && items.length) ? items.map(function (it) {
            if (isNormal) {
              return '<div style="padding:10px 13px;border-top:1px solid var(--border-subtle);display:flex;gap:9px">' +
                '<div style="width:3px;border-radius:2px;background:' + color + '"></div>' +
                '<div><div style="font-size:12.5px;font-weight:600;color:var(--text-primary)">' + dashEsc(it.label) + '</div>' +
                '<div style="font-size:10.5px;color:var(--text-tertiary);margin-top:2px">' + dashEsc(it.detail) + '</div></div></div>';
            }
            return '<div style="padding:10px 13px;border-top:1px solid var(--border-subtle);display:flex;gap:9px">' +
              '<div style="width:3px;border-radius:2px;background:' + color + '"></div>' +
              '<div style="min-width:0"><div style="font-size:12px;font-weight:600;color:var(--text-primary);display:flex;gap:6px;align-items:center">' +
              '<span style="font-size:9.5px;font-weight:800;padding:1px 6px;border-radius:5px;background:' + color + '22;color:' + color + '">' + dashEsc(it.module) + '</span>' + dashEsc(it.title) + '</div>' +
              '<div style="font-size:10.5px;color:var(--text-tertiary);margin-top:3px">' + dashEsc(it.detail) + '</div></div></div>';
          }).join('') : '<div style="padding:16px 13px;border-top:1px solid var(--border-subtle);font-size:11.5px;color:var(--text-tertiary);text-align:center">해당 항목 없음</div>';
          // 즉시조치·주의는 알림 센터와 같은 원장이다 — 목록은 앞부분만, 전체는 알림 센터에서.
          if (!isNormal && items && typeof count === 'number' && count > items.length) {
            body += '<a href="/?view=alerts" style="display:block;padding:9px 13px;border-top:1px solid var(--border-subtle);font-size:11.5px;font-weight:700;color:' + color + ';text-decoration:none">알림 센터에서 전체 ' + count + '건 보기 →</a>';
          }
          return '<div style="border:1px solid ' + color + '55;border-radius:12px;overflow:hidden">' +
            '<div style="padding:10px 13px;background:' + color + '18;color:' + color + ';display:flex;align-items:center;justify-content:space-between;font-size:12.5px;font-weight:800">' +
            '<span>' + emoji + ' ' + title + '</span><span style="font-size:15px">' + count + '</span></div>' + body + '</div>';
        }
        return '<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:12px;margin-bottom:16px" class="dash-triage">' +
          col('즉시조치', '🔴', '#ef4444', risk.counts.critical, risk.critical, false) +
          col('주의', '🟠', '#f59e0b', risk.counts.warning, risk.warning, false) +
          col('정상', '🟢', '#10b981', '양호', risk.normal, true) +
          '</div>';
      }

      function dashAiBrief(brief, counts) {
        if (!brief) return '';
        return '<div style="background:linear-gradient(100deg,#1e1b4b,#312e81);border-radius:13px;padding:15px 18px;color:#e0e7ff;display:flex;align-items:center;gap:15px;margin-bottom:18px">' +
          '<div style="width:36px;height:36px;border-radius:10px;background:rgba(129,140,248,.22);display:flex;align-items:center;justify-content:center;font-size:17px;flex:0 0 auto">✦</div>' +
          '<div style="flex:1"><div style="font-size:10.5px;font-weight:700;letter-spacing:1px;color:#a5b4fc">AI 브리핑</div>' +
          '<div style="font-size:13px;font-weight:500;margin-top:3px;color:#fff;line-height:1.5">' + dashEsc(brief) + '</div></div></div>';
      }

      // ② 현장 일일 운영 — KPI + 오늘 할 일 / 인원 / 자재 / 이슈
      function dashOpsBlock(ops) {
        var att = ops.attendance, tasks = ops.tasks, tbm = ops.tbm, arr = ops.arrivals;
        var kpis =
          dashKpi('#3b82f6', 'ph-users', '오늘 출역', att.present + '<small>/' + att.planned + '명</small>', att.rate + '% 출역', (att.byCompany || []).map(function (c) { return dashEsc(c.name) + ' ' + c.count; }).join(' · ') || '출근 데이터 없음') +
          dashKpi('#8b5cf6', 'ph-list-checks', '오늘 작업', tasks.total + '<small>건</small>', (tasks.critical ? '★임계 ' + tasks.critical : '') + (tasks.highRisk ? ' · 고위험 ' + tasks.highRisk : '') || '진행 작업', '현장 노무 기준') +
          dashKpi('#10b981', 'ph-signature', 'TBM / 안전카드', tbm.done + '<small>/' + tbm.cards + '</small>', (tbm.waiting ? '서명 대기 ' + tbm.waiting + '건' : '완료'), '오늘 생성 카드') +
          dashKpi('#06b6d4', 'ph-package', '오늘 자재 입고', arr.total + '<small>건</small>', (arr.inTransit ? '배송중 ' + arr.inTransit : '도착 예정'), 'ETA 오늘');

        // 오늘 할 일 리스트
        var taskRows = (tasks.list || []).length ? tasks.list.map(function (t) {
          var ac = t.nextAction === '안전계획' ? '#3b82f6' : t.nextAction === 'TBM' ? '#f59e0b' : t.nextAction === '시작' ? '#10b981' : 'var(--text-tertiary)';
          return '<div style="display:flex;align-items:center;gap:11px;padding:9px 0;border-bottom:1px solid var(--border-subtle)">' +
            '<span class="cell-mono" style="font-size:10px;color:var(--text-tertiary);width:46px">' + dashEsc(t.activityId || '') + '</span>' +
            '<div style="flex:1;min-width:0"><div style="font-size:12.5px;color:var(--text-primary)">' + dashEsc(t.name) +
            (t.isCritical ? ' <span style="background:rgba(239,68,68,.15);color:#ef4444;font-size:9.5px;padding:1px 5px;border-radius:4px;font-weight:700">★</span>' : '') +
            (t.ehsHigh ? ' <span style="background:rgba(239,68,68,.15);color:#ef4444;font-size:9.5px;padding:1px 5px;border-radius:4px;font-weight:700">고위험</span>' : '') + '</div>' +
            '<div style="font-size:10px;color:var(--text-tertiary);margin-top:2px">' + dashEsc(t.trade || '') + (t.crewSize ? ' · ' + t.crewSize + '명' : ' · 인원 없음') + '</div></div>' +
            '<span style="font-size:10.5px;font-weight:700;color:' + ac + ';border:1px solid ' + ac + ';border-radius:6px;padding:2px 8px">' + dashEsc(t.nextAction) + '</span></div>';
        }).join('') : '<div style="padding:22px;text-align:center;color:var(--text-tertiary);font-size:12.5px">오늘 예정된 현장 작업이 없습니다.</div>';

        // 인원 회사별 바
        var compBars = (att.byCompany || []).length ? att.byCompany.map(function (c) {
          var pct = att.present > 0 ? Math.round(c.count / att.present * 100) : 0;
          return '<div style="margin-bottom:9px"><div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:3px"><span style="color:var(--text-secondary)">' + dashEsc(c.name) + '</span><span class="cell-mono" style="color:var(--text-primary)">' + c.count + '명</span></div>' +
            '<div class="progress-bar"><div class="progress-fill" style="width:' + pct + '%;background:var(--brand-primary)"></div></div></div>';
        }).join('') : '<div style="font-size:12px;color:var(--text-tertiary);text-align:center;padding:12px">오늘 출근 기록이 없습니다.</div>';

        // 오늘 도착 자재
        var arrRows = (arr.list || []).length ? arr.list.map(function (a) {
          var c = a.delay === 'late' ? '#ef4444' : a.delay === 'risk' ? '#f59e0b' : '#10b981';
          var s = a.delay === 'late' ? '지연' : a.delay === 'risk' ? '임박' : '정시';
          return '<div style="display:flex;align-items:center;gap:11px;padding:9px 0;border-bottom:1px solid var(--border-subtle)">' +
            '<span style="font-size:9.5px;font-weight:800;padding:3px 6px;border-radius:5px;background:rgba(6,182,212,.16);color:#06b6d4">' + dashEsc(a.status) + '</span>' +
            '<div style="flex:1;min-width:0"><div style="font-size:12.5px;color:var(--text-primary)">' + dashEsc(a.name) + '</div>' +
            '<div style="font-size:10px;color:var(--text-tertiary);margin-top:2px">' + dashEsc(a.vendor || '') + '</div></div>' +
            '<span style="font-size:10.5px;font-weight:700;color:' + c + '">' + s + '</span></div>';
        }).join('') : '<div style="padding:18px;text-align:center;color:var(--text-tertiary);font-size:12px">오늘 도착 예정 자재가 없습니다.</div>';

        // 오늘 안전 이슈
        var issueRows = (ops.issues || []).length ? ops.issues.map(function (i) {
          return '<div style="display:flex;align-items:center;gap:11px;padding:9px 0;border-bottom:1px solid var(--border-subtle)">' +
            '<span style="font-size:9.5px;font-weight:800;padding:3px 6px;border-radius:5px;background:rgba(245,158,11,.16);color:#f59e0b">' + dashEsc(i.kind) + '</span>' +
            '<div style="flex:1;min-width:0"><div style="font-size:12.5px;color:var(--text-primary);white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' + dashEsc(i.title) + '</div></div>' +
            '<span style="font-size:10.5px;color:var(--text-tertiary)">' + dashEsc(i.detail) + '</span></div>';
        }).join('') : '<div style="padding:18px;text-align:center;color:var(--text-tertiary);font-size:12px">미조치 안전 이슈가 없습니다.</div>';

        return '<div class="kpi-row" style="grid-template-columns:repeat(4,1fr)">' + kpis + '</div>' +
          '<div class="dashboard-grid-main dash-ops2" style="display:grid;grid-template-columns:1.5fr 1fr;gap:16px">' +
          '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-calendar-check"></i> 오늘 할 일 · 공정</div><span style="font-size:11px;color:var(--brand-primary);cursor:pointer" onclick="window.goToView(\'wbs\')">공정관리 →</span></div><div class="panel-body padded" style="padding-top:4px">' + taskRows + '</div></div>' +
          '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-users-three"></i> 인원 실시간</div><span style="font-size:11px;color:var(--text-tertiary)">출역 ' + att.rate + '%</span></div><div class="panel-body padded">' + compBars + '</div></div>' +
          '</div>' +
          '<div class="dash-ops2" style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-top:16px">' +
          '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-truck"></i> 오늘 도착 예정 자재</div><span style="font-size:11px;color:var(--brand-primary);cursor:pointer" onclick="window.goToView(\'wbs\')">조달 →</span></div><div class="panel-body padded" style="padding-top:4px">' + arrRows + '</div></div>' +
          '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-warning-circle"></i> 오늘 안전 이슈</div><span style="font-size:11px;color:var(--brand-primary);cursor:pointer" onclick="window.goToView(\'safety\')">안전관리 →</span></div><div class="panel-body padded" style="padding-top:4px">' + issueRows + '</div></div>' +
          '</div>';
      }

      function dashKpi(color, icon, label, value, meta, sub) {
        return '<div class="kpi-card" style="border-left:3px solid ' + color + '">' +
          '<div class="kpi-label">' + dashEsc(label) + ' <i class="ph ' + icon + '" style="font-size:15px;color:' + color + '"></i></div>' +
          '<div class="kpi-value">' + value + '</div>' +
          '<div class="kpi-meta" style="color:var(--text-secondary)">' + meta + '</div>' +
          '<div style="font-size:10.5px;color:var(--text-tertiary);margin-top:2px">' + dashEsc(sub) + '</div></div>';
      }

      // 실제 통합 알림 데이터베이스를 사용하는 새 알림 센터.
      async function renderUnifiedAlerts() {
        pageContainer.innerHTML = skeleton();

        try {
          var alerts = await window.API.getAlerts('all');
          alerts = Array.isArray(alerts) ? alerts : [];

          var moduleMeta = {
            DOC:      { label: 'AI 문서', icon: 'ph-files', color: '#2563eb', bg: 'rgba(37,99,235,.10)' },
            CONTRACT: { label: '계약', icon: 'ph-file-text', color: '#7c3aed', bg: 'rgba(124,58,237,.10)' },
            WBS:      { label: '공정/프로젝트', icon: 'ph-tree-structure', color: '#0891b2', bg: 'rgba(8,145,178,.10)' },
            SAFETY:   { label: '안전', icon: 'ph-shield-warning', color: '#dc2626', bg: 'rgba(220,38,38,.10)' },
            HR:       { label: '인원', icon: 'ph-users', color: '#475569', bg: 'rgba(71,85,105,.10)' },
            INV:      { label: '자재/장비', icon: 'ph-package', color: '#d97706', bg: 'rgba(217,119,6,.10)' },
            VEH:      { label: '차량', icon: 'ph-car', color: '#2563eb', bg: 'rgba(37,99,235,.10)' },
            HSG:      { label: '숙소', icon: 'ph-house', color: '#059669', bg: 'rgba(5,150,105,.10)' }
          };
          var severityMeta = {
            '긴급': { dot: '#ef4444', color: '#b91c1c', bg: 'rgba(239,68,68,.08)', border: 'rgba(239,68,68,.24)' },
            '주의': { dot: '#f59e0b', color: '#b45309', bg: 'rgba(245,158,11,.07)', border: 'rgba(245,158,11,.22)' },
            '일반': { dot: '#3b82f6', color: '#1d4ed8', bg: 'rgba(59,130,246,.06)', border: 'rgba(59,130,246,.18)' }
          };
          var statusMeta = {
            '미처리': { color: '#dc2626', bg: 'rgba(239,68,68,.10)' },
            '처리중': { color: '#d97706', bg: 'rgba(245,158,11,.10)' },
            '완료': { color: '#059669', bg: 'rgba(16,185,129,.10)' },
            '무시': { color: '#64748b', bg: 'rgba(100,116,139,.10)' }
          };
          var state = window._unifiedAlertState || { severity: 'all', module: 'all', pending: false };
          window._unifiedAlertState = state;
          var today = new Date().toISOString().slice(0, 10);
          var urgent = alerts.filter(function (a) { return a.severity === '긴급' && a.status !== '완료' && a.status !== '무시'; }).length;
          var caution = alerts.filter(function (a) { return a.severity === '주의' && a.status !== '완료' && a.status !== '무시'; }).length;
          var todayNew = alerts.filter(function (a) { return String(a.ts || '').slice(0, 10) === today; }).length;
          var done = alerts.filter(function (a) { return a.status === '완료'; }).length;

          var badge = document.getElementById('alert-unread-badge');
          if (badge) badge.textContent = urgent + caution;

          function elapsed(value) {
            if (!value) return '';
            var date = new Date(String(value).replace(' ', 'T'));
            if (Number.isNaN(date.getTime())) return String(value);
            var minutes = Math.max(0, Math.floor((Date.now() - date.getTime()) / 60000));
            if (minutes < 60) return minutes + '분 전';
            if (minutes < 1440) return Math.floor(minutes / 60) + '시간 전';
            return Math.floor(minutes / 1440) + '일 전';
          }

          var modulesInUse = Array.from(new Set(alerts.map(function (a) { return a.module; }).filter(Boolean)));
          var moduleOptions = modulesInUse.map(function (key) {
            var meta = moduleMeta[key] || { label: key };
            return '<option value="' + safeHtml(key) + '">' + safeHtml(meta.label) + '</option>';
          }).join('');

          pageContainer.innerHTML =
            '<div class="header-section"><div>'
              + '<h1 class="page-title"><i class="ph ph-bell-ringing" style="color:#f97316"></i> 통합 알림 센터</h1>'
              + '<p class="page-subtitle">문서·계약·공정·안전·인원·장비의 기한과 위험 신호를 한곳에서 확인하고 조치합니다.</p>'
            + '</div><div class="action-row">'
              + '<a href="/document-hub" class="btn-secondary" style="text-decoration:none"><i class="ph ph-files"></i> AI 문서함</a>'
              + '<button class="btn-primary" id="unified-alert-refresh"><i class="ph ph-arrows-clockwise"></i> 새로고침</button>'
            + '</div></div>'
            + '<div class="kpi-row" style="grid-template-columns:repeat(5,minmax(0,1fr));margin-bottom:16px">'
              + '<div class="kpi-card" style="border-left:3px solid #ef4444"><div class="kpi-label">미처리 긴급</div><div class="kpi-value" style="color:#dc2626">' + urgent + '</div><div class="kpi-meta">즉시 조치 필요</div></div>'
              + '<div class="kpi-card" style="border-left:3px solid #f59e0b"><div class="kpi-label">미처리 주의</div><div class="kpi-value" style="color:#d97706">' + caution + '</div><div class="kpi-meta">기한 내 검토 필요</div></div>'
              + '<div class="kpi-card" style="border-left:3px solid #3b82f6"><div class="kpi-label">오늘 신규</div><div class="kpi-value" style="color:#2563eb">' + todayNew + '</div><div class="kpi-meta">오늘 발생</div></div>'
              + '<div class="kpi-card" style="border-left:3px solid #10b981"><div class="kpi-label">처리 완료</div><div class="kpi-value" style="color:#059669">' + done + '</div><div class="kpi-meta">조치 기록 보존</div></div>'
              + '<div class="kpi-card" style="border-left:3px solid #64748b"><div class="kpi-label">전체 알림</div><div class="kpi-value">' + alerts.length + '</div><div class="kpi-meta">권한 범위 내 누적</div></div>'
            + '</div>'
            + '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:14px;padding:12px 14px;background:var(--bg-elevated);border:1px solid var(--border-color);border-radius:10px">'
              + '<span style="font-size:11px;font-weight:800;color:var(--text-tertiary)">긴급도</span>'
              + '<button class="unified-severity btn-secondary" data-severity="all">전체</button>'
              + '<button class="unified-severity btn-secondary" data-severity="긴급">긴급</button>'
              + '<button class="unified-severity btn-secondary" data-severity="주의">주의</button>'
              + '<button class="unified-severity btn-secondary" data-severity="일반">일반</button>'
              + '<select id="unified-module" style="margin-left:8px;background:var(--bg-subtle);border:1px solid var(--border-color);color:var(--text-primary);padding:7px 10px;border-radius:7px;font-size:11px"><option value="all">전체 모듈</option>' + moduleOptions + '</select>'
              + '<label style="display:flex;align-items:center;gap:6px;font-size:11px;font-weight:700;color:var(--text-secondary);cursor:pointer"><input id="unified-pending" type="checkbox"> 미처리만 보기</label>'
            + '</div>'
            + '<div id="unified-alert-list"></div>';

          var moduleSelect = document.getElementById('unified-module');
          var pendingCheck = document.getElementById('unified-pending');
          moduleSelect.value = state.module;
          pendingCheck.checked = state.pending;

          function renderList() {
            var list = alerts.filter(function (alertItem) {
              if (state.severity !== 'all' && alertItem.severity !== state.severity) return false;
              if (state.module !== 'all' && alertItem.module !== state.module) return false;
              if (state.pending && (alertItem.status === '완료' || alertItem.status === '무시')) return false;
              return true;
            });
            var target = document.getElementById('unified-alert-list');
            if (!list.length) {
              target.innerHTML = '<div class="panel"><div class="panel-body" style="padding:42px;text-align:center;color:var(--text-tertiary)"><i class="ph ph-bell-slash" style="font-size:38px;display:block;margin-bottom:10px"></i>조건에 맞는 알림이 없습니다.</div></div>';
              return;
            }

            target.innerHTML = list.map(function (alertItem) {
              var severity = severityMeta[alertItem.severity] || severityMeta['일반'];
              var module = moduleMeta[alertItem.module] || { label: alertItem.module || '기타', icon: 'ph-bell', color: '#64748b', bg: 'rgba(100,116,139,.10)' };
              var status = statusMeta[alertItem.status] || statusMeta['미처리'];
              var closed = alertItem.status === '완료' || alertItem.status === '무시';
              var detailButton = alertItem.actionUrl
                ? '<button class="btn-secondary unified-action" data-action="open" data-id="' + safeHtml(alertItem.id) + '"><i class="ph ph-arrow-square-out"></i> 관련 화면</button>'
                : '';
              var actionButtons = closed ? '' : '<div style="display:flex;gap:7px;flex-wrap:wrap;margin-top:10px">'
                + detailButton
                + '<button class="btn-secondary unified-action" data-action="complete" data-id="' + safeHtml(alertItem.id) + '" style="color:#059669"><i class="ph ph-check"></i> 처리 완료</button>'
                + '<button class="btn-secondary unified-action" data-action="ignore" data-id="' + safeHtml(alertItem.id) + '"><i class="ph ph-x"></i> 무시</button>'
                + '</div>';
              return '<article style="border:1px solid ' + severity.border + ';background:' + severity.bg + ';border-radius:12px;padding:16px 18px;margin-bottom:10px;' + (closed ? 'opacity:.62;' : '') + '">'
                + '<div style="display:flex;align-items:flex-start;gap:12px">'
                  + '<span style="width:10px;height:10px;border-radius:50%;margin-top:6px;background:' + severity.dot + ';box-shadow:0 0 0 4px ' + severity.bg + '"></span>'
                  + '<div style="flex:1;min-width:0">'
                    + '<div style="display:flex;align-items:center;gap:7px;flex-wrap:wrap;margin-bottom:6px">'
                      + '<span style="font-family:monospace;font-size:10px;font-weight:800;color:var(--text-tertiary)">' + safeHtml(alertItem.id) + '</span>'
                      + '<span style="padding:3px 8px;border-radius:999px;background:' + module.bg + ';color:' + module.color + ';font-size:10px;font-weight:800"><i class="ph ' + module.icon + '"></i> ' + safeHtml(module.label) + '</span>'
                      + '<span style="padding:3px 8px;border-radius:999px;background:' + status.bg + ';color:' + status.color + ';font-size:10px;font-weight:800">' + safeHtml(alertItem.status || '미처리') + '</span>'
                      + '<span style="margin-left:auto;font-size:10px;color:var(--text-tertiary)">' + safeHtml(elapsed(alertItem.ts)) + '</span>'
                    + '</div>'
                    + '<div style="font-size:14px;font-weight:800;color:var(--text-primary);margin-bottom:4px">' + safeHtml(alertItem.title || '알림') + '</div>'
                    + '<div style="font-size:12px;line-height:1.6;color:var(--text-secondary)">' + safeHtml(alertItem.content || '') + '</div>'
                    + (alertItem.dueAt ? '<div style="margin-top:7px;font-size:11px;font-weight:700;color:' + severity.color + '"><i class="ph ph-calendar-blank"></i> 기한 ' + safeHtml(alertItem.dueAt) + '</div>' : '')
                    + actionButtons
                  + '</div>'
                + '</div>'
              + '</article>';
            }).join('');

            document.querySelectorAll('.unified-action').forEach(function (button) {
              button.addEventListener('click', async function () {
                var alertItem = alerts.find(function (item) { return item.id === button.dataset.id; });
                if (!alertItem) return;
                if (button.dataset.action === 'open') {
                  window.location.assign(alertItem.actionUrl);
                  return;
                }
                button.disabled = true;
                var nextStatus = button.dataset.action === 'complete' ? '완료' : '무시';
                try {
                  var result = await window.API.updateAlertStatus(alertItem.id, nextStatus);
                  if (result && result.success === false) throw new Error(result.error || '알림 상태 변경 실패');
                  alertItem.status = nextStatus;
                  renderList();
                } catch (error) {
                  button.disabled = false;
                  window.showToast(error.message || '알림 상태를 변경하지 못했습니다.', true);
                }
              });
            });
          }

          document.querySelectorAll('.unified-severity').forEach(function (button) {
            if (button.dataset.severity === state.severity) button.classList.add('btn-primary');
            button.addEventListener('click', function () {
              state.severity = button.dataset.severity;
              document.querySelectorAll('.unified-severity').forEach(function (item) { item.classList.remove('btn-primary'); });
              button.classList.add('btn-primary');
              renderList();
            });
          });
          moduleSelect.addEventListener('change', function () { state.module = moduleSelect.value; renderList(); });
          pendingCheck.addEventListener('change', function () { state.pending = pendingCheck.checked; renderList(); });
          document.getElementById('unified-alert-refresh').addEventListener('click', renderUnifiedAlerts);
          renderList();
        } catch (error) {
          renderError('통합 알림 센터를 불러오지 못했습니다: ' + error.message);
          console.error('[renderUnifiedAlerts]', error);
        }
      }

      // ── SAFETY ──────────────────────────────────────────
      async function renderSafety() {
        pageContainer.innerHTML = skeleton();
        try {
          var safetyStorageKey = 'smart_ai_safety_work_items_v2';
          var selectedWorkId = window._safetySelectedWorkId || null;
          var currentFilter = window._safetyFilter || 'all';

          var CP1252_MAP = {
            '€': 0x80, '‚': 0x82, 'ƒ': 0x83, '„': 0x84, '…': 0x85, '†': 0x86, '‡': 0x87,
            'ˆ': 0x88, '‰': 0x89, 'Š': 0x8A, '‹': 0x8B, 'Œ': 0x8C, 'Ž': 0x8E,
            '‘': 0x91, '’': 0x92, '“': 0x93, '”': 0x94, '•': 0x95, '–': 0x96, '—': 0x97,
            '˜': 0x98, '™': 0x99, 'š': 0x9A, '›': 0x9B, 'œ': 0x9C, 'ž': 0x9E, 'Ÿ': 0x9F
          };

          function repairMojibake(text) {
            if (!text || typeof text !== 'string') return text;
            if (!/[ÃÂâ€ðŸìíëêÌÍÎÏÐÑÒÓÔÕÖØÙÚÛÜÝÞß]/.test(text)) return text;
            try {
              var bytes = [];
              for (var i = 0; i < text.length; i++) {
                var ch = text[i];
                var code = ch.charCodeAt(0);
                if (CP1252_MAP[ch] !== undefined) {
                  bytes.push(CP1252_MAP[ch]);
                } else if (code <= 255) {
                  bytes.push(code);
                } else {
                  return text;
                }
              }
              var decoded = new TextDecoder('utf-8', { fatal: false }).decode(new Uint8Array(bytes));
              if (!decoded || decoded.indexOf('\uFFFD') !== -1) return text;
              return decoded;
            } catch (e) {
              return text;
            }
          }

          function repairObject(obj) {
            if (obj === null || obj === undefined) return obj;
            if (typeof obj === 'string') {
              return repairMojibake(obj);
            }
            if (Array.isArray(obj)) {
              return obj.map(function(item) { return repairObject(item); });
            }
            if (typeof obj === 'object') {
              var newObj = {};
              for (var key in obj) {
                if (obj.hasOwnProperty(key)) {
                  newObj[key] = repairObject(obj[key]);
                }
              }
              return newObj;
            }
            return obj;
          }

          // 데모 카드 시드는 폐기됨(2026-07-16 정리) — 빈 서버는 빈 목록으로 시작한다.
          var DEMO_SAFETY_IDS = ['WRK-2605-001', 'WRK-2605-002', 'WRK-2605-003'];
          function defaultSafetyItems() {
            return [];
          }
          function stripDemoSafetyItems(items) {
            if (!Array.isArray(items)) return [];
            return items.filter(function(it) { return it && DEMO_SAFETY_IDS.indexOf(it.id) < 0; });
          }

          function loadSafetyItemsOffline() {
            try {
              var raw = localStorage.getItem(safetyStorageKey);
              if (raw) {
                return stripDemoSafetyItems(JSON.parse(raw));
              }
              var legacyRaw = localStorage.getItem('smart_ai_safety_work_items_v1');
              if (legacyRaw) {
                var legacyData = JSON.parse(legacyRaw);
                if (Array.isArray(legacyData)) {
                  var repairedData = stripDemoSafetyItems(repairObject(legacyData));
                  localStorage.setItem(safetyStorageKey, JSON.stringify(repairedData));
                  return repairedData;
                }
              }
            } catch (e) {}
            return defaultSafetyItems();
          }

          // Server is the source of truth (TBM signatures / close reports are legal records).
          // localStorage is kept only as an offline cache + fallback.
          async function loadSafetyItems() {
            if (window.apiCache) { delete window.apiCache['api_getSafetyWorkItems[]']; }
            try {
              var res = await gsRun('api_getSafetyWorkItems', [], null);
              if (res && res.success && Array.isArray(res.items)) {
                // 정리 마이그레이션이 아직 안 돈 서버(백업 복원 등)에서 데모 카드가 부활하지 않게 서버 응답도 필터.
                res.items = stripDemoSafetyItems(res.items);
                if (res.items.length === 0) {
                  // First run with an empty server: migrate any local-only items up.
                  var local = loadSafetyItemsOffline();
                  if (Array.isArray(local) && local.length) {
                    gsRun('api_saveSafetyWorkItems', [local]).catch(function(){});
                    return local;
                  }
                }
                localStorage.setItem(safetyStorageKey, JSON.stringify(res.items));
                return res.items;
              }
            } catch (e) {}
            return loadSafetyItemsOffline();
          }

          var safetyItems = await loadSafetyItems();

          function saveSafetyItems() {
            localStorage.setItem(safetyStorageKey, JSON.stringify(safetyItems));
            if (window.apiCache) { delete window.apiCache['api_getSafetyWorkItems[]']; }
            try { gsRun('api_saveSafetyWorkItems', [safetyItems]).catch(function(){}); } catch (e) {}
          }

          function esc(v) {
            return String(v == null ? '' : v).replace(/[&<>"']/g, function(ch) {
              return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch];
            });
          }

          function selectedItem() {
            return safetyItems.find(function(w){ return w.id === selectedWorkId; }) || safetyItems[0];
          }

          function badge(text) {
            var ok = ['승인완료','완료','확정완료','조치완료'].indexOf(text) !== -1;
            var warn = ['검토중','마감대기','추천완료','조치중','서명중','진행중'].indexOf(text) !== -1;
            var color = ok ? 'var(--status-success)' : warn ? 'var(--status-warning)' : 'var(--text-tertiary)';
            var bg = ok ? 'rgba(16,185,129,.12)' : warn ? 'rgba(245,158,11,.12)' : 'var(--bg-surface-elevated)';
            return '<span style="display:inline-flex;align-items:center;padding:2px 8px;border-radius:10px;background:'+bg+';color:'+color+';font-size:10px;font-weight:700">'+esc(text)+'</span>';
          }

          function bar(v) {
            v = Math.max(0, Math.min(100, Number(v) || 0));
            return '<div class="progress-wrapper"><div class="progress-bar"><div class="progress-fill" style="width:'+v+'%;background:var(--brand-primary)"></div></div><div class="progress-text">'+v+'%</div></div>';
          }

          function nextAction(w) {
            if (w.planStatus === '미생성' || w.planStatus === '초안' || w.planStatus === '수정필요') return 'AI 계획서 생성';
            if (w.planStatus === '검토중') return '승인';
            if (w.tbmStatus === '대기') return 'TBM 시작';
            if (w.tbmStatus === '진행중' || w.tbmStatus === '서명중') return '서명/완료';
            if (w.closeStatus !== '저장완료' && w.closeStatus !== '완료') return '작업 마감';
            if (w.progressStatus !== '확정완료') return '공정 확정';
            return '기록 보기';
          }

          function filterItems() {
            return safetyItems.filter(function(w) {
              if (currentFilter === 'all') return true;
              if (currentFilter === 'plan') return w.planStatus !== '승인완료';
              if (currentFilter === 'tbm') return w.planStatus === '승인완료' && w.tbmStatus !== '완료';
              if (currentFilter === 'close') return w.tbmStatus === '완료' && w.closeStatus !== '완료' && w.closeStatus !== '저장완료';
              if (currentFilter === 'progress') return w.closeStatus === '저장완료' && w.progressStatus !== '확정완료';
              if (currentFilter === 'issue') return (w.issues || []).some(function(i){ return i.status !== '완료' && i.status !== '조치완료'; });
              if (currentFilter === 'done') return w.progressStatus === '확정완료';
              return true;
            });
          }

          function counts() {
            var total = safetyItems.length;
            var plans = safetyItems.filter(function(w){ return w.planStatus === '승인완료'; }).length;
            var tbm = safetyItems.filter(function(w){ return w.tbmStatus === '완료'; }).length;
            var progressWait = safetyItems.filter(function(w){ return w.progressStatus === '추천완료'; }).length;
            var issues = safetyItems.reduce(function(sum,w){ return sum + (w.issues || []).filter(function(i){ return i.status !== '완료' && i.status !== '조치완료'; }).length; }, 0);
            return {total:total, plans:plans, tbm:tbm, progressWait:progressWait, issues:issues};
          }

          // 안전관리 전체 초기화 — 새 프로젝트 시작 시 화면을 깨끗이 비운다.
          // 서버 삭제 + 오프라인 캐시(localStorage)까지 비운다: 캐시를 안 비우면 다음 로드에서
          // 삭제분이 서버로 재업로드돼 되살아난다(사용자가 겪은 "또 생김"의 원인).
          window.clearSafetyWork = async function() {
            if (!confirm('현재 안전관리의 모든 작업 카드(AI 계획서 · TBM 서명 · 이슈 포함)를 삭제하고 처음부터 시작합니다.\n되돌릴 수 없습니다. 진행할까요?')) return;
            var site = window.currentSiteId || 'ALL';
            try {
              var res = await gsRun('api_clearSafetyWork', [site], []);
              try { localStorage.removeItem('smart_ai_safety_work_items_v2'); localStorage.removeItem('smart_ai_safety_work_items_v1'); } catch (e) {}
              if (window.apiCache) { Object.keys(window.apiCache).forEach(function(k) { if (k.indexOf('api_getSafetyWorkItems') >= 0) delete window.apiCache[k]; }); }
              window._safetySelectedWorkId = null;
              var d = (res && res.deleted) || {};
              alert('✅ 초기화 완료: 작업카드 ' + (d.cards || 0) + '건 삭제 (서명 ' + (d.signatures || 0) + ' · 이슈 ' + (d.issues || 0) + ')');
              renderSafety();
            } catch (e) { alert('❌ 초기화 실패: ' + (e && e.message ? e.message : e)); }
          };

          function renderSafetyShell() {
            var c = counts();
            if (alertBadge) alertBadge.textContent = c.issues;
            pageContainer.innerHTML =
              '<div class="header-section"><div>'
              +'<h1 class="page-title">AI 작업안전관리</h1>'
              +'<p class="page-subtitle">작업내용 입력 → 안전 작업 계획서 생성 → TBM/서명 → 작업 마감 → AI 공정율 추천</p>'
              +'</div><div class="action-row">'
              +'<button class="btn-secondary" onclick="openMasterSheet()"><i class="ph ph-table"></i> 마스터 시트</button>'
              +'<button class="btn-secondary" onclick="window.clearSafetyWork()" style="border-color:rgba(239,68,68,0.4);color:#ef4444"><i class="ph ph-trash"></i> 전체 초기화</button>'
              +'<button class="btn-primary" id="safety-new-work-btn"><i class="ph ph-plus"></i> 오늘 작업 등록</button>'
              +'</div></div>'
              +'<div class="kpi-row" style="grid-template-columns:repeat(5,1fr)" id="safety-kpis"></div>'
              +'<div class="tab-nav" id="safety-tabs">'
              +'<button class="tab-btn active" data-tab="s-today"><i class="ph ph-calendar-check"></i> 오늘의 작업</button>'
              +'<button class="tab-btn" data-tab="s-ai-plan"><i class="ph ph-sparkle"></i> AI 계획서</button>'
              +'<button class="tab-btn" data-tab="s-tbm"><i class="ph ph-signature"></i> TBM / 서명</button>'
              +'<button class="tab-btn" data-tab="s-close"><i class="ph ph-chart-pie-slice"></i> 작업 마감 / 공정</button>'
              +'<button class="tab-btn" data-tab="s-issues"><i class="ph ph-warning-circle"></i> 이슈</button>'
              +'<button class="tab-btn" data-tab="s-records"><i class="ph ph-folder-open"></i> 프로젝트 기록</button>'
              +'</div>'
              +'<div id="s-today" class="tab-content" style="display:block"></div>'
              +'<div id="s-ai-plan" class="tab-content" style="display:none"></div>'
              +'<div id="s-tbm" class="tab-content" style="display:none"></div>'
              +'<div id="s-close" class="tab-content" style="display:none"></div>'
              +'<div id="s-issues" class="tab-content" style="display:none"></div>'
              +'<div id="s-records" class="tab-content" style="display:none"></div>'
              +'<div id="safety-modal-root"></div>';

            document.querySelectorAll('#safety-tabs .tab-btn').forEach(function(btn){
              btn.addEventListener('click', function(){
                document.querySelectorAll('#safety-tabs .tab-btn').forEach(function(b){ b.classList.remove('active'); });
                btn.classList.add('active');
                document.querySelectorAll('#page-container .tab-content').forEach(function(el){ el.style.display = 'none'; });
                document.getElementById(btn.getAttribute('data-tab')).style.display = 'block';
                renderAllSafetyTabs();
              });
            });
            document.getElementById('safety-new-work-btn').addEventListener('click', openNewWorkModal);
            renderAllSafetyTabs();
          }

          function renderKpis() {
            var c = counts();
            document.getElementById('safety-kpis').innerHTML =
              '<div class="kpi-card" style="border-left:3px solid var(--brand-primary)"><div class="kpi-label"><i class="ph ph-briefcase"></i> 오늘 진행 작업</div><div class="kpi-value" style="color:var(--brand-primary)">'+c.total+'</div><div class="kpi-meta">단기 프로젝트 작업 카드</div></div>'
              +'<div class="kpi-card" style="border-left:3px solid var(--status-success)"><div class="kpi-label"><i class="ph ph-shield-check"></i> 안전계획 승인</div><div class="kpi-value" style="color:var(--status-success)">'+c.plans+' / '+c.total+'</div><div class="kpi-meta">PHA · PTP · TBM 초안 포함</div></div>'
              +'<div class="kpi-card" style="border-left:3px solid #8b5cf6"><div class="kpi-label"><i class="ph ph-users-three"></i> TBM 완료</div><div class="kpi-value" style="color:#8b5cf6">'+c.tbm+' / '+c.total+'</div><div class="kpi-meta">작업자 서명 기준</div></div>'
              +'<div class="kpi-card" style="border-left:3px solid var(--status-warning)"><div class="kpi-label"><i class="ph ph-chart-line-up"></i> 공정 반영 대기</div><div class="kpi-value" style="color:var(--status-warning)">'+c.progressWait+'</div><div class="kpi-meta">AI 추천 후 관리자 확정</div></div>'
              +'<div class="kpi-card" style="border-left:3px solid var(--status-danger)"><div class="kpi-label"><i class="ph ph-warning"></i> 미조치 이슈</div><div class="kpi-value" style="color:var(--status-danger)">'+c.issues+'</div><div class="kpi-meta">마감 전 조치 필요</div></div>';
          }

          function renderTodayTab() {
            var rows = filterItems().map(function(w){
              var selected = w.id === selectedWorkId ? 'background:rgba(37,99,235,.06)' : '';
              return '<tr style="cursor:pointer;'+selected+'" onclick="window._safetySelectWork(\''+w.id+'\')">'
                +'<td class="cell-mono">'+esc(w.id)+'</td>'
                +'<td><div class="cell-primary">'+esc(w.title)+'</div><div style="font-size:10px;color:var(--text-tertiary);margin-top:3px">'+esc(w.project)+' · '+esc(w.site)+'</div></td>'
                +'<td style="text-align:center">'+esc(w.crew)+'명</td><td>'+badge(w.planStatus)+'</td><td>'+badge(w.tbmStatus)+'</td><td>'+badge(w.closeStatus)+'</td>'
                +'<td style="min-width:150px">'+bar(w.progress)+'</td><td class="cell-mono">'+esc(w.due)+'</td>'
                +'<td><div style="display:flex;gap:4px;align-items:center;justify-content:flex-end">'
                +'<button class="btn-secondary safety-next-btn" data-id="'+esc(w.id)+'" style="padding:4px 8px;font-size:11px">'+esc(nextAction(w))+'</button>'
                +'<button class="icon-btn" title="작업 수정" onclick="event.stopPropagation(); window._safetyEditWork(\''+esc(w.id)+'\')" style="padding:4px 6px"><i class="ph ph-pencil-simple"></i></button>'
                +'<button class="icon-btn" title="작업 삭제" onclick="event.stopPropagation(); window._safetyDeleteWork(\''+esc(w.id)+'\')" style="padding:4px 6px;color:var(--status-danger)"><i class="ph ph-trash"></i></button>'
                +'</div></td></tr>';
            }).join('');
            document.getElementById('s-today').innerHTML =
              '<div style="display:grid;grid-template-columns:1.45fr .9fr;gap:16px">'
              +'<div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-list-checks"></i> 오늘 작업 흐름</div>'
              +'<select id="safety-filter" class="search-inline" style="width:180px"><option value="all">전체</option><option value="plan">계획서 미완료</option><option value="tbm">TBM 대기</option><option value="close">마감 대기</option><option value="progress">공정 반영 대기</option><option value="issue">미조치 있음</option><option value="done">완료</option></select></div>'
              +'<div class="panel-body"><table class="data-table"><thead><tr><th>ID</th><th>작업내용</th><th>인원</th><th>계획서</th><th>TBM</th><th>마감</th><th>공정율</th><th>기한</th><th>다음</th></tr></thead><tbody>'+(rows || '<tr><td colspan="9" style="text-align:center;padding:28px;color:var(--text-tertiary)">해당 조건의 작업이 없습니다.</td></tr>')+'</tbody></table></div></div>'
              +'<div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-clock-countdown"></i> 오늘 해야 할 일</div></div><div class="panel-body padded" id="safety-next-list"></div></div></div>';
            document.getElementById('safety-filter').value = currentFilter;
            document.getElementById('safety-filter').addEventListener('change', function(){ currentFilter = this.value; window._safetyFilter = currentFilter; renderAllSafetyTabs(); });
            document.querySelectorAll('.safety-next-btn').forEach(function(btn){
              btn.addEventListener('click', function(e){ e.stopPropagation(); window._safetySelectWork(btn.getAttribute('data-id')); goNextStep(selectedItem()); });
            });
            renderNextList();
          }

          function renderNextList() {
            var items = safetyItems.map(function(w){
              return '<div style="padding:10px 0;border-bottom:1px solid var(--border-subtle);cursor:pointer" onclick="window._safetySelectWork(\''+w.id+'\'); window._safetyGoNext(\''+w.id+'\')">'
                +'<div style="font-weight:700;font-size:12px;color:var(--brand-primary)">'+esc(w.project)+' · '+esc(nextAction(w))+'</div>'
                +'<div style="font-size:11px;color:var(--text-tertiary);margin-top:3px">'+esc(w.title)+'</div></div>';
            }).join('');
            var el = document.getElementById('safety-next-list');
            if (el) el.innerHTML = items;
          }

          function renderPlanTab() {
            var w = selectedItem();
            document.getElementById('s-ai-plan').innerHTML =
              '<div style="display:grid;grid-template-columns:420px 1fr;gap:16px">'
              +'<div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-pencil-simple-line"></i> 작업내용 입력</div>'+badge(w.planStatus)+'</div><div class="panel-body padded">'
              +'<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:6px">프로젝트 / 장소</label><input id="ai-project-input" class="search-inline" style="width:100%;margin-bottom:10px" value="'+esc(w.project+' / '+w.site)+'">'
              +'<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:6px">작업내용</label><textarea id="ai-work-input" style="width:100%;height:138px;background:var(--bg-base);border:1px solid var(--border-subtle);border-radius:6px;color:var(--text-primary);font-family:var(--font-base);font-size:12px;padding:10px;resize:vertical">'+esc(w.workText)+'</textarea>'
              +'<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:10px"><input id="ai-qty-input" class="search-inline" style="width:100%" value="'+esc(w.qty)+'"><select id="ai-unit-input" class="search-inline" style="width:100%"><option '+(w.unit==='m'?'selected':'')+'>m</option><option '+(w.unit==='ea'?'selected':'')+'>ea</option><option '+(w.unit==='%'?'selected':'')+'>%</option><option '+(w.unit==='단계'?'selected':'')+'>단계</option></select></div>'
              +'<button class="btn-primary" id="ai-generate-plan" style="width:100%;margin-top:14px"><i class="ph ph-sparkle"></i> AI 안전계획 생성</button></div></div>'
              +'<div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-file-text"></i> PHA · PTP · TBM 초안</div><span style="font-size:10px;color:var(--status-warning);font-weight:700">현장 책임자 확인 필요</span></div><div class="panel-body padded" id="ai-plan-preview"></div></div></div>';
            document.getElementById('ai-generate-plan').addEventListener('click', function(){ generatePlan(w.id); });
            renderPlanPreview(w);
          }

          function safetyPlanBody(w) {
            var p = w.aiPlan;
            if (!p) {
              return '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px"><div><div style="font-size:12px;font-weight:700;margin-bottom:6px;color:var(--brand-primary)">PHA 위험성평가</div><div style="font-size:12px;color:var(--text-tertiary);line-height:1.8">「AI 안전계획 생성」을 누르면 공종·위험도 기반으로 위험성평가·PTP·필수 PPE·작업허가·폭염/환경·TBM 주제가 생성됩니다.</div></div><div><div style="font-size:12px;font-weight:700;margin-bottom:6px;color:var(--status-success)">PTP 작업 전 계획</div><div style="font-size:12px;color:var(--text-tertiary)">생성 대기 중</div></div></div>';
            }
            function chips(arr, color){ return (arr||[]).map(function(x){ return '<span style="display:inline-block;padding:3px 8px;margin:2px;border-radius:12px;background:'+color+'22;color:'+color+';font-size:11px">'+esc(x)+'</span>'; }).join(''); }
            function riskColor(lv){ return lv==='상'?'var(--status-danger)':lv==='중'?'var(--status-warning)':'var(--status-success)'; }
            var hazardRows = (p.hazards||[]).map(function(h){ return '<tr><td style="font-size:12px">'+esc(h.hazard)+'</td><td><span style="color:'+riskColor(h.risk_level)+';font-weight:700;font-size:11px">'+esc(h.risk_level)+'</span></td><td style="font-size:12px;color:var(--text-secondary)">'+esc(h.control)+'</td></tr>'; }).join('');
            var ptp = (p.ptp_steps||[]).map(function(s){ return '<li>'+esc(s)+'</li>'; }).join('');
            var tbm = (p.tbm_topics||[]).map(function(s){ return '<li>'+esc(s)+'</li>'; }).join('');
            return ''
              + (p.summary ? '<div style="padding:10px 12px;background:var(--bg-subtle);border-radius:8px;font-size:12px;color:var(--text-secondary);margin-bottom:12px"><b style="color:var(--text-primary)">요약:</b> '+esc(p.summary)+'</div>' : '')
              + '<div style="font-size:12px;font-weight:700;margin-bottom:6px;color:var(--brand-primary)">PHA 위험성평가</div><table class="data-table" style="margin-bottom:14px"><thead><tr><th>위험요인</th><th>위험도</th><th>대책</th></tr></thead><tbody>'+(hazardRows||'<tr><td colspan="3" style="color:var(--text-tertiary)">-</td></tr>')+'</tbody></table>'
              + '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px"><div><div style="font-size:12px;font-weight:700;margin-bottom:6px;color:var(--status-success)">PTP 작업 전 단계</div><ol style="margin:0;padding-left:18px;font-size:12px;line-height:1.8;color:var(--text-secondary)">'+ptp+'</ol></div><div><div style="font-size:12px;font-weight:700;margin-bottom:6px;color:#a78bfa">TBM 토의 주제</div><ul style="margin:0;padding-left:18px;font-size:12px;line-height:1.8;color:var(--text-secondary)">'+tbm+'</ul></div></div>'
              + '<div style="margin-top:12px;font-size:12px;font-weight:700;color:var(--text-secondary)">필수 보호구</div><div style="margin:4px 0">'+chips(p.required_ppe, '#3b82f6')+'</div>'
              + ((p.permits&&p.permits.length) ? '<div style="margin-top:8px;font-size:12px;font-weight:700;color:var(--text-secondary)">필요 허가(PTW)</div><div style="margin:4px 0">'+chips(p.permits, '#f59e0b')+'</div>' : '')
              + ((p.heat_environment&&p.heat_environment.length) ? '<div style="margin-top:12px;padding:10px 12px;background:rgba(245,158,11,.10);border-left:3px solid #f59e0b;border-radius:6px"><div style="font-size:12px;font-weight:700;color:#f59e0b;margin-bottom:4px"><i class="ph ph-thermometer-hot"></i> 폭염·환경 대책</div><ul style="margin:0;padding-left:18px;font-size:12px;line-height:1.8;color:var(--text-secondary)">'+(p.heat_environment||[]).map(function(s){return '<li>'+esc(s)+'</li>';}).join('')+'</ul></div>' : '')
              + (p.key_risk ? '<div style="margin-top:12px;padding:10px 12px;background:rgba(239,68,68,.08);border-left:3px solid var(--status-danger);border-radius:6px;font-size:12px;color:var(--text-primary)"><b>핵심 위험:</b> '+esc(p.key_risk)+'</div>' : '');
          }

          function renderPlanPreview(w) {
            var el = document.getElementById('ai-plan-preview');
            if (!el) return;
            el.innerHTML =
              '<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px;margin-bottom:14px"><div style="padding:10px;background:var(--bg-subtle);border-radius:8px"><div style="font-size:10px;color:var(--text-tertiary)">작업명</div><div style="font-weight:700;font-size:12px;margin-top:4px">'+esc(w.title)+'</div></div><div style="padding:10px;background:var(--bg-subtle);border-radius:8px"><div style="font-size:10px;color:var(--text-tertiary)">예정 작업량</div><div style="font-weight:700;font-size:12px;margin-top:4px">'+esc(w.qty)+' '+esc(w.unit)+'</div></div><div style="padding:10px;background:rgba(245,158,11,.08);border-radius:8px"><div style="font-size:10px;color:var(--status-warning)">승인 상태</div><div style="font-weight:700;font-size:12px;margin-top:4px;color:var(--status-warning)">'+esc(w.planStatus)+'</div></div></div>'
              + safetyPlanBody(w)
              +'<div style="display:flex;gap:8px;margin-top:14px;flex-wrap:wrap"><button class="btn-secondary" id="edit-plan-btn" '+(w.aiPlan ? '' : 'disabled')+' title="AI 추천을 현장에 맞게 수정"><i class="ph ph-pencil-simple"></i> 계획 편집</button><button class="btn-secondary" id="ptw-btn" title="화기·고소·밀폐·전기 LOTO 등 작업허가서 발행·서명"><i class="ph ph-shield-check"></i> 작업허가서</button><button class="btn-primary" id="approve-plan-btn" '+(w.planStatus === '승인완료' ? 'disabled' : '')+'><i class="ph ph-check-circle"></i> 승인</button><button class="btn-secondary" id="reject-plan-btn"><i class="ph ph-x-circle"></i> 반려</button><button class="btn-secondary" id="save-plan-draft-btn"><i class="ph ph-floppy-disk"></i> 초안 저장</button></div>';
            document.getElementById('edit-plan-btn').addEventListener('click', function(){ if (w.aiPlan) window.openSafetyPlanEdit(w.id); });
            document.getElementById('ptw-btn').addEventListener('click', function(){ window.openPtwModal(w.id); });
            document.getElementById('approve-plan-btn').addEventListener('click', function(){ updateWork(w.id, {planStatus:'승인완료', tbmStatus: w.tbmStatus === '대기' ? '대기' : w.tbmStatus}); switchTab('s-tbm'); });
            document.getElementById('reject-plan-btn').addEventListener('click', function(){ updateWork(w.id, {planStatus:'수정필요'}); });
            document.getElementById('save-plan-draft-btn').addEventListener('click', function(){ updateWork(w.id, {planStatus:'초안'}); });
          }

          window.openSafetyPlanEdit = function(workCode) {
            var item = (safetyItems || []).filter(function(c){ return c.id === workCode; })[0];
            var p = (item && item.aiPlan) || {};
            var root = document.getElementById('safety-modal-root');
            function lines(arr){ return (arr || []).join('\n'); }
            function hazRow(h){ h = h || {}; return '<div class="sp-haz-row" style="display:grid;grid-template-columns:1fr 64px 1fr 28px;gap:6px;margin-bottom:6px;align-items:center">' +
              '<input class="wbs-edit-field sp-haz" placeholder="위험요인" value="' + esc(h.hazard || '') + '">' +
              '<select class="wbs-edit-field sp-risk">' + ['상','중','하'].map(function(r){ return '<option' + (h.risk_level === r ? ' selected' : '') + '>' + r + '</option>'; }).join('') + '</select>' +
              '<input class="wbs-edit-field sp-ctrl" placeholder="대책" value="' + esc(h.control || '') + '">' +
              '<button type="button" class="sp-haz-del" style="background:none;border:none;color:var(--status-danger);cursor:pointer;font-size:18px;line-height:1">&times;</button></div>'; }
            var LBL = 'font-size:12px;color:var(--text-primary);font-weight:600;display:block;margin:12px 0 5px';

            root.innerHTML =
              '<div style="position:fixed;inset:0;background:rgba(0,0,0,.7);z-index:10001;display:flex;align-items:center;justify-content:center;padding:20px">' +
              '<div class="panel" style="width:720px;max-width:96vw;max-height:90vh;margin:0;display:flex;flex-direction:column">' +
              '<div class="panel-header"><div class="panel-title"><i class="ph ph-pencil-simple"></i> AI 안전계획 편집</div><button id="sp-close" class="icon-btn"><i class="ph ph-x"></i></button></div>' +
              '<div class="panel-body padded" style="overflow-y:auto">' +
                '<div style="font-size:11px;color:var(--text-tertiary)">AI 추천을 현장 상황에 맞게 수정하세요. 위험요인은 행 추가/삭제, 목록은 한 줄에 하나씩.</div>' +
                '<label style="' + LBL + '">요약</label>' +
                '<input id="sp-summary" class="wbs-edit-field" value="' + esc(p.summary || '') + '">' +
                '<label style="' + LBL + '">위험요인 · 위험도 · 대책 (PHA)</label>' +
                '<div id="sp-haz-list">' + ((p.hazards && p.hazards.length ? p.hazards : [{}]).map(hazRow).join('')) + '</div>' +
                '<button type="button" id="sp-haz-add" class="btn-secondary" style="padding:5px 10px;font-size:12px"><i class="ph ph-plus"></i> 위험 추가</button>' +
                '<label style="' + LBL + '">필수 PPE (한 줄에 하나)</label><textarea id="sp-ppe" class="wbs-edit-field" style="height:70px;resize:vertical">' + esc(lines(p.required_ppe)) + '</textarea>' +
                '<label style="' + LBL + '">작업허가 PTW (한 줄에 하나)</label><textarea id="sp-permits" class="wbs-edit-field" style="height:58px;resize:vertical">' + esc(lines(p.permits)) + '</textarea>' +
                '<label style="' + LBL + '">폭염 · 환경 대책 (한 줄에 하나)</label><textarea id="sp-heat" class="wbs-edit-field" style="height:58px;resize:vertical">' + esc(lines(p.heat_environment)) + '</textarea>' +
                '<label style="' + LBL + '">PTP 작업 전 단계 (한 줄에 하나)</label><textarea id="sp-ptp" class="wbs-edit-field" style="height:70px;resize:vertical">' + esc(lines(p.ptp_steps)) + '</textarea>' +
                '<label style="' + LBL + '">TBM 주제 (한 줄에 하나)</label><textarea id="sp-tbm" class="wbs-edit-field" style="height:58px;resize:vertical">' + esc(lines(p.tbm_topics)) + '</textarea>' +
                '<label style="' + LBL + '">핵심 위험</label><input id="sp-keyrisk" class="wbs-edit-field" value="' + esc(p.key_risk || '') + '">' +
              '</div>' +
              '<div style="display:flex;gap:8px;padding:14px 16px;border-top:1px solid var(--border-default)">' +
                '<button id="sp-cancel" class="btn-secondary" style="flex:1">취소</button>' +
                '<button id="sp-save" class="btn-secondary" style="flex:1"><i class="ph ph-floppy-disk"></i> 저장</button>' +
                '<button id="sp-save-approve" class="btn-primary" style="flex:1;background:#7c3aed"><i class="ph ph-check-circle"></i> 저장 후 승인</button>' +
              '</div></div></div>';

            function close(){ root.innerHTML = ''; }
            root.querySelector('#sp-close').addEventListener('click', close);
            root.querySelector('#sp-cancel').addEventListener('click', close);
            root.querySelector('#sp-haz-add').addEventListener('click', function(){
              var d = document.createElement('div'); d.innerHTML = hazRow({}); root.querySelector('#sp-haz-list').appendChild(d.firstChild);
            });
            root.querySelector('#sp-haz-list').addEventListener('click', function(e){
              var b = e.target.closest ? e.target.closest('.sp-haz-del') : null;
              if (b) b.parentNode.remove();
            });

            function collect(){
              function txtLines(id){ return root.querySelector(id).value.split('\n').map(function(s){ return s.trim(); }).filter(Boolean); }
              var hazards = Array.prototype.slice.call(root.querySelectorAll('.sp-haz-row')).map(function(row){
                return { hazard: row.querySelector('.sp-haz').value.trim(), risk_level: row.querySelector('.sp-risk').value, control: row.querySelector('.sp-ctrl').value.trim() };
              }).filter(function(h){ return h.hazard || h.control; });
              return {
                summary: root.querySelector('#sp-summary').value.trim(), hazards: hazards,
                required_ppe: txtLines('#sp-ppe'), permits: txtLines('#sp-permits'), heat_environment: txtLines('#sp-heat'),
                ptp_steps: txtLines('#sp-ptp'), tbm_topics: txtLines('#sp-tbm'), key_risk: root.querySelector('#sp-keyrisk').value.trim()
              };
            }
            async function persist(approve){
              var btns = root.querySelectorAll('button'); btns.forEach(function(b){ b.disabled = true; });
              try {
                var res = await gsRun('api_saveSafetyPlan', [workCode, collect(), !!approve], {});
                if (!res || !res.success){ alert('저장 실패: ' + (res && res.error || '오류')); btns.forEach(function(b){ b.disabled = false; }); return; }
                safetyItems = await loadSafetyItems();
                renderAllSafetyTabs();
                close();
                if (approve) switchTab('s-tbm');
              } catch(e){ alert('오류: ' + (e && e.message || e)); btns.forEach(function(b){ b.disabled = false; }); }
            }
            root.querySelector('#sp-save').addEventListener('click', function(){ persist(false); });
            root.querySelector('#sp-save-approve').addEventListener('click', function(){ persist(true); });
          };

          window.openPtwModal = async function(workCode) {
            var root = document.getElementById('safety-modal-root');
            function statusColor(s){ return s === '서명완료' ? '#10b981' : s === '승인' ? '#3b82f6' : s === '취소' ? '#ef4444' : s === '만료' ? '#94a3b8' : '#f59e0b'; }
            async function reload(){
              var res = await gsRun('api_getCardPermits', [workCode], { permits: [] });
              var permits = (res && res.permits) || [];
              var body = root.querySelector('#ptw-body');
              if (!body) return;
              if (!permits.length){ body.innerHTML = '<div style="padding:22px;text-align:center;color:var(--text-tertiary);font-size:13px">발행된 작업허가서가 없습니다.<br>아래 <b>"AI 계획서에서 발행"</b>을 누르면 계획서의 필요 허가(화기·고소·밀폐·전기 LOTO)가 발행됩니다.</div>'; return; }
              body.innerHTML = permits.map(function(p){
                var acts = '';
                if (p.status === '발행') acts += '<button class="ptw-act btn-secondary" data-id="' + p.id + '" data-action="approve" style="padding:4px 10px;font-size:11px">승인</button>';
                if (p.status === '승인') acts += '<button class="ptw-act btn-primary" data-id="' + p.id + '" data-action="sign" style="padding:4px 10px;font-size:11px;background:#10b981">서명</button>';
                if (p.status !== '서명완료' && p.status !== '취소') acts += '<button class="ptw-act btn-secondary" data-id="' + p.id + '" data-action="cancel" style="padding:4px 10px;font-size:11px;color:#ef4444;border-color:rgba(239,68,68,.4)">취소</button>';
                var prec = (p.precautions || []).slice(0, 4).map(function(x){ return '<li>' + esc(x) + '</li>'; }).join('');
                return '<div style="border:1px solid var(--border-default);border-radius:10px;padding:12px;margin-bottom:10px">' +
                  '<div style="display:flex;align-items:center;gap:10px;margin-bottom:6px">' +
                    '<span class="cell-mono" style="font-size:11px;color:var(--text-tertiary)">' + esc(p.permitNo) + '</span>' +
                    '<span style="font-weight:700;font-size:13px;color:var(--text-primary)">' + esc(p.title) + '</span>' +
                    '<span style="margin-left:auto;background:' + statusColor(p.status) + '22;color:' + statusColor(p.status) + ';font-size:11px;font-weight:700;padding:2px 9px;border-radius:10px">' + esc(p.status) + '</span>' +
                  '</div>' +
                  '<div style="font-size:11px;color:var(--text-tertiary);margin-bottom:6px">유효 ' + esc(p.validFrom || '') + (p.validTo && p.validTo !== p.validFrom ? ' ~ ' + esc(p.validTo) : '') + (p.signedBy ? ' · 서명 ' + esc(p.signedBy) : '') + '</div>' +
                  (prec ? '<div style="font-size:11px;font-weight:700;color:var(--text-secondary);margin-bottom:2px">안전 조치</div><ul style="margin:0 0 8px;padding-left:18px;font-size:11px;color:var(--text-secondary);line-height:1.7">' + prec + '</ul>' : '') +
                  '<div style="display:flex;gap:6px">' + acts + '</div>' +
                '</div>';
              }).join('');
              body.querySelectorAll('.ptw-act').forEach(function(btn){
                btn.addEventListener('click', async function(){
                  var action = btn.getAttribute('data-action'); var id = btn.getAttribute('data-id');
                  var signedBy = null;
                  if (action === 'sign'){ signedBy = prompt('서명자(작업 책임자) 이름'); if (signedBy === null) return; }
                  if (action === 'cancel' && !confirm('이 작업허가서를 취소할까요?')) return;
                  btn.disabled = true;
                  var r = await gsRun('api_actPermit', [Number(id), action, signedBy], {});
                  if (!r || !r.success){ alert(r && r.error || '처리 실패'); btn.disabled = false; return; }
                  reload();
                });
              });
            }
            root.innerHTML =
              '<div style="position:fixed;inset:0;background:rgba(0,0,0,.7);z-index:10001;display:flex;align-items:center;justify-content:center;padding:20px">' +
              '<div class="panel" style="width:620px;max-width:96vw;max-height:88vh;margin:0;display:flex;flex-direction:column">' +
              '<div class="panel-header"><div class="panel-title"><i class="ph ph-shield-check"></i> 작업허가서 (PTW)</div><button id="ptw-close" class="icon-btn"><i class="ph ph-x"></i></button></div>' +
              '<div class="panel-body padded" style="overflow-y:auto"><div style="font-size:11px;color:var(--text-tertiary);margin-bottom:10px">발행 → 승인 → 서명완료. 고위험 작업은 서명완료된 허가서가 있어야 착수할 수 있습니다.</div><div id="ptw-body">불러오는 중...</div></div>' +
              '<div style="display:flex;gap:8px;padding:14px 16px;border-top:1px solid var(--border-default)">' +
                '<button id="ptw-close2" class="btn-secondary" style="flex:1">닫기</button>' +
                '<button id="ptw-issue" class="btn-primary" style="flex:1;background:#7c3aed"><i class="ph ph-plus"></i> AI 계획서에서 발행</button>' +
              '</div></div></div>';
            root.querySelector('#ptw-close').addEventListener('click', function(){ root.innerHTML = ''; });
            root.querySelector('#ptw-close2').addEventListener('click', function(){ root.innerHTML = ''; });
            root.querySelector('#ptw-issue').addEventListener('click', async function(){
              var b = this; b.disabled = true;
              var r = await gsRun('api_issuePermitsForCard', [workCode], {});
              b.disabled = false;
              if (!r || !r.success){ alert(r && r.error || '발행 실패'); return; }
              if (r.issued === 0) alert('새로 발행할 허가가 없습니다(이미 발행됨).');
              reload();
            });
            reload();
          };

          function renderTbmTab() {
            var w = selectedItem();
            var canStart = w.planStatus === '승인완료';
            var signRows = (w.signatures || []).map(function(s, idx){
              return '<tr><td class="cell-primary">'+esc(s.name)+'</td><td>'+esc(s.role)+'</td><td class="cell-mono">'+esc(s.time)+'</td><td>'+badge(s.signed ? '완료' : '대기')+'</td><td><button class="btn-secondary sign-worker-btn" data-idx="'+idx+'" style="padding:4px 8px;font-size:11px" '+(!canStart || s.signed ? 'disabled' : '')+'>서명</button></td></tr>';
            }).join('');
            document.getElementById('s-tbm').innerHTML =
              '<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px"><div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-megaphone"></i> TBM 진행 내용</div>'+badge(w.tbmStatus)+'</div><div class="panel-body padded"><div style="font-size:13px;font-weight:700;margin-bottom:8px">'+esc(w.title)+'</div><div style="font-size:12px;color:var(--text-secondary);line-height:1.7">승인된 안전계획서를 기준으로 주요 위험, 작업순서, 보호구, 작업 중지 기준을 공유합니다. 작업자는 내용을 확인한 뒤 서명합니다.</div><div style="display:flex;gap:8px;margin-top:14px"><button class="btn-primary" id="tbm-start-btn" '+(!canStart || w.tbmStatus !== '대기' ? 'disabled' : '')+'>TBM 시작</button><button class="btn-secondary" id="tbm-sign-all-btn" '+(!canStart || w.tbmStatus === '완료' ? 'disabled' : '')+'>전체 서명 처리</button><button class="btn-primary" id="tbm-complete-btn" '+(!canStart || w.signatures.some(function(s){return !s.signed;}) || w.tbmStatus === '완료' ? 'disabled' : '')+'>TBM 완료</button></div></div></div><div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-signature"></i> 작업자 서명</div><button class="btn-secondary" id="add-worker-btn" style="padding:4px 10px;font-size:12px"><i class="ph ph-plus"></i> 작업자 추가</button></div><div class="panel-body"><table class="data-table"><thead><tr><th>작업자</th><th>역할</th><th>확인시간</th><th>서명</th><th></th></tr></thead><tbody>'+signRows+'</tbody></table></div></div></div>';
            document.getElementById('tbm-start-btn').addEventListener('click', function(){ updateWork(w.id, {tbmStatus:'서명중'}); });
            document.getElementById('tbm-sign-all-btn').addEventListener('click', function(){ w.signatures.forEach(function(s){ s.signed = true; s.time = new Date().toTimeString().slice(0,5); }); updateWork(w.id, {tbmStatus:'서명중'}); });
            document.getElementById('tbm-complete-btn').addEventListener('click', function(){ updateWork(w.id, {tbmStatus:'완료', closeStatus:'마감대기'}); switchTab('s-close'); });
            document.getElementById('add-worker-btn').addEventListener('click', function(){ var name = prompt('작업자 이름'); if (!name) return; w.signatures.push({name:name, role:'작업자', signed:false, time:'-'}); updateWork(w.id, {tbmStatus:w.tbmStatus}); });
            document.querySelectorAll('.sign-worker-btn').forEach(function(btn){ btn.addEventListener('click', function(){ var idx = Number(btn.getAttribute('data-idx')); w.signatures[idx].signed = true; w.signatures[idx].time = new Date().toTimeString().slice(0,5); updateWork(w.id, {tbmStatus:'서명중'}); }); });
          }

          function renderCloseTab() {
            var w = selectedItem();
            var canClose = w.tbmStatus === '완료';
            window._closePhotos = [];
            document.getElementById('s-close').innerHTML =
              '<div style="display:grid;grid-template-columns:420px 1fr;gap:16px"><div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-flag-checkered"></i> 작업 마감 입력</div>'+badge(w.closeStatus)+'</div><div class="panel-body padded"><label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:6px">실제 완료내용</label><textarea id="close-work-input" style="width:100%;height:118px;background:var(--bg-base);border:1px solid var(--border-subtle);border-radius:6px;color:var(--text-primary);font-family:var(--font-base);font-size:12px;padding:10px;resize:vertical">'+esc(w.closeText)+'</textarea><div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:10px"><input id="done-qty-input" class="search-inline" style="width:100%" value="'+esc(w.doneQty || 0)+'"><input id="total-qty-input" class="search-inline" style="width:100%" value="'+esc(w.totalQty || w.qty || 0)+'"></div><select id="work-state-input" class="search-inline" style="width:100%;margin-top:10px"><option>일부 완료</option><option>완료</option><option>지연</option><option>중단</option><option>재작업 필요</option></select><div style="margin-top:12px"><label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:6px"><i class="ph ph-camera"></i> 현장 사진 첨부 <span style="color:var(--brand-primary)">(AI 종합분석)</span></label><input id="close-photo-input" type="file" accept="image/*" multiple capture="environment" style="font-size:12px;color:var(--text-secondary);max-width:100%"><div id="close-photo-strip" style="display:flex;flex-wrap:wrap;gap:6px;margin-top:8px"></div><div style="font-size:10px;color:var(--text-tertiary);margin-top:4px">사진을 첨부하고 <b>AI 공정율 분석</b>을 누르면 시공 상태·품질·안전을 함께 분석합니다. (최대 6장)</div></div><div style="display:flex;gap:8px;margin-top:14px"><button class="btn-secondary" id="save-close-btn" '+(!canClose ? 'disabled' : '')+'>마감 저장</button><button class="btn-primary" id="ai-progress-btn" '+(!canClose ? 'disabled' : '')+'>AI 공정율 분석</button></div></div></div><div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-chart-donut"></i> 공정율 추천 및 확정</div>'+badge(w.progressStatus)+'</div><div class="panel-body padded" id="progress-result"></div></div></div>';
            document.getElementById('save-close-btn').addEventListener('click', function(){ saveClose(w.id, false); });
            document.getElementById('ai-progress-btn').addEventListener('click', function(){ saveClose(w.id, true); });
            var photoInput = document.getElementById('close-photo-input');
            if (photoInput) photoInput.addEventListener('change', function(){ handleClosePhotos(this.files); });
            renderProgressResult(w);
          }

          // 첨부 사진을 캔버스로 다운스케일(최대 1600px, JPEG 0.8)해 base64 로 보관 — 전송량 절감.
          function handleClosePhotos(fileList) {
            var files = Array.prototype.slice.call(fileList || []);
            window._closePhotos = window._closePhotos || [];
            files.forEach(function(file){
              if (window._closePhotos.length >= 6) return;
              if (!/^image\//.test(file.type)) return;
              var reader = new FileReader();
              reader.onload = function(e){
                var img = new Image();
                img.onload = function(){
                  var max = 1600, w2 = img.width, h2 = img.height;
                  if (w2 > max || h2 > max) { var r = Math.min(max / w2, max / h2); w2 = Math.round(w2 * r); h2 = Math.round(h2 * r); }
                  var cv = document.createElement('canvas'); cv.width = w2; cv.height = h2;
                  cv.getContext('2d').drawImage(img, 0, 0, w2, h2);
                  var dataUrl = cv.toDataURL('image/jpeg', 0.8);
                  window._closePhotos.push({ data: dataUrl.split(',')[1], mime_type: 'image/jpeg', name: file.name || ('photo' + (window._closePhotos.length + 1)) });
                  renderClosePhotoStrip();
                };
                img.src = e.target.result;
              };
              reader.readAsDataURL(file);
            });
          }

          function renderClosePhotoStrip() {
            var strip = document.getElementById('close-photo-strip');
            if (!strip) return;
            strip.innerHTML = (window._closePhotos || []).map(function(p, i){
              return '<div style="position:relative;width:56px;height:56px;border-radius:6px;overflow:hidden;border:1px solid var(--border-subtle)">'
                + '<img src="data:' + p.mime_type + ';base64,' + p.data + '" style="width:100%;height:100%;object-fit:cover">'
                + '<button onclick="window.removeClosePhoto(' + i + ')" title="삭제" style="position:absolute;top:0;right:0;background:rgba(0,0,0,.6);color:#fff;border:none;width:16px;height:16px;line-height:16px;font-size:11px;cursor:pointer;padding:0">×</button></div>';
            }).join('');
          }
          window.removeClosePhoto = function(i){ (window._closePhotos || []).splice(i, 1); renderClosePhotoStrip(); };

          function aiFlags(title, arr, color) {
            if (!arr || !arr.length) return '';
            return '<div style="margin-top:8px"><div style="font-size:11px;font-weight:700;color:'+color+'">'+title+'</div><ul style="margin:4px 0 0;padding-left:16px">'+arr.map(function(s){ return '<li>'+esc(s)+'</li>'; }).join('')+'</ul></div>';
          }

          function renderProgressResult(w) {
            var el = document.getElementById('progress-result');
            if (!el) return;
            var total = Number(w.totalQty || w.qty || 0);
            var done = Number(w.doneQty || 0);
            var ai = w.aiProgress;
            var rate = ai ? Math.max(0, Math.min(100, Number(ai.recommended_progress || 0))) : (total > 0 ? Math.round(done / total * 100) : Number(w.progress || 0));
            var remain = Math.max(total - done, 0);
            el.innerHTML =
              '<div style="display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:14px"><div style="padding:10px;background:var(--bg-subtle);border-radius:8px"><div style="font-size:10px;color:var(--text-tertiary)">예정</div><div style="font-size:20px;font-weight:700">'+total+'</div></div><div style="padding:10px;background:rgba(16,185,129,.08);border-radius:8px"><div style="font-size:10px;color:var(--status-success)">완료</div><div style="font-size:20px;font-weight:700;color:var(--status-success)">'+done+'</div></div><div style="padding:10px;background:rgba(245,158,11,.08);border-radius:8px"><div style="font-size:10px;color:var(--status-warning)">잔여</div><div style="font-size:20px;font-weight:700;color:var(--status-warning)">'+remain+'</div></div><div style="padding:10px;background:rgba(37,99,235,.08);border-radius:8px"><div style="font-size:10px;color:var(--brand-primary)">AI 추천</div><div style="font-size:20px;font-weight:700;color:var(--brand-primary)">'+rate+'%</div></div></div>'+bar(rate)
              + (ai
                  ? '<div style="margin-top:14px;padding:12px;background:rgba(37,99,235,.06);border-left:3px solid var(--brand-primary);border-radius:6px;font-size:12px;color:var(--text-secondary);line-height:1.7">'
                    + '<b style="color:var(--brand-primary)">AI 추천 ('+esc(ai.status || '')+')</b>'
                    + (ai.photo_count ? ' <span style="font-size:10px;color:var(--text-tertiary)">· 📸 사진 '+ai.photo_count+'장 종합분석</span>' : '')
                    + '<br>'+esc(ai.summary || ai.rationale || '')
                    + (ai.summary && ai.rationale ? '<br><span style="color:var(--text-tertiary)">근거: '+esc(ai.rationale)+'</span>' : '')
                    + aiFlags('📸 사진 소견', ai.photo_findings, 'var(--text-secondary)')
                    + aiFlags('⚠ 품질 지적', ai.quality_flags, 'var(--status-warning)')
                    + aiFlags('🦺 안전 지적', ai.safety_flags, 'var(--status-danger)')
                    + (ai.follow_up ? '<div style="margin-top:6px;color:var(--text-tertiary)">후속: '+esc(ai.follow_up)+'</div>' : '')
                    + '</div>'
                  : '<div style="margin-top:14px;padding:12px;background:var(--bg-subtle);border-radius:8px;font-size:12px;color:var(--text-secondary);line-height:1.7">「AI 공정율 분석」을 누르면 마감 보고(첨부 사진 포함)를 바탕으로 AI가 공정율·품질·안전을 종합 분석합니다. 관리자가 확정하면 프로젝트 기록에 반영됩니다.</div>')
              +'<div style="display:flex;align-items:center;gap:8px;margin-top:14px"><input id="confirm-progress-input" class="search-inline" style="width:90px" value="'+rate+'%"><button class="btn-primary" id="confirm-progress-btn" '+(w.progressStatus !== '추천완료' ? 'disabled' : '')+'>공정율 확정 반영</button><button class="btn-secondary" id="next-work-btn">다음 작업 생성</button></div>';
            document.getElementById('confirm-progress-btn').addEventListener('click', function(){ var v = parseInt(document.getElementById('confirm-progress-input').value, 10); updateWork(w.id, {progress:isNaN(v)?rate:v, progressStatus:'확정완료', closeStatus:'완료'}); switchTab('s-records'); });
            document.getElementById('next-work-btn').addEventListener('click', function(){ createNextWork(w); });
          }

          function renderIssuesTab() {
            var allIssues = [];
            safetyItems.forEach(function(w){ (w.issues || []).forEach(function(i, idx){ allIssues.push({work:w, issue:i, idx:idx}); }); });
            document.getElementById('s-issues').innerHTML =
              '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-warning-circle"></i> 사고 · 아차사고 · 미조치 사항</div><button class="btn-primary" id="add-issue-btn" style="padding:4px 10px;font-size:12px"><i class="ph ph-plus"></i> 등록</button></div><div class="panel-body"><table class="data-table"><thead><tr><th>유형</th><th>작업</th><th>내용</th><th>담당</th><th>상태</th><th></th></tr></thead><tbody>'+allIssues.map(function(x){ return '<tr><td>'+esc(x.issue.type)+'</td><td>'+esc(x.work.project)+'</td><td class="cell-primary">'+esc(x.issue.text)+'</td><td>'+esc(x.issue.owner || '-')+'</td><td>'+badge(x.issue.status)+'</td><td><button class="btn-secondary issue-done-btn" data-work="'+esc(x.work.id)+'" data-idx="'+x.idx+'" style="padding:4px 8px;font-size:11px">조치 완료</button></td></tr>'; }).join('')+'</tbody></table></div></div>';
            document.getElementById('add-issue-btn').addEventListener('click', function(){ var w = selectedItem(); var text = prompt('이슈 내용을 입력하세요'); if (!text) return; w.issues = w.issues || []; w.issues.push({type:'미조치', text:text, owner:'담당자 미정', status:'대기'}); updateWork(w.id, {}); });
            document.querySelectorAll('.issue-done-btn').forEach(function(btn){ btn.addEventListener('click', function(){ var w = safetyItems.find(function(x){ return x.id === btn.getAttribute('data-work'); }); if (!w) return; w.issues[Number(btn.getAttribute('data-idx'))].status = '조치완료'; updateWork(w.id, {}); }); });
          }

          function renderRecordsTab() {
            document.getElementById('s-records').innerHTML =
              '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-archive"></i> 프로젝트 안전·작업 기록</div><button class="btn-secondary" id="pdf-report-btn" style="padding:4px 10px;font-size:12px"><i class="ph ph-file-pdf"></i> PDF 출력</button></div><div class="panel-body"><table class="data-table"><thead><tr><th>프로젝트</th><th>작업</th><th>안전계획</th><th>TBM</th><th>마감</th><th>공정</th><th>이슈</th></tr></thead><tbody>'+safetyItems.map(function(w){ return '<tr><td class="cell-primary">'+esc(w.project)+'</td><td>'+esc(w.title)+'</td><td>'+badge(w.planStatus)+'</td><td>'+badge(w.tbmStatus)+'</td><td>'+badge(w.closeStatus)+'</td><td>'+bar(w.progress)+'</td><td>'+((w.issues || []).length)+'건</td></tr>'; }).join('')+'</tbody></table></div></div>';
            document.getElementById('pdf-report-btn').addEventListener('click', function(){ alert('PDF 리포트 생성 준비 완료: 실제 PDF 출력 API 연결 단계입니다.'); });
          }

          function renderAllSafetyTabs() {
            renderKpis();
            // 등록된 작업이 없으면(데모 카드 제거 후 초기 상태) 선택 작업에 의존하는 탭 대신 빈 상태 안내.
            if (safetyItems.length === 0) {
              var emptyHtml = '<div class="panel"><div class="panel-body" style="padding:48px 24px;text-align:center">'
                + '<i class="ph ph-clipboard-text" style="font-size:48px;color:var(--text-tertiary)"></i>'
                + '<div style="font-size:16px;font-weight:700;color:var(--text-primary);margin:12px 0 6px">등록된 작업이 없습니다</div>'
                + '<div style="font-size:13px;color:var(--text-secondary)">상단의 <strong>오늘 작업 등록</strong> 버튼으로 첫 작업을 등록하면<br>AI 계획서 → TBM/서명 → 마감 → 공정율 추천 흐름이 시작됩니다.</div>'
                + '</div></div>';
              ['s-today', 's-ai-plan', 's-tbm', 's-close', 's-issues', 's-records'].forEach(function(id) {
                var el = document.getElementById(id);
                if (el) el.innerHTML = emptyHtml;
              });
              return;
            }
            renderTodayTab();
            renderPlanTab();
            renderTbmTab();
            renderCloseTab();
            renderIssuesTab();
            renderRecordsTab();
          }

          function updateWork(id, patch) {
            var w = safetyItems.find(function(x){ return x.id === id; });
            if (!w) return;
            Object.keys(patch || {}).forEach(function(k){ w[k] = patch[k]; });
            saveSafetyItems();
            renderAllSafetyTabs();
          }

          function applyServerItem(id, item) {
            var i = safetyItems.findIndex(function(x){ return x.id === id; });
            if (i >= 0 && item) { safetyItems[i] = item; }
            localStorage.setItem(safetyStorageKey, JSON.stringify(safetyItems));
            renderAllSafetyTabs();
          }

          async function generatePlan(id) {
            var w = safetyItems.find(function(x){ return x.id === id; });
            if (!w) return;
            var project = document.getElementById('ai-project-input').value.split('/');
            w.project = (project[0] || w.project).trim();
            w.site = (project[1] || w.site).trim();
            w.workText = document.getElementById('ai-work-input').value;
            w.qty = Number(document.getElementById('ai-qty-input').value || w.qty || 0);
            w.totalQty = w.qty;
            w.unit = document.getElementById('ai-unit-input').value;
            var btn = document.getElementById('ai-generate-plan');
            if (btn) { btn.disabled = true; btn.innerHTML = '<i class="ph ph-spinner-gap"></i> AI 안전계획 분석 중...'; }
            try {
              var res = await gsRun('api_generateSafetyPlan', [w], null);
              if (res && res.success && res.item) { applyServerItem(id, res.item); return; }
              alert((res && res.error) || 'AI 계획 생성에 실패했습니다. (GEMINI_API_KEY 설정 확인)');
            } catch (e) { alert('AI 계획 생성 오류: ' + e.message); }
            w.planStatus = '검토중'; saveSafetyItems(); renderAllSafetyTabs();
          }

          async function saveClose(id, analyze) {
            var w = safetyItems.find(function(x){ return x.id === id; });
            if (!w) return;
            w.closeText = document.getElementById('close-work-input').value;
            w.doneQty = Number(document.getElementById('done-qty-input').value || 0);
            w.totalQty = Number(document.getElementById('total-qty-input').value || w.qty || 0);
            w.closeStatus = '저장완료';
            if (!analyze) { saveSafetyItems(); renderAllSafetyTabs(); return; }
            var photos = (window._closePhotos || []).map(function(p){ return { data: p.data, mime_type: p.mime_type }; });
            var btn = document.getElementById('ai-progress-btn');
            if (btn) { btn.disabled = true; btn.innerHTML = '<i class="ph ph-spinner-gap"></i> ' + (photos.length ? '사진 종합분석 중...' : 'AI 공정율 분석 중...'); }
            try {
              var payload = Object.assign({}, w, { photos: photos });
              var res = await gsRun('api_recommendSafetyProgress', [payload], null);
              if (res && res.success && res.item) { applyServerItem(id, res.item); return; }
              alert((res && res.error) || 'AI 공정율 분석에 실패했습니다. (GEMINI_API_KEY 설정 확인)');
            } catch (e) { alert('AI 공정율 분석 오류: ' + e.message); }
            w.progress = w.totalQty > 0 ? Math.round(w.doneQty / w.totalQty * 100) : w.progress;
            w.progressStatus = '추천완료'; saveSafetyItems(); renderAllSafetyTabs();
          }

          function createNextWork(w) {
            var remain = Math.max(Number(w.totalQty || 0) - Number(w.doneQty || 0), 0);
            if (!remain) { alert('잔여 수량이 없습니다.'); return; }
            var id = 'WRK-' + new Date().getTime().toString().slice(-8);
            safetyItems.push({
              id:id, project:w.project, site:w.site, title:'잔여 작업: '+w.title, crew:w.crew, qty:remain, unit:w.unit, due:'다음 작업일',
              planStatus:'미생성', tbmStatus:'대기', closeStatus:'시작전', progressStatus:'미분석', progress:0, doneQty:0, totalQty:remain,
              workText:'이전 작업 잔여 '+remain+w.unit+' 진행. '+w.title, closeText:'', signatures:[], issues:[]
            });
            selectedWorkId = id;
            window._safetySelectedWorkId = id;
            saveSafetyItems();
            switchTab('s-ai-plan');
          }

          function goNextStep(w) {
            var action = nextAction(w);
            if (action === 'AI 계획서 생성' || action === '승인') switchTab('s-ai-plan');
            else if (action === 'TBM 시작' || action === '서명/완료') switchTab('s-tbm');
            else if (action === '작업 마감' || action === '공정 확정') switchTab('s-close');
            else switchTab('s-records');
          }

          function switchTab(tabId) {
            var btn = document.querySelector('#safety-tabs [data-tab="'+tabId+'"]');
            if (btn) btn.click();
          }

          function openNewWorkModal() {
            var root = document.getElementById('safety-modal-root');
            var proj = window.WBS_CURRENT_PROJECT || '';
            var today = new Date().toISOString().slice(0, 10);
            var TRADES = ['GC', 'ELEC', 'PLUMB', 'MECH', 'FIRE', 'FRAME', 'DEMO', 'DOOR', 'PAINT', 'CEIL', 'TILE', 'MILL', 'FLOOR', 'SPEC', 'INSP', 'LV'];
            function esc(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }
            function ehsBadge(e) { return e === 'high' ? '<span style="color:#ef4444;font-size:10px;font-weight:700">● 고위험</span>' : e === 'medium' ? '<span style="color:#f59e0b;font-size:10px;font-weight:700">● 주의</span>' : ''; }

            root.innerHTML =
              '<div style="position:fixed;inset:0;background:rgba(0,0,0,.65);z-index:5000;display:flex;align-items:center;justify-content:center;padding:24px">' +
              '<div class="panel" style="width:720px;max-width:96vw;max-height:88vh;margin:0;display:flex;flex-direction:column">' +
              '<div class="panel-header"><div class="panel-title"><i class="ph ph-plus-circle"></i> 오늘 작업 등록</div><button id="nw-close" class="icon-btn"><i class="ph ph-x"></i></button></div>' +
              '<div class="panel-body padded" style="overflow-y:auto">' +
                '<div style="display:flex;gap:6px;margin-bottom:14px">' +
                  '<button id="nw-tab-wbs" class="btn-primary" style="flex:1"><i class="ph ph-list-checks"></i> 공정에서 불러오기</button>' +
                  '<button id="nw-tab-manual" class="btn-secondary" style="flex:1"><i class="ph ph-pencil-simple"></i> 직접 추가 (공정에 없음)</button>' +
                '</div>' +
                '<div id="nw-pane-wbs">' +
                  '<div style="display:grid;grid-template-columns:1fr 160px;gap:10px;margin-bottom:10px">' +
                    '<select id="nw-project" class="search-inline" style="width:100%"></select>' +
                    '<input id="nw-date" type="date" class="search-inline" style="width:100%" value="' + today + '">' +
                  '</div>' +
                  '<div style="font-size:11px;color:var(--text-tertiary);margin-bottom:8px">오늘 진행할 작업을 선택하세요(여러 개 가능). 계획 인원·장비가 안전카드로 옮겨지고, <b>실제 작업자는 TBM 때 출석자에서 배정</b>합니다.</div>' +
                  '<div id="nw-list" style="max-height:38vh;overflow-y:auto;border:1px solid var(--border-subtle);border-radius:8px">불러오는 중...</div>' +
                  '<button id="nw-register" class="btn-primary" style="width:100%;margin-top:12px"><i class="ph ph-check-circle"></i> 선택 작업 등록 → 안전카드 생성</button>' +
                '</div>' +
                '<div id="nw-pane-manual" style="display:none">' +
                  '<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">' +
                    '<input id="nwm-name" class="search-inline" placeholder="작업명 *" style="width:100%">' +
                    '<input id="nwm-trade" class="search-inline" list="nwm-trades" placeholder="공종 (예: ELEC)" style="width:100%">' +
                    '<input id="nwm-loc" class="search-inline" placeholder="작업 위치/구역" style="width:100%">' +
                    '<input id="nwm-crew" class="search-inline" placeholder="투입조 (예: 2 electricians + 1 helper)" style="width:100%">' +
                    '<input id="nwm-equip" class="search-inline" placeholder="장비 (쉼표, 예: 시저리프트, 용접기)" style="width:100%">' +
                    '<input id="nwm-date" type="date" class="search-inline" style="width:100%" value="' + today + '">' +
                  '</div>' +
                  '<datalist id="nwm-trades">' + TRADES.map(function (t) { return '<option value="' + t + '">'; }).join('') + '</datalist>' +
                  '<div style="font-size:11px;color:var(--text-tertiary);margin:8px 0">이 작업은 공정관리(WBS)의 <b>"현장 추가(비계획)"</b> 구간에 새 작업으로 삽입되고, 동시에 오늘 안전카드가 생성됩니다. (상단 프로젝트 선택 기준)</div>' +
                  '<button id="nwm-register" class="btn-primary" style="width:100%;margin-top:6px"><i class="ph ph-plus"></i> 공정에 추가 + 안전카드 생성</button>' +
                '</div>' +
              '</div></div></div>';

            root.querySelector('#nw-close').addEventListener('click', function () { root.innerHTML = ''; });
            function showPane(which) {
              root.querySelector('#nw-pane-wbs').style.display = which === 'wbs' ? '' : 'none';
              root.querySelector('#nw-pane-manual').style.display = which === 'manual' ? '' : 'none';
              root.querySelector('#nw-tab-wbs').className = which === 'wbs' ? 'btn-primary' : 'btn-secondary';
              root.querySelector('#nw-tab-manual').className = which === 'manual' ? 'btn-primary' : 'btn-secondary';
            }
            root.querySelector('#nw-tab-wbs').addEventListener('click', function () { showPane('wbs'); });
            root.querySelector('#nw-tab-manual').addEventListener('click', function () { showPane('manual'); });

            function loadPick() {
              var box = root.querySelector('#nw-list');
              var p = root.querySelector('#nw-project').value;
              var d = root.querySelector('#nw-date').value;
              if (!p) { box.innerHTML = '<div style="padding:20px;text-align:center;color:var(--text-tertiary)">프로젝트를 선택하세요.</div>'; return; }
              box.innerHTML = '<div style="padding:16px;color:var(--text-tertiary)">불러오는 중...</div>';
              gsRun('api_getWbsPickList', [p, d], []).then(function (items) {
                items = Array.isArray(items) ? items : [];
                if (!items.length) { box.innerHTML = '<div style="padding:20px;text-align:center;color:var(--text-tertiary)">이 프로젝트에 등록된 작업이 없습니다. 먼저 공정관리에서 CPM을 분석하거나 "직접 추가"로 등록하세요.</div>'; return; }
                box.innerHTML = items.map(function (it) {
                  var carded = it.hasCardToday;
                  return '<label style="display:flex;align-items:center;gap:10px;padding:8px 12px;border-bottom:1px solid var(--border-subtle);' + (carded ? 'opacity:.55' : 'cursor:pointer') + '">' +
                    '<input type="checkbox" class="nw-pick" value="' + esc(it.wbs_code) + '" ' + (carded ? 'disabled checked' : '') + '>' +
                    '<span class="cell-mono" style="font-size:10px;color:var(--text-tertiary);width:46px;flex:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="' + esc(it.activity_id || '') + '">' + esc(it.activity_id || '') + '</span>' +
                    '<span style="flex:1;min-width:0"><span style="font-size:13px;color:var(--text-primary);display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' + (it.isCritical ? '<span style="color:#ef4444">★ </span>' : '') + esc(it.name || '') + '</span>' +
                    '<span style="font-size:11px;color:var(--text-tertiary)">' + esc(it.trade || '') + (it.crewText ? ' · ' + esc(it.crewText) : '') + ' ' + ehsBadge(it.ehs) + (carded ? ' · <span style="color:#10b981">오늘 등록됨</span>' : '') + '</span></span>' +
                  '</label>';
                }).join('');
              }).catch(function (e) { box.innerHTML = '<div style="padding:16px;color:var(--status-danger)">불러오기 실패: ' + (e && e.message || e) + '</div>'; });
            }

            gsRun('api_getProjectList', [], []).then(function (list) {
              var sel = root.querySelector('#nw-project');
              var arr = (Array.isArray(list) ? list : []).filter(function (p) { return p && p.code; });
              sel.innerHTML = arr.length ? arr.map(function (p) { return '<option value="' + esc(p.code) + '"' + (p.code === proj ? ' selected' : '') + '>' + esc(p.code) + ' — ' + esc(p.name || '') + '</option>'; }).join('') : '<option value="">(등록된 프로젝트 없음)</option>';
              loadPick();
            }).catch(function () { loadPick(); });

            root.querySelector('#nw-project').addEventListener('change', loadPick);
            root.querySelector('#nw-date').addEventListener('change', loadPick);

            root.querySelector('#nw-register').addEventListener('click', async function () {
              var picks = Array.prototype.slice.call(root.querySelectorAll('.nw-pick:checked:not(:disabled)')).map(function (c) { return c.value; });
              if (!picks.length) { alert('등록할 작업을 선택하세요.'); return; }
              var btn = this; btn.disabled = true; var old = btn.innerHTML; btn.innerHTML = '등록 중...';
              var d = root.querySelector('#nw-date').value;
              var ok = 0, fail = 0;
              for (var i = 0; i < picks.length; i++) {
                try { var r = await gsRun('api_createSafetyCardForWbs', [picks[i], d], []); if (r && r.success) ok++; else fail++; } catch (e) { fail++; }
              }
              safetyItems = await loadSafetyItems();
              renderAllSafetyTabs();
              root.innerHTML = '';
              alert('✅ ' + ok + '건 등록 완료' + (fail ? (' · ' + fail + '건 실패') : '') + '\nAI 계획서 탭에서 위험요인·PPE·작업허가를 생성하세요.');
              switchTab('s-ai-plan');
            });

            root.querySelector('#nwm-register').addEventListener('click', async function () {
              var name = root.querySelector('#nwm-name').value.trim();
              if (!name) { alert('작업명을 입력하세요.'); return; }
              var p = root.querySelector('#nw-project').value || proj;
              if (!p) { alert('상단 "공정에서 불러오기"에서 프로젝트를 먼저 선택하세요.'); return; }
              var equip = root.querySelector('#nwm-equip').value.split(',').map(function (s) { return s.trim(); }).filter(Boolean);
              var payload = { name: name, trade: root.querySelector('#nwm-trade').value.trim(), location: root.querySelector('#nwm-loc').value.trim(), crew_text: root.querySelector('#nwm-crew').value.trim(), equipment: equip, date: root.querySelector('#nwm-date').value };
              var btn = this; btn.disabled = true; var old = btn.innerHTML; btn.innerHTML = '추가 중...';
              try {
                var r = await gsRun('api_addManualWbsWork', [p, payload], []);
                if (!r || !r.success) { alert('❌ 추가 실패: ' + (r && r.error || '오류')); btn.disabled = false; btn.innerHTML = old; return; }
                safetyItems = await loadSafetyItems();
                renderAllSafetyTabs();
                if (window.apiCache) { Object.keys(window.apiCache).forEach(function (k) { if (k.indexOf('api_getProjectWbsTree') >= 0) delete window.apiCache[k]; }); }
                root.innerHTML = '';
                alert('✅ 공정에 추가 + 안전카드 생성 완료.\nAI 계획서 탭에서 안전계획을 생성하세요.');
                switchTab('s-ai-plan');
              } catch (e) { alert('❌ 오류: ' + (e && e.message || e)); btn.disabled = false; btn.innerHTML = old; }
            });
          }

          window._safetySelectWork = function(id) {
            selectedWorkId = id;
            window._safetySelectedWorkId = id;
            renderAllSafetyTabs();
          };
          window._safetyGoNext = function(id) {
            selectedWorkId = id;
            window._safetySelectedWorkId = id;
            goNextStep(selectedItem());
          };

          // 잘못 등록된 작업 수정 — 핵심 필드를 고쳐 기존 업서트 경로로 저장한다.
          window._safetyEditWork = function(id) {
            var w = safetyItems.find(function(x){ return x.id === id; });
            if (!w) return;
            var root = document.getElementById('safety-modal-root');
            var LBL = 'font-size:12px;color:var(--text-primary);font-weight:600;display:block;margin:12px 0 5px';
            var units = ['m','ea','%','단계'];
            root.innerHTML =
              '<div style="position:fixed;inset:0;background:rgba(0,0,0,.7);z-index:10001;display:flex;align-items:center;justify-content:center;padding:20px">' +
              '<div class="panel" style="width:560px;max-width:96vw;max-height:90vh;margin:0;display:flex;flex-direction:column">' +
              '<div class="panel-header"><div class="panel-title"><i class="ph ph-pencil-simple"></i> 작업 수정</div><button id="swe-close" class="icon-btn"><i class="ph ph-x"></i></button></div>' +
              '<div class="panel-body padded" style="overflow-y:auto">' +
                '<div style="font-size:11px;color:var(--text-tertiary)">잘못 등록된 작업을 현장에 맞게 수정하세요. 작업코드 ' + esc(w.id) + '</div>' +
                '<label style="' + LBL + '">작업내용(제목)</label><input id="swe-title" class="wbs-edit-field" value="' + esc(w.title || '') + '">' +
                '<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">' +
                  '<div><label style="' + LBL + '">프로젝트</label><input id="swe-project" class="wbs-edit-field" value="' + esc(w.project || '') + '"></div>' +
                  '<div><label style="' + LBL + '">현장 / 장소</label><input id="swe-site" class="wbs-edit-field" value="' + esc(w.site || '') + '"></div>' +
                '</div>' +
                '<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px">' +
                  '<div><label style="' + LBL + '">인원(명)</label><input id="swe-crew" type="number" min="0" class="wbs-edit-field" value="' + esc(w.crew || 0) + '"></div>' +
                  '<div><label style="' + LBL + '">예정 작업량</label><input id="swe-qty" type="number" min="0" step="any" class="wbs-edit-field" value="' + esc(w.qty || 0) + '"></div>' +
                  '<div><label style="' + LBL + '">단위</label><select id="swe-unit" class="wbs-edit-field">' + units.map(function(u){ return '<option' + (w.unit === u ? ' selected' : '') + '>' + u + '</option>'; }).join('') + '</select></div>' +
                '</div>' +
                '<label style="' + LBL + '">기한</label><input id="swe-due" class="wbs-edit-field" value="' + esc(w.due || '') + '">' +
                '<label style="' + LBL + '">상세 작업내용</label><textarea id="swe-worktext" class="wbs-edit-field" style="height:80px;resize:vertical">' + esc(w.workText || '') + '</textarea>' +
              '</div>' +
              '<div style="display:flex;gap:8px;padding:14px 16px;border-top:1px solid var(--border-default)">' +
                '<button id="swe-cancel" class="btn-secondary" style="flex:1">취소</button>' +
                '<button id="swe-save" class="btn-primary" style="flex:1"><i class="ph ph-floppy-disk"></i> 저장</button>' +
              '</div></div></div>';
            function close(){ root.innerHTML = ''; }
            root.querySelector('#swe-close').addEventListener('click', close);
            root.querySelector('#swe-cancel').addEventListener('click', close);
            root.querySelector('#swe-save').addEventListener('click', function(){
              var patch = {
                title: root.querySelector('#swe-title').value.trim() || w.title,
                project: root.querySelector('#swe-project').value.trim(),
                site: root.querySelector('#swe-site').value.trim(),
                crew: Number(root.querySelector('#swe-crew').value || 0),
                qty: Number(root.querySelector('#swe-qty').value || 0),
                unit: root.querySelector('#swe-unit').value,
                due: root.querySelector('#swe-due').value.trim(),
                workText: root.querySelector('#swe-worktext').value
              };
              patch.totalQty = patch.qty;
              updateWork(id, patch);
              close();
              if (window.showToast) window.showToast('작업을 수정했습니다.', 'success');
            });
          };

          // 잘못 등록된 작업 삭제 — 서버에서 카드·서명·이슈·PTW 를 함께 제거한다.
          window._safetyDeleteWork = async function(id) {
            var w = safetyItems.find(function(x){ return x.id === id; });
            if (!w) return;
            if (!confirm('작업 "' + (w.title || id) + '" 을(를) 삭제할까요?\n\nTBM 서명·이슈·작업허가서(PTW)도 함께 삭제되며 되돌릴 수 없습니다.\n(공정관리의 연결된 공정 활동은 그대로 유지됩니다.)')) return;
            safetyItems = safetyItems.filter(function(x){ return x.id !== id; });
            if (selectedWorkId === id) { selectedWorkId = null; window._safetySelectedWorkId = null; }
            localStorage.setItem(safetyStorageKey, JSON.stringify(safetyItems));
            if (window.apiCache) { delete window.apiCache['api_getSafetyWorkItems[]']; }
            renderAllSafetyTabs();
            try {
              var r = await gsRun('api_deleteSafetyWork', [id], { success: false });
              if (!r || !r.success) { alert('서버 삭제 실패: ' + ((r && r.error) || '알 수 없는 오류') + '\n화면을 새로고침하면 실제 상태를 확인할 수 있습니다.'); }
              else if (window.showToast) { window.showToast('작업을 삭제했습니다.', 'success'); }
            } catch (e) { alert('서버 삭제 중 오류가 발생했습니다.'); }
          };

          renderSafetyShell();
          return;

          if (alertBadge) alertBadge.textContent = '0';

          var aiSafetyWorkItems = [
            { id:'WRK-2605-001', project:'LGES-AZ 오피스 전기', site:'2층 사무실', title:'천장 전기 배선 정리 및 신규 케이블 포설', crew:3, plan:'승인완료', tbm:'완료', close:'마감대기', progress:60, due:'오늘 17:00' },
            { id:'WRK-2605-002', project:'HFF-02 장비 설치', site:'Production Bay B', title:'컨트롤 패널 앵커 설치 및 케이블 트레이 보강', crew:4, plan:'검토중', tbm:'대기', close:'시작전', progress:35, due:'오늘 13:00' },
            { id:'WRK-2605-003', project:'SST-03 배관 수정', site:'Utility Room', title:'기존 배관 철거 후 신규 라인 12m 설치', crew:5, plan:'초안', tbm:'대기', close:'시작전', progress:15, due:'내일' }
          ];

          function safetyStatus(text) {
            var color = text === '완료' || text === '승인완료' ? 'var(--status-success)' : text === '검토중' || text === '마감대기' ? 'var(--status-warning)' : 'var(--text-tertiary)';
            var bg = text === '완료' || text === '승인완료' ? 'rgba(16,185,129,.12)' : text === '검토중' || text === '마감대기' ? 'rgba(245,158,11,.12)' : 'var(--bg-surface-elevated)';
            return '<span style="display:inline-flex;align-items:center;padding:2px 8px;border-radius:10px;background:'+bg+';color:'+color+';font-size:10px;font-weight:700">'+text+'</span>';
          }

          function progressBar(value) {
            return '<div class="progress-wrapper"><div class="progress-bar"><div class="progress-fill" style="width:'+value+'%;background:var(--brand-primary)"></div></div><div class="progress-text">'+value+'%</div></div>';
          }

          var workRows = aiSafetyWorkItems.map(function(w) {
            return '<tr>'
              +'<td class="cell-mono">'+w.id+'</td>'
              +'<td><div class="cell-primary">'+w.title+'</div><div style="font-size:10px;color:var(--text-tertiary);margin-top:3px">'+w.project+' · '+w.site+'</div></td>'
              +'<td style="text-align:center">'+w.crew+'명</td>'
              +'<td>'+safetyStatus(w.plan)+'</td>'
              +'<td>'+safetyStatus(w.tbm)+'</td>'
              +'<td>'+safetyStatus(w.close)+'</td>'
              +'<td style="min-width:150px">'+progressBar(w.progress)+'</td>'
              +'<td class="cell-mono">'+w.due+'</td>'
              +'</tr>';
          }).join('');

          pageContainer.innerHTML =
            '<div class="header-section"><div>'
            +'<h1 class="page-title">AI 작업안전관리</h1>'
            +'<p class="page-subtitle">작업내용 입력 → 안전 작업 계획서 생성 → TBM/서명 → 작업 마감 → AI 공정율 추천</p>'
            +'</div><div class="action-row">'
            +'<button class="btn-secondary" onclick="openMasterSheet()"><i class="ph ph-table"></i> 마스터 시트</button>'
            +'<button class="btn-primary" id="safety-new-work-btn"><i class="ph ph-plus"></i> 오늘 작업 등록</button>'
            +'</div></div>'

            +'<div class="kpi-row" style="grid-template-columns:repeat(5,1fr)">'
            +'<div class="kpi-card" style="border-left:3px solid var(--brand-primary)"><div class="kpi-label"><i class="ph ph-briefcase"></i> 오늘 진행 작업</div><div class="kpi-value" style="color:var(--brand-primary)">3</div><div class="kpi-meta">단기 프로젝트 작업 카드</div></div>'
            +'<div class="kpi-card" style="border-left:3px solid var(--status-success)"><div class="kpi-label"><i class="ph ph-shield-check"></i> 안전계획 승인</div><div class="kpi-value" style="color:var(--status-success)">1 / 3</div><div class="kpi-meta">PHA · PTP · TBM 초안 포함</div></div>'
            +'<div class="kpi-card" style="border-left:3px solid #8b5cf6"><div class="kpi-label"><i class="ph ph-users-three"></i> TBM 완료</div><div class="kpi-value" style="color:#8b5cf6">1 / 3</div><div class="kpi-meta">작업자 서명 기준</div></div>'
            +'<div class="kpi-card" style="border-left:3px solid var(--status-warning)"><div class="kpi-label"><i class="ph ph-chart-line-up"></i> 공정 반영 대기</div><div class="kpi-value" style="color:var(--status-warning)">1</div><div class="kpi-meta">AI 추천 후 관리자 확정</div></div>'
            +'<div class="kpi-card" style="border-left:3px solid var(--status-danger)"><div class="kpi-label"><i class="ph ph-warning"></i> 미조치 이슈</div><div class="kpi-value" style="color:var(--status-danger)">2</div><div class="kpi-meta">마감 전 조치 필요</div></div>'
            +'</div>'

            +'<div class="tab-nav" id="safety-tabs">'
            +'<button class="tab-btn active" data-tab="s-today"><i class="ph ph-calendar-check"></i> 오늘의 작업</button>'
            +'<button class="tab-btn" data-tab="s-ai-plan"><i class="ph ph-sparkle"></i> AI 계획서</button>'
            +'<button class="tab-btn" data-tab="s-tbm"><i class="ph ph-signature"></i> TBM / 서명</button>'
            +'<button class="tab-btn" data-tab="s-close"><i class="ph ph-chart-pie-slice"></i> 작업 마감 / 공정</button>'
            +'<button class="tab-btn" data-tab="s-issues"><i class="ph ph-warning-circle"></i> 이슈</button>'
            +'<button class="tab-btn" data-tab="s-records"><i class="ph ph-folder-open"></i> 프로젝트 기록</button>'
            +'</div>'

            +'<div id="s-today" class="tab-content" style="display:block">'
            +'<div style="display:grid;grid-template-columns:1.45fr .9fr;gap:16px">'
            +'<div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-list-checks"></i> 오늘 작업 흐름</div><button class="btn-secondary" style="padding:4px 10px;font-size:12px"><i class="ph ph-funnel"></i> 필터</button></div>'
            +'<div class="panel-body"><table class="data-table"><thead><tr><th>ID</th><th>작업내용</th><th>인원</th><th>계획서</th><th>TBM</th><th>마감</th><th>공정율</th><th>기한</th></tr></thead><tbody>'+workRows+'</tbody></table></div></div>'
            +'<div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-clock-countdown"></i> 오늘 해야 할 일</div></div>'
            +'<div class="panel-body padded">'
            +'<div style="padding:10px 0;border-bottom:1px solid var(--border-subtle)"><div style="font-weight:700;font-size:12px;color:var(--status-warning)">HFF-02 안전계획 검토</div><div style="font-size:11px;color:var(--text-tertiary);margin-top:3px">컨트롤 패널 앵커 설치 · TBM 전 승인 필요</div></div>'
            +'<div style="padding:10px 0;border-bottom:1px solid var(--border-subtle)"><div style="font-weight:700;font-size:12px;color:var(--brand-primary)">LGES-AZ 작업 마감 입력</div><div style="font-size:11px;color:var(--text-tertiary);margin-top:3px">완료 수량 입력 후 공정율 확정 대기</div></div>'
            +'<div style="padding:10px 0"><div style="font-weight:700;font-size:12px;color:var(--status-danger)">미조치 2건 확인</div><div style="font-size:11px;color:var(--text-tertiary);margin-top:3px">자재 부족 · 사다리 고정상태 재점검</div></div>'
            +'</div></div></div></div>'

            +'<div id="s-ai-plan" class="tab-content" style="display:none">'
            +'<div style="display:grid;grid-template-columns:420px 1fr;gap:16px">'
            +'<div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-pencil-simple-line"></i> 작업내용 입력</div></div><div class="panel-body padded">'
            +'<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:6px">프로젝트 / 장소</label><input id="ai-project-input" class="search-inline" style="width:100%;margin-bottom:10px" value="LGES-AZ 오피스 전기 / 2층 사무실">'
            +'<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:6px">작업내용</label><textarea id="ai-work-input" style="width:100%;height:138px;background:var(--bg-base);border:1px solid var(--border-subtle);border-radius:6px;color:var(--text-primary);font-family:var(--font-base);font-size:12px;padding:10px;resize:vertical">천장 전기 배선 정리 및 신규 케이블 포설. 작업자는 3명이고 사다리를 사용합니다. 예정 작업량은 30m입니다.</textarea>'
            +'<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:10px"><input id="ai-qty-input" class="search-inline" style="width:100%" value="30"><select id="ai-unit-input" class="search-inline" style="width:100%"><option>m</option><option>ea</option><option>%</option><option>단계</option></select></div>'
            +'<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px"><span class="tag">고소작업</span><span class="tag">전기작업</span><span class="tag">사다리</span><span class="tag">PPE</span></div>'
            +'<button class="btn-primary" id="ai-generate-plan" style="width:100%;margin-top:14px"><i class="ph ph-sparkle"></i> 안전 작업 계획서 생성</button>'
            +'</div></div>'
            +'<div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-file-text"></i> AI 생성 초안</div><span style="font-size:10px;color:var(--status-warning);font-weight:700">현장 책임자 확인 필요</span></div>'
            +'<div class="panel-body padded" id="ai-plan-preview"></div></div>'
            +'</div></div>'

            +'<div id="s-tbm" class="tab-content" style="display:none">'
            +'<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px">'
            +'<div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-megaphone"></i> TBM 진행 내용</div><span>'+safetyStatus('완료')+'</span></div><div class="panel-body padded">'
            +'<div style="font-size:13px;font-weight:700;margin-bottom:8px">오늘 작업은 천장 전기 배선 정리 및 신규 케이블 포설입니다.</div>'
            +'<div style="font-size:12px;color:var(--text-secondary);line-height:1.7">주요 위험은 감전, 사다리 추락, 천장 내부 이물질 낙하입니다. 작업 전 전원 차단과 무전압 확인을 먼저 진행하고, 사다리는 흔들림 없이 설치합니다. 이상 상황 발생 시 즉시 작업을 중지하고 현장 책임자에게 보고합니다.</div>'
            +'<div style="display:flex;gap:8px;margin-top:14px"><span class="tag">안전모</span><span class="tag">보안경</span><span class="tag">절연장갑</span><span class="tag">2인 1조</span></div>'
            +'</div></div>'
            +'<div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-signature"></i> 작업자 서명</div><button class="btn-secondary" style="padding:4px 10px;font-size:12px"><i class="ph ph-plus"></i> 작업자 추가</button></div><div class="panel-body"><table class="data-table"><thead><tr><th>작업자</th><th>역할</th><th>확인시간</th><th>서명</th></tr></thead><tbody><tr><td class="cell-primary">김철수</td><td>전기공</td><td class="cell-mono">07:42</td><td>'+safetyStatus('완료')+'</td></tr><tr><td class="cell-primary">이민준</td><td>보조</td><td class="cell-mono">07:43</td><td>'+safetyStatus('완료')+'</td></tr><tr><td class="cell-primary">임성훈</td><td>감시자</td><td class="cell-mono">-</td><td>'+safetyStatus('대기')+'</td></tr></tbody></table></div></div>'
            +'</div></div>'

            +'<div id="s-close" class="tab-content" style="display:none">'
            +'<div style="display:grid;grid-template-columns:420px 1fr;gap:16px">'
            +'<div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-flag-checkered"></i> 작업 마감 입력</div></div><div class="panel-body padded">'
            +'<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:6px">실제 완료내용</label><textarea id="close-work-input" style="width:100%;height:118px;background:var(--bg-base);border:1px solid var(--border-subtle);border-radius:6px;color:var(--text-primary);font-family:var(--font-base);font-size:12px;padding:10px;resize:vertical">천장 배선 18m 포설 완료. 자재 부족으로 나머지 12m는 내일 진행 예정. 천장 내부 장애물로 작업 속도 지연.</textarea>'
            +'<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:10px"><input id="done-qty-input" class="search-inline" style="width:100%" value="18"><input id="total-qty-input" class="search-inline" style="width:100%" value="30"></div>'
            +'<select id="work-state-input" class="search-inline" style="width:100%;margin-top:10px"><option>일부 완료</option><option>완료</option><option>지연</option><option>중단</option><option>재작업 필요</option></select>'
            +'<button class="btn-primary" id="ai-progress-btn" style="width:100%;margin-top:14px"><i class="ph ph-chart-line-up"></i> AI 공정율 분석</button>'
            +'</div></div>'
            +'<div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-chart-donut"></i> 공정율 추천 및 확정</div><span style="font-size:10px;color:var(--text-tertiary)">AI 추천 + 관리자 확정</span></div><div class="panel-body padded" id="progress-result"></div></div>'
            +'</div></div>'

            +'<div id="s-issues" class="tab-content" style="display:none">'
            +'<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px"><div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-first-aid-kit"></i> 사고 · 아차사고</div><button class="btn-primary" style="padding:4px 10px;font-size:12px"><i class="ph ph-plus"></i> 등록</button></div><div class="panel-body"><table class="data-table"><thead><tr><th>유형</th><th>프로젝트</th><th>내용</th><th>상태</th></tr></thead><tbody><tr><td>위험상황</td><td>HFF-02</td><td class="cell-primary">케이블 트레이 모서리 날카로움</td><td>'+safetyStatus('조치중')+'</td></tr><tr><td>아차사고</td><td>SST-03</td><td class="cell-primary">배관 자재 이동 중 통로 협소</td><td>'+safetyStatus('완료')+'</td></tr></tbody></table></div></div><div class="panel" style="margin:0"><div class="panel-header"><div class="panel-title"><i class="ph ph-wrench"></i> 미조치 사항</div></div><div class="panel-body"><table class="data-table"><thead><tr><th>이슈</th><th>담당</th><th>마감</th><th>상태</th></tr></thead><tbody><tr><td class="cell-primary">자재 부족으로 잔여 12m 대기</td><td>구매팀</td><td>오늘</td><td>'+safetyStatus('조치중')+'</td></tr><tr><td class="cell-primary">사다리 하단 미끄럼 방지패드 교체</td><td>박소장</td><td>내일</td><td>'+safetyStatus('대기')+'</td></tr></tbody></table></div></div></div>'
            +'</div>'

            +'<div id="s-records" class="tab-content" style="display:none">'
            +'<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-archive"></i> 프로젝트 안전·작업 기록</div><button class="btn-secondary" style="padding:4px 10px;font-size:12px"><i class="ph ph-file-pdf"></i> PDF 출력</button></div><div class="panel-body"><table class="data-table"><thead><tr><th>프로젝트</th><th>안전계획</th><th>TBM</th><th>작업마감</th><th>공정 이력</th><th>리포트</th></tr></thead><tbody><tr><td class="cell-primary">LGES-AZ 오피스 전기</td><td>3건</td><td>3회 / 서명 8명</td><td>2건</td><td>35% → 60%</td><td><button class="icon-btn"><i class="ph ph-download-simple"></i></button></td></tr><tr><td class="cell-primary">HFF-02 장비 설치</td><td>1건</td><td>대기</td><td>-</td><td>35%</td><td><button class="icon-btn"><i class="ph ph-download-simple"></i></button></td></tr></tbody></table></div></div>'
            +'</div>';

          function buildPlanPreview() {
            var project = document.getElementById('ai-project-input').value || '미지정 프로젝트';
            var work = document.getElementById('ai-work-input').value || '작업내용 미입력';
            var qty = document.getElementById('ai-qty-input').value || '0';
            var unit = document.getElementById('ai-unit-input').value || '';
            document.getElementById('ai-plan-preview').innerHTML =
              '<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px;margin-bottom:14px">'
              +'<div style="padding:10px;background:var(--bg-subtle);border-radius:8px"><div style="font-size:10px;color:var(--text-tertiary)">작업명</div><div style="font-weight:700;font-size:12px;margin-top:4px">'+project+'</div></div>'
              +'<div style="padding:10px;background:var(--bg-subtle);border-radius:8px"><div style="font-size:10px;color:var(--text-tertiary)">예정 작업량</div><div style="font-weight:700;font-size:12px;margin-top:4px">'+qty+' '+unit+'</div></div>'
              +'<div style="padding:10px;background:rgba(245,158,11,.08);border-radius:8px"><div style="font-size:10px;color:var(--status-warning)">승인 상태</div><div style="font-weight:700;font-size:12px;margin-top:4px;color:var(--status-warning)">초안</div></div>'
              +'</div>'
              +'<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">'
              +'<div><div style="font-size:12px;font-weight:700;margin-bottom:6px;color:var(--brand-primary)">PHA 위험성 분석</div><ul style="margin:0;padding-left:18px;font-size:12px;line-height:1.8;color:var(--text-secondary)"><li>감전 및 전기 접촉 위험</li><li>사다리 사용 중 추락 위험</li><li>천장 내부 이물질 낙하 위험</li><li>무리한 자세로 인한 근골격계 부담</li></ul></div>'
              +'<div><div style="font-size:12px;font-weight:700;margin-bottom:6px;color:var(--status-success)">PTP 작업 전 계획</div><ol style="margin:0;padding-left:18px;font-size:12px;line-height:1.8;color:var(--text-secondary)"><li>작업구역 설정 및 출입 통제</li><li>전원 차단 및 무전압 확인</li><li>사다리 점검 및 2인 1조 배치</li><li>배선 정리, 신규 케이블 포설</li><li>정리정돈 및 완료 사진 기록</li></ol></div>'
              +'</div><div style="margin-top:14px;padding:12px;background:var(--bg-subtle);border-radius:8px;font-size:12px;color:var(--text-secondary);line-height:1.7"><b style="color:var(--text-primary)">TBM 멘트:</b> 오늘 작업은 '+work+' 주요 위험은 감전과 추락입니다. 전원 차단 확인 전 작업하지 않고, 이상 상황 발생 시 즉시 작업을 중지합니다.</div>'
              +'<div style="display:flex;gap:8px;margin-top:14px"><button class="btn-primary"><i class="ph ph-check-circle"></i> 현장 책임자 승인</button><button class="btn-secondary"><i class="ph ph-pencil"></i> 수정</button></div>';
          }

          function buildProgressResult() {
            var done = parseFloat(document.getElementById('done-qty-input').value || '0');
            var total = parseFloat(document.getElementById('total-qty-input').value || '0');
            var rate = total > 0 ? Math.round(done / total * 100) : 0;
            var remain = Math.max(total - done, 0);
            document.getElementById('progress-result').innerHTML =
              '<div style="display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:14px">'
              +'<div style="padding:10px;background:var(--bg-subtle);border-radius:8px"><div style="font-size:10px;color:var(--text-tertiary)">예정</div><div style="font-size:20px;font-weight:700">'+total+'</div></div>'
              +'<div style="padding:10px;background:rgba(16,185,129,.08);border-radius:8px"><div style="font-size:10px;color:var(--status-success)">완료</div><div style="font-size:20px;font-weight:700;color:var(--status-success)">'+done+'</div></div>'
              +'<div style="padding:10px;background:rgba(245,158,11,.08);border-radius:8px"><div style="font-size:10px;color:var(--status-warning)">잔여</div><div style="font-size:20px;font-weight:700;color:var(--status-warning)">'+remain+'</div></div>'
              +'<div style="padding:10px;background:rgba(37,99,235,.08);border-radius:8px"><div style="font-size:10px;color:var(--brand-primary)">AI 추천</div><div style="font-size:20px;font-weight:700;color:var(--brand-primary)">'+rate+'%</div></div>'
              +'</div>'+progressBar(rate)
              +'<div style="margin-top:14px;padding:12px;background:var(--bg-subtle);border-radius:8px;font-size:12px;color:var(--text-secondary);line-height:1.7">AI 분석: 실제 완료내용 기준으로 '+rate+'% 반영을 추천합니다. 지연 사유는 자재 부족과 천장 내부 장애물로 요약됩니다. 잔여 '+remain+'은 다음 작업으로 자동 생성할 수 있습니다.</div>'
              +'<div style="display:flex;align-items:center;gap:8px;margin-top:14px"><input class="search-inline" style="width:90px" value="'+rate+'%"><button class="btn-primary"><i class="ph ph-check-circle"></i> 공정율 확정 반영</button><button class="btn-secondary"><i class="ph ph-arrow-clockwise"></i> 다음 작업 생성</button></div>';
          }

          document.querySelectorAll('#safety-tabs .tab-btn').forEach(function(btn){
            btn.addEventListener('click', function(){
              document.querySelectorAll('#safety-tabs .tab-btn').forEach(function(b){ b.classList.remove('active'); });
              btn.classList.add('active');
              document.querySelectorAll('#page-container .tab-content').forEach(function(c){ c.style.display='none'; });
              document.getElementById(btn.getAttribute('data-tab')).style.display='block';
            });
          });
          document.getElementById('ai-generate-plan').addEventListener('click', buildPlanPreview);
          document.getElementById('ai-progress-btn').addEventListener('click', buildProgressResult);
          document.getElementById('safety-new-work-btn').addEventListener('click', function(){
            document.querySelector('#safety-tabs [data-tab="s-ai-plan"]').click();
            document.getElementById('ai-work-input').focus();
          });
          buildPlanPreview();
          buildProgressResult();
        } catch(err){ renderError('안전관리 로딩 실패: '+err.message); console.error(err); }
      }

      // ── HR ──────────────────────────────────────────
      // 직원 QR 셀프 등록 — 현장을 고르면 인쇄용 QR 포스터를 열고, 작업자가 스캔해 직접 입사지원.
      window.openWorkerJoinModal = async function () {
        var host = document.getElementById('worker-join-modal-root');
        if (!host) { host = document.createElement('div'); host.id = 'worker-join-modal-root'; document.body.appendChild(host); }
        host.innerHTML =
          '<div style="position:fixed;inset:0;background:rgba(0,0,0,.7);z-index:10002;display:flex;align-items:center;justify-content:center;padding:20px">' +
          '<div class="panel" style="width:580px;max-width:96vw;max-height:88vh;margin:0;display:flex;flex-direction:column">' +
          '<div class="panel-header"><div class="panel-title"><i class="ph ph-qr-code"></i> 직원 QR 셀프 등록</div><button id="wj-close" class="icon-btn"><i class="ph ph-x"></i></button></div>' +
          '<div class="panel-body padded" id="wj-body" style="overflow-y:auto"><div style="color:var(--text-tertiary);font-size:13px">현장 목록을 불러오는 중…</div></div></div></div>';
        host.querySelector('#wj-close').addEventListener('click', function () { host.innerHTML = ''; });

        var sites = [];
        try { sites = await gsRun('api_getSiteList', [], []); } catch (e) { /* ignore */ }
        var body = host.querySelector('#wj-body');
        if (!body) return;
        if (!sites || !sites.length) {
          body.innerHTML = '<div style="text-align:center;color:var(--text-tertiary);padding:24px;font-size:13px">등록된 현장이 없습니다. 관리자 → 현장(PROJECT) 관리에서 현장을 먼저 등록하세요.</div>';
          return;
        }
        body.innerHTML =
          '<div style="margin-bottom:12px"><a class="btn-secondary" href="/join?lang=ko" target="_blank" rel="noopener"><i class="ph ph-lock-simple"></i> 직원 등록 (관리자용 · 로그인 필요)</a></div>' +
          '<div style="font-size:13px;line-height:1.6;margin-bottom:12px"><b>현장 QR 하나로 등록·출퇴근</b>합니다. 신규 작업자는 이름·전화번호만 입력하면 그 자리에서 등록됩니다. 이미 등록된 사람은 전화번호 뒷 4자리로 본인을 찾고, 출근·퇴근 버튼만 누릅니다. 인사담당자는 직원 관리에서 신규 직원의 소속을 확인하고 추가정보·W-9 링크를 전달하세요.</div>' +
          '<div style="margin-bottom:12px"><button class="btn-secondary" style="padding:7px 12px;font-size:12px" onclick="window.openCompanyTypeModal()"><i class="ph ph-buildings"></i> 회사 구분 설정 (자사 / 협력사)</button></div>' +
          sites.map(function (s) {
            var quickPoster = '/gate/' + s.id + '/qr';
            // 작업자에게 건네는 링크는 «로그인 없이 열리는» 두 칸짜리 등록 화면이어야 한다.
            // 예전에는 /join 을 복사해 줬는데 그건 인사담당자 전용(로그인 필요)이라,
            // 받은 작업자는 등록 화면 대신 로그인 화면을 만났다.
            var quickForm = window.location.origin + '/gate/' + s.id + '?lang=ko';
            var fullPoster = '/member/site/' + s.id + '/apply/qr';
            return '<div style="display:flex;align-items:center;gap:8px;padding:11px 0;border-bottom:1px solid var(--border-subtle);flex-wrap:wrap">' +
              '<div style="flex:1;min-width:120px"><div style="font-size:13px;font-weight:600;color:var(--text-primary)">' + dashEsc(s.code) + ' · ' + dashEsc(s.name) + '</div>' +
              '<div style="font-size:10.5px;color:var(--text-tertiary);font-family:var(--font-mono,monospace);white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' + dashEsc(quickForm) + '</div></div>' +
              '<button class="btn-secondary" style="padding:6px 9px;font-size:12px" onclick="window.wjCopyLink(\'' + quickForm + '\', this)"><i class="ph ph-link"></i> 링크</button>' +
              '<button class="btn-primary" style="padding:6px 10px;font-size:12px;background:#0877BD;border-color:#0877BD" onclick="window.open(\'' + quickPoster + '\',\'_blank\')" title="등록과 출퇴근에 같은 QR을 사용합니다"><i class="ph ph-qr-code"></i> 현장 QR 인쇄</button>' +
              '</div>';
          }).join('');
      };
      window.wjCopyLink = function (url, btn) {
        if (navigator.clipboard) {
          navigator.clipboard.writeText(url).then(function () {
            if (btn) { var o = btn.innerHTML; btn.innerHTML = '<i class="ph ph-check"></i> 복사됨'; setTimeout(function () { btn.innerHTML = o; }, 1500); }
          });
        }
      };

      // 회사 구분(자사/협력사) — 간편 등록 QR 한 장으로 고용 형태를 자동 판정하는 근거 데이터.
      window.openCompanyTypeModal = async function () {
        var host = document.getElementById('company-type-modal-root');
        if (!host) { host = document.createElement('div'); host.id = 'company-type-modal-root'; document.body.appendChild(host); }
        host.innerHTML =
          '<div style="position:fixed;inset:0;background:rgba(0,0,0,.7);z-index:10003;display:flex;align-items:center;justify-content:center;padding:20px">' +
          '<div class="panel" style="width:620px;max-width:96vw;max-height:88vh;margin:0;display:flex;flex-direction:column">' +
          '<div class="panel-header"><div class="panel-title"><i class="ph ph-buildings"></i> 회사 구분 설정</div><button id="ct-close" class="icon-btn"><i class="ph ph-x"></i></button></div>' +
          '<div class="panel-body padded" id="ct-body" style="overflow-y:auto"><div style="color:var(--text-tertiary);font-size:13px">불러오는 중…</div></div></div></div>';
        host.querySelector('#ct-close').addEventListener('click', function () { host.innerHTML = ''; });
        window.ctLoad();
      };

      window.ctLoad = async function () {
        var host = document.getElementById('company-type-modal-root');
        if (!host) return;
        var body = host.querySelector('#ct-body');
        if (!body) return;
        if (window.apiCache) delete window.apiCache['api_getCompanyTypes[]'];
        var d = null;
        try { d = await gsRun('api_getCompanyTypes', [], null); } catch (e) { /* ignore */ }
        if (!d || !d.companies) { body.innerHTML = '<div style="color:var(--status-danger);font-size:13px">회사 목록을 불러오지 못했습니다.</div>'; return; }

        var warn = d.unclassified > 0
          ? '<div style="background:#fffbeb;border:1px solid #fde68a;color:#92400e;border-radius:10px;padding:10px 12px;font-size:12px;margin-bottom:12px"><b>미지정 ' + d.unclassified + '개</b> — 미지정 회사로 등록하는 작업자에게는 등록 폼이 소속 구분을 직접 묻습니다. 지금 지정해 두면 작업자는 회사만 고르면 됩니다.</div>'
          : '<div style="background:#ecfdf5;border:1px solid #a7f3d0;color:#047857;border-radius:10px;padding:10px 12px;font-size:12px;margin-bottom:12px">모든 회사가 분류되어 있습니다. 작업자는 소속회사만 고르면 고용 형태가 자동 지정됩니다.</div>';

        var opts = Object.keys(d.options || {});
        var rows = d.companies.map(function (c) {
          var sel = '<select class="wbs-edit-field" style="width:170px;padding:6px 8px;font-size:12px" onchange="window.ctSave(' + c.id + ', this.value, this)">' +
            opts.map(function (k) {
              return '<option value="' + k + '"' + (c.type === k ? ' selected' : '') + '>' + dashEsc(d.options[k]) + '</option>';
            }).join('') + '</select>';
          return '<tr style="border-bottom:1px solid var(--border-subtle)">' +
            '<td style="padding:8px 0"><div style="font-size:13px;font-weight:600">' + dashEsc(c.name) + '</div>' +
            '<div style="font-size:10.5px;color:var(--text-tertiary)">' + dashEsc(c.code) + ' · 등록 인원 ' + c.workers + '명</div></td>' +
            '<td style="padding:8px 0;text-align:right">' + sel + '</td></tr>';
        }).join('');

        body.innerHTML = warn +
          '<div style="font-size:12px;color:var(--text-secondary);margin-bottom:10px"><b>자사</b> 소속 → 직접고용(시급 관리). <b>협력사</b> 소속 → 간접고용(출역 인원 관리, 퇴근 미기록 시 16:00 자동 마감).</div>' +
          (rows ? '<table style="width:100%;border-collapse:collapse">' + rows + '</table>'
                : '<div style="color:var(--text-tertiary);font-size:12px">등록된 회사가 없습니다.</div>');
      };

      window.ctSave = async function (id, type, el) {
        if (el) el.disabled = true;
        var res = null;
        try { res = await gsRun('api_setCompanyType', [id, type], null); } catch (e) { /* ignore */ }
        if (el) el.disabled = false;
        if (!res || !res.success) { alert((res && res.error) || '회사 구분 저장에 실패했습니다.'); return; }
        window.ctLoad();
      };

      // 오늘 출역 현황 — 직접고용은 '몇 시간', 협력사는 '몇 명' 관점으로 나눠 본다.
      window.openDailyHeadcountModal = async function () {
        var host = document.getElementById('headcount-modal-root');
        if (!host) { host = document.createElement('div'); host.id = 'headcount-modal-root'; document.body.appendChild(host); }
        host.innerHTML =
          '<div style="position:fixed;inset:0;background:rgba(0,0,0,.7);z-index:10002;display:flex;align-items:center;justify-content:center;padding:20px">' +
          '<div class="panel" style="width:760px;max-width:96vw;max-height:90vh;margin:0;display:flex;flex-direction:column">' +
          '<div class="panel-header"><div class="panel-title"><i class="ph ph-users-three"></i> 오늘 출역 현황</div><button id="hc-close" class="icon-btn"><i class="ph ph-x"></i></button></div>' +
          '<div class="panel-body padded" style="overflow-y:auto">' +
          '<div style="display:flex;gap:8px;align-items:center;margin-bottom:12px;flex-wrap:wrap">' +
          '<select id="hc-site" class="wbs-edit-field" style="max-width:260px"><option value="">전체 현장</option></select>' +
          '<input id="hc-date" type="date" class="wbs-edit-field" style="max-width:170px">' +
          '<button class="btn-secondary" style="padding:6px 12px;font-size:12px" id="hc-reload"><i class="ph ph-arrow-clockwise"></i> 새로고침</button>' +
          '</div><div id="hc-body"><div style="color:var(--text-tertiary);font-size:13px">불러오는 중…</div></div>' +
          '</div></div></div>';
        host.querySelector('#hc-close').addEventListener('click', function () { host.innerHTML = ''; });

        var sel = host.querySelector('#hc-site');
        var sites = [];
        try { sites = await gsRun('api_getSiteList', [], []); } catch (e) { /* ignore */ }
        (sites || []).forEach(function (s) {
          var o = document.createElement('option'); o.value = s.id; o.textContent = s.code + ' · ' + s.name; sel.appendChild(o);
        });
        sel.addEventListener('change', function () { window.hcLoad(); });
        host.querySelector('#hc-date').addEventListener('change', function () { window.hcLoad(); });
        host.querySelector('#hc-reload').addEventListener('click', function () { window.hcLoad(true); });
        window.hcLoad();
      };

      window.hcLoad = async function (fresh) {
        var host = document.getElementById('headcount-modal-root');
        if (!host) return;
        var body = host.querySelector('#hc-body');
        var siteId = host.querySelector('#hc-site').value || '';
        var date = host.querySelector('#hc-date').value || '';
        if (!body) return;
        if (fresh && window.apiCache) { delete window.apiCache['api_getDailyHeadcount'+ JSON.stringify([siteId, date])]; }
        body.innerHTML = '<div style="color:var(--text-tertiary);font-size:13px">불러오는 중…</div>';
        var d = null;
        try { d = await gsRun('api_getDailyHeadcount', [siteId, date], null); } catch (e) { /* ignore */ }
        if (!d) { body.innerHTML = '<div style="color:var(--status-danger);font-size:13px">출역 현황을 불러오지 못했습니다.</div>'; return; }
        host.querySelector('#hc-date').value = d.date || '';

        var kpi =
          '<div class="kpi-row" style="grid-template-columns:repeat(3,1fr);gap:10px;margin-bottom:14px">' +
          '<div class="kpi-card" style="padding:10px 12px"><div class="kpi-label" style="font-size:10px">직접고용 (시급)</div>' +
            '<div class="kpi-value" style="font-size:22px;color:#4338ca;line-height:1.1">' + (d.direct.count || 0) + '명</div>' +
            '<div class="kpi-meta" style="font-size:9.5px;color:var(--text-secondary)">총 ' + (d.direct.workedHours || 0) + 'h · 평균 ' + (d.direct.avgHours || 0) + 'h</div></div>' +
          '<div class="kpi-card" style="padding:10px 12px"><div class="kpi-label" style="font-size:10px">협력사 (간접고용)</div>' +
            '<div class="kpi-value" style="font-size:22px;color:#047857;line-height:1.1">' + (d.indirect.count || 0) + '명</div>' +
            '<div class="kpi-meta" style="font-size:9.5px;color:var(--text-secondary)">퇴근 미기록 ' + (d.indirect.open || 0) + '명 · 16:00 자동마감</div></div>' +
          '<div class="kpi-card" style="padding:10px 12px"><div class="kpi-label" style="font-size:10px">퇴근 미기록 (직접고용)</div>' +
            '<div class="kpi-value" style="font-size:22px;color:' + ((d.direct.open || 0) > 0 ? 'var(--status-danger)' : 'var(--status-success)') + ';line-height:1.1">' + (d.direct.open || 0) + '명</div>' +
            '<div class="kpi-meta" style="font-size:9.5px;color:var(--text-secondary)">자동마감 안 함 — 확인 필요</div></div>' +
          '</div>';

        var comp = (d.companies || []).map(function (c) {
          var color = c.type === 'indirect' ? '#047857' : '#4338ca';
          return '<tr style="border-bottom:1px solid var(--border-subtle)">' +
            '<td style="padding:7px 0;font-size:12px">' + dashEsc(c.company) + '</td>' +
            '<td style="padding:7px 0"><span style="color:' + color + ';font-size:11px;font-weight:700">' + dashEsc(c.typeLabel) + '</span></td>' +
            '<td style="padding:7px 0;text-align:right;font-size:13px;font-weight:700">' + c.count + '명</td>' +
            '<td style="padding:7px 0;text-align:right;font-size:12px;color:var(--text-secondary)">' + (c.type === 'indirect' ? '—' : c.hours + 'h') + '</td>' +
            '<td style="padding:7px 0;text-align:right;font-size:12px;color:' + (c.open > 0 ? 'var(--status-danger)' : 'var(--text-tertiary)') + '">' + c.open + '</td>' +
            '</tr>';
        }).join('');

        var rows = (d.workers || []).map(function (w) {
          return '<tr style="border-bottom:1px solid var(--border-subtle)">' +
            '<td style="padding:6px 0;font-size:12px">' + dashEsc(w.name) + '</td>' +
            '<td style="padding:6px 0;font-size:11.5px;color:var(--text-secondary)">' + dashEsc(w.company) + '</td>' +
            '<td style="padding:6px 0;font-size:11.5px;color:var(--text-secondary)">' + dashEsc(w.trade || '') + '</td>' +
            '<td style="padding:6px 0;font-size:11.5px;color:' + (w.type === 'indirect' ? '#047857' : '#4338ca') + ';font-weight:700">' + dashEsc(w.typeLabel) + '</td>' +
            '<td style="padding:6px 0;text-align:right;font-size:12px">' + (w.in || '—') + '</td>' +
            '<td style="padding:6px 0;text-align:right;font-size:12px">' + (w.out || (w.open ? '재실' : '—')) + '</td>' +
            '<td style="padding:6px 0;text-align:right;font-size:12px;font-weight:700">' + (w.type === 'indirect' ? '—' : w.hours + 'h') + '</td>' +
            '</tr>';
        }).join('');

        body.innerHTML = kpi +
          '<div style="font-size:12.5px;font-weight:700;margin:4px 0 6px">업체별 출역</div>' +
          (comp ? '<table style="width:100%;border-collapse:collapse;margin-bottom:16px"><thead><tr style="border-bottom:1px solid var(--border-subtle)">' +
            '<th style="text-align:left;font-size:10.5px;color:var(--text-tertiary);padding-bottom:5px">업체</th>' +
            '<th style="text-align:left;font-size:10.5px;color:var(--text-tertiary)">고용형태</th>' +
            '<th style="text-align:right;font-size:10.5px;color:var(--text-tertiary)">인원</th>' +
            '<th style="text-align:right;font-size:10.5px;color:var(--text-tertiary)">근무시간</th>' +
            '<th style="text-align:right;font-size:10.5px;color:var(--text-tertiary)">미퇴근</th>' +
            '</tr></thead><tbody>' + comp + '</tbody></table>'
            : '<div style="color:var(--text-tertiary);font-size:12px;margin-bottom:16px">오늘 출근 기록이 없습니다.</div>') +
          '<div style="font-size:12.5px;font-weight:700;margin:4px 0 6px">인원 상세</div>' +
          (rows ? '<table style="width:100%;border-collapse:collapse"><thead><tr style="border-bottom:1px solid var(--border-subtle)">' +
            '<th style="text-align:left;font-size:10.5px;color:var(--text-tertiary);padding-bottom:5px">이름</th>' +
            '<th style="text-align:left;font-size:10.5px;color:var(--text-tertiary)">소속</th>' +
            '<th style="text-align:left;font-size:10.5px;color:var(--text-tertiary)">공정</th>' +
            '<th style="text-align:left;font-size:10.5px;color:var(--text-tertiary)">형태</th>' +
            '<th style="text-align:right;font-size:10.5px;color:var(--text-tertiary)">출근</th>' +
            '<th style="text-align:right;font-size:10.5px;color:var(--text-tertiary)">퇴근</th>' +
            '<th style="text-align:right;font-size:10.5px;color:var(--text-tertiary)">시간</th>' +
            '</tr></thead><tbody>' + rows + '</tbody></table>' : '');
      };

      // 현장 WiFi(BSSID) 등록 — 하이브리드 자동 출퇴근의 실내 확인 기반.
      window.openSiteWifiModal = async function () {
        var host = document.getElementById('site-wifi-modal-root');
        if (!host) { host = document.createElement('div'); host.id = 'site-wifi-modal-root'; document.body.appendChild(host); }
        host.innerHTML =
          '<div style="position:fixed;inset:0;background:rgba(0,0,0,.7);z-index:10002;display:flex;align-items:center;justify-content:center;padding:20px">' +
          '<div class="panel" style="width:640px;max-width:96vw;max-height:90vh;margin:0;display:flex;flex-direction:column">' +
          '<div class="panel-header"><div class="panel-title"><i class="ph ph-wifi-high"></i> 현장 WiFi 등록 (자동 출퇴근용)</div><button id="sw-close" class="icon-btn"><i class="ph ph-x"></i></button></div>' +
          '<div class="panel-body padded" style="overflow-y:auto">' +
          '<div style="font-size:12px;color:var(--text-secondary);margin-bottom:12px">현장 WiFi 공유기(AP)의 <b>BSSID(MAC 주소)</b>를 등록하면, 작업자가 그 AP에 연결됐을 때 <b>실내에서도 현장에 있음</b>이 확인됩니다(GPS 안 잡히는 철골 안 보완). 이름(SSID)이 아닌 BSSID로 검증해 가짜 WiFi를 막습니다.</div>' +
          '<label style="font-size:12px;color:var(--text-primary);font-weight:600;display:block;margin-bottom:6px">현장 선택</label>' +
          '<select id="sw-site" class="wbs-edit-field"><option value="">현장을 선택하세요</option></select>' +
          '<div id="sw-body" style="margin-top:14px"></div>' +
          '</div></div></div>';
        host.querySelector('#sw-close').addEventListener('click', function () { host.innerHTML = ''; });

        var sel = host.querySelector('#sw-site');
        var sites = [];
        try { sites = await gsRun('api_getSiteList', [], []); } catch (e) { /* ignore */ }
        (sites || []).forEach(function (s) {
          var o = document.createElement('option'); o.value = s.id; o.textContent = s.code + ' · ' + s.name; sel.appendChild(o);
        });
        sel.addEventListener('change', function () { window.swLoad(sel.value); });
      };

      window.swLoad = async function (siteId) {
        var body = document.getElementById('sw-body');
        if (!body) return;
        if (!siteId) { body.innerHTML = ''; return; }
        body.innerHTML = '<div style="color:var(--text-tertiary);font-size:13px;padding:12px">불러오는 중…</div>';
        var d = await gsRun('api_getSiteWifi', [siteId], { success: false, aps: [] });
        if (!d || !d.success) { body.innerHTML = '<div style="color:var(--status-danger);font-size:13px;padding:12px">' + dashEsc((d && d.error) || '불러오기 실패') + '</div>'; return; }

        var geo = d.geofence || {};
        var geoWarn = (geo.lat == null || geo.lng == null || !geo.radius)
          ? '<div style="background:rgba(245,158,11,.12);border:1px solid rgba(245,158,11,.4);border-radius:8px;padding:9px 12px;font-size:11.5px;color:#f59e0b;margin-bottom:12px"><i class="ph ph-warning"></i> 이 현장은 GPS 지오펜스(위도·경도·반경)가 설정되지 않았습니다. 관리자 → 현장 관리에서 위치·반경을 입력하면 실외 자동 출퇴근이 활성화됩니다.</div>'
          : '<div style="font-size:11.5px;color:var(--text-tertiary);margin-bottom:12px">GPS 지오펜스: 반경 <b style="color:var(--text-secondary)">' + geo.radius + 'm</b> (실외 경계). 실내는 아래 현장 네트워크가 맡습니다.</div>';

        var rows = (d.aps || []).length ? (d.aps || []).map(function (a) {
          var isNet = a.kind === 'network';
          return '<div style="display:flex;align-items:center;gap:10px;padding:9px 0;border-bottom:1px solid var(--border-subtle)">' +
            '<i class="ph ' + (isNet ? 'ph-globe-simple' : 'ph-wifi-high') + '" style="color:' + (a.active ? 'var(--status-success)' : 'var(--text-tertiary)') + '"></i>' +
            '<div style="flex:1;min-width:0"><div class="cell-mono" style="font-size:12.5px;color:var(--text-primary)">' + dashEsc(a.bssid) + '</div>' +
            '<div style="font-size:10.5px;color:var(--text-tertiary)">' + dashEsc([a.kindLabel, a.ssid, a.label].filter(Boolean).join(' · ') || '—') + '</div></div>' +
            '<button class="icon-btn" title="삭제" style="color:var(--status-danger)" onclick="window.swDelete(' + a.id + ',\'' + siteId + '\')"><i class="ph ph-trash"></i></button></div>';
        }).join('') : '<div style="padding:14px;text-align:center;color:var(--text-tertiary);font-size:12.5px">등록된 AP가 없습니다. 아래에서 추가하세요.</div>';

        body.innerHTML = geoWarn +
          '<div class="docs-card" style="border:1px solid var(--border-subtle);border-radius:10px;padding:6px 14px;margin-bottom:14px">' + rows + '</div>' +
          '<div style="background:rgba(34,197,94,.10);border:1px solid rgba(34,197,94,.35);border-radius:8px;padding:11px 13px;margin-bottom:12px;display:flex;align-items:center;gap:12px;flex-wrap:wrap">' +
          '<div style="flex:1;min-width:220px;font-size:11.5px;color:var(--text-secondary);line-height:1.55">' +
          '지금 이 화면을 <b style="color:var(--text-primary)">현장 WiFi</b>에서 열었다면 이 주소가 그 현장의 주소입니다. 한 번 누르면 등록됩니다.' +
          '<div class="cell-mono" style="font-size:12.5px;color:var(--text-primary);margin-top:4px">' + dashEsc(d.myIp || '—') + '</div></div>' +
          '<button class="btn-primary" style="height:36px;white-space:nowrap" onclick="window.swSaveMyIp(\'' + siteId + '\')"><i class="ph ph-globe-simple"></i> 현재 접속 주소 등록</button>' +
          '</div>' +
          '<div style="display:grid;grid-template-columns:auto 1.4fr 1fr 1fr auto;gap:8px;align-items:end">' +
          '<div><label style="font-size:11px;color:var(--text-tertiary)">종류</label>' +
          '<select id="sw-kind" class="wbs-edit-field" onchange="window.swKindChanged()">' +
          '<option value="bssid">공유기 MAC</option><option value="network">공인 IP 대역</option></select></div>' +
          '<div><label style="font-size:11px;color:var(--text-tertiary)" id="sw-value-label">BSSID (MAC) *</label><input id="sw-bssid" class="wbs-edit-field" placeholder="a4:5e:60:11:22:33"></div>' +
          '<div><label style="font-size:11px;color:var(--text-tertiary)">WiFi 이름(SSID)</label><input id="sw-ssid" class="wbs-edit-field" placeholder="SITE-WIFI"></div>' +
          '<div><label style="font-size:11px;color:var(--text-tertiary)">위치 메모</label><input id="sw-label" class="wbs-edit-field" placeholder="정문 / B동 2층"></div>' +
          '<button class="btn-primary" style="height:38px" onclick="window.swSave(\'' + siteId + '\')"><i class="ph ph-plus"></i> 추가</button>' +
          '</div>' +
          '<div id="sw-hint" style="font-size:10.5px;color:var(--text-tertiary);margin-top:8px"></div>';
        window.swKindChanged();
      };

      // 종류에 따라 안내가 달라진다 — MAC 과 IP 는 생김새도, 구하는 법도, 쓸 수 있는 시점도 다르다.
      window.swKindChanged = function () {
        var kind = ((document.getElementById('sw-kind') || {}).value) || 'bssid';
        var input = document.getElementById('sw-bssid');
        var label = document.getElementById('sw-value-label');
        var hint = document.getElementById('sw-hint');
        if (!input || !label || !hint) return;
        if (kind === 'network') {
          label.textContent = '공인 IP 또는 대역 *';
          input.placeholder = '203.0.113.24 또는 203.0.113.0/24';
          hint.innerHTML = '현장 인터넷 회선의 바깥 주소입니다. <b>웹 브라우저에서도 바로 동작합니다</b> — 폰이 알려주는 값이 아니라 서버가 요청에서 직접 보기 때문입니다. 회선 주소가 고정이 아니면 대역(/24)으로 넣으세요.';
        } else {
          label.textContent = 'BSSID (MAC) *';
          input.placeholder = 'a4:5e:60:11:22:33';
          hint.innerHTML = '가장 정확하지만 <b>네이티브 앱이 나와야 동작합니다</b> — 웹 브라우저는 접속한 WiFi 의 MAC 을 읽을 수 없습니다. 한 공유기가 2.4/5GHz 로 BSSID 가 다르면 둘 다 등록하세요.';
        }
      };

      // 현장 WiFi 에서 이 화면을 열고 누르면 그 회선 주소가 등록된다.
      window.swSaveMyIp = async function (siteId) {
        var d = await gsRun('api_getSiteWifi', [siteId], { success: false });
        if (!d || !d.success || !d.myIp) { alert('현재 접속 주소를 확인하지 못했습니다.'); return; }
        if (!confirm(d.myIp + ' 을(를) 이 현장의 네트워크로 등록할까요?\n\n현장 WiFi 가 아닌 곳(휴대폰 데이터·집)에서 누르면 엉뚱한 주소가 들어갑니다.')) return;
        var r = await gsRun('api_saveSiteWifi', [siteId, { kind: 'network', bssid: d.myIp, label: '현재 접속 주소로 등록' }], { success: false });
        if (window.apiCache) Object.keys(window.apiCache).forEach(function (k) { if (k.indexOf('api_getSiteWifi') >= 0) delete window.apiCache[k]; });
        if (!r || !r.success) { alert('저장 실패: ' + ((r && r.error) || '오류')); return; }
        window.swLoad(siteId);
      };

      window.swSave = async function (siteId) {
        var bssid = (document.getElementById('sw-bssid') || {}).value || '';
        if (!bssid.trim()) { alert('값을 입력하세요.'); return; }
        var payload = { kind: ((document.getElementById('sw-kind') || {}).value) || 'bssid', bssid: bssid.trim(), ssid: (document.getElementById('sw-ssid') || {}).value || '', label: (document.getElementById('sw-label') || {}).value || '' };
        var r = await gsRun('api_saveSiteWifi', [siteId, payload], { success: false });
        if (window.apiCache) Object.keys(window.apiCache).forEach(function (k) { if (k.indexOf('api_getSiteWifi') >= 0) delete window.apiCache[k]; });
        if (!r || !r.success) { alert('저장 실패: ' + ((r && r.error) || '오류')); return; }
        window.swLoad(siteId);
      };

      window.swDelete = async function (id, siteId) {
        if (!confirm('이 AP를 삭제할까요?')) return;
        await gsRun('api_deleteSiteWifi', [id], { success: false });
        if (window.apiCache) Object.keys(window.apiCache).forEach(function (k) { if (k.indexOf('api_getSiteWifi') >= 0) delete window.apiCache[k]; });
        window.swLoad(siteId);
      };

      async function renderHR() {
        pageContainer.innerHTML = skeleton();
        try {
          var userRole = (authenticatedAccount.raw_role || '').toLowerCase();
          var isAdmin = ['super_admin', 'admin', 'hr_manager', 'site_manager'].includes(userRole);
          var isGlobal = (_siteId() === 'ALL');

          if (!isAdmin) {
            pageContainer.innerHTML =
              '<div class="header-section"><div><h1 class="page-title">📍 내 출퇴근 등록 (GPS)</h1>' +
              '<p class="page-subtitle">현장 반경 내에서 출근 및 퇴근을 기록합니다.</p></div></div>' +
              '<div id="tab-my-commute" style="display:block;">' + (typeof window._myCommuteHtmlTemplate === 'function' ? window._myCommuteHtmlTemplate() : '') + '</div>';

            if (typeof window.loadMyCommuteLogs === 'function') window.loadMyCommuteLogs();
            if (typeof window.initMyCommuteGps === 'function') window.initMyCommuteGps();
            return;
          }

          // 통합뷰: getHRData(stats/personnel) + getAttendanceLive(global merged)
          // 단일뷰: getHRData + getDailyTeamMatrix + getDailyAttendanceDetail 병렬
          var hrData, attendance, teamMatrix, attendDetail;
          var queryDate = window._hrSelectedDate || '';  // 날짜 선택기 상태
          if (isGlobal) {
            [hrData, attendance] = await Promise.all([
              window.API.getHRData(),
              window.API.getAttendanceLive()
            ]);
          } else {
            [hrData, teamMatrix, attendDetail] = await Promise.all([
              window.API.getHRData(),
              window.API.getDailyTeamMatrix(),
              window.API.getDailyAttendanceDetail(queryDate)
            ]);
            attendance = hrData ? (hrData.attendance || {}) : {};
          }

          var stats     = hrData ? (hrData.stats || { total: 0, active: 0, onLeave: 0, visaExpiringSoon: 0, safetyExpiring: 0 }) : { total: 0, active: 0, onLeave: 0, visaExpiringSoon: 0, safetyExpiring: 0 };
          var personnel = hrData ? (hrData.list || []) : [];

          // ── 현장별 사이트 배지 색상 맵 ──
          var siteColors = {
            'HFF-02':  '#f59e0b',
            'LGES-AZ': '#2563eb',
            'NV-05':   '#10b981',
            'SST-03':  '#8b5cf6',
            'HWH-04':  '#ef4444',
          };
          function siteBadge(siteId) {
            var c = siteColors[siteId] || '#64748b';
            return '<span style="display:inline-block;padding:1px 7px;border-radius:4px;font-size:10px;font-weight:700;color:white;background:' + c + ';margin-left:4px">' + (siteId || '') + '</span>';
          }

          // ─────────────────────────────────
          // 🌐 통합 뷰 모드
          // ─────────────────────────────────
          if (isGlobal && attendance && attendance.mode === 'global') {
            var ss = attendance.siteStats || {};
            var siteKeys = Object.keys(ss);

            // 현장별 요약 카드
            var siteCardsHtml = siteKeys.map(function(sid) {
              var s = ss[sid];
              var pct = s.totalActive > 0 ? Math.round(s.presentCount / s.totalActive * 100) : 0;
              var c = siteColors[sid] || '#64748b';
              return '<div class="kpi-card" style="border-top:3px solid ' + c + '">' +
                '<div class="kpi-label">' + siteBadge(sid) + ' ' + (s.siteName || sid) + '</div>' +
                '<div class="kpi-value" style="color:' + c + '">' + s.presentCount +
                '<span style="font-size:12px;color:var(--text-tertiary);font-weight:400"> / ' + s.totalActive + '</span></div>' +
                '<div style="background:var(--border-subtle);border-radius:4px;height:6px;margin-top:8px">' +
                '<div style="background:' + c + ';height:6px;border-radius:4px;width:' + pct + '%"></div></div>' +
                '<div class="kpi-meta" style="margin-top:6px"><span style="color:var(--text-secondary)">출근율 ' + pct + '%</span></div>' +
                '</div>';
            }).join('');

            // 통합 출근자 목록 (현장 배지 포함)
            var globalCheckedInHtml = (attendance.checkedIn || []).map(function(e) {
              var checkoutCell = e.checkOut ? e.checkOut : '<span style="color:var(--text-tertiary)">근무중</span>';
              return '<tr><td class="cell-primary">' + (e.name || '-') + '</td>' +
                '<td><span class="tag">' + (e.company || '-') + '</span></td>' +
                '<td>' + (e.team || 'None') + '</td>' +
                '<td>' + siteBadge(e.site) + '</td>' +
                '<td class="cell-mono" style="color:var(--status-success)">' + (e.checkIn || '-') + '</td>' +
                '<td class="cell-mono">' + checkoutCell + '</td></tr>';
            }).join('');

            var globalAbsentHtml = (attendance.notCheckedIn || []).length === 0
              ? '<div style="padding:32px;text-align:center;color:var(--status-success)"><i class="ph ph-check-circle" style="font-size:36px;display:block;margin-bottom:8px"></i>전원 출근 완료</div>'
              : '<table class="data-table"><thead><tr><th>성명</th><th>소속</th><th>현장</th><th>NFC UID</th></tr></thead><tbody>' +
                (attendance.notCheckedIn || []).map(function(e) {
                  return '<tr><td class="cell-primary" style="color:var(--status-warning)">' + (e.name || '-') + '</td>' +
                    '<td><span class="tag">' + (e.company || '-') + '</span></td>' +
                    '<td>' + siteBadge(e.site) + '</td>' +
                    '<td class="cell-mono" style="font-size:10px">' + (e.nfcUid || '-') + '</td></tr>';
                }).join('') + '</tbody></table>';

            pageContainer.innerHTML =
              '<div class="header-section"><div>' +
              '<h1 class="page-title">🌐 통합 현황 — 전체 현장</h1>' +
              '<p class="page-subtitle">모든 연동 현장의 출퇴근 데이터를 통합 집계합니다 (' + attendance.date + ')</p></div>' +
              '<div class="action-row"><button class="btn-secondary" onclick="window.openDailyHeadcountModal()"><i class="ph ph-users-three"></i> 오늘 출역 현황</button><button class="btn-secondary" onclick="window.openWorkerJoinModal()"><i class="ph ph-qr-code"></i> 직원 QR 등록</button><button class="btn-secondary" onclick="window.openSiteWifiModal()"><i class="ph ph-wifi-high"></i> 현장 WiFi 등록</button><button class="btn-secondary" onclick="openMasterSheet()"><i class="ph ph-table"></i> 마스터 시트</button></div></div>' +
              // 전체 KPI
              '<div class="kpi-row" style="grid-template-columns:repeat(4,1fr)">' +
              '<div class="kpi-card"><div class="kpi-label">전체 출근 인원 <i class="ph ph-users" style="font-size:14px;color:var(--text-tertiary)"></i></div>' +
              '<div class="kpi-value" style="color:var(--status-success)">' + attendance.totalPresent + '<span style="font-size:12px;color:var(--text-tertiary);font-weight:400"> / ' + attendance.totalWorkers + '</span></div>' +
              '<div class="kpi-meta"><span style="color:var(--text-secondary)">전체 합산 출근</span></div></div>' +
              '<div class="kpi-card"><div class="kpi-label">미출근 <i class="ph ph-user-minus" style="font-size:14px;color:var(--status-warning)"></i></div>' +
              '<div class="kpi-value" style="color:var(--status-warning)">' + attendance.absentCount + '</div>' +
              '<div class="kpi-meta"><span style="color:var(--text-secondary)">전체 미체크인</span></div></div>' +
              '<div class="kpi-card"><div class="kpi-label">연동 현장 수 <i class="ph ph-buildings" style="font-size:14px;color:var(--brand-primary)"></i></div>' +
              '<div class="kpi-value" style="color:var(--brand-primary)">' + attendance.activeSiteCount + '</div>' +
              '<div class="kpi-meta"><span style="color:var(--text-secondary)">활성 현장</span></div></div>' +
              '<div class="kpi-card"><div class="kpi-label">전체 인원 <i class="ph ph-identification-badge" style="font-size:14px;color:var(--text-tertiary)"></i></div>' +
              '<div class="kpi-value">' + stats.total + '</div>' +
              '<div class="kpi-meta"><span style="color:var(--text-secondary)">ERP 등록 인원</span></div></div>' +
              '</div>' +
              // 현장별 카드
              '<h3 style="font-size:13px;font-weight:700;color:var(--text-secondary);margin:8px 0 12px;text-transform:uppercase;letter-spacing:.06em">현장별 출근 현황</h3>' +
              '<div class="kpi-row" style="grid-template-columns:repeat(' + Math.min(siteKeys.length, 4) + ',1fr);margin-bottom:16px">' + siteCardsHtml + '</div>' +
              // 출퇴근 탭
              '<div class="tab-nav" id="hr-tabs"><button class="tab-btn" data-tab="global">🌐 글로벌 현황</button><button class="tab-btn active" data-tab="attendance">🌐 통합 출퇴근 목록</button><button class="tab-btn" data-tab="personnel">👤 인원 마스터</button></div>' +
              '<div id="tab-global" style="display:none"></div><div id="tab-attendance">' +
              '<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px">' +
              '<div class="panel"><div class="panel-header"><div class="panel-title" style="color:var(--status-success)"><i class="ph ph-check-circle"></i> 출근 완료 (' + attendance.totalPresent + '명)</div></div>' +
              '<div class="panel-body"><table class="data-table"><thead><tr><th>성명</th><th>소속</th><th>팀</th><th>현장</th><th>체크인</th><th>퇴근</th></tr></thead><tbody>' + (globalCheckedInHtml || '<tr><td colspan="6" style="text-align:center;color:var(--text-tertiary)">출근 기록 없음</td></tr>') + '</tbody></table></div></div>' +
              '<div class="panel"><div class="panel-header"><div class="panel-title" style="color:var(--status-warning)"><i class="ph ph-warning"></i> 미출근 (' + attendance.absentCount + '명)</div></div>' +
              '<div class="panel-body">' + globalAbsentHtml + '</div></div></div></div>' +
              '<div id="tab-personnel" style="display:none">' +
              '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-identification-card"></i> 인원 마스터 (전체)</div>' +
              '<input type="text" class="search-inline" id="hr-search" placeholder="이름, ID, 소속 검색..."></div>' +
              '<div class="panel-body"><table class="data-table" id="hr-table"><thead><tr><th>인원ID</th><th>성명</th><th>소속</th><th>직종</th><th>현장</th><th>비자만료</th><th>안전교육</th><th>앱 화면</th></tr></thead><tbody>' +
              personnel.map(function(p) {
                return '<tr><td class="cell-mono">' + p.id + '</td><td class="cell-primary">' + p.nameEn + '</td>' +
                  '<td><span class="tag">' + p.company + '</span></td><td>' + p.role + '</td>' +
                  '<td>' + siteBadge(p.site) + '</td><td class="cell-mono">' + (p.visaExpiry || '-') + '</td>' +
                  '<td>' + statusPill(p.safety) + '</td>' + workerScreenCell(p) + '</tr>';
              }).join('') +
              '</tbody></table></div></div></div>';

          } else {
            // ─────────────────────────────────
            // 🏗️ 단일 현장 모드 (기존 로직 유지)
            // ─────────────────────────────────
            var teamSummaryHtml = (attendance.teamSummary || []).map(function (t) {
              return '<div style="background:var(--bg-base);border:1px solid var(--border-subtle);border-radius:6px;padding:10px 14px;text-align:center">' +
                '<div style="font-size:10px;color:var(--text-tertiary);font-weight:700;text-transform:uppercase;margin-bottom:4px">' + t.team + '</div>' +
                '<div style="font-size:22px;font-weight:700;font-family:var(--font-mono)">' + t.count + '</div>' +
                '<div style="font-size:10px;color:var(--text-tertiary)">명</div></div>';
            }).join('');

            var checkedInHtml = (attendance.checkedIn || []).map(function (e) {
              var checkoutCell = e.checkOut ? e.checkOut : '<span style="color:var(--text-tertiary)">근무중</span>';
              return '<tr><td class="cell-primary">' + (e.name||'-') + '</td><td><span class="tag">' + (e.company||'-') + '</span></td><td>' + (e.team||'None') + '</td><td class="cell-mono" style="color:var(--status-success)">' + (e.checkIn||'-') + '</td><td class="cell-mono">' + checkoutCell + '</td></tr>';
            }).join('');

            var absentHtml = (attendance.absentCount || 0) === 0
              ? '<div style="padding:40px;text-align:center;color:var(--status-success)"><i class="ph ph-check-circle" style="font-size:40px;display:block;margin-bottom:8px"></i>전원 출근 완료</div>'
              : '<table class="data-table"><thead><tr><th>성명</th><th>소속</th><th>NFC UID</th></tr></thead><tbody>' +
                (attendance.notCheckedIn || []).map(function (e) {
                  return '<tr><td class="cell-primary" style="color:var(--status-warning)">' + (e.name||'-') + '</td><td><span class="tag">' + (e.company||'-') + '</span></td><td class="cell-mono" style="font-size:10px">' + (e.nfcUid||'-') + '</td></tr>';
                }).join('') + '</tbody></table>';

            var personnelHtml = personnel.map(function (p) {
              var visaExpDate = p.visaExpiry && p.visaExpiry !== '-' ? new Date(p.visaExpiry) : null;
              var today2 = new Date(); var thirtyDays2 = new Date(today2.getTime() + 30*24*60*60*1000);
              var visaClass = '';
              if (visaExpDate) { if (visaExpDate < today2) visaClass = ' style="color:var(--status-danger);font-weight:700"'; else if (visaExpDate < thirtyDays2) visaClass = ' style="color:var(--status-warning);font-weight:600"'; }
              var krName = p.nameKr ? '<br><span style="font-size:10px;color:var(--text-tertiary)">' + p.nameKr + '</span>' : '';
              var wsColor = p.workerStatus === '귀국' ? 'color:var(--text-tertiary)' : p.workerStatus === '퇴사' ? 'color:var(--status-danger)' : 'color:var(--status-success)';
              return '<tr><td class="cell-mono">' + p.id + '</td><td class="cell-primary">' + p.nameEn + krName + '</td>' +
                '<td><span class="tag">' + p.company + '</span></td><td>' + p.role + '</td>' +
                '<td class="cell-mono">' + (p.visa||'-') + '</td><td class="cell-mono"' + visaClass + '>' + (p.visaExpiry||'-') + '</td>' +
                '<td>' + (p.site||'-') + '</td><td><span style="font-size:11px;' + wsColor + '">' + (p.workerStatus||'파견중') + '</span></td>' +
                '<td>' + statusPill(p.safety) + '</td>' + workerScreenCell(p) + '</tr>';
            }).join('');

            var siteLabel = (window.SITE_NAMES && window.SITE_NAMES[_siteId()]) ? window.SITE_NAMES[_siteId()] : _siteId();

            // ── 일일 팀별 구성인원 매트릭스 (ERP 다크 테마 통합 디자인) ──
            var matrixHtml = '';
            if (teamMatrix && teamMatrix.success && teamMatrix.teams && teamMatrix.teams.length > 0) {
              var tm = teamMatrix;
              var dateParts = (tm.date || '').split('-');
              var yy = dateParts[0] || '----', mm = dateParts[1] || '--', dd = dateParts[2] || '--';

              // 색상 토큰 — 의미적 매핑
              var COLOR_MGR = '#f59e0b';   // 관리자 = 주황 (책임자)
              var COLOR_KOR = '#3b82f6';   // 한국인 = 파랑
              var COLOR_LOC = '#10b981';   // 외국인 = 녹색
              var COLOR_TOTAL = '#a78bfa'; // 합계 = 보라 (brand)

              // ── 우측: 인터랙티브 매트릭스 ──
              // Header 1: 팀명
              var thTeams = tm.teams.map(function(t) {
                var icon = (t === 'MAIN') ? 'ph-buildings' :
                           (t.indexOf('CDC') !== -1) ? 'ph-stack' :
                           (t.indexOf('ASSEMBLY') !== -1) ? 'ph-wrench' :
                           (t.indexOf('CLEAN') !== -1) ? 'ph-broom' :
                           (t === '물류' || t.indexOf('LOGI') !== -1) ? 'ph-truck' :
                           (t.indexOf('현장지원') !== -1 || t.indexOf('LAYDOWN') !== -1) ? 'ph-package' :
                           'ph-users-three';
                return '<th style="padding:10px 8px;background:linear-gradient(180deg,rgba(167,139,250,0.18),rgba(167,139,250,0.08));border-bottom:1px solid var(--border-default);color:var(--text-primary);font-size:11px;font-weight:700;letter-spacing:0.3px;text-align:center;text-transform:uppercase;white-space:nowrap">' +
                  '<i class="ph ' + icon + '" style="font-size:13px;color:' + COLOR_TOTAL + ';margin-right:4px"></i>' + t + '</th>';
              }).join('');

              // Header 2: 팀장 이름
              var thForemen = tm.teams.map(function(t) {
                var foreman = (t === 'MAIN') ? '사무실' : (tm.foremen[t] || '—');
                var isOffice = (t === 'MAIN');
                return '<th style="padding:6px 8px;background:var(--bg-base);border-bottom:1px solid var(--border-subtle);color:' +
                  (isOffice ? 'var(--text-tertiary)' : 'var(--text-secondary)') +
                  ';font-size:10px;font-weight:500;text-align:center;font-style:' + (isOffice ? 'italic' : 'normal') + '">' +
                  (isOffice ? '' : '<i class="ph ph-user-circle" style="font-size:11px;margin-right:3px;opacity:0.6"></i>') +
                  foreman + '</th>';
              }).join('');

              // ── 회사별 좌(통계 카드) + 우(자기 팀 매트릭스) 행 빌더 ──
              function getTeamIcon(t) {
                return (t === 'MAIN') ? 'ph-buildings' :
                       (t.indexOf('CDC') !== -1) ? 'ph-stack' :
                       (t.indexOf('ASSEMBLY') !== -1 || t.indexOf('ASSY') !== -1) ? 'ph-wrench' :
                       (t.indexOf('CLEAN') !== -1) ? 'ph-broom' :
                       (t === '물류' || t.indexOf('LOGI') !== -1) ? 'ph-truck' :
                       (t.indexOf('현장지원') !== -1 || t.indexOf('LAYDOWN') !== -1) ? 'ph-package' :
                       (t.indexOf('배관') !== -1) ? 'ph-pipe' :
                       'ph-users-three';
              }

              // 1) 회사가 사용한 팀 추출 (matrix에 카운트가 있는 팀)
              function extractCompanyTeams(companyData) {
                var s = new Set();
                ['관리자','한국인','외국인'].forEach(function(div) {
                  Object.keys((companyData.matrix && companyData.matrix[div]) || {}).forEach(function(t) {
                    if ((companyData.matrix[div][t] || 0) > 0) s.add(t);
                  });
                });
                return [...s].sort(function(a, b) {
                  if (a === 'MAIN') return -1;
                  if (b === 'MAIN') return 1;
                  return 0;
                });
              }

              // 2) 좌측 통계 박스 (회사 단위)
              function buildLeftStatBox(company) {
                var compColor = window.getCompanyColor ? window.getCompanyColor(company.name) : COLOR_TOTAL;
                var t = company.totals || { manager:0, korean:0, local:0, total:0 };
                var pctMgr = t.total > 0 ? Math.round(t.manager/t.total*100) : 0;
                var pctKor = t.total > 0 ? Math.round(t.korean /t.total*100) : 0;
                var pctLoc = t.total > 0 ? Math.round(t.local  /t.total*100) : 0;
                function row(label, count, pct, color, icon) {
                  return '<div style="display:flex;align-items:center;gap:8px;padding:7px 10px;background:var(--bg-base);border-radius:6px;border-left:2px solid ' + color + '">' +
                    '<i class="ph ' + icon + '" style="font-size:13px;color:' + color + ';flex-shrink:0"></i>' +
                    '<span style="font-size:10px;color:var(--text-tertiary);flex:1">' + label + '</span>' +
                    '<span class="cell-mono" style="font-size:14px;font-weight:800;color:' + color + '">' + count + '</span>' +
                    '<span style="font-size:9px;color:var(--text-tertiary);width:28px;text-align:right">' + (count > 0 ? pct + '%' : '-') + '</span>' +
                    '</div>';
                }
                return '<div style="display:flex;flex-direction:column;gap:6px;padding:12px;background:linear-gradient(135deg,' + compColor + '15,transparent);border:1px solid ' + compColor + '44;border-radius:10px;height:fit-content">' +
                  '<div style="display:flex;align-items:center;justify-content:space-between;padding-bottom:8px;border-bottom:1px solid ' + compColor + '33;margin-bottom:4px">' +
                    '<div style="display:flex;align-items:center;gap:6px">' +
                      '<i class="ph ph-buildings" style="font-size:16px;color:' + compColor + '"></i>' +
                      '<span style="font-size:13px;font-weight:800;color:var(--text-primary);letter-spacing:0.3px">' + company.name + '</span>' +
                    '</div>' +
                    '<span class="cell-mono" style="font-size:18px;font-weight:800;color:' + compColor + ';line-height:1">' + (t.total || 0) + '</span>' +
                  '</div>' +
                  row('관리자', t.manager || 0, pctMgr, COLOR_MGR, 'ph-crown') +
                  row('한국인', t.korean  || 0, pctKor, COLOR_KOR, 'ph-flag') +
                  row('외국인', t.local   || 0, pctLoc, COLOR_LOC, 'ph-globe') +
                  '<div style="margin-top:4px;padding:6px 10px;background:' + compColor + '22;border-radius:6px;display:flex;justify-content:space-between;align-items:center">' +
                    '<span style="font-size:10px;color:var(--text-tertiary);font-weight:700;letter-spacing:0.5px;text-transform:uppercase">합계</span>' +
                    '<span class="cell-mono" style="font-size:13px;font-weight:800;color:' + compColor + '">' + (t.total || 0) + ' 명</span>' +
                  '</div>' +
                  '</div>';
              }

              // 3) 우측 매트릭스 (회사 단위 — 자기 팀만)
              function buildRightMatrix(company) {
                var compColor = window.getCompanyColor ? window.getCompanyColor(company.name) : COLOR_TOTAL;
                var compTeams = extractCompanyTeams(company);

                if (compTeams.length === 0) {
                  return '<div style="background:var(--bg-panel);border:1px solid var(--border-subtle);border-radius:10px;padding:32px;text-align:center;color:var(--text-tertiary);font-size:12px;display:flex;align-items:center;justify-content:center">' +
                    '<i class="ph ph-clock-counter-clockwise" style="font-size:18px;margin-right:8px;opacity:0.5"></i>오늘 출근 데이터 없음</div>';
                }

                var thTeams = compTeams.map(function(t) {
                  return '<th style="padding:9px 8px;background:linear-gradient(180deg,' + compColor + '25,' + compColor + '08);border-bottom:1px solid ' + compColor + '44;color:var(--text-primary);font-size:11px;font-weight:700;letter-spacing:0.3px;text-align:center;text-transform:uppercase;white-space:nowrap">' +
                    '<i class="ph ' + getTeamIcon(t) + '" style="font-size:13px;color:' + compColor + ';margin-right:4px"></i>' + t + '</th>';
                }).join('');

                var thForemen = compTeams.map(function(t) {
                  var foreman = (t === 'MAIN') ? '사무실' : (tm.foremen[t] || '—');
                  var isOffice = (t === 'MAIN');
                  return '<th style="padding:5px 8px;background:var(--bg-base);border-bottom:1px solid var(--border-subtle);color:' +
                    (isOffice ? 'var(--text-tertiary)' : 'var(--text-secondary)') +
                    ';font-size:10px;font-weight:500;text-align:center;font-style:' + (isOffice ? 'italic' : 'normal') + '">' +
                    (isOffice ? '' : '<i class="ph ph-user-circle" style="font-size:11px;margin-right:3px;opacity:0.6"></i>') +
                    foreman + '</th>';
                }).join('');

                function buildRow(label, rowKey, color, icon) {
                  var cells = compTeams.map(function(t) {
                    var v = (company.matrix[rowKey] && company.matrix[rowKey][t]) || 0;
                    var emptyClass = v === 0 ? 'opacity:0.25' : '';
                    return '<td style="padding:0;border-bottom:1px solid var(--border-subtle);text-align:center;position:relative;height:38px;' + emptyClass + '">' +
                      '<div style="position:relative;display:flex;align-items:center;justify-content:center;height:100%">' +
                      (v > 0 ? '<div style="position:absolute;bottom:0;left:10%;right:10%;height:2px;background:' + color + ';border-radius:1px;opacity:0.7"></div>' : '') +
                      '<span class="cell-mono" style="font-size:14px;font-weight:700;color:' + (v > 0 ? color : 'var(--text-tertiary)') + '">' + v + '</span>' +
                      '</div></td>';
                  }).join('');
                  return '<tr><td style="padding:8px 12px;border-bottom:1px solid var(--border-subtle);background:var(--bg-base);text-align:left;font-weight:600;font-size:12px;color:var(--text-primary);white-space:nowrap">' +
                    '<i class="ph ' + icon + '" style="color:' + color + ';margin-right:6px;font-size:13px"></i>' + label + '</td>' +
                    cells + '</tr>';
                }

                var subtotalCells = compTeams.map(function(t) {
                  var v = company.subtotals && company.subtotals[t] ? company.subtotals[t] : 0;
                  return '<td style="padding:10px 8px;background:linear-gradient(180deg,' + compColor + '20,transparent);text-align:center">' +
                    '<span class="cell-mono" style="font-size:15px;font-weight:800;color:' + (v > 0 ? compColor : 'var(--text-tertiary)') + '">' + v + '</span></td>';
                }).join('');

                return '<div style="background:var(--bg-panel);border:1px solid ' + compColor + '33;border-radius:10px;overflow:hidden">' +
                    '<div style="overflow-x:auto"><table style="width:100%;border-collapse:collapse">' +
                      '<thead>' +
                        '<tr><th style="padding:9px 12px;background:linear-gradient(180deg,' + compColor + '25,' + compColor + '08);border-bottom:1px solid ' + compColor + '44;color:var(--text-tertiary);font-size:10px;font-weight:700;letter-spacing:1px;text-align:left;text-transform:uppercase">TEAM</th>' + thTeams + '</tr>' +
                        '<tr><th style="padding:5px 12px;background:var(--bg-base);border-bottom:1px solid var(--border-subtle);color:var(--text-tertiary);font-size:9px;font-weight:600;letter-spacing:0.5px;text-align:left;text-transform:uppercase">FOREMAN</th>' + thForemen + '</tr>' +
                      '</thead>' +
                      '<tbody>' +
                        buildRow('관리자', '관리자', COLOR_MGR, 'ph-crown') +
                        buildRow('한국인', '한국인', COLOR_KOR, 'ph-flag') +
                        buildRow('외국인', '외국인', COLOR_LOC, 'ph-globe') +
                        '<tr style="border-top:2px solid ' + compColor + '44">' +
                          '<td style="padding:10px 12px;background:linear-gradient(90deg,' + compColor + '22,' + compColor + '08);text-align:left;font-weight:800;font-size:12px;color:var(--text-primary);letter-spacing:0.3px">' +
                          '<i class="ph ph-equals" style="color:' + compColor + ';margin-right:6px;font-size:13px"></i>소 계</td>' +
                          subtotalCells + '</tr>' +
                      '</tbody>' +
                    '</table></div>' +
                  '</div>';
              }

              // 4) 회사 목록 — 등록 회사 모두 포함, 출근 많은 순 정렬
              var companies = (tm.byCompany || []).slice();
              var registered = tm.registered || { managerByCompany: {} };
              var existingNames = new Set(companies.map(function(c) { return c.name; }));
              Object.keys(registered.managerByCompany || {}).forEach(function(cn) {
                if (!existingNames.has(cn)) {
                  companies.push({
                    name: cn,
                    matrix: { '관리자': {}, '한국인': {}, '외국인': {} },
                    totals: { manager: 0, korean: 0, local: 0, total: 0 },
                    subtotals: {}
                  });
                }
              });
              companies.sort(function(a, b) { return (b.totals.total || 0) - (a.totals.total || 0); });

              // 5) 회사별 행 (좌측 박스 + 우측 매트릭스) HTML
              var companyRowsHtml = companies.length === 0
                ? '<div style="padding:32px;text-align:center;color:var(--text-tertiary)">출근 데이터 없음</div>'
                : companies.map(function(c) {
                    return '<div style="display:grid;grid-template-columns:230px 1fr;gap:14px;align-items:start">' +
                      buildLeftStatBox(c) +
                      buildRightMatrix(c) +
                      '</div>';
                  }).join('');

              // 6) 하단 전체 합계 (모든 회사 합산)
              var grandTotal = tm.totals.grandTotal || 0;
              var grandHtml = '<div style="margin-top:6px;padding:14px 18px;background:linear-gradient(135deg,' + COLOR_TOTAL + '22,' + COLOR_TOTAL + '08);border:1px solid ' + COLOR_TOTAL + '44;border-radius:10px;display:flex;align-items:center;justify-content:space-between;gap:18px">' +
                '<div style="display:flex;align-items:center;gap:8px">' +
                  '<i class="ph ph-users-four" style="font-size:22px;color:' + COLOR_TOTAL + '"></i>' +
                  '<span style="font-size:13px;font-weight:800;color:var(--text-primary);letter-spacing:0.3px">전체 합계</span>' +
                  '<span class="cell-mono" style="font-size:11px;color:var(--text-tertiary);background:var(--bg-base);padding:3px 8px;border-radius:4px">' + companies.length + '개사</span>' +
                '</div>' +
                '<div style="display:flex;align-items:center;gap:18px;font-size:12px">' +
                  '<span style="display:flex;align-items:center;gap:5px"><i class="ph ph-crown" style="color:' + COLOR_MGR + '"></i><span style="color:var(--text-tertiary)">관리자</span><span class="cell-mono" style="color:' + COLOR_MGR + ';font-weight:800">' + (tm.totals.manager||0) + '</span></span>' +
                  '<span style="display:flex;align-items:center;gap:5px"><i class="ph ph-flag" style="color:' + COLOR_KOR + '"></i><span style="color:var(--text-tertiary)">한국인</span><span class="cell-mono" style="color:' + COLOR_KOR + ';font-weight:800">' + (tm.totals.korean||0) + '</span></span>' +
                  '<span style="display:flex;align-items:center;gap:5px"><i class="ph ph-globe" style="color:' + COLOR_LOC + '"></i><span style="color:var(--text-tertiary)">외국인</span><span class="cell-mono" style="color:' + COLOR_LOC + ';font-weight:800">' + (tm.totals.local||0) + '</span></span>' +
                  '<span style="display:flex;align-items:center;gap:5px;padding-left:14px;border-left:1px solid var(--border-default)"><span style="color:var(--text-tertiary)">총</span><span class="cell-mono" style="font-size:18px;color:' + COLOR_TOTAL + ';font-weight:800">' + grandTotal + '</span><span style="color:var(--text-tertiary)">명</span></span>' +
                '</div></div>';

              var unclassifiedHtml = (tm.unclassified && tm.unclassified.length > 0)
                ? '<div style="margin-top:8px;display:flex;align-items:center;gap:8px;padding:10px 12px;background:rgba(239,68,68,0.10);border-radius:8px;border:1px solid rgba(239,68,68,0.25);font-size:11px;color:var(--status-danger)">' +
                  '<i class="ph ph-warning"></i>P열 미분류 <strong>' + tm.unclassified.length + '명</strong> (관리자 수동 지정 필요)</div>'
                : '';

              // ── 전체 패널 컨테이너 ──
              matrixHtml =
                '<div class="panel" style="margin-bottom:16px;overflow:hidden">' +
                  '<div class="panel-header" style="background:linear-gradient(90deg,rgba(167,139,250,0.10),transparent);border-bottom:1px solid var(--border-default);padding:14px 18px;display:flex;align-items:center;justify-content:space-between">' +
                    '<div class="panel-title" style="display:flex;align-items:center;gap:10px">' +
                      '<i class="ph ph-chart-bar" style="font-size:18px;color:' + COLOR_TOTAL + '"></i>' +
                      '<span style="color:var(--text-primary);font-weight:700;font-size:14px">일일 회사·팀별 구성인원</span>' +
                      '<span style="font-size:10px;padding:3px 8px;background:rgba(167,139,250,0.15);color:' + COLOR_TOTAL + ';border-radius:4px;font-weight:600;letter-spacing:0.3px">' + yy + '.' + mm + '.' + dd + '</span>' +
                    '</div>' +
                    '<div style="display:flex;align-items:center;gap:6px;font-size:11px;color:var(--text-tertiary)">' +
                      '<i class="ph ph-clock"></i>' +
                      '<span>실시간 PAYABLE_TIMESHEET 집계</span>' +
                    '</div>' +
                  '</div>' +
                  '<div class="panel-body" style="padding:14px;display:flex;flex-direction:column;gap:14px">' +
                    companyRowsHtml +
                    grandHtml +
                    unclassifiedHtml +
                  '</div>' +
                '</div>';
            }

            // KPI 신규 의미: 본사 통합 인원현황
            var regInfo = (teamMatrix && teamMatrix.registered) || { total: stats.total || 0, managerTotal: 0, managerByCompany: {} };
            var totals = (teamMatrix && teamMatrix.totals) || { manager: 0, korean: 0, local: 0, grandTotal: 0 };
            var totalAttended = totals.grandTotal || 0;
            var totalAbsent = (regInfo.total || 0) - totalAttended;
            // 회사별 관리자 분포 미니 표시
            var mgrCompanyHint = Object.keys(regInfo.managerByCompany || {}).map(function(cn) {
              return cn + ' ' + regInfo.managerByCompany[cn];
            }).join(' · ');

            pageContainer.innerHTML =
              '<div class="header-section"><div><h1 class="page-title">인사 / 출퇴근 관리</h1>' +
              '<p class="page-subtitle">' + ORG_NAME + ' 총 인원 현황 (' + (attendance.date||'') + ')</p></div>' +
              '<div class="action-row"><button class="btn-secondary" onclick="window.openDailyHeadcountModal()"><i class="ph ph-users-three"></i> 오늘 출역 현황</button><button class="btn-secondary" onclick="window.openWorkerJoinModal()"><i class="ph ph-qr-code"></i> 직원 QR 등록</button><button class="btn-secondary" onclick="window.openSiteWifiModal()"><i class="ph ph-wifi-high"></i> 현장 WiFi 등록</button><button class="btn-primary" onclick="window.downloadHrAttendanceExcel()"><i class="ph ph-file-xls"></i> 현황보고 엑셀 다운로드</button></div></div>' +
              // 60% 압축 KPI 카드 — padding/font 축소
              '<div class="kpi-row" style="grid-template-columns:repeat(5,1fr);gap:10px;margin-bottom:12px">' +
              '<div class="kpi-card" style="padding:10px 12px"><div class="kpi-label" style="font-size:10px">관리자 총합<i class="ph ph-crown" style="font-size:12px;color:#f59e0b"></i></div>' +
                '<div class="kpi-value" style="font-size:22px;color:#f59e0b;line-height:1.1">' + (regInfo.managerTotal || 0) + '</div>' +
                '<div class="kpi-meta" style="font-size:9px"><span style="color:var(--text-secondary)">' + (mgrCompanyHint || '회사별 등록 합계') + '</span></div></div>' +
              '<div class="kpi-card" style="padding:10px 12px"><div class="kpi-label" style="font-size:10px">한국인<i class="ph ph-flag" style="font-size:12px;color:#3b82f6"></i></div>' +
                '<div class="kpi-value" style="font-size:22px;color:#3b82f6;line-height:1.1">' + (totals.korean || 0) + '</div>' +
                '<div class="kpi-meta" style="font-size:9px"><span style="color:var(--text-secondary)">오늘 출근</span></div></div>' +
              '<div class="kpi-card" style="padding:10px 12px"><div class="kpi-label" style="font-size:10px">외국인<i class="ph ph-globe" style="font-size:12px;color:#10b981"></i></div>' +
                '<div class="kpi-value" style="font-size:22px;color:#10b981;line-height:1.1">' + (totals.local || 0) + '</div>' +
                '<div class="kpi-meta" style="font-size:9px"><span style="color:var(--text-secondary)">오늘 출근</span></div></div>' +
              '<div class="kpi-card" style="padding:10px 12px"><div class="kpi-label" style="font-size:10px">총 등록인원<i class="ph ph-identification-card" style="font-size:12px;color:var(--brand-primary)"></i></div>' +
                '<div class="kpi-value" style="font-size:22px;color:var(--brand-primary);line-height:1.1">' + (regInfo.total || 0) + '</div>' +
                '<div class="kpi-meta" style="font-size:9px"><span style="color:var(--text-secondary)">Active 인원</span></div></div>' +
              '<div class="kpi-card" style="padding:10px 12px"><div class="kpi-label" style="font-size:10px">총 출석<i class="ph ph-identification-badge" style="font-size:12px;color:var(--status-success)"></i></div>' +
                '<div class="kpi-value" style="font-size:22px;color:var(--status-success);line-height:1.1">' + totalAttended + '</div>' +
                '<div class="kpi-meta" style="font-size:9px"><span style="color:var(--status-warning)">미출석 ' + totalAbsent + '명</span></div></div>' +
              '</div>' +
              '<div class="tab-nav" id="hr-tabs"><button class="tab-btn active" data-tab="labor">🔗 공정 배치</button><button class="tab-btn" data-tab="global">🌐 글로벌 현황</button><button class="tab-btn" data-tab="attendance">🔖 출퇴근 현황</button><button class="tab-btn" data-tab="personnel">👤 인원 마스터</button></div>' +
              '<div id="tab-labor"><div style="padding:32px;text-align:center;color:var(--text-tertiary)"><i class="ph ph-spinner ph-spin"></i> 공정 배치 현황 로딩 중...</div></div>' +
              '<div id="tab-global" style="display:none"></div><div id="tab-attendance" style="display:none">' +
              matrixHtml +
              // ── 출근 상세 보고 (좌) + 회사별 통계 도표 (우) — 컨테이너만 ──
              '<div style="display:grid;grid-template-columns:1.2fr 1fr;gap:16px" class="hr-detail-grid">' +
                '<div id="attendance-detail-panel" class="panel"><div class="panel-header" style="display:flex;justify-content:space-between;align-items:center">' +
                  '<div class="panel-title" style="color:var(--status-success)"><i class="ph ph-list-bullets"></i> 출근 상세 보고</div>' +
                  '<span style="font-size:11px;color:var(--text-tertiary)" id="att-detail-count"></span>' +
                '</div><div class="panel-body" id="attendance-detail-body" style="padding:0"><div style="padding:32px;text-align:center;color:var(--text-tertiary)"><i class="ph ph-spinner ph-spin"></i> 로딩 중...</div></div></div>' +
                '<div id="company-stats-panel" class="panel"><div class="panel-header" style="display:flex;justify-content:space-between;align-items:center;gap:12px">' +
                  '<div class="panel-title" style="color:var(--brand-primary)"><i class="ph ph-chart-bar-horizontal"></i> 회사별/팀별 통계</div>' +
                  '<div style="display:flex;align-items:center;gap:6px">' +
                    '<button onclick="window.shiftStatsDate(-1)" style="background:var(--bg-base);border:1px solid var(--border-default);color:var(--text-primary);width:28px;height:28px;border-radius:6px;cursor:pointer">‹</button>' +
                    '<input id="stats-date-picker" type="date" value="' + (attendance.date || '') + '" style="background:var(--bg-base);border:1px solid var(--border-default);color:var(--text-primary);padding:4px 8px;border-radius:6px;font-size:12px;cursor:pointer" onchange="window.loadCompanyStats(this.value)">' +
                    '<button onclick="window.shiftStatsDate(1)" style="background:var(--bg-base);border:1px solid var(--border-default);color:var(--text-primary);width:28px;height:28px;border-radius:6px;cursor:pointer">›</button>' +
                  '</div>' +
                '</div><div class="panel-body" id="company-stats-body" style="padding:16px"><div style="padding:32px;text-align:center;color:var(--text-tertiary)"><i class="ph ph-spinner ph-spin"></i> 로딩 중...</div></div></div>' +
              '</div>' +
              '</div>' +
              '<div id="tab-personnel" style="display:none">' +
              '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-identification-card"></i> 인원 마스터</div>' +
              '<input type="text" class="search-inline" id="hr-search" placeholder="이름, ID, 소속 검색..."></div>' +
              '<div class="panel-body"><table class="data-table" id="hr-table"><thead><tr><th>인원ID</th><th>성명</th><th>소속</th><th>직종</th><th>국적</th><th>비자만료</th><th>현장</th><th>상태</th><th>안전교육</th><th>앱 화면</th></tr></thead><tbody>' + personnelHtml + '</tbody></table></div></div></div>';
          }

          // 공통: 탭 이벤트 + 검색
          function ensureGlobalTab() {
            var gt = document.getElementById('tab-global');
            if (gt && !gt.getAttribute('data-loaded')) { gt.setAttribute('data-loaded', '1'); window.renderGlobalHrInto(gt, true); }
          }
          function ensureLaborTab() {
            var lt = document.getElementById('tab-labor');
            if (lt && !lt.getAttribute('data-loaded')) { lt.setAttribute('data-loaded', '1'); window.renderLaborAllocation(lt); }
          }
          document.querySelectorAll('#hr-tabs .tab-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
              document.querySelectorAll('#hr-tabs .tab-btn').forEach(function (b) { b.classList.remove('active'); });
              btn.classList.add('active');
              var tab = btn.dataset.tab;
              var lb = document.getElementById('tab-labor'); if (lb) lb.style.display = tab === 'labor' ? '' : 'none';
              var g = document.getElementById('tab-global'); if (g) g.style.display = tab === 'global' ? '' : 'none';
              document.getElementById('tab-attendance').style.display = tab === 'attendance' ? '' : 'none';
              document.getElementById('tab-personnel').style.display = tab === 'personnel' ? '' : 'none';
              if (tab === 'global') ensureGlobalTab();
              if (tab === 'labor') ensureLaborTab();
            });
          });
          // 기본 진입 탭이 공정 배치이므로 즉시 로드
          ensureLaborTab();
          if (window._pendingHrTab) {
            var pendingHrTab = window._pendingHrTab;
            window._pendingHrTab = null;
            var pendingHrTabButton = document.querySelector('#hr-tabs .tab-btn[data-tab="' + pendingHrTab + '"]');
            if (pendingHrTabButton) pendingHrTabButton.click();
          }
          var srch = document.getElementById('hr-search');
          if (srch) {
            srch.addEventListener('input', function () {
              var q = this.value.toLowerCase();
              document.querySelectorAll('#hr-table tbody tr').forEach(function (row) {
                row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
              });
            });
          }

          // 출근 상세 보고 + 회사별 통계 비동기 로드 (단일 현장 뷰일 때만)
          if (!isGlobal && document.getElementById('attendance-detail-body')) {
            window.loadAttendanceDetail(attendance.date || null);
            window.loadCompanyStats(attendance.date || null);
          }
        } catch (err) { renderError('인원 데이터 로딩 실패: ' + err.message); console.error(err); }
      }

      // ─────────────────────────────────────────────
      // 🔗 공정 배치 현황 — 오늘 WBS 작업 계획인원 vs 실투입(안전카드 서명)
      // ─────────────────────────────────────────────
      window.renderLaborAllocation = async function (host) {
        var el = (typeof host === 'string') ? document.getElementById(host) : host;
        if (!el) return;
        el.innerHTML = '<div style="padding:32px;text-align:center;color:var(--text-tertiary)"><i class="ph ph-spinner ph-spin"></i> 공정 배치 현황 로딩 중...</div>';
        try {
          var d = await window.API.getLaborAllocation();
          if (!d || d.success === false) { el.innerHTML = '<div class="panel"><div class="panel-body" style="padding:24px;color:var(--status-warning)">공정 배치 데이터를 불러오지 못했습니다.</div></div>'; return; }
          var items = d.items || [];
          var k = d.kpi || {};
          var fillRate = (k.demand > 0) ? Math.round((k.assigned || 0) / k.demand * 100) : 0;
          var mhRate = (k.plannedMH > 0) ? Math.round((k.actualMH || 0) / k.plannedMH * 100) : 0;

          var STATUS = {
            na:             { label: '인원계획없음', color: 'var(--text-tertiary)', bg: 'transparent' },
            surplus:        { label: '초과 투입',    color: '#3b82f6', bg: 'rgba(59,130,246,.08)' },
            ok:             { label: '충족',         color: '#10b981', bg: 'rgba(16,185,129,.08)' },
            short:          { label: '인력 부족',    color: '#f59e0b', bg: 'rgba(245,158,11,.10)' },
            critical_short: { label: '임계 부족',    color: '#ef4444', bg: 'rgba(239,68,68,.12)' }
          };

          var kpi =
            '<div class="kpi-grid" style="grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:16px">' +
              '<div class="kpi-card"><div class="kpi-label">오늘 출역 / 필요</div>' +
                '<div class="kpi-value" style="color:var(--brand-primary)">' + (k.present || 0) + ' <span style="font-size:14px;color:var(--text-tertiary)">/ ' + (k.demand || 0) + '명</span></div>' +
                '<div class="kpi-meta"><span style="color:var(--text-secondary)">미배치 ' + (k.unassigned || 0) + '명</span></div></div>' +
              '<div class="kpi-card"><div class="kpi-label">공정 배치율</div>' +
                '<div class="kpi-value" style="color:' + (fillRate >= 90 ? '#10b981' : (fillRate >= 60 ? '#f59e0b' : '#ef4444')) + '">' + fillRate + '%</div>' +
                '<div class="kpi-meta"><span style="color:var(--text-secondary)">실투입 ' + (k.assigned || 0) + ' / 계획 ' + (k.demand || 0) + '</span></div></div>' +
              '<div class="kpi-card"><div class="kpi-label">임계작업 인력부족</div>' +
                '<div class="kpi-value" style="color:' + ((k.criticalShort || 0) > 0 ? '#ef4444' : '#10b981') + '">' + (k.criticalShort || 0) + '<span style="font-size:14px;color:var(--text-tertiary)"> 건</span></div>' +
                '<div class="kpi-meta"><span style="color:' + ((k.criticalShort || 0) > 0 ? 'var(--status-danger)' : 'var(--text-secondary)') + '">' + ((k.criticalShort || 0) > 0 ? '즉시 인원 보강 필요' : '임계경로 정상') + '</span></div></div>' +
              '<div class="kpi-card"><div class="kpi-label">공수 (MH)</div>' +
                '<div class="kpi-value" style="color:var(--brand-primary)">' + (k.actualMH || 0) + '<span style="font-size:14px;color:var(--text-tertiary)"> / ' + (k.plannedMH || 0) + '</span></div>' +
                '<div class="kpi-meta"><span style="color:var(--text-secondary)">달성 ' + mhRate + '%</span></div></div>' +
            '</div>';

          var rows = items.map(function (r) {
            var st = STATUS[r.status] || STATUS.na;
            var pct = r.fillPct || 0;
            var tradeTxt = r.tradeLabel ? (r.tradeLabel + (r.trade ? ' (' + r.trade + ')' : '')) : (r.trade || '-');
            var critBadge = r.isCritical ? '<span title="임계경로" style="display:inline-block;margin-left:6px;font-size:9px;font-weight:700;color:#ef4444;border:1px solid #ef4444;border-radius:4px;padding:0 4px">CP</span>' : '';
            var ehsBadge = r.ehsHigh ? '<span title="고위험 작업" style="display:inline-block;margin-left:4px;font-size:9px;font-weight:700;color:#f59e0b;border:1px solid #f59e0b;border-radius:4px;padding:0 4px">EHS</span>' : '';
            return '<tr style="background:' + st.bg + '">' +
              '<td><div style="font-weight:600">' + (r.name || '-') + critBadge + ehsBadge + '</div><div style="font-size:10px;color:var(--text-tertiary)">' + (r.wbsId || r.activityId || '') + '</div></td>' +
              '<td>' + tradeTxt + '</td>' +
              '<td class="tac" style="font-weight:600">' + r.planned + '</td>' +
              '<td class="tac" style="font-weight:700;color:' + st.color + '">' + r.actual + (r.shortBy > 0 ? ' <span style="font-size:10px;color:#ef4444">(-' + r.shortBy + ')</span>' : '') + '</td>' +
              '<td style="min-width:120px"><div style="display:flex;align-items:center;gap:8px"><div style="flex:1;height:7px;border-radius:4px;background:var(--bg-base);overflow:hidden"><div style="height:100%;width:' + Math.min(100, pct) + '%;background:' + st.color + '"></div></div><span style="font-size:11px;color:var(--text-secondary);min-width:34px;text-align:right">' + pct + '%</span></div></td>' +
              '<td class="tac"><span style="font-size:11px;font-weight:600;color:' + st.color + '">' + st.label + '</span></td>' +
            '</tr>';
          }).join('');

          var emptyRow = '<tr><td colspan="6" style="text-align:center;padding:28px;color:var(--text-tertiary)">오늘 진행 중인 공정 작업이 없습니다.</td></tr>';

          el.innerHTML = kpi +
            '<div class="panel"><div class="panel-header" style="display:flex;justify-content:space-between;align-items:center">' +
              '<div class="panel-title" style="color:var(--brand-primary)"><i class="ph ph-users-three"></i> 공정별 인력 배치 현황 <span style="font-size:11px;color:var(--text-tertiary);font-weight:400">· ' + (d.site || '') + ' · ' + (d.date || '') + '</span></div>' +
              '<span style="font-size:11px;color:var(--text-tertiary)">계획인원 ↔ 실투입(안전카드 서명)</span>' +
            '</div>' +
            '<div class="panel-body" style="padding:0;overflow-x:auto"><table class="data-table"><thead><tr>' +
              '<th>공정 (작업)</th><th>공종</th><th class="tac">계획</th><th class="tac">실투입</th><th>충족률</th><th class="tac">상태</th>' +
            '</tr></thead><tbody>' + (rows || emptyRow) + '</tbody></table></div></div>';
        } catch (err) {
          el.innerHTML = '<div class="panel"><div class="panel-body" style="padding:24px;color:var(--status-danger)">공정 배치 로딩 실패: ' + (err && err.message ? err.message : err) + '</div></div>';
          console.error(err);
        }
      };

      // ──────────────────────────────────────────────
      // 👥 출근 상세 보고 — 회사별 → 팀별 그룹핑 렌더
      // ──────────────────────────────────────────────
      window.COMPANY_COLOR = {
        'AUTORICA': '#f59e0b',
        'AUTORICA LLC': '#f59e0b',
        'AI-KOREA': '#3b82f6',
        'AI KOREA': '#3b82f6',
        'M-SOL': '#10b981',
        'MSOL': '#10b981',
        [ORG_NAME]: '#a78bfa'
      };
      window.getCompanyColor = function(name) {
        var k = String(name || '').toUpperCase().replace(/\s+/g, ' ').trim();
        return window.COMPANY_COLOR[k] || window.COMPANY_COLOR[k.replace(/\s+LLC$/, '').trim()] || '#64748b';
      };
      window.getInitials = function(first, last) {
        var f = String(first || '').trim().charAt(0).toUpperCase();
        var l = String(last  || '').trim().charAt(0).toUpperCase();
        return (f + l) || '?';
      };

      window.downloadHrAttendanceExcel = function() {
        var site = (typeof _siteId === 'function') ? _siteId() : 'ALL';
        var picker = document.getElementById('stats-date-picker');
        var date = (picker && picker.value) ? picker.value : '';
        var url = '/hr/attendance/export?site=' + encodeURIComponent(site) + (date ? '&date=' + encodeURIComponent(date) : '');
        if (typeof showToast === 'function') showToast('현황보고 엑셀을 생성하는 중...');
        window.location.href = url;
      };

      window.loadAttendanceDetail = async function(date) {
        var body = document.getElementById('attendance-detail-body');
        if (!body) return;
        body.innerHTML = '<div style="padding:32px;text-align:center;color:var(--text-tertiary)"><i class="ph ph-spinner ph-spin"></i> 로딩 중...</div>';
        try {
          var res = await window.API.getAttendanceDetailed(date);
          if (!res.success || !res.companies || res.companies.length === 0) {
            body.innerHTML = '<div style="padding:48px;text-align:center;color:var(--text-tertiary)"><i class="ph ph-info" style="font-size:32px;display:block;margin-bottom:8px;opacity:0.5"></i>해당 날짜에 출근 기록이 없습니다.</div>';
            return;
          }
          var countEl = document.getElementById('att-detail-count');
          if (countEl) countEl.textContent = '총 ' + res.totalCount + '명 · ' + res.companies.length + '개 회사';

          var html = res.companies.map(function(c) {
            var compColor = window.getCompanyColor(c.name);
            var teamsHtml = c.teams.map(function(t) {
              var empsHtml = t.employees.map(function(e) {
                var hasPhoto = e.photoUrl && /^https?:\/\//.test(e.photoUrl);
                // Badge ID escape — 안전한 영숫자만 허용 (사이트ID 같은 잘못된 값 차단)
                var safeBadge = String(e.badgeId || '').replace(/[^A-Za-z0-9_-]/g, '');
                var avatar = hasPhoto
                  ? '<img src="' + e.photoUrl + '" style="width:32px;height:32px;border-radius:50%;object-fit:cover;border:2px solid ' + compColor + '" onerror="this.outerHTML=\'<div style=&quot;width:32px;height:32px;border-radius:50%;background:' + compColor + ';display:flex;align-items:center;justify-content:center;color:white;font-weight:700;font-size:11px;border:2px solid ' + compColor + '&quot;>' + window.getInitials(e.firstName, e.lastName) + '</div>\'">'
                  : '<div style="width:32px;height:32px;border-radius:50%;background:' + compColor + ';display:flex;align-items:center;justify-content:center;color:white;font-weight:700;font-size:11px;border:2px solid ' + compColor + '">' + window.getInitials(e.firstName, e.lastName) + '</div>';
                var nameDisplay = (e.firstName + ' ' + e.lastName).trim() || e.badgeId;
                var statusDot = e.isWorking
                  ? '<span title="근무중" style="display:inline-block;width:6px;height:6px;border-radius:50%;background:var(--status-success);margin-right:4px;animation:pulse 2s infinite"></span>'
                  : '<span title="퇴근완료" style="display:inline-block;width:6px;height:6px;border-radius:50%;background:var(--text-tertiary);margin-right:4px"></span>';
                return '<div data-badge="' + safeBadge + '" onclick="window.openEmpInfoModal(this.dataset.badge)" style="display:flex;align-items:center;gap:10px;padding:8px 14px;border-bottom:1px solid var(--border-subtle);cursor:pointer;transition:background 0.15s" onmouseover="this.style.background=\'rgba(167,139,250,0.08)\'" onmouseout="this.style.background=\'\'">' +
                  avatar +
                  '<div style="flex:1;min-width:0">' +
                    '<div style="font-size:13px;font-weight:600;color:var(--text-primary)">' + statusDot + nameDisplay + '</div>' +
                    '<div style="font-size:10px;color:var(--text-tertiary);margin-top:1px">' +
                      '<span class="cell-mono">' + e.badgeId + '</span>' + (e.role ? ' · ' + e.role : '') + '</div>' +
                  '</div>' +
                  '<div style="text-align:right;flex-shrink:0">' +
                    '<div class="cell-mono" style="font-size:12px;color:var(--status-success);font-weight:700">' + (e.inTime || '-') + '</div>' +
                    '<div style="font-size:10px;color:' + (e.outTime ? 'var(--text-tertiary)' : 'var(--status-warning)') + '">' + (e.outTime || '근무중') + '</div>' +
                  '</div>' +
                  '<i class="ph ph-caret-right" style="color:var(--text-tertiary);font-size:14px;flex-shrink:0"></i>' +
                '</div>';
              }).join('');
              return '<div style="padding:6px 14px;background:rgba(167,139,250,0.05);border-bottom:1px solid var(--border-subtle);font-size:11px;font-weight:600;color:var(--text-secondary);letter-spacing:0.5px;text-transform:uppercase;display:flex;justify-content:space-between;align-items:center">' +
                '<span><i class="ph ph-folder-simple" style="margin-right:6px;color:var(--text-tertiary)"></i>' + t.name + '</span>' +
                '<span style="background:var(--bg-base);padding:2px 8px;border-radius:10px;color:var(--text-tertiary);font-size:10px">' + t.count + '</span>' +
              '</div>' + empsHtml;
            }).join('');
            return '<div style="margin-bottom:0">' +
              '<div style="display:flex;align-items:center;justify-content:space-between;padding:10px 14px;background:linear-gradient(90deg,' + compColor + '22,transparent);border-bottom:1px solid ' + compColor + '44;border-left:3px solid ' + compColor + '">' +
                '<div style="display:flex;align-items:center;gap:10px"><i class="ph ph-buildings" style="color:' + compColor + ';font-size:16px"></i>' +
                  '<span style="font-size:13px;font-weight:700;color:var(--text-primary)">' + c.name + '</span></div>' +
                '<span style="font-size:12px;font-weight:700;color:' + compColor + '">' + c.total + '명</span>' +
              '</div>' + teamsHtml + '</div>';
          }).join('');
          body.innerHTML = '<div style="max-height:600px;overflow-y:auto">' + html + '</div>';
        } catch(err) {
          body.innerHTML = '<div style="padding:32px;text-align:center;color:var(--status-danger)">로딩 실패: ' + err.message + '</div>';
        }
      };

      // ──────────────────────────────────────────────
      // 📊 회사별/팀별 통계 도표 (Stacked Bar + Horizontal Bar)
      // ──────────────────────────────────────────────
      window.loadCompanyStats = async function(date) {
        var body = document.getElementById('company-stats-body');
        if (!body) return;
        body.innerHTML = '<div style="padding:32px;text-align:center;color:var(--text-tertiary)"><i class="ph ph-spinner ph-spin"></i> 통계 집계 중...</div>';
        try {
          var picker = document.getElementById('stats-date-picker');
          if (picker && date) picker.value = date;
          var res = await window.API.getCompanyTeamStats(date);
          if (!res.success || (!res.byCompany.length && !res.byTeam.length)) {
            body.innerHTML = '<div style="padding:48px;text-align:center;color:var(--text-tertiary)"><i class="ph ph-info" style="font-size:32px;display:block;margin-bottom:8px;opacity:0.5"></i>해당 날짜에 데이터가 없습니다.</div>';
            return;
          }

          var COLOR_MGR = '#f59e0b', COLOR_KOR = '#3b82f6', COLOR_LOC = '#10b981';
          var maxCompTotal = Math.max.apply(null, res.byCompany.map(function(c){return c.total;})) || 1;
          var maxTeamCount = Math.max.apply(null, res.byTeam.map(function(t){return t.count;})) || 1;

          // 회사별 누적 막대
          var companyHtml = res.byCompany.map(function(c) {
            var compColor = window.getCompanyColor(c.name);
            var w = (c.total / maxCompTotal) * 100;
            var mgrW = c.total > 0 ? (c.manager / c.total) * 100 : 0;
            var korW = c.total > 0 ? (c.korean  / c.total) * 100 : 0;
            var locW = c.total > 0 ? (c.local   / c.total) * 100 : 0;
            return '<div style="margin-bottom:14px">' +
              '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">' +
                '<span style="font-size:12px;font-weight:700;color:var(--text-primary)"><i class="ph ph-buildings" style="color:' + compColor + ';margin-right:6px"></i>' + c.name + '</span>' +
                '<span class="cell-mono" style="font-size:13px;font-weight:700;color:' + compColor + '">' + c.total + '명</span>' +
              '</div>' +
              '<div style="height:24px;background:var(--bg-base);border-radius:6px;overflow:hidden;display:flex;width:' + w + '%;min-width:60px;border:1px solid var(--border-subtle)">' +
                (c.manager > 0 ? '<div title="관리자 ' + c.manager + '명" style="width:' + mgrW + '%;background:' + COLOR_MGR + ';display:flex;align-items:center;justify-content:center;color:#000;font-size:10px;font-weight:700">' + (mgrW > 12 ? c.manager : '') + '</div>' : '') +
                (c.korean  > 0 ? '<div title="한국인 ' + c.korean  + '명" style="width:' + korW + '%;background:' + COLOR_KOR + ';display:flex;align-items:center;justify-content:center;color:#fff;font-size:10px;font-weight:700">' + (korW > 12 ? c.korean : '') + '</div>' : '') +
                (c.local   > 0 ? '<div title="외국인 ' + c.local   + '명" style="width:' + locW + '%;background:' + COLOR_LOC + ';display:flex;align-items:center;justify-content:center;color:#fff;font-size:10px;font-weight:700">' + (locW > 12 ? c.local : '') + '</div>' : '') +
              '</div>' +
              '<div style="display:flex;gap:10px;font-size:10px;color:var(--text-tertiary);margin-top:4px">' +
                '<span><span style="display:inline-block;width:8px;height:8px;background:' + COLOR_MGR + ';border-radius:2px;margin-right:4px"></span>관리자 ' + c.manager + '</span>' +
                '<span><span style="display:inline-block;width:8px;height:8px;background:' + COLOR_KOR + ';border-radius:2px;margin-right:4px"></span>한국인 ' + c.korean + '</span>' +
                '<span><span style="display:inline-block;width:8px;height:8px;background:' + COLOR_LOC + ';border-radius:2px;margin-right:4px"></span>외국인 ' + c.local + '</span>' +
              '</div>' +
            '</div>';
          }).join('');

          // 팀별 가로 막대
          var teamHtml = res.byTeam.map(function(t) {
            var w = (t.count / maxTeamCount) * 100;
            return '<div style="display:flex;align-items:center;gap:10px;margin-bottom:8px">' +
              '<span style="font-size:11px;font-weight:600;color:var(--text-secondary);width:90px;text-align:right;flex-shrink:0">' + t.name + '</span>' +
              '<div style="flex:1;height:18px;background:var(--bg-base);border-radius:4px;overflow:hidden;border:1px solid var(--border-subtle)">' +
                '<div style="height:100%;width:' + w + '%;background:linear-gradient(90deg,#a78bfa,#3b82f6);display:flex;align-items:center;padding:0 6px;color:#fff;font-size:10px;font-weight:700">' + (w > 20 ? t.count : '') + '</div>' +
              '</div>' +
              '<span class="cell-mono" style="font-size:12px;font-weight:700;color:var(--brand-primary);width:32px">' + t.count + '</span>' +
            '</div>';
          }).join('');

          body.innerHTML =
            '<div style="margin-bottom:18px">' +
              '<div style="font-size:11px;color:var(--text-tertiary);font-weight:700;letter-spacing:0.5px;margin-bottom:10px;text-transform:uppercase"><i class="ph ph-buildings" style="margin-right:4px"></i>회사별 분포 (관리자/한국인/외국인)</div>' +
              companyHtml +
            '</div>' +
            '<div style="border-top:1px solid var(--border-subtle);padding-top:14px">' +
              '<div style="font-size:11px;color:var(--text-tertiary);font-weight:700;letter-spacing:0.5px;margin-bottom:10px;text-transform:uppercase"><i class="ph ph-users-three" style="margin-right:4px"></i>팀별 인원 현황</div>' +
              teamHtml +
            '</div>';
        } catch(err) {
          body.innerHTML = '<div style="padding:32px;text-align:center;color:var(--status-danger)">로딩 실패: ' + err.message + '</div>';
        }
      };

      window.shiftStatsDate = function(delta) {
        var picker = document.getElementById('stats-date-picker');
        if (!picker) return;
        var d = new Date(picker.value || new Date().toISOString().slice(0,10));
        d.setDate(d.getDate() + delta);
        var ds = d.toISOString().slice(0, 10);
        picker.value = ds;
        window.loadCompanyStats(ds);
        window.loadAttendanceDetail(ds);
      };

      // ──────────────────────────────────────────────
      // 👤 직원 인포 모달 (사진 + 정보 + 액션)
      // ──────────────────────────────────────────────
      // ──────────────────────────────────────────────
      // 📷 직원 사진 — 카메라 촬영 / 파일 업로드
      // ──────────────────────────────────────────────
      window.ADMIN_PASSWORD = '1234';

      // 이미지 압축 (canvas 리사이즈 → JPEG base64) — 업로드 페이로드 축소
      window._compressImage = function(file, maxSize, quality) {
        return new Promise(function(resolve, reject) {
          var reader = new FileReader();
          reader.onload = function(ev) {
            var img = new Image();
            img.onload = function() {
              var w = img.width, h = img.height;
              var ratio = Math.min(maxSize / w, maxSize / h, 1);
              w = Math.round(w * ratio); h = Math.round(h * ratio);
              var canvas = document.createElement('canvas');
              canvas.width = w; canvas.height = h;
              canvas.getContext('2d').drawImage(img, 0, 0, w, h);
              resolve(canvas.toDataURL('image/jpeg', quality || 0.85));
            };
            img.onerror = reject;
            img.src = ev.target.result;
          };
          reader.onerror = reject;
          reader.readAsDataURL(file);
        });
      };

      // 사진 업로드 후 인포 모달 사진 영역 갱신 + 토스트
      window._afterPhotoUpload = function(res, badgeId) {
        if (!res || !res.success) {
          alert('업로드 실패: ' + (res && res.error ? res.error : '알 수 없는 오류'));
          return;
        }
        // 이미지 영역 즉시 갱신 (캐시 무력화)
        var wrap = document.getElementById('emp-photo-wrapper');
        if (wrap) {
          var compColor = '#a78bfa';
          var fresh = res.fileUrl + '&t=' + Date.now();
          wrap.innerHTML = '<img src="' + fresh + '" style="width:160px;height:160px;border-radius:12px;object-fit:cover;border:3px solid var(--brand-primary)">';
        }
        var t = document.createElement('div');
        t.style.cssText = 'position:fixed;bottom:30px;left:50%;transform:translateX(-50%);background:var(--status-success);color:white;padding:12px 24px;border-radius:8px;font-size:13px;font-weight:700;z-index:10001;box-shadow:0 8px 24px rgba(0,0,0,0.4)';
        t.textContent = '✅ ' + badgeId + ' 사진 업로드 완료';
        document.body.appendChild(t);
        setTimeout(function() { t.remove(); }, 2500);
      };

      // ── 카메라 촬영 모달 (모든 사용자) ──
      window.empPhotoCapture = async function(badgeId) {
        var SITE_ID_PATTERNS = /^(HFF|NV|LGES|SST|HWH)[-_][A-Z0-9]+$/i;
        if (!badgeId || SITE_ID_PATTERNS.test(badgeId)) return;

        var cam = document.createElement('div');
        cam.id = 'cam-modal';
        cam.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.92);z-index:10002;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:14px;padding:20px';
        cam.innerHTML =
          '<div style="color:white;font-size:14px;font-weight:700"><i class="ph ph-camera"></i> ' + badgeId + ' 사진 촬영</div>' +
          '<video id="cam-video" autoplay playsinline style="width:min(100%, 480px);max-height:60vh;border-radius:12px;background:#000;border:2px solid var(--brand-primary)"></video>' +
          '<canvas id="cam-canvas" style="display:none"></canvas>' +
          '<div style="display:flex;gap:10px">' +
            '<button id="cam-snap" style="background:var(--brand-primary);color:white;border:none;padding:12px 24px;border-radius:8px;font-size:13px;font-weight:700;cursor:pointer"><i class="ph ph-camera"></i> 촬영</button>' +
            '<button id="cam-flip" style="background:var(--bg-base);color:var(--text-primary);border:1px solid var(--border-default);padding:12px 16px;border-radius:8px;font-size:13px;cursor:pointer" title="전후방 카메라 전환"><i class="ph ph-arrows-clockwise"></i></button>' +
            '<button id="cam-cancel" style="background:var(--bg-base);color:var(--text-secondary);border:1px solid var(--border-default);padding:12px 24px;border-radius:8px;font-size:13px;cursor:pointer">취소</button>' +
          '</div>' +
          '<div style="color:rgba(255,255,255,0.6);font-size:11px">ESC 또는 [취소] 누르면 닫힘</div>';
        document.body.appendChild(cam);

        var stream = null;
        var facingMode = 'user';
        var video = document.getElementById('cam-video');

        async function startCam(facing) {
          try {
            if (stream) stream.getTracks().forEach(function(t) { t.stop(); });
            stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: facing }, audio: false });
            video.srcObject = stream;
          } catch(err) {
            alert('카메라 권한 필요: ' + err.message);
            cleanup();
          }
        }
        function cleanup() {
          if (stream) stream.getTracks().forEach(function(t) { t.stop(); });
          var m = document.getElementById('cam-modal'); if (m) m.remove();
          document.removeEventListener('keydown', escH);
        }
        var escH = function(e) { if (e.key === 'Escape') cleanup(); };
        document.addEventListener('keydown', escH);
        document.getElementById('cam-cancel').onclick = cleanup;
        document.getElementById('cam-flip').onclick = function() {
          facingMode = facingMode === 'user' ? 'environment' : 'user';
          startCam(facingMode);
        };
        document.getElementById('cam-snap').onclick = async function() {
          var canvas = document.getElementById('cam-canvas');
          var maxSize = 600;
          var ratio = Math.min(maxSize / video.videoWidth, maxSize / video.videoHeight, 1);
          canvas.width = Math.round(video.videoWidth * ratio);
          canvas.height = Math.round(video.videoHeight * ratio);
          canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
          var b64 = canvas.toDataURL('image/jpeg', 0.85);
          this.disabled = true;
          this.innerHTML = '<i class="ph ph-spinner ph-spin"></i> 업로드 중...';
          try {
            var res = await window.API.uploadEmployeePhoto(badgeId, b64, 'image/jpeg');
            cleanup();
            window._afterPhotoUpload(res, badgeId);
          } catch(err) {
            alert('업로드 실패: ' + err.message);
            cleanup();
          }
        };
        startCam(facingMode);
      };

      // ── 파일 업로드 (관리자 — 비밀번호 1234) ──
      window.empPhotoUpload = async function(badgeId) {
        var SITE_ID_PATTERNS = /^(HFF|NV|LGES|SST|HWH)[-_][A-Z0-9]+$/i;
        if (!badgeId || SITE_ID_PATTERNS.test(badgeId)) return;

        var pw = prompt('🔒 관리자 비밀번호를 입력하세요 (' + badgeId + ' 사진 업로드)');
        if (pw === null) return;
        if (pw !== window.ADMIN_PASSWORD) {
          alert('❌ 비밀번호가 틀립니다.');
          return;
        }

        var input = document.createElement('input');
        input.type = 'file';
        input.accept = 'image/jpeg,image/png,image/webp';
        input.style.display = 'none';
        document.body.appendChild(input);
        input.onchange = async function() {
          var file = input.files && input.files[0];
          input.remove();
          if (!file) return;
          if (file.size > 8 * 1024 * 1024) {
            alert('파일이 너무 큽니다 (최대 8MB)');
            return;
          }
          // 진행 토스트
          var t = document.createElement('div');
          t.style.cssText = 'position:fixed;bottom:30px;left:50%;transform:translateX(-50%);background:var(--brand-primary);color:white;padding:12px 24px;border-radius:8px;font-size:13px;font-weight:700;z-index:10001';
          t.innerHTML = '<i class="ph ph-spinner ph-spin"></i> ' + badgeId + ' 사진 업로드 중...';
          document.body.appendChild(t);
          try {
            var b64 = await window._compressImage(file, 600, 0.85);
            var res = await window.API.uploadEmployeePhoto(badgeId, b64, 'image/jpeg');
            t.remove();
            window._afterPhotoUpload(res, badgeId);
          } catch(err) {
            t.remove();
            alert('업로드 실패: ' + err.message);
          }
        };
        input.click();
      };

      window.openEmpInfoModal = async function(badgeId) {
        // 디버그 로그 — 어디서 어떤 인자로 호출됐는지 추적
        console.log('[openEmpInfoModal] badgeId:', JSON.stringify(badgeId), 'caller:', new Error().stack.split('\n').slice(1, 4).join(' | '));

        // 사이트 ID 형식 차단 (예: HFF-02, NV-05, LGES-AZ, SST-03 등)
        var SITE_ID_PATTERNS = /^(HFF|NV|LGES|SST|HWH)[-_][A-Z0-9]+$/i;
        if (!badgeId || SITE_ID_PATTERNS.test(String(badgeId).trim())) {
          console.warn('[openEmpInfoModal] 차단됨 — 사이트 ID 또는 빈값이 Badge ID 자리에 들어옴:', badgeId);
          return;
        }
        // Badge ID는 보통 4-7자 (TF65, TK01 등). 너무 길면 잘못된 호출
        if (String(badgeId).length > 12) {
          console.warn('[openEmpInfoModal] 차단됨 — Badge ID가 너무 김:', badgeId);
          return;
        }

        var modal = document.createElement('div');
        modal.id = 'emp-info-modal';
        modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.7);z-index:10000;display:flex;align-items:center;justify-content:center;padding:20px;backdrop-filter:blur(4px)';
        modal.innerHTML = '<div style="color:white"><i class="ph ph-spinner ph-spin" style="font-size:32px"></i></div>';
        document.body.appendChild(modal);

        var dismissModal = function() { var m = document.getElementById('emp-info-modal'); if (m) m.remove(); document.removeEventListener('keydown', escHandler); };
        var escHandler = function(e) { if (e.key === 'Escape') dismissModal(); };
        document.addEventListener('keydown', escHandler);
        modal.addEventListener('click', function(e) { if (e.target === modal) dismissModal(); });

        try {
          var res = await window.API.getEmployeeDetail(badgeId);
          if (!res.success || !res.employee) {
            var debugInfo = '';
            if (res.totalRowsInSheet) debugInfo += '<div style="margin-top:8px;font-size:11px;color:var(--text-tertiary)">시트 전체: ' + res.totalRowsInSheet + '명</div>';
            if (res.availableBadgesPreview) debugInfo += '<div style="margin-top:4px;font-size:10px;color:var(--text-tertiary);font-family:monospace;word-break:break-all">샘플: ' + res.availableBadgesPreview + '</div>';
            if (res.sheetName) debugInfo += '<div style="margin-top:4px;font-size:10px;color:var(--text-tertiary)">시트명: ' + res.sheetName + '</div>';
            modal.innerHTML = '<div style="background:var(--bg-panel);padding:24px;border-radius:12px;color:var(--text-primary);max-width:500px">' +
              '<div style="color:var(--status-danger);font-weight:700;margin-bottom:8px"><i class="ph ph-warning"></i> 직원 정보를 찾을 수 없습니다</div>' +
              '<div style="color:var(--text-secondary);font-size:13px">' + (res.error || ('Badge ID: ' + badgeId)) + '</div>' +
              debugInfo +
              '<br><button onclick="document.getElementById(\'emp-info-modal\').remove()" class="btn-secondary">닫기</button></div>';
            return;
          }
          var e = res.employee;
          var compColor = window.getCompanyColor(e.company);
          var hasPhoto = e.photoUrl && /^https?:\/\//.test(e.photoUrl);
          var avatarBlock = hasPhoto
            ? '<img src="' + e.photoUrl + '" style="width:160px;height:160px;border-radius:12px;object-fit:cover;border:3px solid ' + compColor + '" onerror="this.outerHTML=\'<div style=&quot;width:160px;height:160px;border-radius:12px;background:linear-gradient(135deg,' + compColor + ',' + compColor + 'AA);display:flex;align-items:center;justify-content:center;color:white;font-weight:800;font-size:48px;border:3px solid ' + compColor + '&quot;>' + window.getInitials(e.firstName, e.lastName) + '</div>\'">'
            : '<div style="width:160px;height:160px;border-radius:12px;background:linear-gradient(135deg,' + compColor + ',' + compColor + 'AA);display:flex;align-items:center;justify-content:center;color:white;font-weight:800;font-size:48px;border:3px solid ' + compColor + '">' + window.getInitials(e.firstName, e.lastName) + '</div>';

          var natFlag = '';
          if (e.divide === '한국인' || /korea/i.test(e.nationality)) natFlag = '🇰🇷 한국인';
          else if (e.divide === '관리자') natFlag = '👑 관리자';
          else natFlag = '🌐 외국인';

          var fullName = (e.firstName + ' ' + e.lastName).trim() || badgeId;
          var workingBadge = e.todayWorking
            ? '<span style="background:rgba(16,185,129,0.15);color:var(--status-success);padding:3px 10px;border-radius:20px;font-size:11px;font-weight:700"><span style="display:inline-block;width:6px;height:6px;border-radius:50%;background:var(--status-success);margin-right:4px;animation:pulse 2s infinite"></span>근무중</span>'
            : (e.todayInTime
                ? '<span style="background:rgba(100,116,139,0.15);color:var(--text-tertiary);padding:3px 10px;border-radius:20px;font-size:11px;font-weight:700">퇴근완료</span>'
                : '<span style="background:rgba(245,158,11,0.15);color:var(--status-warning);padding:3px 10px;border-radius:20px;font-size:11px;font-weight:700">미출근</span>');

          function infoRow(label, val, mono) {
            if (!val) val = '<span style="color:var(--text-tertiary)">—</span>';
            return '<div style="display:flex;justify-content:space-between;padding:8px 0;border-bottom:1px solid var(--border-subtle)">' +
              '<span style="font-size:11px;color:var(--text-tertiary);font-weight:600;letter-spacing:0.3px;text-transform:uppercase">' + label + '</span>' +
              '<span ' + (mono ? 'class="cell-mono"' : '') + ' style="font-size:13px;color:var(--text-primary);font-weight:600;text-align:right">' + val + '</span>' +
            '</div>';
          }

          modal.innerHTML =
            '<div style="background:var(--bg-panel);border:1px solid var(--border-default);border-radius:14px;width:680px;max-width:100%;max-height:90vh;overflow-y:auto;box-shadow:0 24px 48px rgba(0,0,0,0.5)">' +
              '<div style="padding:20px;border-bottom:1px solid var(--border-default);display:flex;justify-content:space-between;align-items:center;background:linear-gradient(90deg,' + compColor + '22,transparent)">' +
                '<div style="display:flex;align-items:center;gap:10px">' +
                  '<i class="ph ph-identification-badge" style="font-size:20px;color:' + compColor + '"></i>' +
                  '<span style="font-size:14px;font-weight:700;color:var(--text-primary)">직원 정보</span>' +
                  workingBadge +
                '</div>' +
                '<button onclick="document.getElementById(\'emp-info-modal\').remove()" style="background:var(--bg-base);border:none;width:32px;height:32px;border-radius:50%;cursor:pointer;color:var(--text-secondary);font-size:18px">×</button>' +
              '</div>' +
              '<div style="padding:24px;display:grid;grid-template-columns:160px 1fr;gap:24px">' +
                '<div style="display:flex;flex-direction:column;align-items:center;gap:12px">' +
                  '<div id="emp-photo-wrapper" style="position:relative">' + avatarBlock + '</div>' +
                  // 카메라 / 업로드 버튼
                  '<div style="display:flex;gap:6px;width:100%">' +
                    '<button onclick="window.empPhotoCapture(\'' + e.badgeId + '\')" style="flex:1;background:var(--bg-base);border:1px solid var(--border-default);color:var(--text-primary);padding:7px;border-radius:6px;cursor:pointer;font-size:11px;font-weight:600;display:flex;align-items:center;justify-content:center;gap:4px" title="카메라로 촬영">' +
                      '<i class="ph ph-camera" style="font-size:13px"></i>촬영</button>' +
                    '<button onclick="window.empPhotoUpload(\'' + e.badgeId + '\')" style="flex:1;background:var(--bg-base);border:1px solid var(--border-default);color:var(--text-secondary);padding:7px;border-radius:6px;cursor:pointer;font-size:11px;font-weight:600;display:flex;align-items:center;justify-content:center;gap:4px" title="관리자: 파일 업로드 (비밀번호)">' +
                      '<i class="ph ph-upload-simple" style="font-size:13px"></i>업로드<i class="ph ph-lock-key" style="font-size:10px;opacity:0.6"></i></button>' +
                  '</div>' +
                  '<div style="text-align:center">' +
                    '<div style="font-size:14px;color:var(--text-tertiary);margin-bottom:2px">' + natFlag + '</div>' +
                    '<div class="cell-mono" style="font-size:11px;color:var(--text-tertiary);background:var(--bg-base);padding:3px 8px;border-radius:6px;display:inline-block">' + e.badgeId + '</div>' +
                  '</div>' +
                '</div>' +
                '<div>' +
                  '<div style="margin-bottom:18px">' +
                    '<div style="font-size:22px;font-weight:800;color:var(--text-primary);line-height:1.2">' + fullName + '</div>' +
                    '<div style="font-size:13px;color:var(--text-secondary);margin-top:4px">' +
                      '<span style="background:' + compColor + '22;color:' + compColor + ';padding:3px 10px;border-radius:6px;font-weight:700;font-size:11px">' + (e.company || '-') + '</span>' +
                      (e.todayTeam ? '  <span style="color:var(--text-tertiary);font-size:11px">·</span>  <strong>' + e.todayTeam + '</strong>' : '') +
                      (e.role ? '  <span style="color:var(--text-tertiary);font-size:11px">·</span>  ' + e.role : '') +
                    '</div>' +
                  '</div>' +
                  // 오늘 출퇴근 카드
                  '<div style="background:var(--bg-base);border-radius:10px;padding:14px;margin-bottom:14px;border:1px solid var(--border-subtle)">' +
                    '<div style="font-size:10px;color:var(--text-tertiary);font-weight:700;letter-spacing:0.5px;margin-bottom:8px;text-transform:uppercase"><i class="ph ph-clock"></i> 오늘 출퇴근</div>' +
                    '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">' +
                      '<div><div style="font-size:10px;color:var(--text-tertiary)">출근</div><div class="cell-mono" style="font-size:18px;font-weight:800;color:var(--status-success)">' + (e.todayInTime || '—') + '</div></div>' +
                      '<div><div style="font-size:10px;color:var(--text-tertiary)">퇴근</div><div class="cell-mono" style="font-size:18px;font-weight:800;color:' + (e.todayOutTime ? 'var(--text-primary)' : 'var(--status-warning)') + '">' + (e.todayOutTime || '근무중') + '</div></div>' +
                    '</div>' +
                    (e.todayShift ? '<div style="margin-top:8px;font-size:11px;color:var(--text-tertiary)">근무형태: <strong style="color:var(--text-secondary)">' + e.todayShift + '</strong></div>' : '') +
                  '</div>' +
                  // 상세 정보
                  '<div>' +
                    infoRow('NFC UID', '<span class="cell-mono" style="font-size:11px">' + (e.nfcUid || '') + '</span>') +
                    infoRow('전화', e.phone || '', true) +
                    infoRow('이메일', e.email ? '<a href="mailto:' + e.email + '" style="color:var(--brand-primary)">' + e.email + '</a>' : '') +
                    infoRow('국적', e.nationality || '') +
                    infoRow('상태', e.status || '') +
                    infoRow('발급일', e.issueDate || '', true) +
                    (e.currentRole ? infoRow('현재 역할', e.currentRole) : '') +
                  '</div>' +
                '</div>' +
              '</div>' +
              // 액션 버튼
              '<div style="padding:16px 24px;border-top:1px solid var(--border-default);display:flex;gap:10px;justify-content:flex-end;background:var(--bg-base)">' +
                '<button onclick="document.getElementById(\'emp-info-modal\').remove()" class="btn-secondary">닫기</button>' +
                '<button onclick="window.open(\'' + e.sheetUrl + '\', \'_blank\')" class="btn-primary"><i class="ph ph-arrow-square-out"></i> 마스터 시트 열기</button>' +
              '</div>' +
            '</div>';
        } catch(err) {
          modal.innerHTML = '<div style="background:var(--bg-panel);padding:24px;border-radius:12px;color:var(--status-danger);max-width:400px">로딩 실패: ' + err.message + '<br><br><button onclick="document.getElementById(\'emp-info-modal\').remove()" class="btn-secondary">닫기</button></div>';
        }
      };

      // ── FINANCE ──────────────────────────────────────────
      window.deleteFinanceExpense = async function(deleteUrl) {
        if (!deleteUrl) return;
        if (!confirm('이 영수증 처리를 삭제할까요?')) return;

        try {
          const tokenEl = document.querySelector('meta[name="csrf-token"]');
          const response = await fetch(deleteUrl, {
            method: 'DELETE',
            headers: {
              'Accept': 'application/json, text/html',
              'X-CSRF-TOKEN': tokenEl ? tokenEl.getAttribute('content') : ''
            }
          });

          if (!response.ok) throw new Error('HTTP ' + response.status);
          window.apiCache = {};
          await renderFinance();
        } catch (err) {
          console.error(err);
          alert('삭제에 실패했습니다. 새로고침 후 다시 시도해 주세요.');
        }
      };

      // 승인대기 건을 목록에서 바로 처리한다 — 승인 화면으로 건너갈 필요 없이.
      // 처리 후 캐시를 비우고 다시 그리므로 KPI(누적 지출·환급 대기)에도 즉시 반영된다.
      window.reviewFinanceExpense = async function(expenseId, decision) {
        var confirmMessages = {
          approved: '이 비용을 승인할까요?',
          rejected: '이 비용을 반려할까요?',
          paid: '이 비용을 지급완료로 처리할까요?'
        };
        if (!expenseId || !confirmMessages[decision]) return;
        if (!confirm(confirmMessages[decision])) return;

        try {
          var result = await window.API.reviewExpense(Number(expenseId), decision);
          if (!result || !result.success) {
            throw new Error((result && result.message) || '처리에 실패했습니다.');
          }
          window.apiCache = {};
          await renderFinance();
        } catch (err) {
          console.error(err);
          alert(err.message || '처리에 실패했습니다. 새로고침 후 다시 시도해 주세요.');
        }
      };

      var financePage = 1, financeSearch = '', financeSite = null;
      var financeFilters = {dateFrom: '', dateTo: '', status: '', payment: ''};
      var financeRequest = 0;
      window.financeExportOptions = function () { return Object.assign({}, financeFilters, {search: financeSearch}); };
      async function renderFinance() {
        var requestId = ++financeRequest;
        if (financeSite !== _siteId()) { financePage = 1; financeSearch = ''; financeSite = _siteId(); }
        pageContainer.innerHTML = skeleton();
        try {
          var [stats, expenses] = await Promise.all([
            window.API.getFinanceStats(),
            window.API.getExpenses(Object.assign({page: financePage}, window.financeExportOptions()))
          ]);
          if (requestId !== financeRequest || financeSite !== _siteId()) return;

          stats = stats || {};
          var expensePage = expenses || {};
          expenses = Array.isArray(expensePage.items) ? expensePage.items : [];
          financePage = Number(expensePage.page || 1);
          var queryTotal = (expensePage.summary || []).reduce(function (sum, item) { return sum + Number(item.amount || 0); }, 0);
          var queryApproved = (expensePage.summary || []).reduce(function (sum, item) { return sum + (['approved', 'paid'].indexOf(item.status) >= 0 ? Number(item.amount || 0) : 0); }, 0);
          function financeOptions(values, selected) { return Object.keys(values).map(function (key) { return '<option value="' + key + '"' + (key === selected ? ' selected' : '') + '>' + values[key] + '</option>'; }).join(''); }

          var mtdBudget = Number(stats.mtdBudget || 0);
          var mtdTotal = Number(stats.mtdTotal || 0);
          var budgetBalance = Number((stats.budgetBalance !== undefined ? stats.budgetBalance : (mtdBudget - mtdTotal)) || 0);
          var budgetPct = mtdBudget > 0 ? Math.min(100, Math.round(mtdTotal / mtdBudget * 100)) : 0;
          // 수주 계약(계약관리) 기준의 프로젝트 손익 — 라벨과 데이터가 어긋나 있던 KPI 교정.
          var contractTotal = Number(stats.contractTotal || 0);
          var totalSpend = Number(stats.totalSpend || 0);
          var contractBalance = Number((stats.contractBalance !== undefined ? stats.contractBalance : (contractTotal - totalSpend)) || 0);
          var contractPct = contractTotal > 0 ? Math.min(100, Math.round(totalSpend / contractTotal * 100)) : 0;
          var pendingApproval = Number(stats.pendingApproval || 0);
          var pendingAmount = Number(stats.pendingAmount || 0);
          // 기성 원장(§5.2) — 수금·미수금은 원가(지출) 프레임이 아니라 수금 프레임이다.
          // 제거됐던 '기성 수금액' 카드의 복원 — 이번엔 billing_receipts 가 진짜 소스다.
          var receivedTotal = Number(stats.receivedTotal || 0);
          var arOutstanding = Number(stats.arOutstanding || 0);
          var collectionRate = Number(stats.collectionRate || 0);
          var arNote = '유보 ' + fmtUSD(stats.retainageHeld || 0) + ' · 제출 대기 ' + fmtUSD(stats.submittedPending || 0) + ' · 분쟁 차감 ' + fmtUSD(stats.disputedDeductions || 0);

          function financeStatusLabel(status) {
            var labels = {
              draft: '임시저장',
              pending: '승인대기',
              approved: '승인완료',
              paid: '지급완료',
              rejected: '반려됨'
            };
            return labels[status] || status || '-';
          }

          var expensesHtml = expenses.map(function (ex) {
            var amtStyle = ex.amount >= 500 ? 'color:var(--status-warning);font-weight:600' : '';
            var receiptLink = ex.receiptUrl ? '<a href="' + safeHtml(ex.receiptUrl) + '" target="_blank" class="btn-primary" style="display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:6px;text-decoration:none;padding:0" title="영수증 보기"><i class="ph ph-image" style="font-size:18px"></i></a>' : '';
            var editLink = ex.editUrl ? '<a href="' + safeHtml(ex.editUrl) + '" class="btn-secondary" style="display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:6px;text-decoration:none;padding:0" title="수정"><i class="ph ph-pencil-simple" style="font-size:17px"></i></a>' : '';
            var deleteButton = ex.deleteUrl ? '<button type="button" class="btn-secondary finance-delete-expense" data-delete-url="' + safeHtml(ex.deleteUrl) + '" style="display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:6px;padding:0;color:var(--status-danger);border-color:var(--status-danger)" title="삭제"><i class="ph ph-trash" style="font-size:17px"></i></button>' : '';
            // 승인대기는 목록에서 바로 승인/반려, 승인완료는 바로 지급완료 처리한다.
            var reviewButtons = '';
            if ((ex.canReview || ex.canPay) && ex.expenseId) {
              var reviewButton = function (decision, title, icon, color) {
                return '<button type="button" class="btn-secondary finance-review-expense" data-expense-id="' + ex.expenseId + '" data-decision="' + decision + '" style="display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:6px;padding:0;color:' + color + ';border-color:' + color + '" title="' + title + '"><i class="ph ' + icon + '" style="font-size:18px"></i></button>';
              };
              if (ex.status === 'pending' && ex.canReview) {
                reviewButtons = reviewButton('approved', '승인', 'ph-check-circle', 'var(--status-success)')
                  + reviewButton('rejected', '반려', 'ph-x-circle', 'var(--status-danger)');
              } else if (ex.status === 'approved' && ex.canPay) {
                reviewButtons = reviewButton('paid', '지급완료 처리', 'ph-currency-circle-dollar', 'var(--brand-primary)');
              }
            }
            var actions = (reviewButtons || receiptLink || editLink || deleteButton)
              ? '<div style="display:flex;gap:6px;align-items:center;justify-content:flex-end">' + reviewButtons + receiptLink + editLink + deleteButton + '</div>'
              : '<span style="color:var(--text-tertiary)">-</span>';
            var siteName = (ex.site && ex.site !== '-') ? '<span class="tag">' + ex.site + '</span>' : '<span style="color:var(--text-tertiary)">-</span>';
            var accountName = (ex.account && ex.account !== '-') ? safeHtml(ex.account) : '<span style="color:var(--text-tertiary)">-</span>';
            var linkedBudget = ex.preApprovalTitle
              ? '<div style="font-size:11px;color:var(--status-success);margin-top:4px">연결 예산: ' + safeHtml(ex.preApprovalTitle) + (ex.preApprovalAmount ? ' · ' + fmtUSD(ex.preApprovalAmount) : '') + '</div>'
              : '';
            var employee = ex.employeeName ? '<div style="font-size:11px;color:var(--text-tertiary);margin-top:4px">제출자: ' + safeHtml(ex.employeeName) + '</div>' : '';
            return '<tr><td class="cell-mono">' + safeHtml(ex.date || '-') + '</td><td>' + siteName + '</td><td>' + accountName + '</td><td class="cell-primary">' + safeHtml(ex.detail || '-') + '<div style="font-size:11px;color:var(--text-tertiary);margin-top:4px">상태: ' + financeStatusLabel(ex.status) + '</div>' + linkedBudget + employee + '</td><td class="cell-mono" style="text-align:right;' + amtStyle + '">' + ('$' + Number(ex.amount || 0).toLocaleString('en-US', {minimumFractionDigits:2,maximumFractionDigits:2})) + '</td><td>' + actions + '</td></tr>';
          }).join('');

          if (!expensesHtml) {
            expensesHtml = '<tr><td colspan="6" style="text-align:center;color:var(--text-tertiary);padding:32px">등록된 비용 내역이 없습니다.</td></tr>';
          }

          var categoryHtml = (stats.byCategory || []).map(function (c) {
            var pct = mtdTotal > 0 ? Math.round(Number(c.amount || 0) / mtdTotal * 100) : 0;
            return '<div><div style="display:flex;justify-content:space-between;margin-bottom:5px"><span style="font-size:12px;color:var(--text-primary)">' + safeHtml(c.name || 'Other') + '</span><span class="cell-mono" style="font-size:12px">' + fmtUSD(c.amount) + '</span></div>' +
              '<div class="progress-wrapper"><div class="progress-bar"><div class="progress-fill" style="width:' + pct + '%;background:' + c.color + '"></div></div><span class="progress-text" style="color:var(--text-tertiary)">' + pct + '%</span></div></div>';
          }).join('');

          if (!categoryHtml) {
            categoryHtml = '<div style="text-align:center;color:var(--text-tertiary);padding:24px">이번 달 지출 분류가 없습니다.</div>';
          }

          var expenseWizardUrl = '/mobile-expense/wizard-ai';
          if (_siteId() && _siteId() !== 'ALL') {
            expenseWizardUrl += '?site=' + encodeURIComponent(_siteId());
          }

          pageContainer.innerHTML =
            // 현장을 골랐을 때 이 숫자에 본사 공통(현장 미지정)이 섞여 있다는 사실을 말한다.
            // 규약은 그대로 두되 침묵하지 않는다 — 표시가 없으면 현장 소장은 이 숫자를
            // "우리 현장 것" 으로 읽고, 현장 둘의 숫자를 더해 본사 공통을 두 번 세게 된다.
            '<div class="header-section"><div><h1 class="page-title">재무 / 비용 관리</h1><p class="page-subtitle">비용 제출 내역 · 승인 대기 · 청구 현황' +
            (stats.includesHqCommon
              ? ' · <span title="현장을 고르면 그 현장 것에 본사 공통(현장 미지정)이 함께 계산됩니다. 그래서 현장별 숫자를 서로 더하면 공통분이 겹칩니다 — 전체 합계는 「전체 현장」으로 보세요." style="color:var(--brand-primary);font-weight:600;cursor:help">본사 공통 포함</span>'
              : '') + '</p></div>' +
            '<div class="action-row" style="flex-wrap: wrap; gap: 8px;">' +
            '  <a href="/mobile-expense/index" class="btn-secondary" style="display:inline-flex;align-items:center;gap:6px;text-decoration:none;height:38px;padding:0 14px;border-radius:6px;"><i class="ph ph-receipt" style="font-size:16px"></i> 비용/영수증 목록</a>' +
            '  <a href="/expense-pre-approval/index" class="btn-secondary" style="display:inline-flex;align-items:center;gap:6px;text-decoration:none;height:38px;padding:0 14px;border-radius:6px;"><i class="ph ph-hand-coins" style="font-size:16px"></i> 사전 예산 승인</a>' +
            '  <a href="' + expenseWizardUrl + '" class="btn-primary" style="display:inline-flex;align-items:center;gap:6px;text-decoration:none;height:38px;padding:0 14px;border-radius:6px;background:linear-gradient(135deg,#7c3aed,#2563eb);border:none;"><i class="ph ph-magic-wand" style="font-size:16px"></i> AI 경비 등록</a>' +
            '  <button class="btn-secondary" style="height:38px;padding:0 14px;border-radius:6px;" onclick="window.print()"><i class="ph ph-printer"></i> 지출내역 출력</button>' +
            '</div></div>' +
            '<div class="kpi-row" style="grid-template-columns:repeat(6,1fr)">' +
            '<div class="kpi-card"><div class="kpi-label">총 수주 금액 (계약)<i class="ph ph-buildings" style="font-size:14px;color:var(--brand-primary)"></i></div><div class="kpi-value">' + fmtUSD(contractTotal) + '</div>' +
            '<div class="kpi-meta"><div class="progress-bar" style="flex:1"><div class="progress-fill" style="width:' + contractPct + '%;background:var(--brand-primary)"></div></div><span style="color:var(--text-secondary);margin-left:6px">소진율 ' + contractPct + '%</span></div></div>' +
            '<div class="kpi-card" onclick="window.goToView(\'billing-admin\')" style="cursor:pointer"><div class="kpi-label">기성 수금액 (고객사 지급)<i class="ph ph-hand-coins" style="font-size:14px;color:var(--status-success)"></i></div><div class="kpi-value" style="color:var(--status-success)">' + fmtUSD(receivedTotal) + '</div><div class="kpi-meta"><span style="color:var(--text-secondary)">수금률 ' + collectionRate + '% · 기성 원장 열기</span></div></div>' +
            '<div class="kpi-card" onclick="window.goToView(\'billing-admin\')" style="cursor:pointer"><div class="kpi-label">미수금 (AR)<i class="ph ph-warning-circle" style="font-size:14px;color:var(--status-warning)"></i></div><div class="kpi-value" style="color:var(--status-warning)">' + fmtUSD(arOutstanding) + '</div><div class="kpi-meta"><span style="color:var(--text-secondary)">' + arNote + '</span></div></div>' +
            '<div class="kpi-card"><div class="kpi-label">개인카드 환급 대기<i class="ph ph-hand-coins" style="font-size:14px;color:var(--status-success)"></i></div><div class="kpi-value" style="color:var(--status-success)">' + fmtUSD(stats.claimable) + '</div><div class="kpi-meta"><span style="color:var(--text-secondary)">승인됨 · 직원에게 지급할 경비</span></div></div>' +
            '<div class="kpi-card"><div class="kpi-label">누적 지출 금액 (비용)<i class="ph ph-credit-card" style="font-size:14px;color:var(--status-warning)"></i></div><div class="kpi-value" style="color:var(--status-warning)">' + fmtUSD(totalSpend) + '</div><div class="kpi-meta"><span style="color:var(--text-secondary)">승인·지급 전체 누적 · 이번 달 ' + fmtUSD(mtdTotal) + (Number(stats.pendingSpend) > 0 ? ' · <span style="color:var(--status-warning)">승인대기 ' + fmtUSD(Number(stats.pendingSpend)) + ' 별도</span>' : '') + '</span></div></div>' +
            '<div class="kpi-card"><div class="kpi-label">계약금액 대비 지출 잔액<i class="ph ph-piggy-bank" style="font-size:14px;color:var(--text-tertiary)"></i></div><div class="kpi-value">' + fmtUSD(contractBalance) + '</div><div class="kpi-meta"><span class="trend-' + (contractBalance >= 0 ? 'up' : 'down') + '"><i class="ph ph-line-segments"></i></span><span style="color:var(--text-secondary)">총 수주 − 누적 지출' + (Number(stats.pendingSpend) > 0 ? ' · 대기 반영 시 ' + fmtUSD(Number(stats.projectedBalance)) : '') + '</span></div></div>' +
            '</div>' +

            '<div class="dashboard-grid-main" style="grid-template-columns:2fr 1fr">' +
            '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-list-bullets"></i> 비용 제출 내역</div>' +
            '<button id="btn-fin-export" class="btn-secondary" style="font-size:12px; padding:6px 12px; min-height:36px" onclick="window.downloadFinanceExcel()"><i class="ph ph-download-simple"></i> 조회 결과 엑셀</button></div>' +
            '<form id="fin-query" style="display:flex;flex-wrap:wrap;gap:10px;align-items:end;padding:14px">' +
            '<label>시작일<input aria-label="시작일" class="search-inline" type="date" id="fin-from" value="' + safeHtml(financeFilters.dateFrom) + '"></label>' +
            '<label>종료일<input aria-label="종료일" class="search-inline" type="date" id="fin-to" value="' + safeHtml(financeFilters.dateTo) + '"></label>' +
            '<label>상태<select aria-label="상태" class="search-inline" id="fin-status">' + financeOptions({'':'전체',draft:'임시저장',pending:'승인대기',approved:'승인완료',paid:'지급완료',rejected:'반려'}, financeFilters.status) + '</select></label>' +
            '<label>결제<select aria-label="결제" class="search-inline" id="fin-payment">' + financeOptions({'':'전체',personal:'개인 결제',corporate:'회사 결제'}, financeFilters.payment) + '</select></label>' +
            '<input aria-label="비용 검색" type="search" maxlength="200" class="search-inline" id="fin-search" placeholder="내역 · 계정 · 제출자 · 현장" value="' + safeHtml(financeSearch) + '">' +
            '<button type="submit" class="btn-primary">조회</button><button type="button" id="fin-reset" class="btn-secondary">초기화</button></form>' +
            '<div style="padding:0 14px 14px;font-size:13px">조회 ' + Number(expensePage.total || 0) + '건 · 합계 $' + queryTotal.toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2}) + ' · 승인·지급 $' + queryApproved.toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2}) + '<span style="color:var(--text-tertiary)"> · 현장은 상단 선택 적용 / 상단 지표는 전체 현황</span></div>' +
            '<div class="panel-body"><table class="data-table" id="fin-table"><thead><tr>' +
            '<th>날짜</th><th>현장</th><th>계정</th><th>세부내역</th><th style="text-align:right">금액</th><th style="text-align:right">관리</th>' +
            '</tr></thead><tbody>' + expensesHtml + '</tbody></table></div>' +
            '<div style="display:flex;gap:12px;align-items:center;padding:12px"><button id="fin-prev" class="btn-secondary" ' + (financePage <= 1 ? 'disabled' : '') + '>이전</button><span>' + financePage + ' / ' + Number(expensePage.lastPage || 1) + ' · ' + Number(expensePage.total || 0) + '건</span><button id="fin-next" class="btn-secondary" ' + (financePage >= Number(expensePage.lastPage || 1) ? 'disabled' : '') + '>다음</button></div></div>' +
            '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-chart-pie-slice"></i> 계정별 지출현황</div></div>' +
            '<div class="panel-body padded" style="display:flex;flex-direction:column;gap:14px">' + categoryHtml + '</div></div>' +
            '</div>';

          document.getElementById('fin-prev').onclick = function () { financePage--; renderFinance(); };
          document.getElementById('fin-next').onclick = function () { financePage++; renderFinance(); };
          document.getElementById('fin-query').onsubmit = function (event) {
            event.preventDefault();
            var from = document.getElementById('fin-from').value, to = document.getElementById('fin-to').value;
            if (from && to && from > to) { alert('종료일은 시작일 이후로 선택해 주세요.'); return; }
            financeSearch = document.getElementById('fin-search').value.trim();
            financeFilters = {dateFrom:from, dateTo:to, status:document.getElementById('fin-status').value, payment:document.getElementById('fin-payment').value};
            financePage = 1; renderFinance();
          };
          document.getElementById('fin-reset').onclick = function () { financeSearch = ''; financeFilters = {dateFrom:'',dateTo:'',status:'',payment:''}; financePage = 1; renderFinance(); };
          document.getElementById('fin-query').addEventListener('input', function () { document.getElementById('btn-fin-export').disabled = true; document.getElementById('btn-fin-export').title = '조회 버튼을 눌러 조건을 적용해 주세요.'; });
          document.querySelectorAll('.finance-delete-expense').forEach(function (button) {
            button.addEventListener('click', function () {
              window.deleteFinanceExpense(this.dataset.deleteUrl);
            });
          });
          document.querySelectorAll('.finance-review-expense').forEach(function (button) {
            button.addEventListener('click', function () {
              window.reviewFinanceExpense(this.dataset.expenseId, this.dataset.decision);
            });
          });
        } catch (err) { if (requestId === financeRequest) renderError('재무 데이터 로딩 실패'); console.error(err); }
      }

      // ── INVENTORY ──────────────────────────────────────────
      // 카테고리별 아이콘 + 색상
      window.INV_CATEGORY_META = {
        '중장비':   { icon: 'ph-truck',          color: '#f59e0b', prefix: 'EQ' },
        '전동공구': { icon: 'ph-screwdriver',    color: '#3b82f6', prefix: 'TL' },
        '측정기':   { icon: 'ph-gauge',          color: '#a78bfa', prefix: 'IN' },
        '수공구':   { icon: 'ph-wrench',         color: '#10b981', prefix: 'HT' },
        '안전장비': { icon: 'ph-shield-check',   color: '#ef4444', prefix: 'SF' },
        '중장비':   { icon: 'ph-truck',          color: '#f59e0b', prefix: 'EQ' },
        '전동공구': { icon: 'ph-screwdriver',    color: '#3b82f6', prefix: 'TL' },
        '측정기':   { icon: 'ph-gauge',          color: '#a78bfa', prefix: 'IN' },
        '수공구':   { icon: 'ph-wrench',         color: '#10b981', prefix: 'HT' },
        '안전장비': { icon: 'ph-shield-check',   color: '#ef4444', prefix: 'SF' },
        'Power Tool (전동공구)': { icon: 'ph-screwdriver', color: '#3b82f6', prefix: 'TL' },
        'Hand Tool (수공구)': { icon: 'ph-wrench', color: '#10b981', prefix: 'HT' },
        'Pipes & Fittings (배관 자재)': { icon: 'ph-line-segments', color: '#06b6d4', prefix: 'PP' },
        'Conduit & Electrical (전선관/전기 자재)': { icon: 'ph-lightning', color: '#f59e0b', prefix: 'EL' },
        'Wires & Cables (전선/케이블)': { icon: 'ph-sketch-logo', color: '#a78bfa', prefix: 'CB' },
        'Valves & Controls (밸브/계측기)': { icon: 'ph-gauge', color: '#ec4899', prefix: 'VL' },
        'Fasteners & Anchors (체결류/피스)': { icon: 'ph-nut', color: '#64748b', prefix: 'FT' },
        'Generator & Power (발전기/동력원)': { icon: 'ph-lightning-slash', color: '#eab308', prefix: 'GN' },
        'Welding Machine (용접기)': { icon: 'ph-flame', color: '#f97316', prefix: 'WD' },
        'Heavy Equipment (중장비)': { icon: 'ph-truck', color: '#ef4444', prefix: 'EQ' },
        'Safety & PPE (안전 용품)': { icon: 'ph-shield-check', color: '#10b981', prefix: 'SF' },
        'Other Materials (기타 자재/공구)': { icon: 'ph-package', color: '#94a3b8', prefix: 'INV' }
      };
      window.getInvCatMeta = function(cat) {
        return window.INV_CATEGORY_META[cat] || { icon: 'ph-package', color: '#94a3b8', prefix: 'INV' };
      };

      async function renderInventory() {
        pageContainer.innerHTML = skeleton();
        try {
          var res = await window.API.getInventoryDashboard();
          if (!res || !res.success) {
            pageContainer.innerHTML =
              '<div class="header-section"><div><h1 class="page-title">자재 / 장비 (Inventory)</h1>' +
              '<p class="page-subtitle">회사 보유 자산 · 사진 AI 등록</p></div></div>' +
              '<div class="panel"><div class="panel-body padded"><div style="color:var(--status-danger);text-align:center;padding:32px">' +
              '데이터를 불러오지 못했습니다: ' + (res && res.error || '알 수 없는 오류') + '</div></div></div>';
            return;
          }

          var totals = res.totals || {};
          var matrix = res.matrix || { categories: [], sites: [], cells: {}, categoryMeta: {} };
          var catMeta = matrix.categoryMeta || {};
          var assets = res.assets || [];
          var groups = res.groups || [];
          var inspections = res.upcomingInspections || [];

          var GROUP_META = {
            material:  { label: '자재 (Material)',  icon: 'ph-stack',        color: '#06b6d4' },
            tool:      { label: '공구 (Tool)',      icon: 'ph-wrench',       color: '#3b82f6' },
            equipment: { label: '장비 (Equipment)', icon: 'ph-truck',        color: '#f59e0b' },
            safety:    { label: '안전 (Safety)',    icon: 'ph-shield-check', color: '#10b981' },
            facility:  { label: '가설/시설',        icon: 'ph-buildings',    color: '#a78bfa' }
          };
          var GROUP_ORDER = ['material', 'tool', 'equipment', 'safety', 'facility'];
          window._invGroupMeta = GROUP_META;

          // ── 1. 헤더 + 액션 ──
          var headerHtml =
            '<div class="header-section"><div><h1 class="page-title">자재 / 장비 (Inventory)</h1>' +
            '<p class="page-subtitle">기능별 분류 · 구매/임대 구분 · 현장·담당자 사용 추적</p></div>' +
            '<div class="action-row">' +
              '<button class="btn-secondary" onclick="window.refreshInventory()"><i class="ph ph-arrow-clockwise"></i> 새로고침</button>' +
              '<button class="btn-secondary" onclick="window.downloadInventoryExcel()"><i class="ph ph-file-csv"></i> 엑셀 다운로드</button>' +
              // 지우기 전에 반드시 한 번 받아 두는 용도. 서버가 대장 그대로를 표로 내려보낸다.
              '<button class="btn-secondary" onclick="window.exportEquipmentSheet()"><i class="ph ph-download-simple"></i> 표로 내보내기(백업)</button>' +
              (res.canClear
                ? '<button class="btn-secondary" style="border-color:var(--status-danger);color:var(--status-danger)" onclick="window.clearEquipmentAll()"><i class="ph ph-trash"></i> 전체 비우기</button>'
                : '') +
              '<button class="btn-primary" style="background:linear-gradient(135deg,#7c3aed,#2563eb);border:none" onclick="window.runAIInventoryRegister()"><i class="ph ph-robot"></i> AI 사진 등록</button>' +
            '</div></div>' +
            window.inventoryTabsHtml('assets');

          // ── 2. KPI 5종 (총 자산가치 제거 → 구매/임대/배치/보관/점검) ──
          function kpiCard(label, value, icon, color, meta) {
            return '<div class="kpi-card" style="padding:10px 12px"><div class="kpi-label" style="font-size:10px">' + label +
              '<i class="ph ' + icon + '" style="font-size:12px;color:' + color + '"></i></div>' +
              '<div class="kpi-value" style="font-size:22px;color:' + color + ';line-height:1.1">' + value + '</div>' +
              '<div class="kpi-meta" style="font-size:9px"><span style="color:var(--text-secondary)">' + meta + '</span></div></div>';
          }
          var inspColor = (totals.inspectionDue > 0) ? 'var(--status-danger)' : 'var(--status-success)';
          var kpiHtml =
            '<div class="kpi-row" style="grid-template-columns:repeat(5,1fr);gap:10px;margin-bottom:14px">' +
              kpiCard('구매 (소유)', (totals.owned || 0), 'ph-shopping-cart-simple', '#10b981', '자사 자산') +
              kpiCard('임대', (totals.rented || 0), 'ph-handshake', '#f59e0b', '렌탈 계약') +
              kpiCard('현장 배치중', (totals.inUse || 0), 'ph-truck', '#3b82f6', '사용중') +
              kpiCard('창고 보관', (totals.inStorage || 0), 'ph-package', '#a78bfa', '즉시 사용 가능') +
              kpiCard('점검 임박', (totals.inspectionDue || 0), 'ph-warning-circle', inspColor, '30일 이내') +
            '</div>';

          // ── 3. 필터바 (구매/임대 · 대분류 · 검색) ──
          window._invFilter = window._invFilter || { own: 'ALL', group: 'ALL', q: '' };
          var f = window._invFilter;
          var ownSeg = [['ALL', '전체'], ['소유', '구매'], ['임대', '임대']].map(function(o) {
            var on = f.own === o[0];
            return '<button onclick="window.setInvFilter(\'own\',\'' + o[0] + '\')" style="padding:5px 12px;border-radius:6px;border:1px solid ' +
              (on ? 'var(--brand-primary)' : 'var(--border-default)') + ';background:' + (on ? 'rgba(124,58,237,0.15)' : 'transparent') +
              ';color:' + (on ? '#a78bfa' : 'var(--text-secondary)') + ';font-size:11px;font-weight:600;cursor:pointer">' + o[1] + '</button>';
          }).join('');
          var groupChips = [['ALL', '전체 분류', 'ph-squares-four']].concat(groups.map(function(g) {
            var gm = GROUP_META[g.key] || { icon: 'ph-package' };
            return [g.key, g.label + ' ' + g.count, gm.icon];
          })).map(function(o) {
            var on = f.group === o[0];
            return '<button onclick="window.setInvFilter(\'group\',\'' + o[0] + '\')" style="padding:5px 10px;border-radius:6px;border:1px solid ' +
              (on ? 'var(--brand-primary)' : 'var(--border-default)') + ';background:' + (on ? 'rgba(124,58,237,0.15)' : 'transparent') +
              ';color:' + (on ? '#a78bfa' : 'var(--text-secondary)') + ';font-size:11px;font-weight:600;cursor:pointer;white-space:nowrap">' +
              '<i class="ph ' + o[2] + '" style="margin-right:4px"></i>' + o[1] + '</button>';
          }).join('');
          var filterHtml =
            '<div class="panel" style="margin-bottom:14px"><div class="panel-body" style="padding:12px 14px;display:flex;flex-wrap:wrap;gap:10px;align-items:center">' +
              '<div style="display:flex;gap:6px">' + ownSeg + '</div>' +
              '<div style="width:1px;height:20px;background:var(--border-default)"></div>' +
              '<div style="display:flex;gap:6px;flex-wrap:wrap;flex:1">' + groupChips + '</div>' +
              '<div style="position:relative"><i class="ph ph-magnifying-glass" style="position:absolute;left:8px;top:50%;transform:translateY(-50%);color:var(--text-tertiary);font-size:13px"></i>' +
              '<input id="inv-search" type="text" value="' + (f.q || '') + '" placeholder="모델/자산ID/현장 검색" oninput="window.setInvFilter(\'q\', this.value)" ' +
              'style="padding:6px 10px 6px 28px;border-radius:6px;border:1px solid var(--border-default);background:var(--bg-body);color:var(--text-primary);font-size:11px;width:190px;outline:none"></div>' +
            '</div></div>';

          // ── 4. 기능 분류 × 현 위치 매트릭스 (대분류로 묶음) ──
          var matrixHtml = '';
          if (matrix.sites.length > 0) {
            var thSites = matrix.sites.map(function(s) {
              var icon = s === '창고' ? 'ph-package' : 'ph-buildings';
              return '<th style="padding:10px 8px;background:linear-gradient(180deg,rgba(167,139,250,0.18),rgba(167,139,250,0.05));border-bottom:1px solid var(--border-default);color:var(--text-primary);font-size:11px;font-weight:700;text-align:center">' +
                '<i class="ph ' + icon + '" style="font-size:13px;margin-right:4px;color:#a78bfa"></i>' + s + '</th>';
            }).join('');

            var byGroup = {};
            matrix.categories.forEach(function(cat) {
              var gk = (catMeta[cat] && catMeta[cat].group) || 'material';
              (byGroup[gk] = byGroup[gk] || []).push(cat);
            });

            var bodyRows = '';
            GROUP_ORDER.forEach(function(gk) {
              var cats = byGroup[gk];
              if (!cats || !cats.length) return;
              var gm = GROUP_META[gk] || { label: gk, icon: 'ph-package', color: '#94a3b8' };
              bodyRows += '<tr><td colspan="' + (matrix.sites.length + 1) + '" style="padding:8px 14px;background:var(--bg-base);border-top:1px solid var(--border-default);border-bottom:1px solid var(--border-subtle)">' +
                '<span style="font-size:11px;font-weight:700;color:' + gm.color + ';letter-spacing:0.4px"><i class="ph ' + gm.icon + '" style="margin-right:6px"></i>' + gm.label + '</span></td></tr>';
              cats.forEach(function(cat) {
                var meta = window.getInvCatMeta(cat);
                var tradeLabel = (catMeta[cat] && catMeta[cat].tradeLabel) || '';
                var cells = matrix.sites.map(function(site) {
                  var v = (matrix.cells[cat] && matrix.cells[cat][site]) || 0;
                  var dim = v === 0 ? 'opacity:0.25' : '';
                  return '<td style="padding:0;border-bottom:1px solid var(--border-subtle);text-align:center;height:40px;cursor:pointer;' + dim + '" ' +
                    'onclick="window.filterInventory(\'' + cat.replace(/'/g, "\\'") + '\',\'' + site + '\')">' +
                    '<span class="cell-mono" style="font-size:15px;font-weight:700;color:' + (v > 0 ? meta.color : 'var(--text-tertiary)') + '">' + v + '</span></td>';
                }).join('');
                bodyRows += '<tr>' +
                  '<td style="padding:9px 14px 9px 28px;border-bottom:1px solid var(--border-subtle);text-align:left;font-weight:600;font-size:12px;white-space:nowrap">' +
                  '<i class="ph ' + meta.icon + '" style="color:' + meta.color + ';margin-right:8px;font-size:14px"></i>' + cat +
                  (tradeLabel ? '<span style="color:var(--text-tertiary);font-size:10px;margin-left:6px">' + tradeLabel + '</span>' : '') + '</td>' +
                  cells + '</tr>';
              });
            });

            var subtotalCells = matrix.sites.map(function(site) {
              var sum = 0;
              matrix.categories.forEach(function(cat) { sum += (matrix.cells[cat] && matrix.cells[cat][site]) || 0; });
              return '<td style="padding:12px 8px;background:linear-gradient(180deg,rgba(167,139,250,0.18),transparent);text-align:center">' +
                '<span class="cell-mono" style="font-size:16px;font-weight:800;color:#a78bfa">' + sum + '</span></td>';
            }).join('');

            matrixHtml =
              '<div class="panel" style="margin-bottom:14px;overflow:hidden">' +
                '<div class="panel-header" style="background:linear-gradient(90deg,rgba(167,139,250,0.10),transparent);padding:14px 18px">' +
                  '<div class="panel-title" style="display:flex;align-items:center;gap:10px">' +
                    '<i class="ph ph-chart-bar" style="font-size:18px;color:#a78bfa"></i>' +
                    '<span style="color:var(--text-primary);font-weight:700;font-size:14px">기능 분류 × 현 위치 매트릭스</span>' +
                    '<span style="font-size:10px;padding:3px 8px;background:rgba(167,139,250,0.15);color:#a78bfa;border-radius:4px;font-weight:600">셀 클릭 시 필터</span>' +
                  '</div></div>' +
                '<div class="panel-body" style="padding:0"><div style="overflow-x:auto">' +
                  '<table style="width:100%;border-collapse:collapse"><thead>' +
                    '<tr><th style="padding:10px 14px;background:linear-gradient(180deg,rgba(167,139,250,0.18),rgba(167,139,250,0.05));border-bottom:1px solid var(--border-default);color:var(--text-tertiary);font-size:10px;font-weight:700;letter-spacing:1px;text-align:left">카테고리</th>' +
                    thSites + '</tr>' +
                  '</thead><tbody>' + bodyRows +
                    '<tr style="border-top:2px solid var(--border-default)"><td style="padding:12px 14px;background:linear-gradient(90deg,rgba(167,139,250,0.18),rgba(167,139,250,0.08));text-align:left;font-weight:700;font-size:13px"><i class="ph ph-equals" style="color:#a78bfa;margin-right:8px"></i>소 계</td>' +
                    subtotalCells + '</tr>' +
                  '</tbody></table>' +
                '</div></div></div>';
          }

          // ── 5. 자산 추적 테이블 (취득 목적 + 현 위치/담당자 + 구매·임대) ──
          window._invAssets = assets;
          var assetPanel =
            '<div class="panel" style="margin-bottom:14px">' +
              '<div class="panel-header"><div class="panel-title" style="display:flex;align-items:center;gap:8px">' +
                '<i class="ph ph-list-magnifying-glass" style="color:#a78bfa"></i> 자산 추적 ' +
                '<span id="inv-asset-count" style="font-size:11px;color:var(--text-tertiary);font-weight:500"></span></div></div>' +
              // 골라 지우기 — 「이건 지우고 저건 남기고」 가 대부분의 실제 정리다.
              // 한 대씩 창을 열어 지우게 하면 146대를 정리하는 데 146번을 누르게 된다.
              '<div id="inv-bulk-bar" style="display:none;padding:10px 14px;border-bottom:1px solid var(--border-default);' +
                'background:rgba(220,38,38,0.06);align-items:center;gap:10px">' +
                '<span id="inv-bulk-count" style="font-size:12.5px;font-weight:700;color:var(--status-danger)"></span>' +
                '<button class="btn-secondary" style="padding:5px 12px;font-size:12px;border-color:var(--status-danger);color:var(--status-danger)" ' +
                  'onclick="window.deleteSelectedEquipment()">선택 삭제</button>' +
                '<button class="btn-secondary" style="padding:5px 12px;font-size:12px" onclick="window.clearEquipmentSelection()">선택 해제</button>' +
              '</div>' +
              '<div class="panel-body" style="padding:0"><div style="overflow-x:auto">' +
              '<table class="data-table" style="width:100%"><thead><tr>' +
                '<th style="width:34px;text-align:center"><input type="checkbox" id="inv-check-all" onclick="window.toggleAllEquipment(this.checked)" title="전부 선택"></th>' +
                '<th>자산ID</th><th>분류</th><th>모델</th><th>구분</th><th>취득 목적 (프로젝트·현장)</th><th>현 위치</th><th>현 담당자</th><th>상태</th>' +
              '</tr></thead><tbody id="inv-asset-tbody"></tbody></table>' +
              '</div></div></div>';

          // ── 6. 점검 임박 ──
          var inspHtml = '';
          if (inspections.length > 0) {
            inspHtml =
              '<div class="panel" style="margin-bottom:14px;border-left:3px solid var(--status-warning)">' +
                '<div class="panel-header"><div class="panel-title" style="color:var(--status-warning)"><i class="ph ph-clock-countdown"></i> 점검/캘리브레이션 임박 (' + inspections.length + ')</div></div>' +
                '<div class="panel-body" style="padding:0">' +
                '<table class="data-table"><thead><tr><th>자산ID</th><th>카테고리</th><th>이름</th><th>점검일</th><th>D-day</th></tr></thead><tbody>' +
                  inspections.map(function(i) {
                    var meta = window.getInvCatMeta(i.category);
                    var dColor = i.dDay < 0 ? 'var(--status-danger)' : (i.dDay <= 7 ? 'var(--status-warning)' : 'var(--text-secondary)');
                    return '<tr style="cursor:pointer" onclick="window.openInventoryAssetModal(\'' + i.assetId + '\')">' +
                      '<td class="cell-mono">' + i.assetId + '</td>' +
                      '<td><i class="ph ' + meta.icon + '" style="color:' + meta.color + ';margin-right:4px"></i>' + i.category + '</td>' +
                      '<td class="cell-primary">' + i.name + '</td>' +
                      '<td class="cell-mono">' + i.nextInspect + '</td>' +
                      '<td><span style="color:' + dColor + ';font-weight:700">' + (i.dDay < 0 ? 'D+' + Math.abs(i.dDay) : 'D-' + i.dDay) + '</span></td>' +
                    '</tr>';
                  }).join('') +
                '</tbody></table></div></div>';
          }

          var emptyHtml = totals.count === 0
            ? '<div class="panel"><div class="panel-body padded"><div style="text-align:center;padding:48px;color:var(--text-tertiary)">' +
              '<i class="ph ph-package" style="font-size:48px;display:block;margin-bottom:12px;opacity:0.5"></i>' +
              '아직 등록된 자산이 없습니다.<br><small>상단 [AI 사진 등록] 버튼으로 자재/장비를 등록하세요.</small>' +
              '</div></div></div>'
            : '';

          pageContainer.innerHTML = headerHtml + kpiHtml + filterHtml + matrixHtml + assetPanel + inspHtml + emptyHtml;
          window.renderInvAssets();
        } catch (err) {
          pageContainer.innerHTML = '<div class="panel"><div class="panel-body padded"><div style="color:var(--status-danger);text-align:center;padding:32px">자재/장비 로딩 실패: ' + err.message + '</div></div></div>';
        }
      }

      // 필터 변경 — own/group은 칩 스타일 갱신 위해 전체 재렌더, 검색어는 테이블만 갱신
      window.setInvFilter = function(key, val) {
        window._invFilter = window._invFilter || { own: 'ALL', group: 'ALL', q: '' };
        window._invFilter[key] = val;
        if (key === 'q') { window.renderInvAssets(); }
        else { renderInventory(); }
      };

      // 자산 추적 테이블 본문 렌더 (클라이언트 필터)
      window.renderInvAssets = function() {
        var tbody = document.getElementById('inv-asset-tbody');
        if (!tbody) return;
        var f = window._invFilter || { own: 'ALL', group: 'ALL', q: '' };
        var q = (f.q || '').trim().toLowerCase();
        var GM = window._invGroupMeta || {};
        var rows = (window._invAssets || []).filter(function(a) {
          if (f.own !== 'ALL' && a.acquisitionType !== f.own) return false;
          if (f.group !== 'ALL' && a.group !== f.group) return false;
          if (q) {
            var hay = (a.assetId + ' ' + a.name + ' ' + a.currentSite + ' ' + a.holder + ' ' + a.purposeProject + ' ' + a.purposeSite + ' ' + a.tradeLabel).toLowerCase();
            if (hay.indexOf(q) < 0) return false;
          }
          return true;
        });
        var cnt = document.getElementById('inv-asset-count');
        if (cnt) cnt.textContent = '(' + rows.length + '건)';
        setTimeout(function () { if (window.paintInvBulkBar) window.paintInvBulkBar(); }, 0);
        if (!rows.length) {
          tbody.innerHTML = '<tr><td colspan="9" style="text-align:center;color:var(--text-tertiary);padding:28px">조건에 맞는 자산이 없습니다.</td></tr>';
          return;
        }
        tbody.innerHTML = rows.map(function(a) {
          var gm = GM[a.group] || { color: '#94a3b8', icon: 'ph-package' };
          var ownPill = a.acquisitionType === '소유'
            ? '<span style="font-size:10px;font-weight:700;color:#10b981;background:rgba(16,185,129,0.12);padding:2px 8px;border-radius:10px">구매</span>'
            : '<span style="font-size:10px;font-weight:700;color:#f59e0b;background:rgba(245,158,11,0.12);padding:2px 8px;border-radius:10px">임대</span>';
          var purpose = (a.purposeProject && a.purposeProject !== '-')
            ? '<span class="cell-mono" style="font-size:11px">' + a.purposeProject + '</span>'
            : '<span style="color:var(--text-tertiary)">미지정</span>';
          if (a.purposeSite && a.purposeSite !== '-') purpose += ' <span style="color:var(--text-secondary);font-size:11px">· ' + a.purposeSite + '</span>';
          var holder = (a.holder && a.holder !== '미배정') ? a.holder : '<span style="color:var(--text-tertiary)">미배정</span>';
          var picked = (window._invSelected || {})[a.realId] ? ' checked' : '';
          return '<tr style="cursor:pointer" onclick="window.openInventoryAssetModal(\'' + a.assetId + '\')">' +
            // 체크칸을 누른 것은 «열어 보겠다» 가 아니다 — 행 열기로 번지지 않게 막는다.
            '<td style="text-align:center" onclick="event.stopPropagation()">' +
              '<input type="checkbox"' + picked + ' onclick="window.toggleEquipmentPick(' + a.realId + ', this.checked)"></td>' +
            '<td class="cell-mono">' + a.assetId + '</td>' +
            '<td><i class="ph ' + gm.icon + '" style="color:' + gm.color + ';margin-right:5px"></i>' + a.tradeLabel + '</td>' +
            '<td class="cell-primary">' + a.name + '</td>' +
            '<td>' + ownPill + '</td>' +
            '<td>' + purpose + '</td>' +
            '<td>' + (a.currentSite || '창고') + '</td>' +
            '<td>' + holder + '</td>' +
            '<td>' + statusPill(a.status) + '</td>' +
          '</tr>';
        }).join('');
      };

      /* ══════════ 자재·장비 대장 정리 ══════════
       *
       * 장비를 지우면 <b>수불 이력과 QR 점검 기록이 CASCADE 로 함께 사라진다</b>
       * (데이터베이스에 직접 물어 확인했다). 그래서 지우기 전에 그 숫자를 세어
       * 보여 주고, 지우기 직전의 대장을 표 파일로 손에 쥐여 준다.
       */

      window._invSelected = {};

      function invDownloadCsv(name, csv) {
        var blob = new Blob([csv], { type: 'text/csv;charset=utf-8' });
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = name;
        document.body.appendChild(a);
        a.click();
        setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
      }

      function invCall(method, args) {
        return window.gsRun(method, args || [], null).then(function (res) {
          if (!res) throw new Error('서버 응답이 없습니다.');
          if (res.success === false) throw new Error(res.error || '요청이 거부되었습니다.');
          return res;
        });
      }

      window.exportEquipmentSheet = function () {
        var group = (window._invFilter && window._invFilter.group) || 'ALL';
        invCall('api_exportEquipment', [group]).then(function (r) {
          invDownloadCsv(r.fileName, r.csv);
          showToast(r.count + '건을 표로 내려받았습니다.');
        }).catch(function (e) { alert('오류: ' + e.message); });
      };

      window.toggleEquipmentPick = function (id, on) {
        if (on) window._invSelected[id] = true;
        else delete window._invSelected[id];
        window.paintInvBulkBar();
      };

      window.toggleAllEquipment = function (on) {
        var rows = document.querySelectorAll('#inv-asset-tbody input[type=checkbox]');
        window._invSelected = {};
        rows.forEach(function (cb) {
          cb.checked = on;
          var m = (cb.getAttribute('onclick') || '').match(/toggleEquipmentPick\((\d+)/);
          if (on && m) window._invSelected[m[1]] = true;
        });
        window.paintInvBulkBar();
      };

      window.clearEquipmentSelection = function () {
        window._invSelected = {};
        var all = document.getElementById('inv-check-all');
        if (all) all.checked = false;
        document.querySelectorAll('#inv-asset-tbody input[type=checkbox]').forEach(function (cb) { cb.checked = false; });
        window.paintInvBulkBar();
      };

      window.paintInvBulkBar = function () {
        var bar = document.getElementById('inv-bulk-bar');
        var label = document.getElementById('inv-bulk-count');
        if (!bar || !label) return;
        var n = Object.keys(window._invSelected || {}).length;
        bar.style.display = n ? 'flex' : 'none';
        label.textContent = n + '개 선택됨';
      };

      window.deleteSelectedEquipment = function () {
        var ids = Object.keys(window._invSelected || {});
        if (!ids.length) return;
        if (!confirm(ids.length + '개를 지웁니다.\n\n이 장비들의 수불 이력과 QR 점검 기록도 함께 사라집니다.\n지우기 직전 내용은 표 파일로 내려받습니다.\n\n계속할까요?')) return;

        invCall('api_deleteEquipmentMany', [ids]).then(function (r) {
          if (r.backupCsv) invDownloadCsv(r.backupName, r.backupCsv);
          showToast(r.count + '건을 지웠습니다. (수불 ' + r.rentals + '건 · 점검 ' + r.checks + '건 함께 삭제)');
          window._invSelected = {};
          renderInventory();
        }).catch(function (e) { alert('오류: ' + e.message); });
      };

      /** 전체 비우기 — 세어 보여 주고, 적어서 확인받고, 백업을 내려보낸 뒤 지운다. */
      window.clearEquipmentAll = function () {
        var group = (window._invFilter && window._invFilter.group) || 'ALL';

        invCall('api_clearEquipment', [group, '', true]).then(function (p) {
          if (!p.count) { alert('이 범위에는 지울 자재·장비가 없습니다.'); return; }

          var warn = '[' + p.scope + ']\n\n' +
            '자재·장비 ' + p.count + '건을 지웁니다.\n' +
            '함께 사라지는 것:\n' +
            '  · 불출·반납 이력 ' + p.rentals + '건\n' +
            '  · QR 사용 점검 기록 ' + p.checks + '건\n\n' +
            '되돌릴 수 없습니다. 지우기 직전 내용은 표 파일로 내려받습니다.\n\n' +
            '계속하시려면 아래에 「전부 삭제」 라고 그대로 적어 주세요.';

          var typed = window.prompt(warn, '');
          if (typed === null) return;

          invCall('api_clearEquipment', [group, typed, false]).then(function (r) {
            if (r.backupCsv) invDownloadCsv(r.backupName, r.backupCsv);
            showToast(r.count + '건을 지웠습니다. (수불 ' + r.rentals + '건 · 점검 ' + r.checks + '건 함께 삭제)');
            window._invSelected = {};
            renderInventory();
          }).catch(function (e) { alert('오류: ' + e.message); });
        }).catch(function (e) { alert('오류: ' + e.message); });
      };

      // 새로고침
      window.refreshInventory = function() { renderInventory(); };

      // 자재/장비 ↔ 렌탈 계약 서브탭 — 사이드바 메뉴 통합 후 두 화면을 오가는 공용 탭
      window.inventoryTabsHtml = function (active) {
        function tab(key, icon, label, view) {
          var cls = (active === key) ? 'btn-primary' : 'btn-secondary';
          return '<button class="' + cls + '" style="padding:7px 16px;font-size:12.5px" onclick="window.goToView(\'' + view + '\')"><i class="ph ' + icon + '"></i> ' + label + '</button>';
        }
        return '<div style="display:flex;gap:8px;margin-bottom:14px">' +
          tab('assets', 'ph-package', '자산 현황', 'inventory') +
          tab('rental', 'ph-handshake', '렌탈 계약', 'rental') +
          '</div>';
      };

      // 현재 활성화된 뷰(렌탈 or 인벤토리) 리프레시
      window.refreshCurrentEquipmentView = function() {
        if (window._currentView === 'inventory') {
          window.refreshInventory();
        } else if (typeof window.renderRental === 'function') {
          window.renderRental(true);
        }
      };

      // 엑셀 다운로드
      window.downloadInventoryExcel = async function() {
        try {
          var items = await window.API.getRentalList() || [];
          if (items.length === 0) {
            alert('다운로드할 데이터가 없습니다.');
            return;
          }

          var headers = ['자산ID', '장비종류', '모델명', '제조사/브랜드', '소속현장', '구매/대여시작일', '대여종료일', '배정회사', '배정팀', '담당자', '운영/보관상태'];
          var rows = items.map(function(item) {
            return [
              item.id || '',
              item.equipType || '',
              item.model || '',
              item.vendor || '-',
              item.siteCode || '창고',
              item.startDate || '-',
              item.endDate || '-',
              item.company || '-',
              item.team || '-',
              item.operator || '',
              item.status || '대기중'
            ];
          });

          var csvContent = '\uFEFF'; // UTF-8 BOM
          csvContent += headers.map(function(h) { return '"' + h.replace(/"/g, '""') + '"'; }).join(',') + '\r\n';
          rows.forEach(function(row) {
            csvContent += row.map(function(v) { 
              var strVal = (v === null || v === undefined) ? '' : String(v);
              return '"' + strVal.replace(/"/g, '""') + '"'; 
            }).join(',') + '\r\n';
          });

          var blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
          var url = URL.createObjectURL(blob);
          var link = document.createElement('a');
          link.setAttribute('href', url);
          link.setAttribute('download', '자재_장비_인벤토리_현황_' + new Date().toISOString().slice(0, 10) + '.csv');
          link.style.visibility = 'hidden';
          document.body.appendChild(link);
          link.click();
          document.body.removeChild(link);
        } catch (err) {
          alert('엑셀 다운로드 실패: ' + err.message);
        }
      };

      // 자동 셋업 — 시트 + 폴더 한번에
      window.bootstrapInventory = async function() {
        if (!confirm('Inventory 시트 3개 + Drive 폴더 6개를 자동 생성합니다.\n계속하시겠습니까?')) return;
        try {
          var s = await window.API.setupInventorySheets();
          var f = await window.API.setupInventoryFolders();
          alert('✅ 셋업 완료\n시트: ' + (s.created || []).join(', ') + '\n폴더 ID는 Apps Script 실행 로그에서 확인하여 Code.gs FOLDERS에 입력 후 push 재배포 필요');
          renderInventory();
        } catch(err) {
          alert('셋업 실패: ' + err.message);
        }
      };

      // AI 사진 등록 실행
      window.runAIInventoryRegister = function() {
  var modal = document.createElement('div');
  modal.id = 'ai-inventory-reg-modal';
  modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.7);z-index:9999;display:flex;align-items:center;justify-content:center;padding:20px;';
  
  modal.innerHTML =
    '<style>' +
      '#ai-inventory-reg-modal * { box-sizing: border-box; }' +
      '#ai-inventory-reg-modal .webcam-slot-card { transition: all 0.2s; }' +
      '#ai-inventory-reg-modal .webcam-slot-card:hover { background: rgba(124, 58, 237, 0.05) !important; border-color: var(--brand-primary) !important; }' +
      '#ai-inventory-reg-modal .active-target { box-shadow: 0 0 8px rgba(124, 58, 237, 0.4); animation: target-pulse 2s infinite ease-in-out; }' +
      '#ai-inventory-reg-modal input[type="text"],' +
      '#ai-inventory-reg-modal input[type="number"],' +
      '#ai-inventory-reg-modal select,' +
      '#ai-inventory-reg-modal input[type="date"] {' +
      '  width: 100%;' +
      '  background: var(--bg-base);' +
      '  border: 1px solid var(--border-strong);' +
      '  border-radius: 8px;' +
      '  padding: 10px 12px;' +
      '  color: var(--text-primary);' +
      '  font-size: 13px;' +
      '  outline: none;' +
      '  transition: border-color 0.2s, box-shadow 0.2s;' +
      '}' +
      '#ai-inventory-reg-modal input[type="text"]:focus,' +
      '#ai-inventory-reg-modal input[type="number"]:focus,' +
      '#ai-inventory-reg-modal select:focus,' +
      '#ai-inventory-reg-modal input[type="date"]:focus {' +
      '  border-color: #7c3aed;' +
      '  box-shadow: 0 0 0 3px rgba(124, 58, 237, 0.15);' +
      '}' +
      '#ai-inventory-reg-modal label {' +
      '  display: block;' +
      '  font-size: 12px;' +
      '  font-weight: 600;' +
      '  color: var(--text-secondary);' +
      '  margin-bottom: 6px;' +
      '}' +
      '#ai-inventory-reg-modal .btn-primary {' +
      '  background: linear-gradient(135deg, #7c3aed, #2563eb);' +
      '  border: none;' +
      '  color: #fff;' +
      '  font-weight: 600;' +
      '  border-radius: 8px;' +
      '  height: 38px;' +
      '  transition: opacity 0.2s, transform 0.1s;' +
      '}' +
      '#ai-inventory-reg-modal .btn-primary:hover {' +
      '  opacity: 0.9;' +
      '}' +
      '#ai-inventory-reg-modal .btn-primary:active {' +
      '  transform: scale(0.98);' +
      '}' +
      '#ai-inventory-reg-modal .btn-secondary {' +
      '  background: var(--bg-base);' +
      '  border: 1px solid var(--border-strong);' +
      '  color: var(--text-primary);' +
      '  font-weight: 600;' +
      '  border-radius: 8px;' +
      '  height: 38px;' +
      '  transition: background 0.2s, transform 0.1s;' +
      '}' +
      '#ai-inventory-reg-modal .btn-secondary:hover {' +
      '  background: var(--bg-body);' +
      '}' +
      '#ai-inventory-reg-modal .btn-secondary:active {' +
      '  transform: scale(0.98);' +
      '}' +
      '#inventory-modal-close-btn {' +
      '  transition: color 0.2s, transform 0.2s;' +
      '}' +
      '#inventory-modal-close-btn:hover {' +
      '  color: var(--text-primary);' +
      '  transform: rotate(90deg);' +
      '}' +
      '@keyframes target-pulse { 0%, 100% { border-color: var(--brand-primary); } 50% { border-color: var(--border-strong); } }' +
      '@media (max-width: 640px) { #inventory-camera-area { grid-template-columns: 1fr !important; } }' +
    '</style>' +
    '<div style="background:var(--bg-panel);border:1px solid var(--border-default);border-radius:16px;padding:20px;width:520px;max-width:100%;max-height:90vh;overflow-y:auto;box-shadow:0 10px 25px rgba(0,0,0,0.5);position:relative;box-sizing:border-box;">' +
      '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;border-bottom:1px solid var(--border-subtle);padding-bottom:12px;">' +
        '<h2 style="font-size:16px;font-weight:700;color:var(--text-primary);display:flex;align-items:center;gap:8px;margin:0;"><i class="ph ph-robot" style="color:#7c3aed;font-size:22px;"></i> AI 자재/장비 자동 등록</h2>' +
        '<button type="button" id="inventory-modal-close-btn" style="background:none;border:none;color:var(--text-secondary);font-size:20px;cursor:pointer;padding:0;"><i class="ph ph-x"></i></button>' +
      '</div>' +
      '<div style="font-size: 12px; color: var(--text-secondary); margin-bottom: 16px; line-height:1.5;">' +
        '구매 계약서나 구매 영수증 및 장비 사진들을 업로드하거나 실시간 카메라로 촬영하세요.<br>Gemini AI 엔진이 문서와 사진 정보를 자동으로 판독하여 자재 대장에 등록합니다.' +
      '</div>' +
      '<input type="file" id="inventory-file-contract" style="display:none" accept="application/pdf,image/*">' +
      '<input type="file" id="inventory-file-photo_front" style="display:none" accept="image/*">' +
      '<input type="file" id="inventory-file-photo_rear" style="display:none" accept="image/*">' +
      '<input type="file" id="inventory-file-photo_left" style="display:none" accept="image/*">' +
      '<input type="file" id="inventory-file-photo_right" style="display:none" accept="image/*">' +
      '<div style="display: flex; gap: 8px; margin-bottom: 16px;">' +
        '<button type="button" id="inventory-btn-toggle-upload" class="btn-primary" style="flex: 1; justify-content: center; height: 38px; border-radius: 8px; cursor:pointer;">' +
          '<i class="ph ph-upload-simple"></i> 파일 업로드' +
        '</button>' +
        '<button type="button" id="inventory-btn-toggle-camera" class="btn-secondary" style="flex: 1; justify-content: center; height: 38px; border-radius: 8px; cursor:pointer;">' +
          '<i class="ph ph-camera"></i> 실시간 카메라' +
        '</button>' +
      '</div>' +
      '<div id="inventory-upload-area" style="display:flex; flex-direction:column; gap:12px; margin-bottom: 16px;">' +
        '<div id="inventory-card-contract" style="border: 2px dashed var(--border-strong); border-radius: var(--radius-md); padding: 16px; text-align: center; cursor: pointer; transition: 0.2s; position: relative; background: var(--bg-body); min-height: 75px; display: flex; align-items: center; justify-content: center; flex-direction: column;" onmouseover="this.style.borderColor=\'var(--brand-primary)\'" onmouseout="if(!this.dataset.hasFile) this.style.borderColor=\'var(--border-strong)\'">' +
          '<div class="empty-state" style="display:flex; flex-direction:column; align-items:center; gap:6px;">' +
            '<i class="ph ph-file-text" style="font-size: 24px; color: var(--text-tertiary);"></i>' +
            '<div style="font-weight: 600; font-size:13px; color:var(--text-primary);">구매 영수증 / 계약서 파일 (PDF/이미지) <span style="color:var(--status-danger)">*</span></div>' +
            '<div style="font-size: 11px; color: var(--text-tertiary);">클릭하여 파일 업로드</div>' +
          '</div>' +
          '<div class="preview-state" style="display: none; width:100%; text-align:center; position:relative;">' +
            '<div class="preview-icon-wrapper" style="font-size: 24px; color: var(--brand-primary); margin-bottom: 4px;"><i class="ph ph-file-pdf"></i></div>' +
            '<img class="preview-img" style="max-height: 50px; max-width: 100%; object-fit: contain; border-radius: 4px; display: none; margin: 0 auto 4px;">' +
            '<div class="file-name" style="font-size: 12px; color: var(--text-primary); font-weight: 600; word-break: break-all; padding: 0 32px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;"></div>' +
            '<button type="button" class="trash-btn" style="position: absolute; top: -8px; right: -8px; background: rgba(0,0,0,0.6); color: #fff; width:24px; height:24px; border-radius:50%; border:none; cursor:pointer; display:flex; align-items:center; justify-content:center; font-size:12px;"><i class="ph ph-trash"></i></button>' +
          '</div>' +
        '</div>' +
        '<div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">' +
          '<div id="inventory-card-photo_front" style="border: 2px dashed var(--border-strong); border-radius: var(--radius-md); text-align: center; cursor: pointer; transition: 0.2s; position: relative; background: var(--bg-body); height: 80px; display: flex; align-items: center; justify-content: center; flex-direction: column;" onmouseover="this.style.borderColor=\'var(--brand-primary)\'" onmouseout="if(!this.dataset.hasFile) this.style.borderColor=\'var(--border-strong)\'">' +
            '<div class="empty-state" style="display:flex; flex-direction:column; align-items:center; gap:4px;">' +
              '<i class="ph ph-camera" style="font-size: 20px; color: var(--text-tertiary);"></i>' +
              '<div style="font-weight: 600; font-size:12px; color:var(--text-primary);">전면 사진</div>' +
            '</div>' +
            '<div class="preview-state" style="display: none; width: 100%; height: 100%;">' +
              '<img class="preview-img" style="width: 100%; height: 100%; object-fit: cover; border-radius: 6px;">' +
              '<button type="button" class="trash-btn" style="position: absolute; top: 4px; right: 4px; background: rgba(0,0,0,0.6); color: #fff; width:20px; height:20px; border-radius:50%; border:none; cursor:pointer; display:flex; align-items:center; justify-content:center; font-size: 11px;"><i class="ph ph-trash"></i></button>' +
            '</div>' +
          '</div>' +
          '<div id="inventory-card-photo_rear" style="border: 2px dashed var(--border-strong); border-radius: var(--radius-md); text-align: center; cursor: pointer; transition: 0.2s; position: relative; background: var(--bg-body); height: 80px; display: flex; align-items: center; justify-content: center; flex-direction: column;" onmouseover="this.style.borderColor=\'var(--brand-primary)\'" onmouseout="if(!this.dataset.hasFile) this.style.borderColor=\'var(--border-strong)\'">' +
            '<div class="empty-state" style="display:flex; flex-direction:column; align-items:center; gap:4px;">' +
              '<i class="ph ph-camera" style="font-size: 20px; color: var(--text-tertiary);"></i>' +
              '<div style="font-weight: 600; font-size:12px; color:var(--text-primary);">후면 사진</div>' +
            '</div>' +
            '<div class="preview-state" style="display: none; width: 100%; height: 100%;">' +
              '<img class="preview-img" style="width: 100%; height: 100%; object-fit: cover; border-radius: 6px;">' +
              '<button type="button" class="trash-btn" style="position: absolute; top: 4px; right: 4px; background: rgba(0,0,0,0.6); color: #fff; width:20px; height:20px; border-radius:50%; border:none; cursor:pointer; display:flex; align-items:center; justify-content:center; font-size: 11px;"><i class="ph ph-trash"></i></button>' +
            '</div>' +
          '</div>' +
          '<div id="inventory-card-photo_left" style="border: 2px dashed var(--border-strong); border-radius: var(--radius-md); text-align: center; cursor: pointer; transition: 0.2s; position: relative; background: var(--bg-body); height: 80px; display: flex; align-items: center; justify-content: center; flex-direction: column;" onmouseover="this.style.borderColor=\'var(--brand-primary)\'" onmouseout="if(!this.dataset.hasFile) this.style.borderColor=\'var(--brand-primary)\'">' +
            '<div class="empty-state" style="display:flex; flex-direction:column; align-items:center; gap:4px;">' +
              '<i class="ph ph-camera" style="font-size: 20px; color: var(--text-tertiary);"></i>' +
              '<div style="font-weight: 600; font-size:12px; color:var(--text-primary);">좌측 사진</div>' +
            '</div>' +
            '<div class="preview-state" style="display: none; width: 100%; height: 100%;">' +
              '<img class="preview-img" style="width: 100%; height: 100%; object-fit: cover; border-radius: 6px;">' +
              '<button type="button" class="trash-btn" style="position: absolute; top: 4px; right: 4px; background: rgba(0,0,0,0.6); color: #fff; width:20px; height:20px; border-radius:50%; border:none; cursor:pointer; display:flex; align-items:center; justify-content:center; font-size: 11px;"><i class="ph ph-trash"></i></button>' +
            '</div>' +
          '</div>' +
          '<div id="inventory-card-photo_right" style="border: 2px dashed var(--border-strong); border-radius: var(--radius-md); text-align: center; cursor: pointer; transition: 0.2s; position: relative; background: var(--bg-body); height: 80px; display: flex; align-items: center; justify-content: center; flex-direction: column;" onmouseover="this.style.borderColor=\'var(--brand-primary)\'" onmouseout="if(!this.dataset.hasFile) this.style.borderColor=\'var(--strong)\'">' +
            '<div class="empty-state" style="display:flex; flex-direction:column; align-items:center; gap:4px;">' +
              '<i class="ph ph-camera" style="font-size: 20px; color: var(--text-tertiary);"></i>' +
              '<div style="font-weight: 600; font-size:12px; color:var(--text-primary);">우측 사진</div>' +
            '</div>' +
            '<div class="preview-state" style="display: none; width: 100%; height: 100%;">' +
              '<img class="preview-img" style="width: 100%; height: 100%; object-fit: cover; border-radius: 6px;">' +
              '<button type="button" class="trash-btn" style="position: absolute; top: 4px; right: 4px; background: rgba(0,0,0,0.6); color: #fff; width:20px; height:20px; border-radius:50%; border:none; cursor:pointer; display:flex; align-items:center; justify-content:center; font-size: 11px;"><i class="ph ph-trash"></i></button>' +
            '</div>' +
          '</div>' +
        '</div>' +
      '</div>' +
      '<div id="inventory-camera-area" style="display: none; grid-template-columns: 1.2fr 1fr; gap: 12px; align-items: start; margin-bottom: 16px;">' +
        '<div style="background: var(--bg-body); border-radius: var(--radius-md); padding: 8px; border: 1px solid var(--border-strong);">' +
          '<div style="position: relative; border-radius: var(--radius-sm); overflow: hidden; background: #000; aspect-ratio: 4/3; display: flex; align-items: center; justify-content: center;">' +
            '<video id="inventory-video-stream" autoplay playsinline style="width: 100%; height: 100%; object-fit: cover;"></video>' +
            '<div id="inventory-camera-overlay-label" style="position: absolute; bottom: 8px; left: 8px; right: 8px; background: rgba(0,0,0,0.6); color: var(--text-primary); font-size: 11px; padding: 4px 6px; border-radius: 4px; text-align: center; font-weight: 600; border: 1px solid rgba(255,255,255,0.1);">' +
              '촬영 대상: 구매 영수증 / 계약서' +
            '</div>' +
          '</div>' +
          '<div style="display: flex; gap: 8px; margin-top: 8px;">' +
            '<button type="button" id="inventory-btn-capture" class="btn-primary" style="flex: 1; justify-content: center; height: 34px; font-size: 12px; font-weight: 600; cursor:pointer;">' +
              '<i class="ph ph-camera"></i> 사진 촬영' +
            '</button>' +
          '</div>' +
          '<div id="inventory-camera-select-container" style="margin-top: 8px; display: none; align-items:center; gap:6px;">' +
            '<span style="font-size:10px; color:var(--text-secondary); font-weight:600; white-space:nowrap;">카메라:</span>' +
            '<select id="inventory-camera-device-select" style="flex:1; padding: 4px; background: var(--bg-base); border: 1px solid var(--border-strong); border-radius: 4px; color: var(--text-primary); font-size: 10px; outline: none;"></select>' +
          '</div>' +
        '</div>' +
        '<div style="display: flex; flex-direction: column; gap: 8px; background: var(--bg-body); border-radius: var(--radius-md); padding: 8px; border: 1px solid var(--border-strong);">' +
          '<div style="font-size:11px; font-weight:700; color:var(--text-secondary); margin-bottom:2px; padding-bottom:4px; border-bottom:1px solid var(--border-subtle)">촬영 슬롯 선택</div>' +
          '<div class="webcam-slot-card active-target" data-slot="contract" style="display: flex; align-items: center; justify-content: space-between; border: 1px solid var(--border-strong); border-radius: var(--radius-md); padding: 6px 10px; cursor: pointer; transition: 0.2s; background: var(--bg-base);">' +
            '<div style="display: flex; align-items: center; gap: 8px; overflow: hidden; width: 80%;">' +
              '<div class="slot-thumbnail" style="width: 28px; height: 28px; border-radius: 4px; background: var(--bg-body); display: flex; align-items: center; justify-content: center; border: 1px solid var(--border-subtle); overflow: hidden; flex-shrink: 0;">' +
                '<i class="ph ph-file-text" style="color: var(--text-tertiary); font-size: 14px;"></i>' +
              '</div>' +
              '<div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">' +
                '<div style="font-size: 11px; font-weight: 600; color: var(--text-primary);">계약서/영수증 <span style="color:var(--status-danger)">*</span></div>' +
                '<div class="slot-status" style="font-size: 9px; color: var(--text-tertiary);">선택된 파일 없음</div>' +
              '</div>' +
            '</div>' +
            '<div style="display: flex; align-items: center; gap: 6px;">' +
              '<span class="target-badge" style="font-size: 8px; padding: 1px 4px; border-radius: 8px; background: var(--brand-primary); color: #fff; font-weight: 700; display: inline-block;">TARGET</span>' +
              '<button type="button" class="slot-delete-btn" style="background: none; border: none; color: var(--status-danger); cursor: pointer; display: none; font-size: 12px; padding: 2px;"><i class="ph ph-trash"></i></button>' +
            '</div>' +
          '</div>' +
          '<div class="webcam-slot-card" data-slot="photo_front" style="display: flex; align-items: center; justify-content: space-between; border: 1px solid var(--border-strong); border-radius: var(--radius-md); padding: 6px 10px; cursor: pointer; transition: 0.2s; background: var(--bg-base);">' +
            '<div style="display: flex; align-items: center; gap: 8px; overflow: hidden; width: 80%;">' +
              '<div class="slot-thumbnail" style="width: 28px; height: 28px; border-radius: 4px; background: var(--bg-body); display: flex; align-items: center; justify-content: center; border: 1px solid var(--border-subtle); overflow: hidden; flex-shrink: 0;">' +
                '<i class="ph ph-camera" style="color: var(--text-tertiary); font-size: 14px;"></i>' +
              '</div>' +
              '<div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">' +
                '<div style="font-size: 11px; font-weight: 600; color: var(--text-primary);">전면 사진</div>' +
                '<div class="slot-status" style="font-size: 9px; color: var(--text-tertiary);">선택된 사진 없음</div>' +
              '</div>' +
            '</div>' +
            '<div style="display: flex; align-items: center; gap: 6px;">' +
              '<span class="target-badge" style="font-size: 8px; padding: 1px 4px; border-radius: 8px; background: var(--brand-primary); color: #fff; font-weight: 700; display: none;">TARGET</span>' +
              '<button type="button" class="slot-delete-btn" style="background: none; border: none; color: var(--status-danger); cursor: pointer; display: none; font-size: 12px; padding: 2px;"><i class="ph ph-trash"></i></button>' +
            '</div>' +
          '</div>' +
          '<div class="webcam-slot-card" data-slot="photo_rear" style="display: flex; align-items: center; justify-content: space-between; border: 1px solid var(--border-strong); border-radius: var(--radius-md); padding: 6px 10px; cursor: pointer; transition: 0.2s; background: var(--bg-base);">' +
            '<div style="display: flex; align-items: center; gap: 8px; overflow: hidden; width: 80%;">' +
              '<div class="slot-thumbnail" style="width: 28px; height: 28px; border-radius: 4px; background: var(--bg-body); display: flex; align-items: center; justify-content: center; border: 1px solid var(--border-subtle); overflow: hidden; flex-shrink: 0;">' +
                '<i class="ph ph-camera" style="color: var(--text-tertiary); font-size: 14px;"></i>' +
              '</div>' +
              '<div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">' +
                '<div style="font-size: 11px; font-weight: 600; color: var(--text-primary);">후면 사진</div>' +
                '<div class="slot-status" style="font-size: 9px; color: var(--text-tertiary);">선택된 사진 없음</div>' +
              '</div>' +
            '</div>' +
            '<div style="display: flex; align-items: center; gap: 6px;">' +
              '<span class="target-badge" style="font-size: 8px; padding: 1px 4px; border-radius: 8px; background: var(--brand-primary); color: #fff; font-weight: 700; display: none;">TARGET</span>' +
              '<button type="button" class="slot-delete-btn" style="background: none; border: none; color: var(--status-danger); cursor: pointer; display: none; font-size: 12px; padding: 2px;"><i class="ph ph-trash"></i></button>' +
            '</div>' +
          '</div>' +
          '<div class="webcam-slot-card" data-slot="photo_left" style="display: flex; align-items: center; justify-content: space-between; border: 1px solid var(--border-strong); border-radius: var(--radius-md); padding: 6px 10px; cursor: pointer; transition: 0.2s; background: var(--bg-base);">' +
            '<div style="display: flex; align-items: center; gap: 8px; overflow: hidden; width: 80%;">' +
              '<div class="slot-thumbnail" style="width: 28px; height: 28px; border-radius: 4px; background: var(--bg-body); display: flex; align-items: center; justify-content: center; border: 1px solid var(--border-subtle); overflow: hidden; flex-shrink: 0;">' +
                '<i class="ph ph-camera" style="color: var(--text-tertiary); font-size: 14px;"></i>' +
              '</div>' +
              '<div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">' +
                '<div style="font-size: 11px; font-weight: 600; color: var(--text-primary);">좌측 사진</div>' +
                '<div class="slot-status" style="font-size: 9px; color: var(--text-tertiary);">선택된 사진 없음</div>' +
              '</div>' +
            '</div>' +
            '<div style="display: flex; align-items: center; gap: 6px;">' +
              '<span class="target-badge" style="font-size: 8px; padding: 1px 4px; border-radius: 8px; background: var(--brand-primary); color: #fff; font-weight: 700; display: none;">TARGET</span>' +
              '<button type="button" class="slot-delete-btn" style="background: none; border: none; color: var(--status-danger); cursor: pointer; display: none; font-size: 12px; padding: 2px;"><i class="ph ph-trash"></i></button>' +
            '</div>' +
          '</div>' +
          '<div class="webcam-slot-card" data-slot="photo_right" style="display: flex; align-items: center; justify-content: space-between; border: 1px solid var(--border-strong); border-radius: var(--radius-md); padding: 6px 10px; cursor: pointer; transition: 0.2s; background: var(--bg-base);">' +
            '<div style="display: flex; align-items: center; gap: 8px; overflow: hidden; width: 80%;">' +
              '<div class="slot-thumbnail" style="width: 28px; height: 28px; border-radius: 4px; background: var(--bg-body); display: flex; align-items: center; justify-content: center; border: 1px solid var(--border-subtle); overflow: hidden; flex-shrink: 0;">' +
                '<i class="ph ph-camera" style="color: var(--text-tertiary); font-size: 14px;"></i>' +
              '</div>' +
              '<div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">' +
                '<div style="font-size: 11px; font-weight: 600; color: var(--text-primary);">우측 사진</div>' +
                '<div class="slot-status" style="font-size: 9px; color: var(--text-tertiary);">선택된 사진 없음</div>' +
              '</div>' +
            '</div>' +
            '<div style="display: flex; align-items: center; gap: 6px;">' +
              '<span class="target-badge" style="font-size: 8px; padding: 1px 4px; border-radius: 8px; background: var(--brand-primary); color: #fff; font-weight: 700; display: none;">TARGET</span>' +
              '<button type="button" class="slot-delete-btn" style="background: none; border: none; color: var(--status-danger); cursor: pointer; display: none; font-size: 12px; padding: 2px;"><i class="ph ph-trash"></i></button>' +
            '</div>' +
          '</div>' +
        '</div>' +
      '</div>' +
      '<div id="inventory-initial-controls" style="margin-top: 12px; display:flex; justify-content:flex-end; gap:12px;">' +
        '<button type="button" id="inventory-upload-cancel-btn" class="btn-secondary" style="padding:0 20px; cursor:pointer;">취소</button>' +
        '<button type="button" id="inventory-upload-submit-btn" class="btn-primary" style="padding:0 24px; cursor:pointer;">AI 분석 실행</button>' +
      '</div>' +
      '<div id="inventory-analysis-loading" style="display:none; flex-direction:column; align-items:center; justify-content:center; padding:30px 0; gap:12px;">' +
        '<div style="width:40px; height:40px; border:4px solid rgba(124,58,237,0.2); border-top-color:#7c3aed; border-radius:50%; animation:spin 1s linear infinite"></div>' +
        '<div style="color:var(--text-primary); font-size:14px; font-weight:700;">Gemini AI가 분석하는 중...</div>' +
        '<div style="color:var(--text-secondary); font-size:12px; text-align:center; max-width:320px; line-height:1.4;">영수증 및 자재 정보를 추출하여 자동 매핑하고 있습니다. 잠시만 기다려주세요.</div>' +
      '</div>' +
      '<div id="inventory-analysis-result-container" style="display:none; flex-direction:column; gap:12px; margin-top:12px;">' +
        '<h3 style="font-size:14px; font-weight:700; color:var(--text-primary); margin:0; padding-top:12px; border-top:1px solid var(--border-subtle); display:flex; align-items:center; gap:6px;"><i class="ph ph-check-square" style="color:var(--status-success)"></i> AI 분석 결과 검증</h3>' +
        '<div style="font-size:11px; color:var(--text-secondary); background:rgba(124,58,237,0.06); border:1px solid rgba(124,58,237,0.15); border-radius:6px; padding:8px 10px; line-height:1.4;">AI가 추출한 정보입니다. 실제 영수증 내용과 대조 후 수정이 필요한 부분은 직접 변경하고 저장하세요.</div>' +
        '<form id="ai-inventory-save-form" style="display:flex; flex-direction:column; gap:12px;">' +
          '<input type="hidden" name="contract_path">' +
          '<input type="hidden" name="photo_front">' +
          '<input type="hidden" name="photo_rear">' +
          '<input type="hidden" name="photo_left">' +
          '<input type="hidden" name="photo_right">' +
          '<input type="hidden" name="details">' +
          '<div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">' +
            '<div>' +
              '<label>자재/장비 종류 (Category)</label>' +
              '<input type="text" name="equipment_type" required placeholder="예: Power Tool (전동공구)">' +
            '</div>' +
            '<div>' +
              '<label>자재/장비 모델명</label>' +
              '<input type="text" name="model" required>' +
            '</div>' +
          '</div>' +
          '<div style="display:grid; grid-template-columns:2fr 1fr; gap:10px;">' +
            '<div>' +
              '<label>구매처/브랜드 (Vendor)</label>' +
              '<input type="text" name="vendor">' +
            '</div>' +
            '<div>' +
              '<label>수량 (Qty)</label>' +
              '<input type="number" name="quantity" min="1" value="1">' +
            '</div>' +
          '</div>' +
          // 구분(구매/임대) + 취득 목적(어느 프로젝트/현장 쓰려고) — "왜 샀나" 기록.
          '<div style="display:grid; grid-template-columns:1fr 1.4fr 1fr; gap:10px;">' +
            '<div>' +
              '<label>구분 (구매/임대)</label>' +
              '<select name="acquisition_type"><option value="소유">구매 (보유)</option><option value="임대">임대 (렌탈)</option><option value="리스">리스</option></select>' +
            '</div>' +
            '<div>' +
              '<label>취득 목적 프로젝트</label>' +
              '<select name="project_id"><option value="">미지정</option></select>' +
            '</div>' +
            '<div>' +
              '<label>취득 목적 현장</label>' +
              '<select name="purchased_for_site_id"><option value="">미지정</option></select>' +
            '</div>' +
          '</div>' +
          '<div id="inventory-ai-extracted-summary" style="display:none; font-size:11px; color:var(--text-secondary); background:rgba(124,58,237,0.06); border:1px solid rgba(124,58,237,0.15); border-radius:6px; padding:8px 10px; line-height:1.6;"></div>' +
          '<div style="display:grid; grid-template-columns:repeat(4,1fr); gap:8px;">' +
            '<div style="grid-column:span 4;">' +
              '<label>구매 일자 (Purchase Date)</label>' +
              '<input type="date" name="rent_start">' +
            '</div>' +
          '</div>' +
          '<div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">' +
            '<div>' +
              '<label>취득 가치/단가 ($)</label>' +
              '<input type="number" name="daily_rate" min="0">' +
            '</div>' +
            '<div>' +
              '<label>배송비 ($)</label>' +
              '<input type="number" name="delivery_fee" min="0">' +
            '</div>' +
          '</div>' +
          '<div id="inventory-ai-uploaded-previews" style="display:grid; grid-template-columns:repeat(4, 1fr); gap:8px; margin-top:4px;"></div>' +
          '<div style="margin-top:8px; display:flex; justify-content:flex-end; gap:12px;">' +
            '<button type="button" id="inventory-save-cancel-btn" class="btn-secondary" style="padding:0 20px;">취소</button>' +
            '<button type="submit" class="btn-primary" style="background:var(--status-success) !important; padding:0 24px; border:none; cursor:pointer;">자산 등록 및 저장</button>' +
          '</div>' +
        '</form>' +
      '</div>' +
    '</div>';

  document.body.appendChild(modal);

  var inventoryFiles = {
    contract: null,
    photo_front: null,
    photo_rear: null,
    photo_left: null,
    photo_right: null
  };

  var currentActiveSlot = 'contract';
  var currentCameraMode = 'upload';
  var localVideoStream = null;
  var availableCameraDevices = [];

  var btnToggleUpload = modal.querySelector('#inventory-btn-toggle-upload');
  var btnToggleCamera = modal.querySelector('#inventory-btn-toggle-camera');
  var uploadArea = modal.querySelector('#inventory-upload-area');
  var cameraArea = modal.querySelector('#inventory-camera-area');
  var initialControls = modal.querySelector('#inventory-initial-controls');
  var loadingDiv = modal.querySelector('#inventory-analysis-loading');
  var resultDiv = modal.querySelector('#inventory-analysis-result-container');
  var saveForm = modal.querySelector('#ai-inventory-save-form');
  var deviceSelect = modal.querySelector('#inventory-camera-device-select');
  var deviceSelectContainer = modal.querySelector('#inventory-camera-select-container');

  // 취득 목적 드롭다운(프로젝트/현장) 채우기 — 등록 시 "어느 프로젝트/현장용"을 한 번에 지정.
  (async function populateInventoryPurposeOptions() {
    try {
      var projSel = saveForm.querySelector('[name="project_id"]');
      var siteSel = saveForm.querySelector('[name="purchased_for_site_id"]');
      var results = await Promise.allSettled([window.API.getProjectList(), window.API.getSiteList()]);
      var projects = results[0].status === 'fulfilled' ? (results[0].value || []) : [];
      var sites = results[1].status === 'fulfilled' ? (results[1].value || []) : [];
      if (projSel) {
        projects.forEach(function(p) {
          var o = document.createElement('option');
          o.value = p.id;
          o.textContent = (p.code ? p.code + ' · ' : '') + (p.name || '');
          projSel.appendChild(o);
        });
      }
      if (siteSel) {
        sites.forEach(function(s) {
          var o = document.createElement('option');
          o.value = s.id;
          o.textContent = (s.code || '') + (s.name ? ' (' + s.name + ')' : '');
          siteSel.appendChild(o);
        });
      }
    } catch (e) { console.error('취득 목적 옵션 로딩 실패', e); }
  })();

  function showUploadMode() {
    currentCameraMode = 'upload';
    btnToggleUpload.className = 'btn-primary';
    btnToggleCamera.className = 'btn-secondary';
    uploadArea.style.display = 'flex';
    cameraArea.style.display = 'none';
    stopCamera();
  }

  async function showCameraMode() {
    currentCameraMode = 'camera';
    btnToggleUpload.className = 'btn-secondary';
    btnToggleCamera.className = 'btn-primary';
    uploadArea.style.display = 'none';
    cameraArea.style.display = 'grid';
    await startCamera();
  }

  btnToggleUpload.onclick = showUploadMode;
  btnToggleCamera.onclick = showCameraMode;

  var cards = ['contract', 'photo_front', 'photo_rear', 'photo_left', 'photo_right'];
  cards.forEach(function(slot) {
    var card = modal.querySelector('#inventory-card-' + slot);
    if (card) {
      card.onclick = function(e) {
        if (e.target.closest('.trash-btn')) return;
        modal.querySelector('#inventory-file-' + slot).click();
      };
    }

    var fileInput = modal.querySelector('#inventory-file-' + slot);
    if (fileInput) {
      fileInput.onchange = function(e) {
        var file = e.target.files[0];
        if (file) {
          setFileSlot(slot, file);
        }
      };
    }
  });

  function setFileSlot(slot, file) {
    inventoryFiles[slot] = file;
    var url = URL.createObjectURL(file);

    var card = modal.querySelector('#inventory-card-' + slot);
    if (card) {
      card.dataset.hasFile = 'true';
      card.style.borderColor = 'var(--border-default)';
      var emptyState = card.querySelector('.empty-state');
      var previewState = card.querySelector('.preview-state');
      emptyState.style.display = 'none';
      previewState.style.display = 'block';

      if (slot === 'contract') {
        var isImg = file.type.startsWith('image/');
        var previewImg = previewState.querySelector('.preview-img');
        var iconWrapper = previewState.querySelector('.preview-icon-wrapper');
        if (isImg) {
          previewImg.src = url;
          previewImg.style.display = 'block';
          iconWrapper.style.display = 'none';
        } else {
          previewImg.style.display = 'none';
          iconWrapper.style.display = 'block';
        }
        previewState.querySelector('.file-name').innerText = file.name;
      } else {
        var img = previewState.querySelector('.preview-img');
        img.src = url;
      }
    }

    var slotRow = modal.querySelector('.webcam-slot-card[data-slot="' + slot + '"]');
    if (slotRow) {
      slotRow.querySelector('.slot-status').innerText = '완료';
      slotRow.querySelector('.slot-status').style.color = 'var(--status-success)';
      slotRow.querySelector('.slot-delete-btn').style.display = 'inline-block';
      
      var thumb = slotRow.querySelector('.slot-thumbnail');
      var isImg = file.type.startsWith('image/');
      if (isImg || slot !== 'contract') {
        thumb.innerHTML = '<img src="' + url + '" style="width:100%;height:100%;object-fit:cover;">';
      } else {
        thumb.innerHTML = '<i class="ph ph-file-pdf" style="color:var(--brand-primary); font-size:18px;"></i>';
      }
    }
  }

  function clearFileSlot(slot) {
    inventoryFiles[slot] = null;
    var fileInput = modal.querySelector('#inventory-file-' + slot);
    if (fileInput) fileInput.value = '';

    var card = modal.querySelector('#inventory-card-' + slot);
    if (card) {
      delete card.dataset.hasFile;
      card.style.borderColor = 'var(--border-strong)';
      var emptyState = card.querySelector('.empty-state');
      var previewState = card.querySelector('.preview-state');
      emptyState.style.display = 'flex';
      previewState.style.display = 'none';
    }

    var slotRow = modal.querySelector('.webcam-slot-card[data-slot="' + slot + '"]');
    if (slotRow) {
      var iconName = (slot === 'contract') ? 'ph-file-text' : 'ph-camera';
      slotRow.querySelector('.slot-thumbnail').innerHTML = '<i class="ph ' + iconName + '" style="color:var(--text-tertiary);"></i>';
      slotRow.querySelector('.slot-status').innerText = (slot === 'contract') ? '선택된 파일 없음' : '선택된 사진 없음';
      slotRow.querySelector('.slot-status').style.color = 'var(--text-tertiary)';
      slotRow.querySelector('.slot-delete-btn').style.display = 'none';
    }
  }

  cards.forEach(function(slot) {
    var card = modal.querySelector('#inventory-card-' + slot);
    if (card) {
      var trashBtn = card.querySelector('.trash-btn');
      if (trashBtn) {
        trashBtn.onclick = function(e) {
          e.stopPropagation();
          clearFileSlot(slot);
        };
      }
    }

    var slotRow = modal.querySelector('.webcam-slot-card[data-slot="' + slot + '"]');
    if (slotRow) {
      var delBtn = slotRow.querySelector('.slot-delete-btn');
      delBtn.onclick = function(e) {
        e.stopPropagation();
        clearFileSlot(slot);
      };
    }
  });

  var slotRows = modal.querySelectorAll('.webcam-slot-card');
  slotRows.forEach(function(row) {
    row.onclick = function() {
      var slot = row.dataset.slot;
      setActiveTargetSlot(slot);
    };
  });

  function setActiveTargetSlot(slot) {
    currentActiveSlot = slot;
    
    slotRows.forEach(function(row) {
      if (row.dataset.slot === slot) {
        row.classList.add('active-target');
        row.style.background = 'rgba(124, 58, 237, 0.1)';
        row.style.borderColor = 'var(--brand-primary)';
        row.querySelector('.target-badge').style.display = 'inline-block';
      } else {
        row.classList.remove('active-target');
        row.style.background = 'var(--bg-base)';
        row.style.borderColor = 'var(--border-strong)';
        row.querySelector('.target-badge').style.display = 'none';
      }
    });

    var labelMap = {
      contract: '구매 영수증 / 계약서',
      photo_front: '장비 전면 사진',
      photo_rear: '장비 후면 사진',
      photo_left: '장비 좌측 사진',
      photo_right: '장비 우측 사진'
    };
    modal.querySelector('#inventory-camera-overlay-label').innerText = '촬영 대상: ' + (labelMap[slot] || slot);
  }

  async function startCamera(preferredDeviceId) {
    stopCamera();
    var video = modal.querySelector('#inventory-video-stream');
    if (navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
      var constraints = {
        video: { facingMode: 'environment' }
      };
      if (preferredDeviceId) {
        constraints.video = { deviceId: { exact: preferredDeviceId } };
      }
      try {
        var stream = await navigator.mediaDevices.getUserMedia(constraints);
        localVideoStream = stream;
        video.srcObject = stream;
        
        if (availableCameraDevices.length === 0) {
          var devices = await navigator.mediaDevices.enumerateDevices();
          availableCameraDevices = devices.filter(function(d) { return d.kind === 'videoinput'; });
          if (availableCameraDevices.length > 1) {
            deviceSelectContainer.style.display = 'flex';
            deviceSelect.innerHTML = '';
            availableCameraDevices.forEach(function(d, idx) {
              var opt = document.createElement('option');
              opt.value = d.deviceId;
              opt.text = d.label || ('Camera ' + (idx + 1));
              if (preferredDeviceId && d.deviceId === preferredDeviceId) {
                opt.selected = true;
              }
              deviceSelect.appendChild(opt);
            });
            deviceSelect.onchange = function() {
              startCamera(deviceSelect.value);
            };
          }
        }
      } catch (err) {
        console.error('Camera stream error:', err);
        alert('카메라를 활성화할 수 없습니다: ' + err.message);
        showUploadMode();
      }
    } else {
      alert('이 브라우저에서는 카메라 스트리밍을 지원하지 않습니다. 파일 업로드 모드를 사용해 주세요.');
      showUploadMode();
    }
  }

  function stopCamera() {
    var video = modal.querySelector('#inventory-video-stream');
    if (video && video.srcObject) {
      var stream = video.srcObject;
      var tracks = stream.getTracks();
      tracks.forEach(function(track) { track.stop(); });
      video.srcObject = null;
    }
    localVideoStream = null;
  }

  modal.querySelector('#inventory-btn-capture').onclick = function() {
    var video = modal.querySelector('#inventory-video-stream');
    if (!video || !video.srcObject) return;

    var canvas = document.createElement('canvas');
    canvas.width = video.videoWidth || 640;
    canvas.height = video.videoHeight || 480;
    var ctx = canvas.getContext('2d');
    ctx.drawImage(video, 0, 0, canvas.width, canvas.height);

    var dataUrl = canvas.toDataURL('image/jpeg');
    var fileName = 'webcam_' + currentActiveSlot + '.jpg';
    var file = dataURLtoFile(dataUrl, fileName);

    setFileSlot(currentActiveSlot, file);

    var sequence = ['contract', 'photo_front', 'photo_rear', 'photo_left', 'photo_right'];
    var nextSlotIdx = sequence.indexOf(currentActiveSlot) + 1;
    
    var foundNext = false;
    for (var i = 0; i < sequence.length; i++) {
      var s = sequence[(nextSlotIdx + i) % sequence.length];
      if (!inventoryFiles[s]) {
        setActiveTargetSlot(s);
        foundNext = true;
        break;
      }
    }
    if (!foundNext) {
      showToast('모든 슬롯이 촬영되었습니다.');
    }
  };

  function dataURLtoFile(dataurl, filename) {
    var arr = dataurl.split(','),
        mime = arr[0].match(/:(.*?);/)[1],
        bstr = atob(arr[1]),
        n = bstr.length,
        u8arr = new Uint8Array(n);
    while (n--) {
      u8arr[n] = bstr.charCodeAt(n);
    }
    return new File([u8arr], filename, { type: mime });
  }

  function cleanUpAndClose() {
    stopCamera();
    modal.remove();
  }

  modal.querySelector('#inventory-modal-close-btn').onclick = cleanUpAndClose;
  modal.querySelector('#inventory-upload-cancel-btn').onclick = cleanUpAndClose;
  modal.querySelector('#inventory-save-cancel-btn').onclick = cleanUpAndClose;

  modal.querySelector('#inventory-upload-submit-btn').onclick = async function(e) {
    e.preventDefault();

    if (!inventoryFiles.contract) {
      alert('구매 영수증 / 계약서는 필수 등록 항목입니다.');
      return;
    }

    uploadArea.style.display = 'none';
    cameraArea.style.display = 'none';
    btnToggleUpload.parentElement.style.display = 'none';
    initialControls.style.display = 'none';
    loadingDiv.style.display = 'flex';
    stopCamera();

    var formData = new FormData();
    formData.append('contract', inventoryFiles.contract);
    if (inventoryFiles.photo_front) formData.append('photo_front', inventoryFiles.photo_front);
    if (inventoryFiles.photo_rear) formData.append('photo_rear', inventoryFiles.photo_rear);
    if (inventoryFiles.photo_left) formData.append('photo_left', inventoryFiles.photo_left);
    if (inventoryFiles.photo_right) formData.append('photo_right', inventoryFiles.photo_right);

    try {
      var tokenEl = document.querySelector('meta[name="csrf-token"]');
      var response = await fetch('/equipment-api/scan-inventory', {
        method: 'POST',
        headers: {
          'X-CSRF-TOKEN': tokenEl ? tokenEl.getAttribute('content') : ''
        },
        body: formData
      });

      if (!response.ok) {
        var errData = await response.json();
        throw new Error(errData.error || 'AI 분석 중 오류가 발생했습니다.');
      }

      var res = await response.json();
      loadingDiv.style.display = 'none';
      resultDiv.style.display = 'flex';

      var data = res.data || {};
      var files = res.files || {};

      saveForm.querySelector('[name="equipment_type"]').value = data.equipment_type || '';
      saveForm.querySelector('[name="model"]').value = data.model || '';
      saveForm.querySelector('[name="vendor"]').value = data.vendor || '';
      saveForm.querySelector('[name="quantity"]').value = data.quantity || 1;
      saveForm.querySelector('[name="rent_start"]').value = data.rent_start || '';
      saveForm.querySelector('[name="daily_rate"]').value = data.daily_rate || 0;
      saveForm.querySelector('[name="delivery_fee"]').value = data.delivery_fee || 0;
      saveForm.querySelector('[name="details"]').value = data.details ? JSON.stringify(data.details) : '';

      var d = data.details || {};
      var sumRows = [];
      if (data.rate_amount) sumRows.push('<b>총 가격/단가</b> $' + data.rate_amount);
      if (d.quote_no) sumRows.push('<b>영수증 번호</b> ' + d.quote_no);
      if (d.ship_to_address) sumRows.push('<b>주소</b> ' + d.ship_to_address);
      if (d.lessor && d.lessor.name) sumRows.push('<b>판매사(Lessor/Seller)</b> ' + d.lessor.name);
      if (d.pricing && d.pricing.total_with_tax) sumRows.push('<b>총 세금포함</b> $' + d.pricing.total_with_tax);
      if (d.terms && d.terms.payment_terms) sumRows.push('<b>지급 조건</b> ' + d.terms.payment_terms);
      if (d.specs) sumRows.push('<b>장비 스펙/시리얼</b> ' + d.specs);
      
      var sumDiv = saveForm.querySelector('#inventory-ai-extracted-summary');
      if (sumRows.length && sumDiv) {
        sumDiv.innerHTML = '<div style="font-weight:700;color:var(--text-primary);margin-bottom:4px">📋 AI 추출 추가 정보 (저장됨)</div>' + sumRows.join(' &nbsp;·&nbsp; ');
        sumDiv.style.display = 'block';
      }

      saveForm.querySelector('[name="contract_path"]').value = files.contract || '';
      saveForm.querySelector('[name="photo_front"]').value = files.photo_front || '';
      saveForm.querySelector('[name="photo_rear"]').value = files.photo_rear || '';
      saveForm.querySelector('[name="photo_left"]').value = files.photo_left || '';
      saveForm.querySelector('[name="photo_right"]').value = files.photo_right || '';

      var previewsDiv = saveForm.querySelector('#inventory-ai-uploaded-previews');
      previewsDiv.innerHTML = '';
      var directions = [
        { key: 'photo_front', label: '전면' },
        { key: 'photo_rear', label: '후면' },
        { key: 'photo_left', label: '좌측' },
        { key: 'photo_right', label: '우측' }
      ];
      directions.forEach(function(d) {
        var src = '';
        if (inventoryFiles[d.key]) {
          src = URL.createObjectURL(inventoryFiles[d.key]);
        } else if (files[d.key]) {
          src = files[d.key];
        }

        if (src) {
          var previewCard = document.createElement('div');
          previewCard.style.cssText = 'text-align:center;background:var(--bg-base);border:1px solid var(--border-default);border-radius:6px;padding:4px;';
          previewCard.innerHTML = 
            '<img src="' + src + '" style="width:100%;height:60px;object-fit:cover;border-radius:4px;margin-bottom:4px;">' +
            '<span style="font-size:10px;color:var(--text-secondary);">' + d.label + '</span>';
          previewsDiv.appendChild(previewCard);
        }
      });

    } catch (err) {
      loadingDiv.style.display = 'none';
      btnToggleUpload.parentElement.style.display = 'flex';
      initialControls.style.display = 'flex';
      if (currentCameraMode === 'camera') {
        cameraArea.style.display = 'grid';
        startCamera();
      } else {
        uploadArea.style.display = 'flex';
      }
      alert('오류: ' + err.message);
    }
  };

  saveForm.onsubmit = async function(e) {
    e.preventDefault();
    var detailsRaw = saveForm.querySelector('[name="details"]').value;
    var detailsObj = null;
    if (detailsRaw) { try { detailsObj = JSON.parse(detailsRaw); } catch (e) { detailsObj = null; } }

    var payload = {
      equipment_type: saveForm.querySelector('[name="equipment_type"]').value,
      model: saveForm.querySelector('[name="model"]').value,
      vendor: saveForm.querySelector('[name="vendor"]').value,
      quantity: parseInt(saveForm.querySelector('[name="quantity"]').value, 10) || 1,
      acquisition_type: saveForm.querySelector('[name="acquisition_type"]').value || '소유',
      project_id: parseInt(saveForm.querySelector('[name="project_id"]').value, 10) || null,
      purchased_for_site_id: parseInt(saveForm.querySelector('[name="purchased_for_site_id"]').value, 10) || null,
      rent_start: saveForm.querySelector('[name="rent_start"]').value || null,
      daily_rate: parseInt(saveForm.querySelector('[name="daily_rate"]').value, 10) || 0,
      delivery_fee: parseInt(saveForm.querySelector('[name="delivery_fee"]').value, 10) || 0,
      details: detailsObj,
      contract_path: saveForm.querySelector('[name="contract_path"]').value || null,
      photo_front: saveForm.querySelector('[name="photo_front"]').value || null,
      photo_rear: saveForm.querySelector('[name="photo_rear"]').value || null,
      photo_left: saveForm.querySelector('[name="photo_left"]').value || null,
      photo_right: saveForm.querySelector('[name="photo_right"]').value || null
    };

    try {
      var tokenEl = document.querySelector('meta[name="csrf-token"]');
      var response = await fetch('/equipment-api/save-inventory', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-CSRF-TOKEN': tokenEl ? tokenEl.getAttribute('content') : ''
        },
        body: JSON.stringify(payload)
      });

      if (!response.ok) {
        var errData = await response.json();
        throw new Error(errData.error || '자재 정보를 저장하는 중 오류가 발생했습니다.');
      }

      modal.remove();
      showToast('자재가 정상적으로 등록되었습니다.');
      window.refreshInventory();
    } catch(err) {
      alert('저장 실패: ' + err.message);
    }
  };
};


      // 자산 상세 모달
      window.openInventoryAssetModal = async function(assetId) {
        if (!window.currentRentals || window.currentRentals.length === 0) {
          try {
            window.currentRentals = await window.API.getRentalList() || [];
          } catch(e) {
            console.error(e);
          }
        }
        var r = (window.currentRentals || []).find(x => x.id === assetId);
        if (!r) {
          try {
            window.currentRentals = await window.API.getRentalList() || [];
            r = (window.currentRentals || []).find(x => x.id === assetId);
          } catch(e) {
            console.error(e);
          }
        }
        if (r) {
          window.openEquipmentDetailModal(r.realId);
        } else {
          alert('자산을 찾을 수 없습니다: ' + assetId);
        }
      };

      // 매트릭스 셀 클릭 -> 필터링 목록 표시
      window.filterInventory = async function(cat, site) {
        var modal = document.createElement('div');
        modal.id = 'inventory-filter-modal';
        modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.7);z-index:9999;display:flex;align-items:center;justify-content:center;padding:20px;';
        modal.innerHTML = '<div style="color:white"><i class="ph ph-spinner ph-spin" style="font-size:32px"></i></div>';
        document.body.appendChild(modal);
        modal.addEventListener('click', function(e) { if (e.target === modal) modal.remove(); });

        try {
          var items = await window.API.getRentalList() || [];
          window.currentRentals = items; // cache for detail modal lookup
          
          var filtered = items.filter(function(item) {
            var itemCat = item.equipType || '기타';
            var itemLoc = item.siteCode || '창고';
            return itemCat === cat && itemLoc === site;
          });

          var meta = window.getInvCatMeta(cat);
          
          var rowsHtml = filtered.map(function(item) {
            var operator = item.operator || '<span style="color:var(--text-tertiary)">미배정</span>';
            var valueText = item.dailyRate ? '$' + Number(item.dailyRate).toLocaleString() : '-';
            if (item.payload && item.payload.details && item.payload.details.pricing && item.payload.details.pricing.total) {
              valueText = '$' + Number(item.payload.details.pricing.total).toLocaleString();
            }
            return '<tr style="cursor:pointer;" onclick="window.openInventoryFromFilter(' + item.realId + ')">' +
              '<td class="cell-mono">' + (item.id || '') + '</td>' +
              '<td class="cell-primary">' + (item.model || '') + '</td>' +
              '<td>' + (item.vendor || '-') + '</td>' +
              '<td class="cell-mono">' + (item.startDate || '-') + '</td>' +
              '<td class="cell-mono">' + valueText + '</td>' +
              '<td>' + operator + '</td>' +
              '<td>' + statusPill(item.status) + '</td>' +
            '</tr>';
          }).join('');

          if (filtered.length === 0) {
            rowsHtml = '<tr><td colspan="7" style="text-align:center;color:var(--text-tertiary);padding:32px;">등록된 자산이 없습니다.</td></tr>';
          }

          modal.innerHTML =
            '<div style="background:var(--bg-panel);border:1px solid var(--border-default);border-radius:16px;padding:24px;width:800px;max-width:100%;max-height:90vh;overflow-y:auto;box-shadow:0 10px 25px rgba(0,0,0,0.5);">' +
              '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;border-bottom:1px solid var(--border-subtle);padding-bottom:12px;">' +
                '<h2 style="font-size:16px;font-weight:700;color:var(--text-primary);display:flex;align-items:center;gap:8px;margin:0;">' +
                  '<i class="ph ' + meta.icon + '" style="color:' + meta.color + ';font-size:22px;"></i> ' + cat + ' &middot; ' + site + ' 자산 목록' +
                '</h2>' +
                '<button onclick="this.closest(\'#inventory-filter-modal\').remove()" style="background:none;border:none;color:var(--text-secondary);font-size:20px;cursor:pointer;padding:0;"><i class="ph ph-x"></i></button>' +
              '</div>' +
              '<div style="overflow-x:auto;">' +
                '<table class="data-table" style="width:100%;">' +
                  '<thead>' +
                    '<tr>' +
                      '<th>자산ID</th>' +
                      '<th>모델명</th>' +
                      '<th>제조사/브랜드</th>' +
                      '<th>구매/대여일</th>' +
                      '<th>취득가치/단가</th>' +
                      '<th>운영/담당자</th>' +
                      '<th>상태</th>' +
                    '</tr>' +
                  '</thead>' +
                  '<tbody>' + rowsHtml + '</tbody>' +
                '</table>' +
              '</div>' +
              '<div style="margin-top:16px;display:flex;justify-content:flex-end;">' +
                '<button onclick="this.closest(\'#inventory-filter-modal\').remove()" class="btn-secondary" style="padding:8px 16px;">닫기</button>' +
              '</div>' +
            '</div>';

          window.openInventoryFromFilter = function(realId) {
            modal.remove();
            window.openEquipmentDetailModal(realId);
          };
        } catch (err) {
          modal.innerHTML = '<div style="background:var(--bg-panel);padding:24px;border-radius:12px;color:var(--status-danger)">로딩 실패: ' + err.message + '<br><br><button onclick="document.getElementById(\'inventory-filter-modal\').remove()" class="btn-secondary">닫기</button></div>';
        }
      };

      // ── PROJECT ──────────────────────────────────────────
      async function renderVehicle() {
        pageContainer.innerHTML = skeleton();
        try {
          const [stats, vehicles] = await Promise.all([
            window.API.getVehicleStats(),
            window.API.getVehicleList()
          ]);
          var vehiclesListHtml = vehicles.map(function (v) {
            var rentClass = v.rentEnd < '2026-05-30' ? ' text-warning' : '';
            var insClass = v.insuranceExp < '2026-06-30' ? ' text-warning' : '';
            var oilClass = (v.nextOil - v.mileage) < 1000 ? ' text-warning' : '';
            var assignee = v.assignee || '<span style="color:var(--text-tertiary)">미배정</span>';
            var aiTag = '';
            
            // Render table row
            return '<tr style="cursor:pointer" onclick=\'openVehicleDetailModal(' + JSON.stringify(v).replace(/'/g, "&#39;").replace(/"/g, "&quot;") + ')\'>' +
              '<td class="cell-mono">' + v.id + aiTag + '</td>' +
              '<td class="cell-primary cell-mono">' + v.plate + '</td>' +
              '<td>' + v.type + ' ' + v.model + '</td>' +
              '<td>' + assignee + '</td>' +
              '<td class="cell-mono' + rentClass + '">' + v.rentEnd + '</td>' +
              '<td class="cell-mono' + insClass + '">' + v.insuranceExp + '</td>' +
              '<td class="cell-mono">' + (v.mileage||0).toLocaleString() + '</td>' +
              '<td class="cell-mono' + oilClass + '">' + (v.nextOil||0).toLocaleString() + '</td>' +
              '<td>' + statusPill(v.status) + '</td>' +
              '</tr>';
          }).join('');

          pageContainer.innerHTML =
            '<div class="header-section"><div><h1 class="page-title">차량 관리</h1><p class="page-subtitle">렌트 차량 현황 · 보험/등록 만료 추적 · AI 계약서 자동 등록</p></div>' +
            '<div class="action-row">' +
            '<button class="btn-secondary" onclick="window.print()"><i class="ph ph-file-csv"></i> 목록 출력</button>' +
            '<button class="btn-primary" style="background:linear-gradient(135deg,#7c3aed,#2563eb);border:none;" onclick="openAiVehicleRegModal()">' +
            '<i class="ph ph-robot"></i> 🤖 AI 렌트카 등록</button>' +
            '<button class="btn-primary" style="background:var(--status-warning);color:#000;" onclick="openNfcAssignModal(\'VEHICLE\')"><i class="ph ph-identification-card"></i> NFC 배정</button>' +
            '</div></div>' +
            '<div class="kpi-row" style="grid-template-columns:repeat(4,1fr)">' +
            '<div class="kpi-card"><div class="kpi-label">전체 차량</div><div class="kpi-value">' + stats.total + '</div><div class="kpi-meta"><span style="color:var(--text-secondary)">등록 차량</span></div></div>' +
            '<div class="kpi-card"><div class="kpi-label">운행중</div><div class="kpi-value" style="color:var(--status-success)">' + stats.active + '</div><div class="kpi-meta"><span style="color:var(--text-secondary)">정상 배정</span></div></div>' +
            '<div class="kpi-card"><div class="kpi-label">정비중</div><div class="kpi-value" style="color:var(--status-warning)">' + stats.maintenance + '</div><div class="kpi-meta"><span style="color:var(--text-secondary)">서비스 센터</span></div></div>' +
            '<div class="kpi-card"><div class="kpi-label">렌트만료임박</div><div class="kpi-value" style="color:var(--status-danger)">' + (stats.rentExpiringSoon||0) + '</div><div class="kpi-meta"><span style="color:var(--text-secondary)">60일 이내</span></div></div>' +
            '</div>' +
            '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-car"></i> 차량 목록</div></div>' +
            '<div class="panel-body"><table class="data-table"><thead><tr><th>차량ID</th><th>번호판</th><th>모델</th><th>배정자</th><th>렌트만료</th><th>보험만료</th><th>현재마일</th><th>다음오일</th><th>상태</th></tr></thead><tbody>' + (vehiclesListHtml || '<tr><td colspan="9" style="text-align:center;color:var(--text-tertiary);padding:32px">등록된 차량 없음</td></tr>') + '</tbody></table></div></div>';

        } catch (err) { renderError('차량 데이터 로딩 실패'); console.error(err); }
      }

      // AI Rent Car Auto Registration Modal
      window.openAiVehicleRegModal = function() {
        var modal = document.createElement('div');
        modal.id = 'ai-vehicle-reg-modal';
        modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.7);z-index:9999;display:flex;align-items:center;justify-content:center;padding:20px;';
        
        modal.innerHTML =
          '<style>' +
            '#ai-vehicle-reg-modal * { box-sizing: border-box; }' +
            '#ai-vehicle-reg-modal .webcam-slot-card { transition: all 0.2s; }' +
            '#ai-vehicle-reg-modal .webcam-slot-card:hover { background: rgba(124, 58, 237, 0.05) !important; border-color: var(--brand-primary) !important; }' +
            '#ai-vehicle-reg-modal .active-target { box-shadow: 0 0 8px rgba(124, 58, 237, 0.4); animation: target-pulse 2s infinite ease-in-out; }' +
            '#ai-vehicle-reg-modal input[type="text"],' +
            '#ai-vehicle-reg-modal input[type="number"],' +
            '#ai-vehicle-reg-modal input[type="date"] {' +
            '  width: 100%;' +
            '  background: var(--bg-base);' +
            '  border: 1px solid var(--border-strong);' +
            '  border-radius: 8px;' +
            '  padding: 10px 12px;' +
            '  color: var(--text-primary);' +
            '  font-size: 13px;' +
            '  outline: none;' +
            '  transition: border-color 0.2s, box-shadow 0.2s;' +
            '}' +
            '#ai-vehicle-reg-modal input[type="text"]:focus,' +
            '#ai-vehicle-reg-modal input[type="number"]:focus,' +
            '#ai-vehicle-reg-modal input[type="date"]:focus {' +
            '  border-color: #7c3aed;' +
            '  box-shadow: 0 0 0 3px rgba(124, 58, 237, 0.15);' +
            '}' +
            '#ai-vehicle-reg-modal label {' +
            '  display: block;' +
            '  font-size: 12px;' +
            '  font-weight: 600;' +
            '  color: var(--text-secondary);' +
            '  margin-bottom: 6px;' +
            '}' +
            '#ai-vehicle-reg-modal .btn-primary {' +
            '  background: linear-gradient(135deg, #7c3aed, #2563eb);' +
            '  border: none;' +
            '  color: #fff;' +
            '  font-weight: 600;' +
            '  border-radius: 8px;' +
            '  height: 38px;' +
            '  transition: opacity 0.2s, transform 0.1s;' +
            '}' +
            '#ai-vehicle-reg-modal .btn-primary:hover {' +
            '  opacity: 0.9;' +
            '}' +
            '#ai-vehicle-reg-modal .btn-primary:active {' +
            '  transform: scale(0.98);' +
            '}' +
            '#ai-vehicle-reg-modal .btn-secondary {' +
            '  background: var(--bg-base);' +
            '  border: 1px solid var(--border-strong);' +
            '  color: var(--text-primary);' +
            '  font-weight: 600;' +
            '  border-radius: 8px;' +
            '  height: 38px;' +
            '  transition: background 0.2s, transform 0.1s;' +
            '}' +
            '#ai-vehicle-reg-modal .btn-secondary:hover {' +
            '  background: var(--bg-body);' +
            '}' +
            '#ai-vehicle-reg-modal .btn-secondary:active {' +
            '  transform: scale(0.98);' +
            '}' +
            '#vehicle-modal-close-btn {' +
            '  transition: color 0.2s, transform 0.2s;' +
            '}' +
            '#vehicle-modal-close-btn:hover {' +
            '  color: var(--text-primary);' +
            '  transform: rotate(90deg);' +
            '}' +
            '@keyframes target-pulse { 0%, 100% { border-color: var(--brand-primary); } 50% { border-color: var(--border-strong); } }' +
            '@media (max-width: 640px) { #vehicle-camera-area { grid-template-columns: 1fr !important; } }' +
          '</style>' +
          '<div style="background:var(--bg-panel);border:1px solid var(--border-default);border-radius:16px;padding:20px;width:520px;max-width:100%;max-height:90vh;overflow-y:auto;box-shadow:0 10px 25px rgba(0,0,0,0.5);position:relative;box-sizing:border-box;">' +
            // Header
            '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;border-bottom:1px solid var(--border-subtle);padding-bottom:12px;">' +
              '<h2 style="font-size:16px;font-weight:700;color:var(--text-primary);display:flex;align-items:center;gap:8px;margin:0;"><i class="ph ph-robot" style="color:#7c3aed;font-size:22px;"></i> AI 렌트카 자동 등록</h2>' +
              '<button type="button" id="vehicle-modal-close-btn" style="background:none;border:none;color:var(--text-secondary);font-size:20px;cursor:pointer;padding:0;"><i class="ph ph-x"></i></button>' +
            '</div>' +
            
            // Description
            '<div style="font-size: 12px; color: var(--text-secondary); margin-bottom: 16px; line-height:1.5;">' +
              '렌트 계약서와 차량 사진들을 업로드하거나 실시간 카메라로 촬영하세요.<br>Gemini AI 엔진이 사진을 자동으로 판독하여 장부에 즉시 등록합니다.' +
            '</div>' +

            // Hidden file inputs
            '<input type="file" id="vehicle-file-contract" style="display:none" accept="application/pdf,image/*">' +
            '<input type="file" id="vehicle-file-photo_front" style="display:none" accept="image/*">' +
            '<input type="file" id="vehicle-file-photo_rear" style="display:none" accept="image/*">' +
            '<input type="file" id="vehicle-file-photo_left" style="display:none" accept="image/*">' +
            '<input type="file" id="vehicle-file-photo_right" style="display:none" accept="image/*">' +

            // Upload / Camera Toggle
            '<div style="display: flex; gap: 8px; margin-bottom: 16px;">' +
              '<button type="button" id="vehicle-btn-toggle-upload" class="btn-primary" style="flex: 1; justify-content: center; height: 38px; border-radius: 8px; cursor:pointer;">' +
                '<i class="ph ph-upload-simple"></i> 파일 업로드' +
              '</button>' +
              '<button type="button" id="vehicle-btn-toggle-camera" class="btn-secondary" style="flex: 1; justify-content: center; height: 38px; border-radius: 8px; cursor:pointer;">' +
                '<i class="ph ph-camera"></i> 실시간 카메라' +
              '</button>' +
            '</div>' +

            // Upload Mode Area (Grid of Cards)
            '<div id="vehicle-upload-area" style="display:flex; flex-direction:column; gap:12px; margin-bottom: 16px;">' +
              // Contract (Full width card)
              '<div id="vehicle-card-contract" style="border: 2px dashed var(--border-strong); border-radius: var(--radius-md); padding: 16px; text-align: center; cursor: pointer; transition: 0.2s; position: relative; background: var(--bg-body); min-height: 75px; display: flex; align-items: center; justify-content: center; flex-direction: column;" onmouseover="this.style.borderColor=\'var(--brand-primary)\'" onmouseout="if(!this.dataset.hasFile) this.style.borderColor=\'var(--border-strong)\'">' +
                '<div class="empty-state" style="display:flex; flex-direction:column; align-items:center; gap:6px;">' +
                  '<i class="ph ph-file-text" style="font-size: 24px; color: var(--text-tertiary);"></i>' +
                  '<div style="font-weight: 600; font-size:13px; color:var(--text-primary);">렌트 계약서 파일 (PDF/이미지) <span style="color:var(--status-danger)">*</span></div>' +
                  '<div style="font-size: 11px; color: var(--text-tertiary);">클릭하여 파일 업로드</div>' +
                '</div>' +
                '<div class="preview-state" style="display: none; width:100%; text-align:center; position:relative;">' +
                  '<div class="preview-icon-wrapper" style="font-size: 24px; color: var(--brand-primary); margin-bottom: 4px;"><i class="ph ph-file-pdf"></i></div>' +
                  '<img class="preview-img" style="max-height: 50px; max-width: 100%; object-fit: contain; border-radius: 4px; display: none; margin: 0 auto 4px;">' +
                  '<div class="file-name" style="font-size: 12px; color: var(--text-primary); font-weight: 600; word-break: break-all; padding: 0 32px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;"></div>' +
                  '<button type="button" class="trash-btn" style="position: absolute; top: -8px; right: -8px; background: rgba(0,0,0,0.6); color: #fff; width:24px; height:24px; border-radius:50%; border:none; cursor:pointer; display:flex; align-items:center; justify-content:center; font-size:12px;"><i class="ph ph-trash"></i></button>' +
                '</div>' +
              '</div>' +
              
              // Directional photos (2x2 grid)
              '<div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">' +
                // Front
                '<div id="vehicle-card-photo_front" style="border: 2px dashed var(--border-strong); border-radius: var(--radius-md); text-align: center; cursor: pointer; transition: 0.2s; position: relative; background: var(--bg-body); height: 80px; display: flex; align-items: center; justify-content: center; flex-direction: column;" onmouseover="this.style.borderColor=\'var(--brand-primary)\'" onmouseout="if(!this.dataset.hasFile) this.style.borderColor=\'var(--border-strong)\'">' +
                  '<div class="empty-state" style="display:flex; flex-direction:column; align-items:center; gap:4px;">' +
                    '<i class="ph ph-camera" style="font-size: 20px; color: var(--text-tertiary);"></i>' +
                    '<div style="font-weight: 600; font-size:12px; color:var(--text-primary);">전면 사진</div>' +
                  '</div>' +
                  '<div class="preview-state" style="display: none; width: 100%; height: 100%;">' +
                    '<img class="preview-img" style="width: 100%; height: 100%; object-fit: cover; border-radius: 6px;">' +
                    '<button type="button" class="trash-btn" style="position: absolute; top: 4px; right: 4px; background: rgba(0,0,0,0.6); color: #fff; width:20px; height:20px; border-radius:50%; border:none; cursor:pointer; display:flex; align-items:center; justify-content:center; font-size: 11px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +
                // Rear
                '<div id="vehicle-card-photo_rear" style="border: 2px dashed var(--border-strong); border-radius: var(--radius-md); text-align: center; cursor: pointer; transition: 0.2s; position: relative; background: var(--bg-body); height: 80px; display: flex; align-items: center; justify-content: center; flex-direction: column;" onmouseover="this.style.borderColor=\'var(--brand-primary)\'" onmouseout="if(!this.dataset.hasFile) this.style.borderColor=\'var(--border-strong)\'">' +
                  '<div class="empty-state" style="display:flex; flex-direction:column; align-items:center; gap:4px;">' +
                    '<i class="ph ph-camera" style="font-size: 20px; color: var(--text-tertiary);"></i>' +
                    '<div style="font-weight: 600; font-size:12px; color:var(--text-primary);">후면 사진</div>' +
                  '</div>' +
                  '<div class="preview-state" style="display: none; width: 100%; height: 100%;">' +
                    '<img class="preview-img" style="width: 100%; height: 100%; object-fit: cover; border-radius: 6px;">' +
                    '<button type="button" class="trash-btn" style="position: absolute; top: 4px; right: 4px; background: rgba(0,0,0,0.6); color: #fff; width:20px; height:20px; border-radius:50%; border:none; cursor:pointer; display:flex; align-items:center; justify-content:center; font-size: 11px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +
                // Left
                '<div id="vehicle-card-photo_left" style="border: 2px dashed var(--border-strong); border-radius: var(--radius-md); text-align: center; cursor: pointer; transition: 0.2s; position: relative; background: var(--bg-body); height: 80px; display: flex; align-items: center; justify-content: center; flex-direction: column;" onmouseover="this.style.borderColor=\'var(--brand-primary)\'" onmouseout="if(!this.dataset.hasFile) this.style.borderColor=\'var(--border-strong)\'">' +
                  '<div class="empty-state" style="display:flex; flex-direction:column; align-items:center; gap:4px;">' +
                    '<i class="ph ph-camera" style="font-size: 20px; color: var(--text-tertiary);"></i>' +
                    '<div style="font-weight: 600; font-size:12px; color:var(--text-primary);">좌측 사진</div>' +
                  '</div>' +
                  '<div class="preview-state" style="display: none; width: 100%; height: 100%;">' +
                    '<img class="preview-img" style="width: 100%; height: 100%; object-fit: cover; border-radius: 6px;">' +
                    '<button type="button" class="trash-btn" style="position: absolute; top: 4px; right: 4px; background: rgba(0,0,0,0.6); color: #fff; width:20px; height:20px; border-radius:50%; border:none; cursor:pointer; display:flex; align-items:center; justify-content:center; font-size: 11px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +
                // Right
                '<div id="vehicle-card-photo_right" style="border: 2px dashed var(--border-strong); border-radius: var(--radius-md); text-align: center; cursor: pointer; transition: 0.2s; position: relative; background: var(--bg-body); height: 80px; display: flex; align-items: center; justify-content: center; flex-direction: column;" onmouseover="this.style.borderColor=\'var(--brand-primary)\'" onmouseout="if(!this.dataset.hasFile) this.style.borderColor=\'var(--border-strong)\'">' +
                  '<div class="empty-state" style="display:flex; flex-direction:column; align-items:center; gap:4px;">' +
                    '<i class="ph ph-camera" style="font-size: 20px; color: var(--text-tertiary);"></i>' +
                    '<div style="font-weight: 600; font-size:12px; color:var(--text-primary);">우측 사진</div>' +
                  '</div>' +
                  '<div class="preview-state" style="display: none; width: 100%; height: 100%;">' +
                    '<img class="preview-img" style="width: 100%; height: 100%; object-fit: cover; border-radius: 6px;">' +
                    '<button type="button" class="trash-btn" style="position: absolute; top: 4px; right: 4px; background: rgba(0,0,0,0.6); color: #fff; width:20px; height:20px; border-radius:50%; border:none; cursor:pointer; display:flex; align-items:center; justify-content:center; font-size: 11px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +
              '</div>' +
            '</div>' +

            // Camera Mode Area (Side-by-side)
            '<div id="vehicle-camera-area" style="display: none; grid-template-columns: 1.2fr 1fr; gap: 12px; align-items: start; margin-bottom: 16px;">' +
              // Left: Video feed
              '<div style="background: var(--bg-body); border-radius: var(--radius-md); padding: 8px; border: 1px solid var(--border-strong);">' +
                '<div style="position: relative; border-radius: var(--radius-sm); overflow: hidden; background: #000; aspect-ratio: 4/3; display: flex; align-items: center; justify-content: center;">' +
                  '<video id="vehicle-video-stream" autoplay playsinline style="width: 100%; height: 100%; object-fit: cover;"></video>' +
                  '<div id="vehicle-camera-overlay-label" style="position: absolute; bottom: 8px; left: 8px; right: 8px; background: rgba(0,0,0,0.6); color: var(--text-primary); font-size: 11px; padding: 4px 6px; border-radius: 4px; text-align: center; font-weight: 600; border: 1px solid rgba(255,255,255,0.1);">' +
                    '촬영 대상: 계약서' +
                  '</div>' +
                '</div>' +
                '<div style="display: flex; gap: 8px; margin-top: 8px;">' +
                  '<button type="button" id="vehicle-btn-capture" class="btn-primary" style="flex: 1; justify-content: center; height: 34px; font-size: 12px; font-weight: 600; cursor:pointer;">' +
                    '<i class="ph ph-camera"></i> 사진 촬영' +
                  '</button>' +
                '</div>' +
                '<div id="vehicle-camera-select-container" style="margin-top: 8px; display: none; align-items:center; gap:6px;">' +
                  '<span style="font-size:10px; color:var(--text-secondary); font-weight:600; white-space:nowrap;">카메라:</span>' +
                  '<select id="vehicle-camera-device-select" style="flex:1; padding: 4px; background: var(--bg-base); border: 1px solid var(--border-strong); border-radius: 4px; color: var(--text-primary); font-size: 10px; outline: none;"></select>' +
                '</div>' +
              '</div>' +
              
              // Right: Slots selector
              '<div style="display: flex; flex-direction: column; gap: 8px; background: var(--bg-body); border-radius: var(--radius-md); padding: 8px; border: 1px solid var(--border-strong);">' +
                '<div style="font-size:11px; font-weight:700; color:var(--text-secondary); margin-bottom:2px; padding-bottom:4px; border-bottom:1px solid var(--border-subtle)">촬영 슬롯 선택</div>' +
                
                // Contract slot
                '<div class="webcam-slot-card active-target" data-slot="contract" style="display: flex; align-items: center; justify-content: space-between; border: 1px solid var(--border-strong); border-radius: var(--radius-md); padding: 6px 10px; cursor: pointer; transition: 0.2s; background: var(--bg-base);">' +
                  '<div style="display: flex; align-items: center; gap: 8px; overflow: hidden; width: 80%;">' +
                    '<div class="slot-thumbnail" style="width: 28px; height: 28px; border-radius: 4px; background: var(--bg-body); display: flex; align-items: center; justify-content: center; border: 1px solid var(--border-subtle); overflow: hidden; flex-shrink: 0;">' +
                      '<i class="ph ph-file-text" style="color: var(--text-tertiary); font-size: 14px;"></i>' +
                    '</div>' +
                    '<div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">' +
                      '<div style="font-size: 11px; font-weight: 600; color: var(--text-primary);">계약서 <span style="color:var(--status-danger)">*</span></div>' +
                      '<div class="slot-status" style="font-size: 9px; color: var(--text-tertiary);">선택된 파일 없음</div>' +
                    '</div>' +
                  '</div>' +
                  '<div style="display: flex; align-items: center; gap: 6px;">' +
                    '<span class="target-badge" style="font-size: 8px; padding: 1px 4px; border-radius: 8px; background: var(--brand-primary); color: #fff; font-weight: 700; display: inline-block;">TARGET</span>' +
                    '<button type="button" class="slot-delete-btn" style="background: none; border: none; color: var(--status-danger); cursor: pointer; display: none; font-size: 12px; padding: 2px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +

                // Front slot
                '<div class="webcam-slot-card" data-slot="photo_front" style="display: flex; align-items: center; justify-content: space-between; border: 1px solid var(--border-strong); border-radius: var(--radius-md); padding: 6px 10px; cursor: pointer; transition: 0.2s; background: var(--bg-base);">' +
                  '<div style="display: flex; align-items: center; gap: 8px; overflow: hidden; width: 80%;">' +
                    '<div class="slot-thumbnail" style="width: 28px; height: 28px; border-radius: 4px; background: var(--bg-body); display: flex; align-items: center; justify-content: center; border: 1px solid var(--border-subtle); overflow: hidden; flex-shrink: 0;">' +
                      '<i class="ph ph-camera" style="color: var(--text-tertiary); font-size: 14px;"></i>' +
                    '</div>' +
                    '<div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">' +
                      '<div style="font-size: 11px; font-weight: 600; color: var(--text-primary);">전면 사진</div>' +
                      '<div class="slot-status" style="font-size: 9px; color: var(--text-tertiary);">선택된 사진 없음</div>' +
                    '</div>' +
                  '</div>' +
                  '<div style="display: flex; align-items: center; gap: 6px;">' +
                    '<span class="target-badge" style="font-size: 8px; padding: 1px 4px; border-radius: 8px; background: var(--brand-primary); color: #fff; font-weight: 700; display: none;">TARGET</span>' +
                    '<button type="button" class="slot-delete-btn" style="background: none; border: none; color: var(--status-danger); cursor: pointer; display: none; font-size: 12px; padding: 2px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +

                // Rear slot
                '<div class="webcam-slot-card" data-slot="photo_rear" style="display: flex; align-items: center; justify-content: space-between; border: 1px solid var(--border-strong); border-radius: var(--radius-md); padding: 6px 10px; cursor: pointer; transition: 0.2s; background: var(--bg-base);">' +
                  '<div style="display: flex; align-items: center; gap: 8px; overflow: hidden; width: 80%;">' +
                    '<div class="slot-thumbnail" style="width: 28px; height: 28px; border-radius: 4px; background: var(--bg-body); display: flex; align-items: center; justify-content: center; border: 1px solid var(--border-subtle); overflow: hidden; flex-shrink: 0;">' +
                      '<i class="ph ph-camera" style="color: var(--text-tertiary); font-size: 14px;"></i>' +
                    '</div>' +
                    '<div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">' +
                      '<div style="font-size: 11px; font-weight: 600; color: var(--text-primary);">후면 사진</div>' +
                      '<div class="slot-status" style="font-size: 9px; color: var(--text-tertiary);">선택된 사진 없음</div>' +
                    '</div>' +
                  '</div>' +
                  '<div style="display: flex; align-items: center; gap: 6px;">' +
                    '<span class="target-badge" style="font-size: 8px; padding: 1px 4px; border-radius: 8px; background: var(--brand-primary); color: #fff; font-weight: 700; display: none;">TARGET</span>' +
                    '<button type="button" class="slot-delete-btn" style="background: none; border: none; color: var(--status-danger); cursor: pointer; display: none; font-size: 12px; padding: 2px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +

                // Left slot
                '<div class="webcam-slot-card" data-slot="photo_left" style="display: flex; align-items: center; justify-content: space-between; border: 1px solid var(--border-strong); border-radius: var(--radius-md); padding: 6px 10px; cursor: pointer; transition: 0.2s; background: var(--bg-base);">' +
                  '<div style="display: flex; align-items: center; gap: 8px; overflow: hidden; width: 80%;">' +
                    '<div class="slot-thumbnail" style="width: 28px; height: 28px; border-radius: 4px; background: var(--bg-body); display: flex; align-items: center; justify-content: center; border: 1px solid var(--border-subtle); overflow: hidden; flex-shrink: 0;">' +
                      '<i class="ph ph-camera" style="color: var(--text-tertiary); font-size: 14px;"></i>' +
                    '</div>' +
                    '<div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">' +
                      '<div style="font-size: 11px; font-weight: 600; color: var(--text-primary);">좌측 사진</div>' +
                      '<div class="slot-status" style="font-size: 9px; color: var(--text-tertiary);">선택된 사진 없음</div>' +
                    '</div>' +
                  '</div>' +
                  '<div style="display: flex; align-items: center; gap: 6px;">' +
                    '<span class="target-badge" style="font-size: 8px; padding: 1px 4px; border-radius: 8px; background: var(--brand-primary); color: #fff; font-weight: 700; display: none;">TARGET</span>' +
                    '<button type="button" class="slot-delete-btn" style="background: none; border: none; color: var(--status-danger); cursor: pointer; display: none; font-size: 12px; padding: 2px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +

                // Right slot
                '<div class="webcam-slot-card" data-slot="photo_right" style="display: flex; align-items: center; justify-content: space-between; border: 1px solid var(--border-strong); border-radius: var(--radius-md); padding: 6px 10px; cursor: pointer; transition: 0.2s; background: var(--bg-base);">' +
                  '<div style="display: flex; align-items: center; gap: 8px; overflow: hidden; width: 80%;">' +
                    '<div class="slot-thumbnail" style="width: 28px; height: 28px; border-radius: 4px; background: var(--bg-body); display: flex; align-items: center; justify-content: center; border: 1px solid var(--border-subtle); overflow: hidden; flex-shrink: 0;">' +
                      '<i class="ph ph-camera" style="color: var(--text-tertiary); font-size: 14px;"></i>' +
                    '</div>' +
                    '<div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">' +
                      '<div style="font-size: 11px; font-weight: 600; color: var(--text-primary);">우측 사진</div>' +
                      '<div class="slot-status" style="font-size: 9px; color: var(--text-tertiary);">선택된 사진 없음</div>' +
                    '</div>' +
                  '</div>' +
                  '<div style="display: flex; align-items: center; gap: 6px;">' +
                    '<span class="target-badge" style="font-size: 8px; padding: 1px 4px; border-radius: 8px; background: var(--brand-primary); color: #fff; font-weight: 700; display: none;">TARGET</span>' +
                    '<button type="button" class="slot-delete-btn" style="background: none; border: none; color: var(--status-danger); cursor: pointer; display: none; font-size: 12px; padding: 2px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +
              '</div>' +
            '</div>' +

            // Submit Buttons / Controls for Initial Upload Mode
            '<div id="vehicle-initial-controls" style="margin-top: 12px; display:flex; justify-content:flex-end; gap:12px;">' +
              '<button type="button" id="vehicle-upload-cancel-btn" class="btn-secondary" style="padding:0 20px; cursor:pointer;">취소</button>' +
              '<button type="button" id="vehicle-upload-submit-btn" class="btn-primary" style="padding:0 24px; cursor:pointer;">AI 분석 실행</button>' +
            '</div>' +

            // Loading / Analysis Spinner
            '<div id="ai-analysis-loading" style="display:none; flex-direction:column; align-items:center; justify-content:center; padding:30px 0; gap:12px;">' +
              '<div style="width:40px; height:40px; border:4px solid rgba(124,58,237,0.2); border-top-color:#7c3aed; border-radius:50%; animation:spin 1s linear infinite"></div>' +
              '<div style="color:var(--text-primary); font-size:14px; font-weight:700;">Gemini AI가 분석하는 중...</div>' +
              '<div style="color:var(--text-secondary); font-size:12px; text-align:center; max-width:320px; line-height:1.4;">계약서 및 차량 사진 정보를 추출하여 자동 매핑하고 있습니다. 잠시만 기다려주세요.</div>' +
            '</div>' +

            // Verification and save form
            '<div id="ai-analysis-result-container" style="display:none; flex-direction:column; gap:12px; margin-top:12px;">' +
              '<h3 style="font-size:14px; font-weight:700; color:var(--text-primary); margin:0; padding-top:12px; border-top:1px solid var(--border-subtle); display:flex; align-items:center; gap:6px;"><i class="ph ph-check-square" style="color:var(--status-success)"></i> AI 분석 결과 검증</h3>' +
              '<div style="font-size:11px; color:var(--text-secondary); background:rgba(124,58,237,0.06); border:1px solid rgba(124,58,237,0.15); border-radius:6px; padding:8px 10px; line-height:1.4;">AI가 추출한 정보입니다. 실제 계약서 내용과 대조 후 수정이 필요한 부분은 직접 변경하고 저장하세요.</div>' +
              '<form id="ai-vehicle-save-form" style="display:flex; flex-direction:column; gap:12px;">' +
                '<input type="hidden" name="contract_path">' +
                '<input type="hidden" name="photo_front">' +
                '<input type="hidden" name="photo_rear">' +
                '<input type="hidden" name="photo_left">' +
                '<input type="hidden" name="photo_right">' +
                '<div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">' +
                  '<div>' +
                    '<label>차량 번호판</label>' +
                    '<input type="text" name="plate_number" required>' +
                  '</div>' +
                  '<div>' +
                    '<label>차량 모델명</label>' +
                    '<input type="text" name="model" required>' +
                  '</div>' +
                '</div>' +
                '<div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">' +
                  '<div>' +
                    '<label>렌트사 (Vendor)</label>' +
                    '<input type="text" name="vendor">' +
                  '</div>' +
                  '<div>' +
                    '<label>현재 마일리지 (Odometer)</label>' +
                    '<input type="number" name="current_mileage" min="0">' +
                  '</div>' +
                '</div>' +
                '<div style="display:grid; grid-template-columns:repeat(3,1fr); gap:8px;">' +
                  '<div>' +
                    '<label>렌트 시작일</label>' +
                    '<input type="date" name="rent_start">' +
                  '</div>' +
                  '<div>' +
                    '<label>렌트 종료일</label>' +
                    '<input type="date" name="rent_end">' +
                  '</div>' +
                  '<div>' +
                    '<label>보험 만료일</label>' +
                    '<input type="date" name="insurance_expiry">' +
                  '</div>' +
                '</div>' +
                '<div id="ai-uploaded-previews" style="display:grid; grid-template-columns:repeat(4, 1fr); gap:8px; margin-top:4px;"></div>' +
                '<div style="margin-top:8px; display:flex; justify-content:flex-end; gap:12px;">' +
                  '<button type="button" id="vehicle-save-cancel-btn" class="btn-secondary" style="padding:0 20px;">취소</button>' +
                  '<button type="submit" class="btn-primary" style="background:var(--status-success) !important; padding:0 24px; border:none;">차량 등록 및 저장</button>' +
                '</div>' +
              '</form>' +
            '</div>' +
          '</div>';

        document.body.appendChild(modal);

        var vehicleFiles = {
          contract: null,
          photo_front: null,
          photo_rear: null,
          photo_left: null,
          photo_right: null
        };

        var currentActiveSlot = 'contract';
        var currentCameraMode = 'upload';
        var localVideoStream = null;
        var availableCameraDevices = [];

        // Elements
        var btnToggleUpload = modal.querySelector('#vehicle-btn-toggle-upload');
        var btnToggleCamera = modal.querySelector('#vehicle-btn-toggle-camera');
        var uploadArea = modal.querySelector('#vehicle-upload-area');
        var cameraArea = modal.querySelector('#vehicle-camera-area');
        var initialControls = modal.querySelector('#vehicle-initial-controls');
        var loadingDiv = modal.querySelector('#ai-analysis-loading');
        var resultDiv = modal.querySelector('#ai-analysis-result-container');
        var saveForm = modal.querySelector('#ai-vehicle-save-form');
        var deviceSelect = modal.querySelector('#vehicle-camera-device-select');
        var deviceSelectContainer = modal.querySelector('#vehicle-camera-select-container');

        // Helpers
        function showUploadMode() {
          currentCameraMode = 'upload';
          btnToggleUpload.className = 'btn-primary';
          btnToggleCamera.className = 'btn-secondary';
          uploadArea.style.display = 'flex';
          cameraArea.style.display = 'none';
          stopCamera();
        }

        async function showCameraMode() {
          currentCameraMode = 'camera';
          btnToggleUpload.className = 'btn-secondary';
          btnToggleCamera.className = 'btn-primary';
          uploadArea.style.display = 'none';
          cameraArea.style.display = 'grid';
          await startCamera();
        }

        btnToggleUpload.onclick = showUploadMode;
        btnToggleCamera.onclick = showCameraMode;

        var cards = ['contract', 'photo_front', 'photo_rear', 'photo_left', 'photo_right'];
        cards.forEach(function(slot) {
          var card = modal.querySelector('#vehicle-card-' + slot);
          if (card) {
            card.onclick = function(e) {
              if (e.target.closest('.trash-btn')) return;
              modal.querySelector('#vehicle-file-' + slot).click();
            };
          }

          var fileInput = modal.querySelector('#vehicle-file-' + slot);
          if (fileInput) {
            fileInput.onchange = function(e) {
              var file = e.target.files[0];
              if (file) {
                setFileSlot(slot, file);
              }
            };
          }
        });

        // Set file into slot and update UI
        function setFileSlot(slot, file) {
          vehicleFiles[slot] = file;
          var url = URL.createObjectURL(file);

          // Update upload cards
          var card = modal.querySelector('#vehicle-card-' + slot);
          if (card) {
            card.dataset.hasFile = 'true';
            card.style.borderColor = 'var(--border-default)';
            var emptyState = card.querySelector('.empty-state');
            var previewState = card.querySelector('.preview-state');
            emptyState.style.display = 'none';
            previewState.style.display = 'block';

            if (slot === 'contract') {
              var isImg = file.type.startsWith('image/');
              var previewImg = previewState.querySelector('.preview-img');
              var iconWrapper = previewState.querySelector('.preview-icon-wrapper');
              if (isImg) {
                previewImg.src = url;
                previewImg.style.display = 'block';
                iconWrapper.style.display = 'none';
              } else {
                previewImg.style.display = 'none';
                iconWrapper.style.display = 'block';
              }
              previewState.querySelector('.file-name').innerText = file.name;
            } else {
              var img = previewState.querySelector('.preview-img');
              img.src = url;
            }
          }

          // Update webcam list rows
          var slotRow = modal.querySelector('.webcam-slot-card[data-slot="' + slot + '"]');
          if (slotRow) {
            slotRow.querySelector('.slot-status').innerText = '완료';
            slotRow.querySelector('.slot-status').style.color = 'var(--status-success)';
            slotRow.querySelector('.slot-delete-btn').style.display = 'inline-block';
            
            var thumb = slotRow.querySelector('.slot-thumbnail');
            var isImg = file.type.startsWith('image/');
            if (isImg || slot !== 'contract') {
              thumb.innerHTML = '<img src="' + url + '" style="width:100%;height:100%;object-fit:cover;">';
            } else {
              thumb.innerHTML = '<i class="ph ph-file-pdf" style="color:var(--brand-primary); font-size:18px;"></i>';
            }
          }
        }

        // Remove file from slot and update UI
        function clearFileSlot(slot) {
          vehicleFiles[slot] = null;
          var fileInput = modal.querySelector('#vehicle-file-' + slot);
          if (fileInput) fileInput.value = '';

          // Update upload cards
          var card = modal.querySelector('#vehicle-card-' + slot);
          if (card) {
            delete card.dataset.hasFile;
            card.style.borderColor = 'var(--border-strong)';
            var emptyState = card.querySelector('.empty-state');
            var previewState = card.querySelector('.preview-state');
            emptyState.style.display = 'flex';
            previewState.style.display = 'none';
          }

          // Update webcam list rows
          var slotRow = modal.querySelector('.webcam-slot-card[data-slot="' + slot + '"]');
          if (slotRow) {
            var iconName = (slot === 'contract') ? 'ph-file-text' : 'ph-camera';
            slotRow.querySelector('.slot-thumbnail').innerHTML = '<i class="ph ' + iconName + '" style="color:var(--text-tertiary);"></i>';
            slotRow.querySelector('.slot-status').innerText = (slot === 'contract') ? '선택된 파일 없음' : '선택된 사진 없음';
            slotRow.querySelector('.slot-status').style.color = 'var(--text-tertiary)';
            slotRow.querySelector('.slot-delete-btn').style.display = 'none';
          }
        }

        // Trash button click listeners
        cards.forEach(function(slot) {
          var card = modal.querySelector('#vehicle-card-' + slot);
          if (card) {
            var trashBtn = card.querySelector('.trash-btn');
            if (trashBtn) {
              trashBtn.onclick = function(e) {
                e.stopPropagation();
                clearFileSlot(slot);
              };
            }
          }

          var slotRow = modal.querySelector('.webcam-slot-card[data-slot="' + slot + '"]');
          if (slotRow) {
            var delBtn = slotRow.querySelector('.slot-delete-btn');
            delBtn.onclick = function(e) {
              e.stopPropagation();
              clearFileSlot(slot);
            };
          }
        });

        // Webcam slot row clicks (setting active target)
        var slotRows = modal.querySelectorAll('.webcam-slot-card');
        slotRows.forEach(function(row) {
          row.onclick = function() {
            var slot = row.dataset.slot;
            setActiveTargetSlot(slot);
          };
        });

        function setActiveTargetSlot(slot) {
          currentActiveSlot = slot;
          
          slotRows.forEach(function(row) {
            if (row.dataset.slot === slot) {
              row.classList.add('active-target');
              row.style.background = 'rgba(124,58,237,0.1)';
              row.style.borderColor = 'var(--brand-primary)';
              row.querySelector('.target-badge').style.display = 'inline-block';
            } else {
              row.classList.remove('active-target');
              row.style.background = 'var(--bg-base)';
              row.style.borderColor = 'var(--border-strong)';
              row.querySelector('.target-badge').style.display = 'none';
            }
          });

          var labelMap = {
            contract: '렌트 계약서',
            photo_front: '차량 전면 사진',
            photo_rear: '차량 후면 사진',
            photo_left: '차량 좌측 사진',
            photo_right: '차량 우측 사진'
          };
          modal.querySelector('#vehicle-camera-overlay-label').innerText = '촬영 대상: ' + (labelMap[slot] || slot);
        }

        // Camera functions
        async function startCamera(preferredDeviceId) {
          stopCamera();
          var video = modal.querySelector('#vehicle-video-stream');
          if (navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
            var constraints = {
              video: { facingMode: 'environment' }
            };
            if (preferredDeviceId) {
              constraints.video = { deviceId: { exact: preferredDeviceId } };
            }
            try {
              var stream = await navigator.mediaDevices.getUserMedia(constraints);
              localVideoStream = stream;
              video.srcObject = stream;
              
              if (availableCameraDevices.length === 0) {
                var devices = await navigator.mediaDevices.enumerateDevices();
                availableCameraDevices = devices.filter(function(d) { return d.kind === 'videoinput'; });
                if (availableCameraDevices.length > 1) {
                  deviceSelectContainer.style.display = 'flex';
                  deviceSelect.innerHTML = '';
                  availableCameraDevices.forEach(function(d, idx) {
                    var opt = document.createElement('option');
                    opt.value = d.deviceId;
                    opt.text = d.label || ('Camera ' + (idx + 1));
                    if (preferredDeviceId && d.deviceId === preferredDeviceId) {
                      opt.selected = true;
                    }
                    deviceSelect.appendChild(opt);
                  });
                  deviceSelect.onchange = function() {
                    startCamera(deviceSelect.value);
                  };
                }
              }
            } catch (err) {
              console.error('Camera stream error:', err);
              alert('카메라를 활성화할 수 없습니다: ' + err.message);
              showUploadMode();
            }
          } else {
            alert('이 브라우저에서는 카메라 스트리밍을 지원하지 않습니다. 파일 업로드 모드를 사용해 주세요.');
            showUploadMode();
          }
        }

        function stopCamera() {
          var video = modal.querySelector('#vehicle-video-stream');
          if (video && video.srcObject) {
            var stream = video.srcObject;
            var tracks = stream.getTracks();
            tracks.forEach(function(track) { track.stop(); });
            video.srcObject = null;
          }
          localVideoStream = null;
        }

        // Snap and capture
        modal.querySelector('#vehicle-btn-capture').onclick = function() {
          var video = modal.querySelector('#vehicle-video-stream');
          if (!video || !video.srcObject) return;

          var canvas = document.createElement('canvas');
          canvas.width = video.videoWidth || 640;
          canvas.height = video.videoHeight || 480;
          var ctx = canvas.getContext('2d');
          ctx.drawImage(video, 0, 0, canvas.width, canvas.height);

          var dataUrl = canvas.toDataURL('image/jpeg');
          var fileName = 'webcam_' + currentActiveSlot + '.jpg';
          var file = dataURLtoFile(dataUrl, fileName);

          setFileSlot(currentActiveSlot, file);

          var sequence = ['contract', 'photo_front', 'photo_rear', 'photo_left', 'photo_right'];
          var nextSlotIdx = sequence.indexOf(currentActiveSlot) + 1;
          
          var foundNext = false;
          for (var i = 0; i < sequence.length; i++) {
            var s = sequence[(nextSlotIdx + i) % sequence.length];
            if (!vehicleFiles[s]) {
              setActiveTargetSlot(s);
              foundNext = true;
              break;
            }
          }
          if (!foundNext) {
            showToast('모든 슬롯이 촬영되었습니다.');
          }
        };

        function dataURLtoFile(dataurl, filename) {
          var arr = dataurl.split(','),
              mime = arr[0].match(/:(.*?);/)[1],
              bstr = atob(arr[1]),
              n = bstr.length,
              u8arr = new Uint8Array(n);
          while (n--) {
            u8arr[n] = bstr.charCodeAt(n);
          }
          return new File([u8arr], filename, { type: mime });
        }

        function cleanUpAndClose() {
          stopCamera();
          modal.remove();
        }

        modal.querySelector('#vehicle-modal-close-btn').onclick = cleanUpAndClose;
        modal.querySelector('#vehicle-upload-cancel-btn').onclick = cleanUpAndClose;
        modal.querySelector('#vehicle-save-cancel-btn').onclick = cleanUpAndClose;

        // Submit form (Trigger AI Analysis)
        modal.querySelector('#vehicle-upload-submit-btn').onclick = async function(e) {
          e.preventDefault();

          if (!vehicleFiles.contract) {
            alert('렌트 계약서는 필수 등록 항목입니다.');
            return;
          }

          uploadArea.style.display = 'none';
          cameraArea.style.display = 'none';
          btnToggleUpload.parentElement.style.display = 'none';
          initialControls.style.display = 'none';
          loadingDiv.style.display = 'flex';
          stopCamera();

          var formData = new FormData();
          formData.append('contract', vehicleFiles.contract);
          if (vehicleFiles.photo_front) formData.append('photo_front', vehicleFiles.photo_front);
          if (vehicleFiles.photo_rear) formData.append('photo_rear', vehicleFiles.photo_rear);
          if (vehicleFiles.photo_left) formData.append('photo_left', vehicleFiles.photo_left);
          if (vehicleFiles.photo_right) formData.append('photo_right', vehicleFiles.photo_right);

          try {
            var tokenEl = document.querySelector('meta[name="csrf-token"]');
            var response = await fetch('/vehicle-api/scan-rental', {
              method: 'POST',
              headers: {
                'X-CSRF-TOKEN': tokenEl ? tokenEl.getAttribute('content') : ''
              },
              body: formData
            });

            if (!response.ok) {
              var errData = await response.json();
              throw new Error(errData.error || 'AI 분석 중 오류가 발생했습니다.');
            }

            var res = await response.json();
            loadingDiv.style.display = 'none';
            resultDiv.style.display = 'flex';

            var data = res.data || {};
            var files = res.files || {};

            saveForm.querySelector('[name="plate_number"]').value = data.plate_number || '';
            saveForm.querySelector('[name="model"]').value = data.model || '';
            saveForm.querySelector('[name="vendor"]').value = data.vendor || '';
            saveForm.querySelector('[name="current_mileage"]').value = data.current_mileage || 0;
            saveForm.querySelector('[name="rent_start"]').value = data.rent_start || '';
            saveForm.querySelector('[name="rent_end"]').value = data.rent_end || '';
            saveForm.querySelector('[name="insurance_expiry"]').value = data.insurance_expiry || '';

            saveForm.querySelector('[name="contract_path"]').value = files.contract || '';
            saveForm.querySelector('[name="photo_front"]').value = files.photo_front || '';
            saveForm.querySelector('[name="photo_rear"]').value = files.photo_rear || '';
            saveForm.querySelector('[name="photo_left"]').value = files.photo_left || '';
            saveForm.querySelector('[name="photo_right"]').value = files.photo_right || '';

            var previewsDiv = saveForm.querySelector('#ai-uploaded-previews');
            previewsDiv.innerHTML = '';
            var directions = [
              { key: 'photo_front', label: '전면' },
              { key: 'photo_rear', label: '후면' },
              { key: 'photo_left', label: '좌측' },
              { key: 'photo_right', label: '우측' }
            ];
            directions.forEach(function(d) {
              var src = '';
              if (vehicleFiles[d.key]) {
                src = URL.createObjectURL(vehicleFiles[d.key]);
              } else if (files[d.key]) {
                src = files[d.key];
              }

              if (src) {
                var previewCard = document.createElement('div');
                previewCard.style.cssText = 'text-align:center;background:var(--bg-base);border:1px solid var(--border-default);border-radius:6px;padding:4px;';
                previewCard.innerHTML = 
                  '<img src="' + src + '" style="width:100%;height:60px;object-fit:cover;border-radius:4px;margin-bottom:4px;">' +
                  '<span style="font-size:10px;color:var(--text-secondary);">' + d.label + '</span>';
                previewsDiv.appendChild(previewCard);
              }
            });

          } catch (err) {
            loadingDiv.style.display = 'none';
            btnToggleUpload.parentElement.style.display = 'flex';
            initialControls.style.display = 'flex';
            if (currentCameraMode === 'camera') {
              cameraArea.style.display = 'grid';
              startCamera();
            } else {
              uploadArea.style.display = 'flex';
            }
            alert('오류: ' + err.message);
          }
        };

        saveForm.onsubmit = async function(e) {
          e.preventDefault();
          var payload = {
            plate_number: saveForm.querySelector('[name="plate_number"]').value,
            model: saveForm.querySelector('[name="model"]').value,
            vendor: saveForm.querySelector('[name="vendor"]').value,
            current_mileage: parseInt(saveForm.querySelector('[name="current_mileage"]').value, 10) || 0,
            rent_start: saveForm.querySelector('[name="rent_start"]').value || null,
            rent_end: saveForm.querySelector('[name="rent_end"]').value || null,
            insurance_expiry: saveForm.querySelector('[name="insurance_expiry"]').value || null,
            contract_path: saveForm.querySelector('[name="contract_path"]').value || null,
            photo_front: saveForm.querySelector('[name="photo_front"]').value || null,
            photo_rear: saveForm.querySelector('[name="photo_rear"]').value || null,
            photo_left: saveForm.querySelector('[name="photo_left"]').value || null,
            photo_right: saveForm.querySelector('[name="photo_right"]').value || null
          };

          try {
            var tokenEl = document.querySelector('meta[name="csrf-token"]');
            var response = await fetch('/vehicle-api/save', {
              method: 'POST',
              headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': tokenEl ? tokenEl.getAttribute('content') : ''
              },
              body: JSON.stringify(payload)
            });

            if (!response.ok) {
              var errData = await response.json();
              throw new Error(errData.error || '차량 정보를 저장하는 중 오류가 발생했습니다.');
            }

            modal.remove();
            showToast('차량이 성공적으로 등록되었습니다.');
            window.renderVehicle();
          } catch (err) {
            alert('오류: ' + err.message);
          }
        };
      };

      // Detailed Vehicle Info & Chronological Rental History modal
      window.openVehicleDetailModal = async function(v) {
        function getSecureFileUrl(path) {
          if (!path) return '';
          if (path.indexOf('/storage/') === 0) {
            return '/vehicle-api/file?path=' + encodeURIComponent(path.replace('/storage/', ''));
          }
          return path;
        }

        var modal = document.createElement('div');
        modal.id = 'vehicle-detail-modal';
        modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.7);z-index:9999;display:flex;align-items:center;justify-content:center;padding:20px;';
        
        var photosHtml = '';
        var directions = [
          { path: v.photo_front, label: '전면 사진' },
          { path: v.photo_rear, label: '후면 사진' },
          { path: v.photo_left, label: '좌측 사진' },
          { path: v.photo_right, label: '우측 사진' }
        ];
        directions.forEach(function(d) {
          if (d.path) {
            var secureUrl = getSecureFileUrl(d.path);
            photosHtml += '<div style="background:var(--bg-base);border:1px solid var(--border-default);border-radius:8px;padding:6px;text-align:center;">' +
              '<a href="' + secureUrl + '" target="_blank">' +
                '<img src="' + secureUrl + '" style="width:100%;height:100px;object-fit:cover;border-radius:6px;margin-bottom:6px;border:1px solid var(--border-subtle);">' +
              '</a>' +
              '<span style="font-size:11px;font-weight:600;color:var(--text-secondary);">' + d.label + '</span>' +
            '</div>';
          }
        });

        if (photosHtml) {
          photosHtml = '<div style="margin-top:16px;">' +
            '<h4 style="font-size:13px;font-weight:700;color:var(--text-primary);margin-bottom:8px;">차량 사진 (4방향)</h4>' +
            '<div style="display:grid;grid-template-columns:repeat(4,1fr);gap:12px;">' + photosHtml + '</div>' +
          '</div>';
        }

        var contractHtml = v.contract_path 
          ? '<div style="margin-top:12px;"><a href="' + getSecureFileUrl(v.contract_path) + '" target="_blank" class="btn-secondary" style="display:inline-flex;align-items:center;gap:6px;padding:8px 14px;font-size:12px;"><i class="ph ph-file-pdf"></i> 렌트 계약서 파일 보기</a></div>'
          : '';

        var actionButton = '';
        if (v.status === '운행중') {
          actionButton = '<button onclick="openReturnVehicleModal(' + v.realId + ', \'' + v.model + '\', ' + v.mileage + ')" class="btn-primary" style="background:var(--status-danger);border:none;padding:10px 20px;font-weight:700;">차량 반납 처리</button>';
        } else {
          actionButton = '<button onclick="openAssignVehicleModal(' + v.realId + ', \'' + v.model + '\')" class="btn-primary" style="background:var(--status-success);border:none;padding:10px 20px;font-weight:700;">차량 운전자 배정</button>';
        }

        modal.innerHTML =
          '<div style="background:var(--bg-panel);border:1px solid var(--border-default);border-radius:16px;padding:28px;width:700px;max-width:100%;max-height:90vh;overflow-y:auto;box-shadow:0 10px 25px rgba(0,0,0,0.5);">' +
            '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;border-bottom:1px solid var(--border-subtle);padding-bottom:12px;">' +
              '<h2 style="font-size:20px;font-weight:700;color:var(--text-primary);display:flex;align-items:center;gap:8px;margin:0;"><i class="ph ph-car" style="color:var(--brand-primary);"></i> 차량 상세 정보</h2>' +
              '<button onclick="this.closest(\'#vehicle-detail-modal\').remove()" style="background:none;border:none;color:var(--text-secondary);font-size:20px;cursor:pointer;padding:0;"><i class="ph ph-x"></i></button>' +
            '</div>' +
            '<div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;background:var(--bg-base);border-radius:10px;padding:16px;border:1px solid var(--border-subtle);">' +
              '<div>' +
                '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">차량 ID / 모델</span><strong style="font-size:15px;color:var(--text-primary);">' + v.id + ' / ' + v.model + '</strong></div>' +
                '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">번호판 / 제조사 (Vendor)</span><strong style="font-size:15px;color:var(--text-primary);">' + v.plate + ' / ' + v.company + '</strong></div>' +
                '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">현재 마일리지 / 다음 오일 교환</span><strong style="font-size:15px;color:var(--text-primary);">' + v.mileage.toLocaleString() + ' mi / ' + v.nextOil.toLocaleString() + ' mi</strong></div>' +
              '</div>' +
              '<div>' +
                '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">현재 배정자</span><strong style="font-size:15px;color:var(--text-primary);">' + (v.assignee || '미배정') + '</strong></div>' +
                '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">렌트 만료일 / 보험 만료일</span><strong style="font-size:15px;color:var(--text-primary);">' + v.rentEnd + ' / ' + v.insuranceExp + '</strong></div>' +
                '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">차량 상태</span><div>' + statusPill(v.status) + '</div></div>' +
              '</div>' +
            '</div>' +
            photosHtml +
            contractHtml +
            '<div style="margin-top:20px;display:flex;justify-content:space-between;align-items:center;padding-top:16px;border-top:1px solid var(--border-subtle);">' +
              '<div>' + actionButton + '</div>' +
              '<button type="button" onclick="this.closest(\'#vehicle-detail-modal\').remove()" class="btn-secondary" style="padding:10px 20px;">닫기</button>' +
            '</div>' +
            '<div style="margin-top:28px;">' +
              '<h3 style="font-size:16px;font-weight:700;color:var(--text-primary);margin-bottom:12px;display:flex;align-items:center;gap:6px;"><i class="ph ph-clock-counter-clockwise"></i> 대여 및 배정 이력 (Rental History)</h3>' +
              '<div id="vehicle-history-timeline" style="max-height:220px;overflow-y:auto;border:1px solid var(--border-subtle);border-radius:8px;background:var(--bg-base);padding:14px;">' +
                '<div style="color:var(--text-tertiary);text-align:center;padding:12px;">이력을 불러오는 중...</div>' +
              '</div>' +
            '</div>' +
          '</div>';

        document.body.appendChild(modal);

        try {
          var response = await fetch('/vehicle-api/' + v.realId + '/history');
          if (!response.ok) throw new Error('이력 로딩 실패');
          var res = await response.json();
          var history = res.history || [];
          var timelineHtml = '';

          if (history.length === 0) {
            timelineHtml = '<div style="color:var(--text-tertiary);text-align:center;padding:12px;">배정 이력이 없습니다.</div>';
          } else {
            timelineHtml = history.map(function(h) {
              var period = h.returned_at ? h.rented_at + ' ~ ' + h.returned_at : h.rented_at + ' ~ <span style="color:var(--status-success);font-weight:700;">사용 중</span>';
              var mileageInfo = h.end_mileage ? h.start_mileage.toLocaleString() + ' mi → ' + h.end_mileage.toLocaleString() + ' mi' : h.start_mileage.toLocaleString() + ' mi ~';
              var notesText = h.notes ? '<div style="font-size:11px;color:var(--text-tertiary);margin-top:4px;background:rgba(255,255,255,0.05);padding:4px 8px;border-radius:4px;">' + h.notes.replace(/\n/g, '<br>') + '</div>' : '';
              return '<div style="padding:10px 0;border-bottom:1px solid var(--border-subtle);font-size:13px;display:flex;flex-direction:column;gap:4px;">' +
                '<div style="display:flex;justify-content:space-between;align-items:center;">' +
                  '<span style="font-weight:700;color:var(--text-primary);">' + h.driver + '</span>' +
                  '<span style="font-size:11px;color:var(--text-secondary);">' + period + '</span>' +
                '</div>' +
                '<div style="display:flex;justify-content:space-between;font-size:12px;color:var(--text-secondary);">' +
                  '<span>마일리지: ' + mileageInfo + '</span>' +
                  '<span style="font-weight:600;color:' + (h.status === '대여중' ? 'var(--status-success)' : 'var(--text-tertiary)') + ';">' + h.status + '</span>' +
                '</div>' +
                notesText +
              '</div>';
            }).join('');
          }
          modal.querySelector('#vehicle-history-timeline').innerHTML = timelineHtml;
        } catch (err) {
          modal.querySelector('#vehicle-history-timeline').innerHTML = '<div style="color:var(--status-danger);text-align:center;padding:12px;">이력을 불러오지 못했습니다.</div>';
        }
      };

      // Manual Assignment Modal
      window.openAssignVehicleModal = async function(vehicleId, modelName) {
        var modal = document.createElement('div');
        modal.id = 'vehicle-assign-modal';
        modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.8);z-index:10000;display:flex;align-items:center;justify-content:center;padding:20px;';
        
        modal.innerHTML =
          '<div style="background:var(--bg-panel);border:1px solid var(--border-default);border-radius:16px;padding:24px;width:450px;max-width:100%;box-shadow:0 10px 25px rgba(0,0,0,0.5);">' +
            '<h3 style="font-size:18px;font-weight:700;color:var(--text-primary);margin-bottom:16px;">운전자 배정: ' + modelName + '</h3>' +
            '<form id="vehicle-assign-form" style="display:flex;flex-direction:column;gap:16px;">' +
              '<div>' +
                '<label style="display:block;font-size:13px;font-weight:600;color:var(--text-secondary);margin-bottom:6px;">운전자 선택 <span style="color:var(--status-danger)">*</span></label>' +
                '<select name="employee_id" required style="width:100%;background:var(--bg-base);border:1px solid var(--border-default);border-radius:8px;padding:10px;color:var(--text-primary);">' +
                  '<option value="">불러오는 중...</option>' +
                '</select>' +
              '</div>' +
              '<div>' +
                '<label style="display:block;font-size:13px;font-weight:600;color:var(--text-secondary);margin-bottom:6px;">메모</label>' +
                '<textarea name="notes" placeholder="배정 사유 또는 메모를 입력하세요" style="width:100%;height:80px;background:var(--bg-base);border:1px solid var(--border-default);border-radius:8px;padding:10px;color:var(--text-primary);resize:none;"></textarea>' +
              '</div>' +
              '<div style="display:flex;justify-content:flex-end;gap:12px;margin-top:8px;">' +
                '<button type="button" onclick="document.getElementById(\'vehicle-assign-modal\').remove()" class="btn-secondary" style="padding:8px 16px;">취소</button>' +
                '<button type="submit" class="btn-primary" style="background:var(--status-success);border:none;padding:8px 20px;font-weight:700;">배정 완료</button>' +
              '</div>' +
            '</form>' +
          '</div>';

        document.body.appendChild(modal);

        var selectEl = modal.querySelector('[name="employee_id"]');

        try {
          var employees = await window.API.getPersonnelList();
          var activeEmp = employees.filter(function(e) { return e.workerStatus === 'active'; });
          if (activeEmp.length === 0) {
            selectEl.innerHTML = '<option value="">선택 가능한 활성 직원이 없습니다.</option>';
          } else {
            selectEl.innerHTML = '<option value="">-- 운전자 선택 --</option>' + activeEmp.map(function(e) {
              var name = e.nameKr ? e.nameKr + ' (' + e.nameEn + ')' : e.nameEn;
              var comp = e.company ? ' [' + e.company + ']' : '';
              return '<option value="' + e.employeeDbId + '">' + name + comp + '</option>';
            }).join('');
          }
        } catch (err) {
          selectEl.innerHTML = '<option value="">직원 목록을 불러오지 못했습니다.</option>';
        }

        modal.querySelector('#vehicle-assign-form').onsubmit = async function(e) {
          e.preventDefault();
          var payload = {
            vehicle_id: vehicleId,
            employee_id: selectEl.value,
            notes: modal.querySelector('[name="notes"]').value
          };

          try {
            var tokenEl = document.querySelector('meta[name="csrf-token"]');
            var response = await fetch('/vehicle-api/assign', {
              method: 'POST',
              headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': tokenEl ? tokenEl.getAttribute('content') : ''
              },
              body: JSON.stringify(payload)
            });

            if (!response.ok) {
              var errData = await response.json();
              throw new Error(errData.error || '배정 처리 중 오류가 발생했습니다.');
            }

            modal.remove();
            var detailModal = document.getElementById('vehicle-detail-modal');
            if (detailModal) detailModal.remove();
            
            showToast('운전자가 배정되었습니다.');
            window.renderVehicle();
          } catch (err) {
            alert('오류: ' + err.message);
          }
        };
      };

      // ── PROJECT ──────────────────────────────────────────

      // Pay Period 좌우 이동
      window._payrollPeriodStart = null;
      window.shiftPayPeriod = function(delta) {
        if (delta === 0) {
          window._payrollPeriodStart = null;
          renderPayroll();
          return;
        }
        var current = window._payrollPeriodStart ? new Date(window._payrollPeriodStart) : new Date();
        current.setDate(current.getDate() + (delta * 14));
        var ds = current.toISOString().slice(0, 10);
        window._payrollPeriodStart = ds;
        renderPayroll(ds);
      };

      // Run payroll for the current pay period, then open the WH-347 certified payroll doc.
      window.openPayrollDocs = function(btn) {
        var label = btn ? btn.innerHTML : '';
        if (btn) { btn.disabled = true; btn.innerHTML = '<i class="ph ph-spinner"></i> 정산 중...'; }
        gsRun('api_runPayroll', [_siteId(), window._payrollPeriodStart || null], null).then(function(res) {
          if (btn) { btn.disabled = false; btn.innerHTML = label; }
          if (res && res.success && res.certifiedUrl) {
            window.open(res.certifiedUrl, '_blank');
          } else {
            alert((res && res.error) || '급여 정산 문서를 생성할 수 없습니다.');
          }
        }).catch(function(e) {
          if (btn) { btn.disabled = false; btn.innerHTML = label; }
          alert('급여 정산 실행 실패: ' + e.message);
        });
      };

      // Manual Return Modal
      window.openReturnVehicleModal = function(vehicleId, modelName, currentMileage) {
        var modal = document.createElement('div');
        modal.id = 'vehicle-return-modal';
        modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.8);z-index:10000;display:flex;align-items:center;justify-content:center;padding:20px;';
        
        modal.innerHTML =
          '<div style="background:var(--bg-panel);border:1px solid var(--border-default);border-radius:16px;padding:24px;width:400px;max-width:100%;box-shadow:0 10px 25px rgba(0,0,0,0.5);">' +
            '<h3 style="font-size:18px;font-weight:700;color:var(--text-primary);margin-bottom:16px;">차량 반납: ' + modelName + '</h3>' +
            '<form id="vehicle-return-form" style="display:flex;flex-direction:column;gap:16px;">' +
              '<div>' +
                '<label style="display:block;font-size:13px;font-weight:600;color:var(--text-secondary);margin-bottom:6px;">현재 마일리지 (최소 ' + currentMileage.toLocaleString() + ' mi) <span style="color:var(--status-danger)">*</span></label>' +
                '<input type="number" name="current_mileage" required min="' + currentMileage + '" value="' + currentMileage + '" style="width:100%;background:var(--bg-base);border:1px solid var(--border-default);border-radius:8px;padding:10px;color:var(--text-primary);">' +
              '</div>' +
              '<div>' +
                '<label style="display:block;font-size:13px;font-weight:600;color:var(--text-secondary);margin-bottom:6px;">반납 메모</label>' +
                '<textarea name="notes" placeholder="차량 상태(청결도, 파손 여부 등) 또는 특이사항 입력" style="width:100%;height:80px;background:var(--bg-base);border:1px solid var(--border-default);border-radius:8px;padding:10px;color:var(--text-primary);resize:none;"></textarea>' +
              '</div>' +
              '<div style="display:flex;justify-content:flex-end;gap:12px;margin-top:8px;">' +
                '<button type="button" onclick="document.getElementById(\'vehicle-return-modal\').remove()" class="btn-secondary" style="padding:8px 16px;">취소</button>' +
                '<button type="submit" class="btn-primary" style="background:var(--status-danger);border:none;padding:8px 20px;font-weight:700;">반납 완료</button>' +
              '</div>' +
            '</form>' +
          '</div>';

        document.body.appendChild(modal);

        modal.querySelector('#vehicle-return-form').onsubmit = async function(e) {
          e.preventDefault();
          var inputMileage = parseInt(modal.querySelector('[name="current_mileage"]').value, 10);
          if (inputMileage < currentMileage) {
            alert('반납 마일리지는 이전 마일리지보다 작을 수 없습니다.');
            return;
          }

          var payload = {
            vehicle_id: vehicleId,
            current_mileage: inputMileage,
            notes: modal.querySelector('[name="notes"]').value
          };

          try {
            var tokenEl = document.querySelector('meta[name="csrf-token"]');
            var response = await fetch('/vehicle-api/return', {
              method: 'POST',
              headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': tokenEl ? tokenEl.getAttribute('content') : ''
              },
              body: JSON.stringify(payload)
            });

            if (!response.ok) {
              var errData = await response.json();
              throw new Error(errData.error || '반납 처리 중 오류가 발생했습니다.');
            }

            modal.remove();
            var detailModal = document.getElementById('vehicle-detail-modal');
            if (detailModal) detailModal.remove();

            showToast('차량이 반납 완료 처리되었습니다.');
            window.renderVehicle();
          } catch (err) {
            alert('오류: ' + err.message);
          }
        };
      };

      // ── PROJECT ──────────────────────────────────────────
      async function renderPayroll(periodStart) {
        pageContainer.innerHTML = skeleton();
        try {
          var res = await window.API.getPayrollDashboard(periodStart);
          if (!res || !res.success) {
            pageContainer.innerHTML = '<div class="panel"><div class="panel-body padded">' +
              '<div style="color:var(--status-danger);text-align:center;padding:32px">급여 데이터 로딩 실패<br>' + (res && res.error || '알 수 없는 오류') + '</div></div></div>';
            return;
          }

          var period = res.period || {};
          var totals = res.totals || { headcount: 0, regHours: 0, otHours: 0, gross: 0 };
          var companies = res.companies || [];
          var anomalies = res.anomalies || [];
          var employees = res.employees || [];

          var certified = res.certifiedPayroll || { required: false, headcount: 0, sources: [] };

          // 계약이 인증임금(WH-347)을 요구하면 급여를 돌리기 전에 알린다.
          // 다 돌리고 나서 "이 현장 대상이었네" 를 알게 되면 이미 늦다.
          var certifiedHtml = '';
          if (certified.required) {
            var names = (certified.sources || []).map(function (s) { return s.label; }).filter(Boolean);
            names = names.filter(function (v, i) { return names.indexOf(v) === i; });
            var why = names.slice(0, 2).join(' \u00b7 ');
            if (names.length > 2) why += ' 외 ' + (names.length - 2) + '건';
            certifiedHtml =
              '<div class="panel" style="margin-bottom:14px;border-left:3px solid var(--status-warning)">' +
                '<div class="panel-body padded" style="display:flex;align-items:flex-start;gap:12px">' +
                  '<i class="ph ph-seal-warning" style="font-size:20px;color:var(--status-warning);flex:none;margin-top:1px"></i>' +
                  '<div>' +
                    '<div style="font-weight:600">이번 기간 인증임금 대상 ' + certified.headcount + '명 \u2014 WH-347 제출 필요</div>' +
                    '<div style="font-size:12px;color:var(--text-secondary);margin-top:3px">' +
                      (why || '계약 요건') + ' \u00b7 급여 확정 후 대장을 내려받을 수 있습니다</div>' +
                  '</div>' +
                '</div>' +
              '</div>';
          }

          var COLOR_MGR = '#f59e0b', COLOR_KOR = '#3b82f6', COLOR_LOC = '#10b981', COLOR_TOTAL = '#a78bfa';

          // ── 1. Pay Period í—¤ë ” ──
          var periodHtml =
            '<div class="panel" style="margin-bottom:14px"><div class="panel-body padded" style="display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap">' +
              '<div style="display:flex;align-items:center;gap:12px">' +
                '<button onclick="window.shiftPayPeriod(-1)" style="background:var(--bg-base);border:1px solid var(--border-default);color:var(--text-primary);width:36px;height:36px;border-radius:8px;cursor:pointer;font-size:16px">‹</button>' +
                '<div style="text-align:center;min-width:280px">' +
                  '<div style="font-size:10px;color:var(--text-tertiary);font-weight:700;letter-spacing:0.5px;margin-bottom:2px">PAY PERIOD (Bi-weekly)</div>' +
                  '<div class="cell-mono" style="font-size:16px;font-weight:800;color:var(--text-primary)">' + period.start + ' ~ ' + period.end + '</div>' +
                  '<div style="font-size:10px;color:var(--text-tertiary);margin-top:2px">Day ' + (period.currentDay || 0) + ' / ' + (period.totalDays || 14) +
                    (period.isComplete ? ' · <span style="color:var(--status-success)">완료</span>' : ' · <span style="color:var(--status-warning)">진행중</span>') + '</div>' +
                '</div>' +
                '<button onclick="window.shiftPayPeriod(1)" style="background:var(--bg-base);border:1px solid var(--border-default);color:var(--text-primary);width:36px;height:36px;border-radius:8px;cursor:pointer;font-size:16px">›</button>' +
              '</div>' +
              '<div style="display:flex;gap:8px">' +
                '<button class="btn-secondary" onclick="window.shiftPayPeriod(0)"><i class="ph ph-arrow-clockwise"></i> 현재 주기</button>' +
                '<button class="btn-primary" onclick="window.openPayrollDocs(this)"><i class="ph ph-file-pdf"></i>급여 정산 · 명세서</button>' +
              '</div>' +
            '</div></div>';

          // ——— 2. KPI 5종 (60% 압축) ———
          var kpiHtml =
            '<div class="kpi-row" style="grid-template-columns:repeat(5,1fr);gap:10px;margin-bottom:14px">' +
              '<div class="kpi-card" style="padding:10px 12px"><div class="kpi-label" style="font-size:10px">예상 인건비<i class="ph ph-currency-dollar" style="font-size:12px;color:' + COLOR_TOTAL + '"></i></div>' +
                '<div class="kpi-value cell-mono" style="font-size:22px;color:' + COLOR_TOTAL + ';line-height:1.1">$' + (totals.gross||0).toLocaleString() + '</div>' +
                '<div class="kpi-meta" style="font-size:9px"><span style="color:var(--text-secondary)">Pay Period 누적</span></div></div>' +
              '<div class="kpi-card" style="padding:10px 12px"><div class="kpi-label" style="font-size:10px">활성 인원<i class="ph ph-users" style="font-size:12px;color:#a78bfa"></i></div>' +
                '<div class="kpi-value" style="font-size:22px;line-height:1.1">' + totals.headcount + '</div>' +
                '<div class="kpi-meta" style="font-size:9px"><span style="color:var(--text-secondary)">' + companies.length + '개 회사</span></div></div>' +
              '<div class="kpi-card" style="padding:10px 12px"><div class="kpi-label" style="font-size:10px">Regular 공수<i class="ph ph-clock" style="font-size:12px;color:#3b82f6"></i></div>' +
                '<div class="kpi-value cell-mono" style="font-size:22px;color:#3b82f6;line-height:1.1">' + (totals.regHours||0).toLocaleString() + '<span style="font-size:11px"> hr</span></div>' +
                '<div class="kpi-meta" style="font-size:9px"><span style="color:var(--text-secondary)">정규 근무</span></div></div>' +
              '<div class="kpi-card" style="padding:10px 12px"><div class="kpi-label" style="font-size:10px">OT 공수<i class="ph ph-lightning" style="font-size:12px;color:#f59e0b"></i></div>' +
                '<div class="kpi-value cell-mono" style="font-size:22px;color:#f59e0b;line-height:1.1">' + (totals.otHours||0).toLocaleString() + '<span style="font-size:11px"> hr</span></div>' +
                '<div class="kpi-meta" style="font-size:9px"><span style="color:var(--text-secondary)">초과 (1.5×)</span></div></div>' +
              '<div class="kpi-card" style="padding:10px 12px"><div class="kpi-label" style="font-size:10px">이상 타지<i class="ph ph-warning-circle" style="font-size:12px;color:var(--status-danger)"></i></div>' +
                '<div class="kpi-value" style="font-size:22px;color:' + (anomalies.length > 0 ? 'var(--status-danger)' : 'var(--status-success)') + ';line-height:1.1">' + anomalies.length + '</div>' +
                '<div class="kpi-meta" style="font-size:9px"><span style="color:var(--text-secondary)">' + (anomalies.length > 0 ? '검토 필요' : '정상') + '</span></div></div>' +
            '</div>';

          // ——— 3. 회사별 매트릭스 ———
          var companyHtml = companies.length === 0
            ? '<div class="panel" style="margin-bottom:14px"><div class="panel-body padded" style="text-align:center;color:var(--text-tertiary);padding:32px">이번 Pay Period에 데이터 없음</div></div>'
            : '<div class="panel" style="margin-bottom:14px;overflow:hidden">' +
                '<div class="panel-header" style="background:linear-gradient(90deg,rgba(167,139,250,0.10),transparent);padding:14px 18px;display:flex;align-items:center;justify-content:space-between">' +
                  '<div class="panel-title" style="display:flex;align-items:center;gap:10px">' +
                    '<i class="ph ph-chart-bar" style="font-size:18px;color:' + COLOR_TOTAL + '"></i>' +
                    '<span style="color:var(--text-primary);font-weight:700;font-size:14px">회사·직책별 인건비</span>' +
                    '<span style="font-size:10px;padding:3px 8px;background:rgba(167,139,250,0.15);color:' + COLOR_TOTAL + ';border-radius:4px;font-weight:600">' + period.start + ' ~ ' + period.end + '</span>' +
                  '</div>' +
                '</div>' +
                '<div class="panel-body" style="padding:14px;display:grid;grid-template-columns:repeat(auto-fit, minmax(380px, 1fr));gap:14px">' +
                  companies.map(function(c) {
                    var compColor = window.getCompanyColor ? window.getCompanyColor(c.name) : COLOR_TOTAL;
                    var ct = c.totals || { gross:0, count:0, regHours:0, otHours:0 };
                    var div = c.divides || {};
                    ['관리자','한국인','외국인'].forEach(function(k){ if(!div[k]) div[k] = { count:0, hours:0, gross:0 }; });
                    return '<div style="background:var(--bg-panel);border:1px solid ' + compColor + '33;border-radius:10px;overflow:hidden">' +
                        '<div style="padding:12px 16px;background:linear-gradient(90deg,' + compColor + '22,transparent);border-bottom:1px solid ' + compColor + '44;display:flex;align-items:center;justify-content:space-between">' +
                          '<div style="display:flex;align-items:center;gap:8px"><i class="ph ph-buildings" style="font-size:16px;color:' + compColor + '"></i>' +
                          '<span style="font-size:14px;font-weight:800;color:var(--text-primary)">' + c.name + '</span></div>' +
                          '<div style="text-align:right"><div class="cell-mono" style="font-size:18px;font-weight:800;color:' + compColor + '">$' + ct.gross.toLocaleString() + '</div>' +
                          '<div style="font-size:10px;color:var(--text-tertiary)">' + ct.count + '명 · ' + (ct.regHours + ct.otHours).toFixed(1) + 'h</div></div>' +
                        '</div>' +
                        '<div style="padding:12px 14px;display:flex;flex-direction:column;gap:8px">' +
                          (div['관리자'].count > 0 ? '<div style="display:flex;align-items:center;gap:10px"><i class="ph ph-crown" style="color:' + COLOR_MGR + '"></i><span style="flex:1;font-size:12px;color:var(--text-secondary)">관리자 ' + div['관리자'].count + '명</span><span class="cell-mono" style="font-size:11px;color:var(--text-tertiary)">' + div['관리자'].hours.toFixed(1) + 'h</span><span class="cell-mono" style="font-size:13px;font-weight:700;color:' + COLOR_MGR + ';width:90px;text-align:right">$' + div['관리자'].gross.toLocaleString() + '</span></div>' : '') +
                          (div['한국인'].count > 0 ? '<div style="display:flex;align-items:center;gap:10px"><i class="ph ph-flag" style="color:' + COLOR_KOR + '"></i><span style="flex:1;font-size:12px;color:var(--text-secondary)">한국인 ' + div['한국인'].count + '명</span><span class="cell-mono" style="font-size:11px;color:var(--text-tertiary)">' + div['한국인'].hours.toFixed(1) + 'h</span><span class="cell-mono" style="font-size:13px;font-weight:700;color:' + COLOR_KOR + ';width:90px;text-align:right">$' + div['한국인'].gross.toLocaleString() + '</span></div>' : '') +
                          (div['외국인'].count > 0 ? '<div style="display:flex;align-items:center;gap:10px"><i class="ph ph-globe" style="color:' + COLOR_LOC + '"></i><span style="flex:1;font-size:12px;color:var(--text-secondary)">외국인 ' + div['외국인'].count + '명</span><span class="cell-mono" style="font-size:11px;color:var(--text-tertiary)">' + div['외국인'].hours.toFixed(1) + 'h</span><span class="cell-mono" style="font-size:13px;font-weight:700;color:' + COLOR_LOC + ';width:90px;text-align:right">$' + div['외국인'].gross.toLocaleString() + '</span></div>' : '')
                        '</div>' +
                      '</div>';
                  }).join('') +
                '</div>' +
              '</div>';

          // ── 4. 이상 탐지 ──
          var anomalyHtml = anomalies.length === 0
            ? ''
            : '<div class="panel" style="margin-bottom:14px;border-left:3px solid var(--status-danger)">' +
                '<div class="panel-header"><div class="panel-title" style="color:var(--status-danger);display:flex;align-items:center;gap:8px"><i class="ph ph-warning"></i> 이상 탐지 (' + anomalies.length + '건)</div></div>' +
                '<div class="panel-body" style="padding:0">' +
                  '<table class="data-table"><thead><tr><th>Badge</th><th>이름</th><th>회사</th><th>유형</th><th>사유</th></tr></thead><tbody>' +
                  anomalies.map(function(a) {
                    var sevColor = a.severity === 'high' ? 'var(--status-danger)' : 'var(--status-warning)';
                    return '<tr style="cursor:pointer" onclick="window.openEmpInfoModal(\'' + a.badgeId + '\')">' +
                      '<td class="cell-mono">' + a.badgeId + '</td>' +
                      '<td class="cell-primary">' + a.name + '</td>' +
                      '<td><span class="tag">' + a.company + '</span></td>' +
                      '<td><span style="color:' + sevColor + ';font-weight:600;font-size:11px">' + a.type + '</span></td>' +
                      '<td style="font-size:12px">' + a.reason + (a.detail ? ' <span style="color:var(--text-tertiary);font-size:10px">(' + a.detail + ')</span>' : '') + '</td>' +
                    '</tr>';
                  }).join('') +
                  '</tbody></table>' +
                '</div>' +
              '</div>';

          // ── 5. 직원별 정산 테이블 ──
          var empHtml =
            '<div class="panel"><div class="panel-header" style="display:flex;justify-content:space-between;align-items:center">' +
              '<div class="panel-title"><i class="ph ph-list"></i> 직원별 정산 (' + employees.length + '명)</div>' +
              '<input type="text" class="search-inline" id="payroll-search" placeholder="이름, Badge ID 검색...">' +
            '</div>' +
            '<div class="panel-body" style="padding:0">' +
              '<table class="data-table" id="payroll-table">' +
                '<thead><tr><th>Badge</th><th>이름</th><th>회사</th><th>직책</th><th>Reg</th><th>OT</th><th>단가</th><th>Gross</th><th>미마감</th></tr></thead>' +
                '<tbody>' +
                  employees.map(function(e) {
                    var dColor = e.divide === '관리자' ? COLOR_MGR : e.divide === '한국인' ? COLOR_KOR : e.divide === '외국인' ? COLOR_LOC : 'var(--text-tertiary)';
                    var basisLabel = e.basis === 'salary' ? '월급' : '시급';
                    return '<tr style="cursor:pointer" onclick="window.openEmpInfoModal(\'' + e.badgeId + '\')">' +
                      '<td class="cell-mono">' + e.badgeId + '</td>' +
                      '<td class="cell-primary">' + e.name + '</td>' +
                      '<td><span class="tag">' + e.company + '</span></td>' +
                      '<td><span style="color:' + dColor + ';font-size:11px;font-weight:600">' + (e.divide || '-') + '</span></td>' +
                      '<td class="cell-mono">' + (e.regHours||0).toFixed(1) + 'h</td>' +
                      '<td class="cell-mono" style="color:' + (e.otHours > 0 ? COLOR_MGR : 'var(--text-tertiary)') + '">' + (e.otHours||0).toFixed(1) + 'h</td>' +
                      '<td class="cell-mono">$' + (e.rate||0).toFixed(2) + '<span style="font-size:9px;color:var(--text-tertiary)">/' + (e.basis === 'salary' ? 'h*' : 'h') + '</span></td>' +
                      '<td class="cell-mono" style="color:' + COLOR_TOTAL + ';font-weight:700">$' + (e.gross||0).toLocaleString() + '</td>' +
                      '<td>' + (e.openDays > 0 ? '<span style="color:var(--status-danger);font-size:11px;font-weight:600">' + e.openDays + '일</span>' : '-') + '</td>' +
                    '</tr>';
                  }).join('') +
                '</tbody></table>' +
            '</div></div>';

          pageContainer.innerHTML =
            '<div class="header-section"><div><h1 class="page-title">급여 / 정산</h1>' +
              '<p class="page-subtitle">' + (window.SITE_NAMES && window.SITE_NAMES[_siteId()] || _siteId()) + ' · Bi-weekly Pay Period 기준</p></div>' +
              '<div class="action-row"><button class="btn-secondary" onclick="openMasterSheet()"><i class="ph ph-table"></i> 시트 마스터</button></div>' +
            '</div>' +
            periodHtml + certifiedHtml + kpiHtml + companyHtml + anomalyHtml + empHtml;

          // 검색 핸들러
          var srch = document.getElementById('payroll-search');
          if (srch) srch.addEventListener('input', function() {
            var q = this.value.toLowerCase();
            document.querySelectorAll('#payroll-table tbody tr').forEach(function(row) {
              row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
            });
          });
        } catch (e) {
          pageContainer.innerHTML = '<div class="panel"><div class="panel-body padded"><div style="color:var(--status-danger);text-align:center;padding:32px">급여 현황 로딩 중 오류<br>' + e.message + '</div></div></div>';
        }
      }

      // Pay Period 좌우 이동
      window._payrollPeriodStart = null;
      window.shiftPayPeriod = function(delta) {
        if (delta === 0) {
          window._payrollPeriodStart = null;
          renderPayroll();
          return;
        }
        var current = window._payrollPeriodStart ? new Date(window._payrollPeriodStart) : new Date();
        current.setDate(current.getDate() + (delta * 14));
        var ds = current.toISOString().slice(0, 10);
        window._payrollPeriodStart = ds;
        renderPayroll(ds);
      };

      // Run payroll for the current pay period, then open the WH-347 certified payroll doc.
      window.openPayrollDocs = function(btn) {
        var label = btn ? btn.innerHTML : '';
        if (btn) { btn.disabled = true; btn.innerHTML = '<i class="ph ph-spinner"></i> 정산 중...'; }
        gsRun('api_runPayroll', [_siteId(), window._payrollPeriodStart || null], null).then(function(res) {
          if (btn) { btn.disabled = false; btn.innerHTML = label; }
          if (res && res.success && res.certifiedUrl) {
            window.open(res.certifiedUrl, '_blank');
          } else {
            alert((res && res.error) || '급여 정산 문서를 생성할 수 없습니다.');
          }
        }).catch(function(e) {
          if (btn) { btn.disabled = false; btn.innerHTML = label; }
          alert('급여 정산 실행 실패: ' + e.message);
        });
      };

      // ══════════════════════════════════════════════════════
      // WBS — 실시간 공정 관리 (AI 메뉴얼 분석 기반)
      // 프로젝트 목록/공정 트리는 전부 DB(projects, wbs_items)에서 로드한다.
      // 안전 작업카드와 연결된 SubTask 는 TBM 게이트("안전 없이 공정 없다")가 적용된다.
      // ══════════════════════════════════════════════════════
      window.WBS_CURRENT_PROJECT = null;

      // 내부 상태는 5종(AI생성/검수완료/진행중/완료/보류)이지만 화면에는 4종만 보인다 —
      // "AI생성"과 "검수완료"의 차이는 관리 절차이지 현장이 알 일이 아니다. 상태가
      // 다섯 색이면 범례부터 공부해야 한다.
      var WBS_STATUS_DISPLAY = { 'AI생성': '대기', '검수완료': '대기', '진행중': '진행중', '완료': '완료', '보류': '보류' };
      var WBS_STATUS_META = {
        '대기':   { color: '#3b82f6', bg: 'rgba(59,130,246,0.13)',  icon: 'ph-circle-dashed' },
        '진행중': { color: '#f59e0b', bg: 'rgba(245,158,11,0.13)',  icon: 'ph-arrows-clockwise' },
        '완료':   { color: '#10b981', bg: 'rgba(16,185,129,0.13)',  icon: 'ph-check-circle' },
        '보류':   { color: '#64748b', bg: 'rgba(100,116,139,0.13)', icon: 'ph-pause-circle' }
      };
      var WBS_COMPANY_COLORS = ['#3b82f6', '#f59e0b', '#10b981', '#8b5cf6', '#ec4899', '#14b8a6', '#f97316', '#6366f1'];
      // 6열 — 상태·작업명·공종·일수·진척·액션. ID/인원·장비/공수는 편집 모달에서 본다.
      // 아홉 칸짜리 표는 어느 칸을 봐야 하는지부터 가르쳐야 했다.
      var WBS_GRID_COLS = '86px minmax(240px,1fr) 130px 48px 132px 116px';

      function wbsEsc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function(ch) {
          return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
        });
      }
      function wbsJsArg(v) {
        return wbsEsc(String(v == null ? '' : v).replace(/\\/g, '\\\\').replace(/'/g, "\\'"));
      }
      function wbsStatusMeta(status) {
        var shown = WBS_STATUS_DISPLAY[status] || status;
        return WBS_STATUS_META[shown] || { color: 'var(--text-tertiary)', bg: 'var(--bg-base)', icon: 'ph-circle' };
      }
      function wbsStatusPill(status) {
        var shown = WBS_STATUS_DISPLAY[status] || status || '-';
        var m = wbsStatusMeta(status);
        return '<span style="display:inline-flex;align-items:center;gap:5px;background:' + m.bg + ';color:' + m.color + ';font-size:11px;font-weight:700;padding:3px 9px;border-radius:20px;white-space:nowrap">' +
          '<i class="ph ' + m.icon + '"></i>' + wbsEsc(shown) + '</span>';
      }
      function wbsCompanyColor(name, companies) {
        var idx = companies.indexOf(name);
        return idx >= 0 ? WBS_COMPANY_COLORS[idx % WBS_COMPANY_COLORS.length] : '#64748b';
      }
      // 임계경로 — 여기가 밀리면 준공이 밀린다.
      function wbsCpBadge(sub) {
        if (!sub.isCritical) return '';
        return '<span title="임계경로 — 이 작업이 지연되면 준공일이 그대로 밀립니다" style="background:rgba(239,68,68,0.15);color:#ef4444;font-size:10px;padding:2px 7px;border-radius:4px;font-weight:700;margin-left:8px;white-space:nowrap">★ 임계</span>';
      }

      // 여유(float)가 적은 작업은 곧 임계경로가 된다.
      function wbsPredsChip(sub) {
        var out = '';
        if (sub.preds && sub.preds.length) {
          out += '<span title="선행작업: ' + wbsEsc(sub.preds.join(', ')) + '" style="color:var(--text-tertiary);font-size:10px;margin-left:8px;white-space:nowrap"><i class="ph ph-arrow-elbow-down-right"></i> ' + sub.preds.length + '</span>';
        }
        if (!sub.isCritical && sub.floatDays !== null && sub.floatDays !== undefined && sub.floatDays <= 5) {
          out += '<span title="총 여유 ' + sub.floatDays + '일 — 임계경로에 근접" style="color:#f59e0b;font-size:10px;margin-left:6px;white-space:nowrap">여유 ' + sub.floatDays + 'd</span>';
        }
        return out;
      }

      // 인원 · 장비 — 안전계획의 입력값. 계획 대비 실제 서명 인원을 같이 보여준다.
      function wbsCrewLabel(sub) {
        if (!sub.crewSize) return '<span style="color:var(--text-tertiary)">-</span>';
        var eq = (sub.equipment && sub.equipment.length)
          ? ' <i class="ph ph-crane-tower" style="color:#f59e0b" title="장비: ' + wbsEsc(sub.equipment.join(', ')) + '"></i>' : '';
        var actual = sub.actualCrew > 0 ? '<span style="color:#10b981">' + sub.actualCrew + '</span>/' : '';
        return actual + sub.crewSize + '명' + eq;
      }

      function wbsSafetyChip(sub) {
        if (sub.tbmGated) {
          return '<span onclick="event.stopPropagation();window.goToView(\'safety\')" title="오늘 안전카드(' + wbsEsc(sub.safetyWorkCode || '') + ')의 TBM/서명이 완료되어야 공정을 진행할 수 있습니다" style="cursor:pointer;background:rgba(245,158,11,0.15);color:#f59e0b;font-size:10px;padding:2px 7px;border-radius:4px;font-weight:700;margin-left:8px;white-space:nowrap"><i class="ph ph-lock-key"></i> TBM 대기</span>';
        }
        if (sub.hasCardToday) {
          return '<span onclick="event.stopPropagation();window.goToView(\'safety\')" title="오늘 안전카드 ' + wbsEsc(sub.safetyWorkCode || '') + ' — TBM 완료" style="cursor:pointer;background:rgba(16,185,129,0.15);color:#10b981;font-size:10px;padding:2px 7px;border-radius:4px;font-weight:700;margin-left:8px;white-space:nowrap"><i class="ph ph-shield-check"></i> 안전완료</span>';
        }
        if (sub.safetyCardCount > 0) {
          return '<span title="지난 안전카드 ' + sub.safetyCardCount + '장 (오늘자는 없음)" style="color:var(--text-tertiary);font-size:10px;margin-left:8px;white-space:nowrap"><i class="ph ph-shield"></i> ' + sub.safetyCardCount + '</span>';
        }
        return '';
      }

      // 오늘 할 일 — 현장이 매일 보는 목록. 임계경로 먼저, 다음 행동이 버튼으로 바로 보인다.
      function wbsTodayPanel(today) {
        if (!today || !today.success) return '';

        var rows = (today.items || []).map(function(it) {
          var act = it.nextAction;
          var actColor = act === '안전계획' ? '#3b82f6' : act === 'TBM' ? '#f59e0b' : act === '시작' ? '#10b981' : 'var(--text-tertiary)';
          var actIcon = act === '안전계획' ? 'ph-shield-plus' : act === 'TBM' ? 'ph-signature' : act === '시작' ? 'ph-play' : 'ph-arrows-clockwise';
          var onClick = act === '안전계획'
            ? 'window.createWbsSafetyCard(\'' + wbsJsArg(it.wbs_id) + '\')'
            : act === 'TBM'
              ? 'window.goToView(\'safety\')'
              : act === '시작'
                ? 'window.toggleWbsComplete(\'' + wbsJsArg(it.wbs_id) + '\',\'진행중\')'
                : 'window.openWbsLaborModal(\'' + wbsJsArg(it.wbs_id) + '\')';

          return '<div style="display:grid;grid-template-columns:auto minmax(200px,1fr) 150px 110px 96px;gap:12px;align-items:center;padding:9px 12px;border-bottom:1px solid var(--border-subtle);' +
            (it.isCritical ? 'border-left:3px solid #ef4444;' : 'border-left:3px solid transparent;') + '">' +
            '<span class="cell-mono" style="font-size:10px;color:var(--text-tertiary);min-width:44px">' + wbsEsc(it.activity_id || '') + '</span>' +
            '<span style="min-width:0"><span style="font-size:13px;color:var(--text-primary)">' + wbsEsc(it.sub_name) + '</span>' +
            (it.isCritical ? '<span style="background:rgba(239,68,68,0.15);color:#ef4444;font-size:10px;padding:1px 6px;border-radius:4px;font-weight:700;margin-left:6px">★</span>' : '') +
            (it.ehs === 'high' ? '<span style="background:rgba(239,68,68,0.15);color:#ef4444;font-size:10px;padding:1px 6px;border-radius:4px;font-weight:700;margin-left:6px">고위험</span>' : '') +
            '<div style="font-size:10px;color:var(--text-tertiary);margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' + wbsEsc(it.stagePath || '') + '</div></span>' +
            '<span style="font-size:11px;color:var(--text-secondary);cursor:pointer" onclick="window.openWbsLaborModal(\'' + wbsJsArg(it.wbs_id) + '\')" title="' + wbsEsc(it.crewText || '') + ' — 클릭하면 실투입 확인">' +
            (it.crewSize ? '<i class="ph ph-users"></i> ' + it.crewSize + '명' : '<span style="color:var(--text-tertiary)">인원 없음</span>') +
            ((it.equipment && it.equipment.length) ? ' <i class="ph ph-crane-tower" style="color:#f59e0b" title="' + wbsEsc(it.equipment.join(', ')) + '"></i>' : '') + '</span>' +
            '<span class="cell-mono" style="font-size:11px;color:var(--text-tertiary)">' + wbsEsc(it.plannedStart || '') + '~</span>' +
            '<button onclick="' + onClick + '" style="background:none;border:1px solid ' + actColor + ';color:' + actColor + ';border-radius:6px;padding:4px 10px;font-size:11px;font-weight:700;cursor:pointer;white-space:nowrap"><i class="ph ' + actIcon + '"></i> ' + act + '</button>' +
            '</div>';
        }).join('');

        var body = today.total === 0
          ? '<div style="padding:28px;text-align:center;color:var(--text-tertiary);font-size:13px">오늘(' + wbsEsc(today.date) + ') 예정된 작업이 없습니다.</div>'
          : rows;

        return '<div class="panel" style="margin-bottom:18px;border:1px solid rgba(59,130,246,0.35)">' +
          '<div class="panel-header" style="background:rgba(59,130,246,0.06)">' +
          '<div class="panel-title"><i class="ph ph-calendar-check" style="color:#3b82f6"></i> 오늘 할 일 — ' + wbsEsc(today.date) + '</div>' +
          '<div style="display:flex;align-items:center;gap:14px;font-size:11px">' +
          '<span style="color:var(--text-secondary)">작업 <strong style="color:var(--text-primary)">' + today.total + '</strong></span>' +
          (today.criticalCount > 0 ? '<span style="color:#ef4444">★ 임계 ' + today.criticalCount + '</span>' : '') +
          (today.needsPlanCount > 0 ? '<span style="color:#3b82f6">안전계획 필요 ' + today.needsPlanCount + '</span>' : '') +
          (today.tbmWaitCount > 0 ? '<span style="color:#f59e0b">TBM 대기 ' + today.tbmWaitCount + '</span>' : '') +
          (today.plannedCrew > 0 ? '<span style="color:var(--text-secondary)">계획 인원 <strong style="color:var(--text-primary)">' + today.plannedCrew + '명</strong></span>' : '') +
          '</div></div>' +
          '<div class="panel-body" style="padding:0;overflow-x:auto"><div style="min-width:720px">' + body + '</div></div></div>';
      }


      // ===== 오늘 할 일(현장 노무) ↔ 조달 관리(자재 납기) 구분 토글 =====
      function wbsOpsBlock(today, procure) {
        var view = window._wbsOpsView || 'today';
        var todayN = (today && today.total) || 0;
        var procN = (procure && procure.total) || 0;
        var atRisk = (procure && procure.atRisk) || 0;
        function tab(key, icon, label, count, badge) {
          var on = view === key;
          return '<button onclick="window.wbsSetOpsView(\'' + key + '\')" style="border:none;border-radius:8px 8px 0 0;padding:9px 16px;font-size:13px;font-weight:700;cursor:pointer;background:' + (on ? 'var(--bg-panel)' : 'transparent') + ';color:' + (on ? 'var(--text-primary)' : 'var(--text-tertiary)') + ';border-bottom:2px solid ' + (on ? '#7c3aed' : 'transparent') + '">' +
            '<i class="ph ' + icon + '"></i> ' + label + ' <span style="opacity:.6">' + count + '</span>' +
            (badge > 0 ? ' <span style="background:#ef4444;color:#fff;font-size:10px;padding:1px 6px;border-radius:8px;margin-left:2px">' + badge + '</span>' : '') + '</button>';
        }
        return '<div id="wbs-ops-block" style="margin-bottom:18px">' +
          '<div style="display:flex;gap:4px;border-bottom:1px solid var(--border-subtle)">' +
          tab('today', 'ph-calendar-check', '오늘 할 일', todayN, 0) +
          tab('procure', 'ph-package', '조달 관리', procN, atRisk) +
          '</div>' +
          '<div id="wbs-ops-today"' + (view === 'today' ? '' : ' style="display:none"') + '>' + wbsTodayPanel(today) + '</div>' +
          '<div id="wbs-ops-procure"' + (view === 'procure' ? '' : ' style="display:none"') + '>' + wbsProcurementPanel(procure) + '</div>' +
          '</div>';
      }

      window.wbsSetOpsView = function(v) {
        window._wbsOpsView = v;
        var el = document.getElementById('wbs-ops-block');
        if (el) el.outerHTML = wbsOpsBlock(window._wbsToday, window._wbsProcure);
      };

      async function wbsReloadProcurement(keepView) {
        var pid = window.WBS_CURRENT_PROJECT;
        if (window.apiCache) Object.keys(window.apiCache).forEach(function(k){ if (k.indexOf('api_getProcurement') >= 0) delete window.apiCache[k]; });
        var pr = await window.API.getProcurement(pid);
        window._wbsProcure = pr;
        if (keepView !== false) window._wbsOpsView = 'procure';
        var el = document.getElementById('wbs-ops-block');
        if (el) el.outerHTML = wbsOpsBlock(window._wbsToday, pr);
      }

      function wbsProcurementPanel(p) {
        if (!p || !p.success) return '<div class="panel" style="margin:0"><div class="panel-body" style="padding:24px;text-align:center;color:var(--text-tertiary);font-size:13px">조달 데이터를 불러오지 못했습니다.</div></div>';
        var STAGES = p.statuses || ['발주대기','발주완료','생산중','선적중','통관중','입고완료'];
        var rows = (p.items || []).map(function(it){ return wbsProcureRow(it, STAGES); }).join('');
        var body = (p.total === 0)
          ? '<div style="padding:28px;text-align:center;color:var(--text-tertiary);font-size:13px">조달·발주 공정이 없습니다.<br><span style="font-size:11px">WBS 작업 이름에 <b>조달·발주·구매·제작</b>이 있고 인원이 없는 공정이 자동으로 여기에 모입니다.</span></div>'
          : rows;
        return '<div class="panel" style="margin:0;border:1px solid rgba(234,88,12,0.3)">' +
          '<div class="panel-header" style="background:rgba(234,88,12,0.06)">' +
          '<div class="panel-title"><i class="ph ph-package" style="color:#ea580c"></i> 조달 관리 — 자재 납기</div>' +
          '<div style="display:flex;align-items:center;gap:14px;font-size:11px">' +
          '<span style="color:var(--text-secondary)">품목 <strong style="color:var(--text-primary)">' + p.total + '</strong></span>' +
          (p.inTransit > 0 ? '<span style="color:#3b82f6">배송중 ' + p.inTransit + '</span>' : '') +
          (p.delivered > 0 ? '<span style="color:#10b981">입고 ' + p.delivered + '</span>' : '') +
          (p.atRisk > 0 ? '<span style="color:#ef4444;font-weight:700">⚠ 지연위험 ' + p.atRisk + '</span>' : '') +
          '</div></div>' +
          '<div class="panel-body" style="padding:0;overflow-x:auto"><div style="min-width:900px">' +
          '<div style="display:grid;grid-template-columns:54px minmax(170px,1fr) 116px 158px 92px 92px 96px 96px;gap:10px;padding:9px 12px;border-bottom:1px solid var(--border-default);font-size:10px;font-weight:700;color:var(--text-tertiary);letter-spacing:.3px">' +
          '<span>코드</span><span>품목 · 공종</span><span>협력사</span><span>상태</span><span>ETA</span><span>납기</span><span>여유</span><span style="text-align:right">관리</span></div>' +
          body + '</div></div></div>';
      }

      function wbsProcureRow(it, STAGES) {
        var alertBorder = it.alert === 'critical' ? '#ef4444' : it.alert === 'warning' ? '#f59e0b' : it.alert === 'watch' ? '#eab308' : 'transparent';
        var stageColor = it.status === '입고완료' ? '#10b981' : it.status === '통관중' || it.status === '선적중' ? '#3b82f6' : it.status === '생산중' ? '#8b5cf6' : it.status === '발주완료' ? '#0ea5e9' : 'var(--text-tertiary)';

        // 여유(slack) 라벨.
        var slackHtml;
        if (it.delay === 'done') slackHtml = '<span style="color:#10b981;font-size:11px;font-weight:700">입고완료</span>';
        else if (it.delay === 'unknown') slackHtml = '<span style="color:var(--text-tertiary);font-size:11px">ETA 미정</span>';
        else if (it.slack < 0) slackHtml = '<span style="color:#ef4444;font-size:11px;font-weight:800">지연 ' + (-it.slack) + '일</span>';
        else if (it.slack <= 7) slackHtml = '<span style="color:#f59e0b;font-size:11px;font-weight:700">여유 ' + it.slack + '일</span>';
        else slackHtml = '<span style="color:#10b981;font-size:11px;font-weight:600">여유 ' + it.slack + '일</span>';

        var purchaseCanManage = window.ERP_BOOT.purchaseCanBuy;
        var advanceBtn = !purchaseCanManage || it.status === '입고완료' ? '' :
          '<button onclick="window.wbsProcAdvance(\'' + wbsJsArg(it.wbs_id) + '\')" title="다음 단계로 (' + wbsEsc(it.nextStatus) + ')" style="background:none;border:1px solid #ea580c;color:#ea580c;border-radius:6px;padding:3px 8px;font-size:11px;font-weight:700;cursor:pointer"><i class="ph ph-arrow-right"></i></button>';

        return '<div style="display:grid;grid-template-columns:54px minmax(170px,1fr) 116px 158px 92px 92px 96px 96px;gap:10px;align-items:center;padding:9px 12px;border-bottom:1px solid var(--border-subtle);border-left:3px solid ' + alertBorder + '">' +
          '<span class="cell-mono" style="font-size:10px;color:var(--text-tertiary)">' + wbsEsc(it.activityId || '') + '</span>' +
          '<span style="min-width:0"><span style="font-size:13px;color:var(--text-primary)">' + wbsEsc(it.name) + '</span>' +
          (it.isCritical ? '<span style="background:rgba(239,68,68,0.15);color:#ef4444;font-size:10px;padding:1px 6px;border-radius:4px;font-weight:700;margin-left:6px">★</span>' : '') +
          '<div style="font-size:10px;color:var(--text-tertiary);margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' + wbsEsc(it.stagePath || it.trade || '') + '</div></span>' +
          '<span style="font-size:11px;color:var(--text-secondary);white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' + wbsEsc(it.vendor || '—') + '</span>' +
          '<span>' + '<div style="display:flex;align-items:center;gap:6px"><span style="font-size:11px;font-weight:700;color:' + stageColor + '">' + wbsEsc(it.status) + '</span></div>' +
          '<div style="height:5px;background:var(--bg-base);border-radius:3px;overflow:hidden;margin-top:4px"><div style="height:100%;width:' + (it.progress || 0) + '%;background:' + stageColor + '"></div></div></span>' +
          '<span class="cell-mono" style="font-size:11px;color:' + (it.delay === 'late' ? '#ef4444' : 'var(--text-secondary)') + '">' + wbsEsc(it.eta || '—') + '</span>' +
          '<span class="cell-mono" style="font-size:11px;color:var(--text-tertiary)">' + wbsEsc(it.needBy || '—') + '</span>' +
          '<span>' + slackHtml + '</span>' +
          '<span style="display:flex;gap:4px;justify-content:flex-end">' + advanceBtn +
          (purchaseCanManage ? '<button onclick="window.wbsProcEdit(\'' + wbsJsArg(it.wbs_id) + '\')" title="조달 상세 편집" style="background:none;border:1px solid var(--border-default);color:var(--text-secondary);border-radius:6px;padding:3px 8px;font-size:11px;cursor:pointer"><i class="ph ph-pencil-simple"></i></button>' : '') +
          '</span></div>';
      }

      window.wbsProcAdvance = async function(wbsCode) {
        if (!window.ERP_BOOT.purchaseCanBuy) return;
        var it = ((window._wbsProcure && window._wbsProcure.items) || []).filter(function(x){ return x.wbs_id === wbsCode; })[0];
        if (!it) return;
        var r = await window.API.updateProcurement(window.WBS_CURRENT_PROJECT, wbsCode, { status: it.nextStatus });
        if (!r || !r.success) { alert('상태 변경 실패: ' + ((r && r.error) || '오류')); return; }
        if (r.financeWarning) alert(r.financeWarning);
        await wbsReloadProcurement();
      };

      window.wbsProcEdit = function(wbsCode) {
        if (!window.ERP_BOOT.purchaseCanBuy) return;
        var it = ((window._wbsProcure && window._wbsProcure.items) || []).filter(function(x){ return x.wbs_id === wbsCode; })[0];
        if (!it) return;
        var STAGES = (window._wbsProcure && window._wbsProcure.statuses) || ['발주대기','발주완료','생산중','선적중','통관중','입고완료'];
        var root = document.getElementById('safety-modal-root') || (function(){ var d = document.createElement('div'); d.id = 'wbs-proc-modal-root'; document.body.appendChild(d); return d; })();
        var LBL = 'font-size:12px;color:var(--text-primary);font-weight:600;display:block;margin:12px 0 5px';
        root.innerHTML =
          '<div style="position:fixed;inset:0;background:rgba(0,0,0,.7);z-index:10001;display:flex;align-items:center;justify-content:center;padding:20px">' +
          '<div class="panel" style="width:540px;max-width:96vw;max-height:90vh;margin:0;display:flex;flex-direction:column">' +
          '<div class="panel-header"><div class="panel-title"><i class="ph ph-package"></i> 조달 상세 — ' + wbsEsc(it.name) + '</div><button id="pe-close" class="icon-btn"><i class="ph ph-x"></i></button></div>' +
          '<div class="panel-body padded" style="overflow-y:auto">' +
          '<div style="font-size:11px;color:var(--text-tertiary)">납기 ' + wbsEsc(it.needBy || '미정') + ' (WBS 종료일) · ' + (it.isCritical ? '<b style="color:#ef4444">임계경로</b>' : '여유 공정') + '</div>' +
          '<div style="margin:12px 0 4px;padding:12px;border:1px dashed #ea580c;border-radius:10px;background:rgba(234,88,12,0.06)">' +
          '<div style="font-size:12px;font-weight:700;color:#ea580c;margin-bottom:6px"><i class="ph ph-sparkle"></i> 발주서 · 서류 AI 분석</div>' +
          '<div style="font-size:11px;color:var(--text-tertiary);margin-bottom:8px">발주서/선적서/통관/납품확인서를 올리면 벤더·PO·금액·ETA 를 자동 기입하고 <b>단계를 자동 판정</b>합니다.</div>' +
          '<div style="display:flex;gap:8px;align-items:center">' +
          '<input type="file" id="pe-aifile" accept=".pdf,image/*,.docx,.xlsx" style="flex:1;font-size:11px;color:var(--text-secondary)">' +
          '<button type="button" id="pe-analyze" class="btn-secondary" style="white-space:nowrap;border-color:#ea580c;color:#ea580c"><i class="ph ph-robot"></i> 분석</button>' +
          '</div><div id="pe-ai-result" style="font-size:11px;margin-top:8px">' + (it.documentUrl ? '<a href="' + wbsEsc(it.documentUrl) + '" target="_blank" style="color:#ea580c"><i class="ph ph-paperclip"></i> ' + wbsEsc(it.documentName || '첨부 서류') + '</a>' : '') + '</div>' +
          '</div>' +
          '<label style="' + LBL + '">상태</label><select id="pe-status" class="wbs-edit-field">' + STAGES.map(function(s){ return '<option' + (it.status === s ? ' selected' : '') + '>' + s + '</option>'; }).join('') + '</select>' +
          '<div><label style="' + LBL + '">품목 <span style="color:var(--text-tertiary);font-weight:400">(품목 마스터)</span></label>' +
          '<input id="pe-item" class="wbs-edit-field" list="pe-item-options" value="' + wbsEsc(it.itemName || '') + '" placeholder="등록된 품목 선택 (품목·분류 화면에서 관리)"><datalist id="pe-item-options"></datalist></div>' +
          '<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">' +
          '<div><label style="' + LBL + '">협력사 / 벤더</label><input id="pe-vendor" class="wbs-edit-field" list="pe-vendor-options" value="' + wbsEsc(it.vendor || '') + '" placeholder="거래처 선택/입력"><datalist id="pe-vendor-options"></datalist></div>' +
          '<div><label style="' + LBL + '">발주번호(PO)</label><input id="pe-pono" class="wbs-edit-field" value="' + wbsEsc(it.poNo || '') + '"></div>' +
          '</div>' +
          '<div><label style="' + LBL + '">발주 계약 <span style="color:var(--text-tertiary);font-weight:400">(협력사 계약에 이 발주를 겁니다)</span></label>' +
          '<select id="pe-contract" class="wbs-edit-field"><option value="">계약 없이 발주</option></select>' +
          '<div id="pe-contract-sum" style="font-size:11px;color:var(--text-tertiary);margin-top:3px"></div></div>' +
          '<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">' +
          '<div><label style="' + LBL + '">발주일</label><input id="pe-ordered" type="date" class="wbs-edit-field" value="' + wbsEsc(it.orderedOn || '') + '"></div>' +
          '<div><label style="' + LBL + '">도착예정(ETA)</label><input id="pe-eta" type="date" class="wbs-edit-field" value="' + wbsEsc(it.eta || '') + '"></div>' +
          '</div>' +
          '<div style="display:grid;grid-template-columns:2fr 1fr;gap:10px">' +
          '<div><label style="' + LBL + '">금액</label><input id="pe-amount" type="number" step="any" min="0" class="wbs-edit-field" value="' + (it.amount != null ? it.amount : '') + '"></div>' +
          '<div><label style="' + LBL + '">통화</label><input id="pe-currency" class="wbs-edit-field" value="' + wbsEsc(it.currency || 'USD') + '"></div>' +
          '</div>' +
          '<label style="' + LBL + '">메모</label><textarea id="pe-note" class="wbs-edit-field" style="height:60px;resize:vertical">' + wbsEsc(it.note || '') + '</textarea>' +
          '</div>' +
          '<div style="display:flex;gap:8px;padding:14px 16px;border-top:1px solid var(--border-default)">' +
          '<button id="pe-cancel" class="btn-secondary" style="flex:1">취소</button>' +
          '<button id="pe-save" class="btn-primary" style="flex:1;background:#ea580c;border:none"><i class="ph ph-floppy-disk"></i> 저장</button>' +
          '</div></div></div>';
        function close(){ root.innerHTML = ''; }
        root.querySelector('#pe-close').addEventListener('click', close);
        root.querySelector('#pe-cancel').addEventListener('click', close);

        // 벤더 칸을 거래처 마스터와 잇는다 — 같은 회사를 화면마다 다시 타이핑하면
        // "Graybar" / "Graybar Inc." 오타 하나로 거래처별 발주 집계가 갈라진다.
        gsRun('api_getVendorList', [], []).then(function(vendors) {
          var dl = root.querySelector('#pe-vendor-options');
          if (!dl || !Array.isArray(vendors)) return;
          dl.innerHTML = vendors.map(function(v) {
            var name = v && v.name ? String(v.name) : '';
            return name ? '<option value="' + wbsEsc(name) + '">' + wbsEsc(v.category && v.category !== '-' ? v.category : '') + '</option>' : '';
          }).join('');
        }).catch(function() {});

        // 발주 계약 연결 — 계약을 걸어야 "이 계약으로 얼마나 샀나"(계약 대비 발주
        // 누계)가 나온다. 목록은 list 응답에 함께 온 발주(payable)·상호 계약이다.
        (function() {
          var sel = root.querySelector('#pe-contract');
          var sumEl = root.querySelector('#pe-contract-sum');
          var contracts = (window._wbsProcure && window._wbsProcure.contracts) || [];
          contracts.forEach(function(c) {
            var opt = document.createElement('option');
            opt.value = c.id;
            opt.textContent = c.label + (c.vendor ? ' — ' + c.vendor : '');
            if (it.contractId === c.id) opt.selected = true;
            sel.appendChild(opt);
          });
          function showSum() {
            var c = contracts.filter(function(x){ return String(x.id) === sel.value; })[0];
            if (!c) { sumEl.textContent = ''; return; }
            var parts = ['이 계약 발주 누계 ' + (c.poTotal || 0).toLocaleString()];
            if (c.amount != null) {
              parts.push('계약 금액 ' + c.amount.toLocaleString() + (c.currency ? ' ' + c.currency : ''));
              parts.push((c.remaining != null && c.remaining < 0 ? '⚠ 초과 ' : '잔여 ') + Math.abs(c.remaining != null ? c.remaining : 0).toLocaleString());
            }
            sumEl.innerHTML = parts.join(' · ');
            if (c.remaining != null && c.remaining < 0) sumEl.style.color = '#ef4444'; else sumEl.style.color = 'var(--text-tertiary)';
          }
          sel.addEventListener('change', showSum);
          showSum();
        })();

        // 품목 마스터 연결 — 이름을 다시 서술하는 대신 등록된 품목을 고른다.
        // 저장 시 이름→id 로 바꿔 보내므로 표준단가 대비 실발주 비교의 근거가 된다.
        var itemNameToId = {};
        gsRun('api_getItemMaster', [], { items: [] }).then(function(res) {
          var dl = root.querySelector('#pe-item-options');
          var items = (res && Array.isArray(res.items)) ? res.items : [];
          if (!dl || !items.length) return;
          dl.innerHTML = items.map(function(i) {
            if (!i || !i.name) return '';
            itemNameToId[String(i.name)] = i.id;
            var hint = [i.category, i.unit, (i.standardCost != null ? '$' + i.standardCost : '')].filter(Boolean).join(' · ');
            return '<option value="' + wbsEsc(String(i.name)) + '">' + wbsEsc(hint) + '</option>';
          }).join('');
        }).catch(function() {});

        // 발주서/서류 AI 분석 — 업로드 → 추출·단계 판정 → 폼 자동 채움(사람 확인 후 저장).
        var pendingFile = null;
        root.querySelector('#pe-analyze').addEventListener('click', async function(){
          var input = root.querySelector('#pe-aifile');
          if (!input.files || !input.files[0]) { alert('분석할 서류 파일을 선택하세요.'); return; }
          var btn = this; btn.disabled = true; var old = btn.innerHTML; btn.innerHTML = '<i class="ph ph-circle-notch"></i> 분석 중...';
          var resEl = root.querySelector('#pe-ai-result');
          resEl.innerHTML = '<span style="color:var(--text-tertiary)">AI가 서류를 읽는 중…</span>';
          try {
            var tokenEl = document.querySelector('meta[name="csrf-token"]');
            var fd = new FormData(); fd.append('file', input.files[0]); fd.append('siteId', it.siteId || '');
            var res = await fetch('/procurement-api/analyze', { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-TOKEN': tokenEl ? tokenEl.getAttribute('content') : '', 'Accept': 'application/json' }, body: fd });
            var json = await res.json();
            if (!json || !json.success) { resEl.innerHTML = '<span style="color:var(--status-danger)">분석 실패: ' + wbsEsc((json && (json.error || json.message)) || ('HTTP ' + res.status)) + '</span>'; btn.disabled = false; btn.innerHTML = old; return; }
            var d = json.data || {};
            pendingFile = json.file || null;
            if (d.stage) root.querySelector('#pe-status').value = d.stage;
            if (d.vendor) root.querySelector('#pe-vendor').value = d.vendor;
            if (d.po_no) root.querySelector('#pe-pono').value = d.po_no;
            if (d.order_date) root.querySelector('#pe-ordered').value = d.order_date;
            if (d.eta) root.querySelector('#pe-eta').value = d.eta;
            if (d.amount != null) root.querySelector('#pe-amount').value = d.amount;
            if (d.currency) root.querySelector('#pe-currency').value = d.currency;
            var noteEl = root.querySelector('#pe-note');
            if ((d.item_summary || d.summary) && !noteEl.value.trim()) noteEl.value = (d.item_summary || d.summary);
            var kindLabel = { purchase_order: '발주서', shipping: '선적서', customs: '통관서류', delivery: '납품확인서', production: '생산', invoice: '인보이스', quote: '견적서', other: '기타 서류' }[d.doc_kind] || d.doc_kind || '서류';
            resEl.innerHTML = '<span style="color:#10b981"><i class="ph ph-check-circle"></i> ' + wbsEsc(kindLabel) + ' 인식' + (d.stage ? ' → 단계: <b>' + wbsEsc(d.stage) + '</b>' : ' (단계 변경 없음)') + '. 값 확인 후 저장하세요.' + (pendingFile ? ' <i class="ph ph-paperclip"></i> ' + wbsEsc(pendingFile.name) : '') + '</span>';
          } catch (e) { resEl.innerHTML = '<span style="color:var(--status-danger)">분석 중 오류가 발생했습니다.</span>'; }
          btn.disabled = false; btn.innerHTML = old;
        });

        root.querySelector('#pe-save').addEventListener('click', async function(){
          var itemText = (root.querySelector('#pe-item') ? root.querySelector('#pe-item').value.trim() : '');
          var patch = {
            status: root.querySelector('#pe-status').value,
            item_id: itemNameToId[itemText] || '',
            contract_id: root.querySelector('#pe-contract').value,
            vendor: root.querySelector('#pe-vendor').value.trim(),
            po_no: root.querySelector('#pe-pono').value.trim(),
            ordered_on: root.querySelector('#pe-ordered').value,
            eta: root.querySelector('#pe-eta').value,
            amount: root.querySelector('#pe-amount').value,
            currency: root.querySelector('#pe-currency').value.trim(),
            note: root.querySelector('#pe-note').value
          };
          if (pendingFile) { patch.document_disk = pendingFile.disk; patch.document_path = pendingFile.path; patch.document_name = pendingFile.name; }
          var btn = this; btn.disabled = true;
          var r = await window.API.updateProcurement(window.WBS_CURRENT_PROJECT, wbsCode, patch);
          if (!r || !r.success) { alert('저장 실패: ' + ((r && r.error) || '오류')); btn.disabled = false; return; }
          close();
          await wbsReloadProcurement();
          if (r.financeWarning) alert(r.financeWarning);
          else if (window.showToast) window.showToast('조달 정보를 저장했습니다.', 'success');
        });
      };

      function wbsProgressBar(pct, color, width) {
        var p = Math.max(0, Math.min(100, Number(pct) || 0));
        return '<div style="display:flex;align-items:center;gap:8px;min-width:' + (width || 110) + 'px">' +
          '<div style="flex:1;height:6px;background:var(--bg-base);border-radius:3px;overflow:hidden"><div style="height:100%;width:' + p + '%;background:' + color + ';border-radius:3px"></div></div>' +
          '<span class="cell-mono" style="font-size:11px;color:var(--text-secondary);min-width:34px;text-align:right">' + p + '%</span></div>';
      }

      function wbsHeaderHtml(projOptions) {
        // 머리에는 매일 쓰는 것만 — 프로젝트 선택과 새로고침. 셋업·파괴적 작업
        // (AI 분석, 공정표 교체 — TBM 서명까지 지운다, 메뉴얼 폴더)은 ⚙ 뒤로 숨긴다.
        // 매일 보는 화면에서 위험한 버튼이 손 닿는 곳에 있으면 언젠가 눌린다.
        return '<div class="header-section"><div>' +
          '<h1 class="page-title"><i class="ph ph-tree-structure" style="color:#7c3aed"></i> 공정 관리</h1>' +
          '<p class="page-subtitle">오늘 할 일 → 공정표 → 숫자 3개. 보고는 K-TALK 현장 상황실에 쓰면 AI 가 반영을 제안합니다.</p>' +
          '</div>' +
          '<div class="action-row" style="gap:8px">' +
          (projOptions
            ? '<select id="wbs-project-select" onchange="window.changeWbsProject(this.value)" style="background:var(--bg-base);border:1px solid var(--border-default);color:var(--text-primary);padding:8px 12px;border-radius:8px;font-size:13px;font-weight:600;cursor:pointer;max-width:280px">' + projOptions + '</select>'
            : '') +
          '<button class="btn-secondary" onclick="window.refreshWbs()" title="프로젝트 목록/공정 데이터 새로고침"><i class="ph ph-arrows-clockwise"></i></button>' +
          '<details style="position:relative"><summary class="btn-secondary" style="list-style:none;cursor:pointer" title="공정표 설정"><i class="ph ph-gear-six"></i></summary>' +
          '<div style="position:absolute;right:0;top:calc(100% + 6px);z-index:40;background:var(--bg-panel);border:1px solid var(--border-strong);border-radius:10px;padding:8px;display:flex;flex-direction:column;gap:6px;min-width:190px;box-shadow:0 8px 24px rgba(0,0,0,0.25)">' +
          '<button class="btn-secondary" style="justify-content:flex-start" onclick="window.runWbsAiAnalysis()"><i class="ph ph-robot"></i> AI 메뉴얼 분석</button>' +
          '<button class="btn-secondary" style="justify-content:flex-start" onclick="window.openWbsScheduleReplace()" title="엑셀 공정표로 갈아끼우기 — 기존 진행 기록이 교체됩니다"><i class="ph ph-microsoft-excel-logo"></i> 공정표 교체</button>' +
          '<button class="btn-secondary" style="justify-content:flex-start" onclick="window.openWbsManualFolder()"><i class="ph ph-folder-open"></i> 메뉴얼 폴더</button>' +
          '<button class="btn-secondary" style="justify-content:flex-start" onclick="window.openGuestLinkModal()" title="손님(발주처)이 로그인 없이 공정 현황만 보는 링크"><i class="ph ph-link"></i> 손님 링크</button>' +
          '</div></details>' +
          '</div></div>';
      }

      // 프로젝트가 하나도 없을 때 — 새 프로젝트 시작 온보딩.
      function wbsNoProjectsHtml() {
        return '<div class="panel"><div class="panel-body" style="padding:56px 24px;text-align:center">' +
          '<i class="ph ph-buildings" style="font-size:52px;color:var(--text-tertiary)"></i>' +
          '<div style="font-size:18px;font-weight:700;color:var(--text-primary);margin:14px 0 6px">등록된 프로젝트가 없습니다</div>' +
          '<div style="font-size:13px;color:var(--text-secondary);margin-bottom:28px">새 프로젝트를 시작하려면 아래 순서대로 진행하세요.</div>' +
          '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;max-width:860px;margin:0 auto;text-align:left">' +
          wbsOnboardStep(1, 'ph-buildings', '프로젝트 등록', '관리자 → 현장 / PROJECT 관리에서 프로젝트를 등록하면 이 화면의 드롭다운에 나타납니다.', '<button class="btn-secondary" style="margin-top:10px" onclick="window.open(\'/admin\',\'_blank\')"><i class="ph ph-arrow-square-out"></i> 관리자 열기</button>') +
          wbsOnboardStep(2, 'ph-file-pdf', '매뉴얼 업로드', '설치 매뉴얼/시방서 PDF 를 WBS_MANUAL / 01_처리대기 폴더에 업로드합니다.', '<button class="btn-secondary" style="margin-top:10px" onclick="window.openWbsManualFolder()"><i class="ph ph-folder-open"></i> 메뉴얼 폴더</button>') +
          wbsOnboardStep(3, 'ph-robot', 'AI 메뉴얼 분석', 'AI 가 매뉴얼을 분석해 Stage / Task / SubTask 공정 트리를 자동 생성합니다.', '') +
          '</div></div></div>';
      }

      // WBS 는 존재하지만 현재 선택된 현장(site) 스코프 밖에 있을 때 — 파괴적 재생성 유도 금지.
      function wbsSiteScopedHtml(projectId, total) {
        return '<div class="panel"><div class="panel-body" style="padding:48px 24px;text-align:center">' +
          '<i class="ph ph-map-pin-line" style="font-size:48px;color:#f59e0b"></i>' +
          '<div style="font-size:16px;font-weight:700;color:var(--text-primary);margin:12px 0 6px">' + wbsEsc(projectId) + ' — 현재 현장 범위에 표시할 공정이 없습니다</div>' +
          '<div style="font-size:13px;color:var(--text-secondary);line-height:1.7">이 프로젝트에는 SubTask ' + total + '건의 WBS 가 있지만, 상단에서 선택한 현장 범위 밖에 있습니다.<br>' +
          '상단 <strong>현장 선택을 Global</strong> 로 바꾸거나, 해당 WBS 가 속한 현장을 선택하세요.</div>' +
          '</div></div>';
      }

      // 프로젝트는 있으나 WBS 가 아직 없을 때.
      function wbsEmptyTreeHtml(projectId) {
        return '<div class="panel"><div class="panel-body" style="padding:56px 24px;text-align:center">' +
          '<i class="ph ph-tree-structure" style="font-size:52px;color:#7c3aed"></i>' +
          '<div style="font-size:18px;font-weight:700;color:var(--text-primary);margin:14px 0 6px">' + wbsEsc(projectId) + ' — 아직 생성된 공정(WBS)이 없습니다</div>' +
          '<div style="font-size:13px;color:var(--text-secondary);margin-bottom:28px">매뉴얼을 업로드하고 AI 분석을 실행하면 공정 트리가 자동으로 만들어집니다.</div>' +
          '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;max-width:640px;margin:0 auto;text-align:left">' +
          wbsOnboardStep(1, 'ph-file-pdf', '매뉴얼 업로드', 'WBS_MANUAL / 01_처리대기 폴더에 설치 매뉴얼/시방서 PDF 를 업로드합니다.', '<button class="btn-secondary" style="margin-top:10px" onclick="window.openWbsManualFolder()"><i class="ph ph-folder-open"></i> 메뉴얼 폴더</button>') +
          wbsOnboardStep(2, 'ph-robot', 'AI 메뉴얼 분석 실행', 'Stage / Task / SubTask 3단계 계층과 협력사 · EHS · 공수가 자동 분류됩니다.', '<button class="btn-primary" style="margin-top:10px;background:linear-gradient(135deg,#7c3aed,#2563eb);border:none" onclick="window.runWbsAiAnalysis()"><i class="ph ph-robot"></i> AI 메뉴얼 분석</button>') +
          '</div></div></div>';
      }

      function wbsOnboardStep(no, icon, title, desc, actionHtml) {
        return '<div style="background:var(--bg-base);border:1px solid var(--border-default);border-radius:10px;padding:16px">' +
          '<div style="display:flex;align-items:center;gap:10px;margin-bottom:8px">' +
          '<span style="width:22px;height:22px;border-radius:50%;background:rgba(124,58,237,0.18);color:#a78bfa;font-size:12px;font-weight:800;display:inline-flex;align-items:center;justify-content:center">' + no + '</span>' +
          '<i class="ph ' + icon + '" style="font-size:18px;color:#a78bfa"></i>' +
          '<span style="font-size:13px;font-weight:700;color:var(--text-primary)">' + title + '</span></div>' +
          '<div style="font-size:12px;color:var(--text-secondary);line-height:1.6">' + desc + '</div>' + actionHtml +
          '</div>';
      }

      // 렌더 세대 토큰 — 프로젝트/현장을 빠르게 전환할 때 늦게 도착한 응답이 화면을 덮어쓰지 않게 한다.
      var _wbsRenderGen = 0;

      // ===== 공정표(간트) — 날짜 축 위에 모든 액티비티를 ES~EF 막대로, 날짜 클릭 시 그날 작업 =====
      var WBS_DAY_PX = 26;              // 하루 폭(px)
      var WBS_GANTT_LABEL_W = 300;      // 좌측 고정 라벨 폭(px)
      var WBS_WD = ['일', '월', '화', '수', '목', '금', '토'];
      var WBS_TRADE_COLORS = { GC: '#64748b', ELEC: '#f59e0b', PLUMB: '#3b82f6', MECH: '#06b6d4', FIRE: '#ef4444', FRAME: '#8b5cf6', DEMO: '#a16207', DOOR: '#0ea5e9', PAINT: '#ec4899', CEIL: '#14b8a6', TILE: '#10b981', MILL: '#d97706', FLOOR: '#84cc16', SPEC: '#6366f1', INSP: '#94a3b8', LV: '#22d3ee', DRY: '#0891b2', PE: '#64748b' };
      function wbsTradeColor(t) { if (!t) return '#7c3aed'; var k = String(t).toUpperCase().trim(); return WBS_TRADE_COLORS[k] || '#7c3aed'; }
      // 공종 코드는 저장용, 화면에는 한국어 — ELEC 을 읽을 수 있는 사람만 쓰는 화면이 아니다.
      var WBS_TRADE_LABELS = { GC: '종합', ELEC: '전기', PLUMB: '배관', MECH: '기계', FIRE: '소방', FRAME: '골조', DEMO: '철거', DOOR: '창호', PAINT: '도장', CEIL: '천장', TILE: '타일', MILL: '가구', FLOOR: '바닥', SPEC: '특수', INSP: '검사', LV: '약전', DRY: '건식벽', PE: '설계' };
      function wbsTradeLabel(t) { if (!t) return '-'; var k = String(t).toUpperCase().trim(); return WBS_TRADE_LABELS[k] || t; }
      function wbsPD(s) { if (!s) return null; var p = String(s).split('-'); if (p.length !== 3) return null; var d = new Date(Date.UTC(+p[0], +p[1] - 1, +p[2])); return isNaN(d.getTime()) ? null : d; }
      function wbsDaysBetween(a, b) { return Math.round((b.getTime() - a.getTime()) / 86400000); }
      function wbsAddDays(d, n) { return new Date(d.getTime() + n * 86400000); }
      function wbsISOdate(d) { return d.toISOString().slice(0, 10); }
      function wbsWeekdayNum(d) { return d.getUTCDay(); }
      function wbsTodayISO() { return new Date().toISOString().slice(0, 10); }

      // 간트 범례 — 화면에 실제로 있는 공종만, 한글 이름으로. "공종색" 이라는
      // 설명 한 칸은 아무것도 설명하지 못했다.
      function wbsGanttTradeLegend(tree) {
        var seen = {};
        (tree || []).forEach(function(st) { (st.tasks || []).forEach(function(t) { (t.sub_tasks || []).forEach(function(su) {
          if (su.trade) seen[String(su.trade).toUpperCase().trim()] = true;
        }); }); });
        return Object.keys(seen).slice(0, 8).map(function(k) {
          return '<span style="display:inline-flex;align-items:center;gap:4px"><span style="width:14px;height:8px;background:' + wbsTradeColor(k) + ';border-radius:2px"></span>' + wbsEsc(wbsTradeLabel(k)) + '</span>';
        }).join('') || '';
      }

      // tree(stages > tasks > sub_tasks) → 간트 공정표 HTML.
      function wbsGanttPanel(tree, projectId) {
        var acts = [];
        (tree || []).forEach(function(stage) {
          (stage.tasks || []).forEach(function(task) {
            (task.sub_tasks || []).forEach(function(sub) { acts.push(sub); });
          });
        });
        var minD = null, maxD = null;
        acts.forEach(function(sub) {
          var s = wbsPD(sub.plannedStart), e = wbsPD(sub.plannedEnd) || s;
          if (s) { if (!minD || s < minD) minD = s; if (!maxD || s > maxD) maxD = s; }
          if (e) { if (!maxD || e > maxD) maxD = e; }
        });
        if (!minD || !maxD) {
          return '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-calendar-blank"></i> 공정표 (간트)</div></div>' +
            '<div class="panel-body" style="padding:28px;text-align:center;color:var(--text-tertiary);font-size:13px">시작·종료 예정일이 있는 작업이 없어 공정표를 그릴 수 없습니다.<br>CPM을 다시 임포트하거나 작업 편집에서 예정일을 입력하세요.</div></div>';
        }
        var totalDays = wbsDaysBetween(minD, maxD) + 1;
        var trackW = totalDays * WBS_DAY_PX;
        var todayISO = wbsTodayISO(), todayD = wbsPD(todayISO);
        var todayOff = (todayD && todayD >= minD && todayD <= maxD) ? wbsDaysBetween(minD, todayD) : null;

        // 헤더: 월 구간 + 일자(클릭 가능, 일요일/오늘 강조).
        var months = [], dayCells = '';
        for (var i = 0; i < totalDays; i++) {
          var d = wbsAddDays(minD, i);
          var iso = wbsISOdate(d), wd = wbsWeekdayNum(d), dn = d.getUTCDate();
          var isSun = (wd === 0), isSat = (wd === 6), isToday = (iso === todayISO);
          var mkey = d.getUTCFullYear() + '.' + (d.getUTCMonth() + 1);
          if (months.length === 0 || months[months.length - 1].key !== mkey) months.push({ key: mkey, count: 1 });
          else months[months.length - 1].count++;
          var cellBg = isToday ? 'background:rgba(124,58,237,0.28);color:#a78bfa;font-weight:700;' : isSun ? 'background:rgba(239,68,68,0.10);color:#ef8a8a;' : isSat ? 'background:rgba(148,163,184,0.10);color:var(--text-tertiary);' : 'color:var(--text-tertiary);';
          dayCells += '<div onclick="window.showWbsDayWork(\'' + iso + '\')" title="' + iso + ' (' + WBS_WD[wd] + ') — 클릭: 그날 작업" style="width:' + WBS_DAY_PX + 'px;flex:none;box-sizing:border-box;text-align:center;font-size:9px;line-height:1.15;padding:3px 0;cursor:pointer;border-left:1px solid var(--border-subtle);' + cellBg + '">' + dn + '</div>';
        }
        var monthsHtml = months.map(function(m) { return '<div style="width:' + (m.count * WBS_DAY_PX) + 'px;flex:none;box-sizing:border-box;text-align:center;font-size:10px;font-weight:700;color:var(--text-secondary);border-left:1px solid var(--border-default);padding:3px 0">' + m.key + '</div>'; }).join('');

        // 행: Stage 구분 + 액티비티(시작일 정렬) 막대.
        var rowsHtml = '';
        (tree || []).forEach(function(stage, sIdx) {
          var subs = [];
          (stage.tasks || []).forEach(function(task) { (task.sub_tasks || []).forEach(function(sub) { subs.push(sub); }); });
          if (subs.length === 0) return;
          subs.sort(function(a, b) { return String(a.plannedStart || '9999').localeCompare(String(b.plannedStart || '9999')) || String(a.activity_id || '').localeCompare(String(b.activity_id || '')); });
          rowsHtml += '<div style="display:flex;align-items:stretch;background:var(--bg-surface-elevated);border-top:1px solid var(--border-default)">' +
            '<div style="width:' + WBS_GANTT_LABEL_W + 'px;flex:none;position:sticky;left:0;z-index:3;background:var(--bg-surface-elevated);padding:6px 12px;font-size:12px;font-weight:700;color:#a78bfa;border-right:1px solid var(--border-default);white-space:nowrap;overflow:hidden;text-overflow:ellipsis">STAGE ' + wbsEsc(stage.stage_no || sIdx + 1) + ' · ' + wbsEsc(stage.stage_name || '') + '</div>' +
            '<div style="width:' + trackW + 'px;flex:none"></div></div>';
          subs.forEach(function(sub) {
            var s = wbsPD(sub.plannedStart), e = wbsPD(sub.plannedEnd) || s;
            var barHtml = '';
            if (s) {
              var off = wbsDaysBetween(minD, s), dur = wbsDaysBetween(s, e) + 1;
              var left = off * WBS_DAY_PX, w = Math.max(dur * WBS_DAY_PX, 6);
              var color = sub.isCritical ? '#ef4444' : wbsTradeColor(sub.trade);
              var done = sub.status === '완료';
              var prog = Math.max(0, Math.min(100, parseInt(sub.progress, 10) || 0));
              var label = (w > 54 ? wbsEsc(sub.sub_name || '') : '');
              barHtml = '<div onclick="window.openWbsEditModal(\'' + wbsJsArg(sub.wbs_id) + '\')" title="' + wbsEsc((sub.activity_id ? sub.activity_id + ' · ' : '') + (sub.sub_name || '')) + ' (' + wbsEsc(sub.plannedStart || '') + '~' + wbsEsc(sub.plannedEnd || '') + ')' + (sub.crewText ? ' · ' + wbsEsc(sub.crewText) : '') + (sub.isCritical ? ' · 임계경로' : (sub.floatDays != null ? ' · 여유 ' + sub.floatDays + 'd' : '')) + '" ' +
                'style="position:absolute;left:' + left + 'px;top:4px;height:18px;width:' + w + 'px;background:' + color + ';opacity:' + (done ? '0.55' : '0.92') + ';border-radius:4px;cursor:pointer;overflow:hidden;display:flex;align-items:center;box-shadow:0 1px 2px rgba(0,0,0,0.25)">' +
                (prog > 0 && !done ? '<div style="position:absolute;left:0;top:0;bottom:0;width:' + prog + '%;background:rgba(255,255,255,0.25)"></div>' : '') +
                (done ? '<i class="ph ph-check" style="color:#fff;font-size:11px;margin:0 3px;position:relative"></i>' : '') +
                (label ? '<span style="position:relative;color:#fff;font-size:10px;font-weight:600;white-space:nowrap;padding:0 5px;text-shadow:0 1px 1px rgba(0,0,0,0.4)">' + label + '</span>' : '') +
                '</div>';
            }
            var critDot = sub.isCritical ? '<span style="color:#ef4444;margin-right:3px">★</span>' : '';
            rowsHtml += '<div style="display:flex;align-items:stretch;border-top:1px solid var(--border-subtle)">' +
              '<div style="width:' + WBS_GANTT_LABEL_W + 'px;flex:none;position:sticky;left:0;z-index:2;background:var(--bg-panel);padding:4px 12px;border-right:1px solid var(--border-default);display:flex;align-items:center;gap:6px;overflow:hidden">' +
                '<span class="cell-mono" style="font-size:9px;color:var(--text-tertiary);flex:none;width:46px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="' + wbsEsc(sub.activity_id || '') + '">' + wbsEsc(sub.activity_id || '') + '</span>' +
                '<span onclick="window.openWbsEditModal(\'' + wbsJsArg(sub.wbs_id) + '\')" style="font-size:12px;color:var(--text-primary);cursor:pointer;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;flex:1;min-width:0" title="' + wbsEsc(sub.sub_name || '') + '">' + critDot + wbsEsc(sub.sub_name || '') + '</span>' +
                '<span style="font-size:9px;font-weight:700;color:' + wbsTradeColor(sub.trade) + ';flex:none">' + wbsEsc(sub.trade ? wbsTradeLabel(sub.trade) : '') + '</span>' +
              '</div>' +
              '<div style="width:' + trackW + 'px;flex:none;position:relative;height:26px">' + barHtml + '</div>' +
            '</div>';
          });
        });

        var todayLine = todayOff !== null ? '<div style="position:absolute;top:0;bottom:0;left:' + (WBS_GANTT_LABEL_W + todayOff * WBS_DAY_PX) + 'px;width:2px;background:#7c3aed;opacity:0.7;z-index:4;pointer-events:none"></div>' : '';

        return '<div class="panel">' +
          '<div class="panel-header"><div class="panel-title"><i class="ph ph-chart-bar-horizontal"></i> 공정표 (간트) — ' + wbsEsc(projectId) + '</div>' +
          '<div style="display:flex;align-items:center;gap:12px;font-size:11px;color:var(--text-tertiary);flex-wrap:wrap">' +
            '<span style="display:inline-flex;align-items:center;gap:4px"><span style="width:14px;height:8px;background:#ef4444;border-radius:2px"></span>임계경로</span>' +
            wbsGanttTradeLegend(tree) +
            '<span style="display:inline-flex;align-items:center;gap:4px"><span style="width:2px;height:12px;background:#7c3aed"></span>오늘</span>' +
            '<span><i class="ph ph-cursor-click"></i> 날짜 클릭 = 그날 작업</span>' +
          '</div></div>' +
          '<div class="panel-body" style="padding:0;overflow-x:auto;overflow-y:hidden">' +
            '<div style="position:relative;width:' + (WBS_GANTT_LABEL_W + trackW) + 'px">' +
              '<div style="display:flex;position:sticky;top:0;z-index:5;background:var(--bg-panel);border-bottom:1px solid var(--border-default)">' +
                '<div style="width:' + WBS_GANTT_LABEL_W + 'px;flex:none;position:sticky;left:0;z-index:6;background:var(--bg-panel);border-right:1px solid var(--border-default)"></div>' +
                '<div style="display:flex">' + monthsHtml + '</div>' +
              '</div>' +
              '<div style="display:flex;position:sticky;top:0;z-index:5;background:var(--bg-panel);border-bottom:1px solid var(--border-default)">' +
                '<div style="width:' + WBS_GANTT_LABEL_W + 'px;flex:none;position:sticky;left:0;z-index:6;background:var(--bg-panel);border-right:1px solid var(--border-default);font-size:10px;color:var(--text-tertiary);display:flex;align-items:center;padding:0 12px">작업 ' + acts.length + '개</div>' +
                '<div style="display:flex">' + dayCells + '</div>' +
              '</div>' +
              rowsHtml + todayLine +
            '</div>' +
          '</div></div>';
      }

      // 특정 날짜에 진행 중인 작업 목록 + 계획 인원 합계 (간트 날짜 클릭 시).
      window.showWbsDayWork = function(iso) {
        var idx = window._wbsSubIndex || {};
        var items = Object.keys(idx).map(function(k) { return idx[k]; }).filter(function(s) {
          if (!s.plannedStart) return false;
          var e = s.plannedEnd || s.plannedStart;
          return s.plannedStart <= iso && iso <= e;
        });
        items.sort(function(a, b) { return (b.isCritical ? 1 : 0) - (a.isCritical ? 1 : 0) || String(a.trade || '').localeCompare(String(b.trade || '')) || String(a.activity_id || '').localeCompare(String(b.activity_id || '')); });
        var crewSum = 0, critN = 0;
        items.forEach(function(s) { crewSum += parseFloat(s.crewSize) || 0; if (s.isCritical) critN++; });
        var d = wbsPD(iso), wd = d ? WBS_WD[wbsWeekdayNum(d)] : '';
        var rows = items.length ? items.map(function(s) {
          var color = s.isCritical ? '#ef4444' : wbsTradeColor(s.trade);
          return '<div onclick="window.openWbsEditModal(\'' + wbsJsArg(s.wbs_id) + '\')" style="display:grid;grid-template-columns:42px 1fr auto;gap:10px;align-items:center;padding:8px 10px;border-radius:6px;border-left:3px solid ' + color + ';background:var(--bg-base);margin-bottom:6px;cursor:pointer">' +
            '<span class="cell-mono" style="font-size:10px;color:var(--text-tertiary)">' + wbsEsc(s.activity_id || '') + '</span>' +
            '<span style="min-width:0"><span style="font-size:13px;color:var(--text-primary);display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' + (s.isCritical ? '<span style="color:#ef4444">★ </span>' : '') + wbsEsc(s.sub_name || '') + '</span>' +
              '<span style="font-size:11px;color:var(--text-tertiary)">' + wbsEsc(s.trade || '') + (s.company ? ' · ' + wbsEsc(s.company) : ' · 미배정') + (s.crewText ? ' · ' + wbsEsc(s.crewText) : '') + '</span></span>' +
            '<span class="cell-mono" style="font-size:10px;color:var(--text-secondary);text-align:right;white-space:nowrap">' + wbsEsc(s.plannedStart || '') + '<br>~ ' + wbsEsc(s.plannedEnd || '') + '</span>' +
          '</div>';
        }).join('') : '<div style="text-align:center;color:var(--text-tertiary);padding:28px;font-size:13px">이 날짜에 예정된 작업이 없습니다.</div>';

        var modal = document.createElement('div');
        modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.7);z-index:10000;display:flex;align-items:center;justify-content:center';
        modal.innerHTML = '<div style="background:var(--bg-panel);border:1px solid var(--border-default);border-radius:14px;padding:22px;width:560px;max-width:92vw;max-height:82vh;display:flex;flex-direction:column">' +
          '<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px">' +
            '<h3 style="margin:0;display:flex;align-items:center;gap:8px;font-size:16px;color:var(--text-primary)"><i class="ph ph-calendar-check" style="color:#7c3aed"></i> ' + wbsEsc(iso) + ' (' + wd + ')</h3>' +
            '<button id="wbs-day-close" style="background:none;border:none;color:var(--text-tertiary);font-size:22px;cursor:pointer;line-height:1">&times;</button></div>' +
          '<div style="display:flex;gap:18px;font-size:12px;color:var(--text-secondary);margin-bottom:14px">' +
            '<span>진행 작업 <b style="color:var(--text-primary);font-size:15px">' + items.length + '</b> 개</span>' +
            '<span>계획 인원 <b style="color:#7c3aed;font-size:15px">' + crewSum + '</b> 명</span>' +
            '<span>임계 <b style="color:#ef4444;font-size:15px">' + critN + '</b> 건</span></div>' +
          '<div style="overflow-y:auto;flex:1">' + rows + '</div></div>';
        document.body.appendChild(modal);
        var close = function() { modal.remove(); };
        modal.querySelector('#wbs-day-close').addEventListener('click', close);
        modal.addEventListener('click', function(e) { if (e.target === modal) close(); });
      };

      // 공정표(간트) / 상세(트리) 뷰 전환 — 재조회 없이 표시만 토글.
      window.setWbsView = function(mode) {
        window._wbsViewMode = mode;
        var g = document.getElementById('wbs-view-gantt'), t = document.getElementById('wbs-view-tree');
        if (g) g.style.display = (mode === 'gantt' ? '' : 'none');
        if (t) t.style.display = (mode === 'tree' ? '' : 'none');
        [['wbs-view-gantt-btn', 'gantt'], ['wbs-view-tree-btn', 'tree']].forEach(function(p) {
          var btn = document.getElementById(p[0]); if (!btn) return;
          var active = (p[1] === mode);
          btn.style.background = active ? '#7c3aed' : 'transparent';
          btn.style.color = active ? '#fff' : 'var(--text-secondary)';
        });
      };

      // ═══════════════════════ 현장 상황실 (Ops Room) ═══════════════════════
      // 형식 없이 올린 글·카톡 붙여넣기를 AI 가 읽고 "공정 반영 제안"으로 바꾼다.
      function opsEsc(v) {
        return String(v === null || v === undefined ? '' : v)
          .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
      }

      var OPS_CAT = {
        progress:    { label: '작업 마감·진행', color: '#22c55e', icon: 'ph-flag-checkered' },
        plan:        { label: '작업 계획',     color: '#3b82f6', icon: 'ph-calendar-plus' },
        procurement: { label: '자재·조달',     color: '#ea580c', icon: 'ph-package' },
        labor:       { label: '인력·출역',     color: '#a855f7', icon: 'ph-users-three' },
        expense:     { label: '지출·영수증',   color: '#16a34a', icon: 'ph-receipt' },
        issue:       { label: '이슈·안전',     color: '#ef4444', icon: 'ph-warning-circle' },
        inspection:  { label: '검사·검측',     color: '#0ea5e9', icon: 'ph-magnifying-glass' },
        request:     { label: '지시·요청',     color: '#f59e0b', icon: 'ph-hand-pointing' },
        approval:    { label: '승인',          color: '#0d9488', icon: 'ph-seal-check' },
        decision:    { label: '의사결정',      color: '#7c3aed', icon: 'ph-scales' },
        todo:        { label: '준비·조치',     color: '#64748b', icon: 'ph-check-square' },
        installation:{ label: '설치 기성',     color: '#10b981', icon: 'ph-hammer' },
        noise:       { label: '잡담',          color: '#94a3b8', icon: 'ph-chat-dots' }
      };

      // ── 상황실 그리기 도구
      // 카테고리를 두 글자로 — 카드 한 줄에 «작업 마감·진행» 같은 긴 이름이 서면 요약이 밀려난다.
      var OPS_SHORT = {
        progress: '진행', plan: '계획', procurement: '자재', labor: '인원', expense: '지출', issue: '이슈',
        inspection: '검사', request: '지시', approval: '승인', decision: '결정', todo: '준비',
        submittal: '제출물', billing: '청구', installation: '설치', permit: '허가', hr: '인사', admin: '사무', noise: '잡담'
      };
      var OPS_TRADE_COLOR = { '전기': '#f59e0b', '배관': '#0ea5e9', '기계': '#6366f1', '소방': '#ef4444', '건축': '#22c55e', '토목': '#a16207', '주방': '#ec4899', '구조': '#64748b' };

      function opsEnsureCss() {
        if (document.getElementById('ops-css')) return;
        var st = document.createElement('style'); st.id = 'ops-css';
        st.textContent =
          '.ops-hide{display:none!important}.ops-two{display:grid;grid-template-columns:1fr 1fr;gap:14px}@media(max-width:860px){.ops-two{grid-template-columns:1fr}}' +
          '.ops-strip{margin-bottom:14px;border:1px solid rgba(239,68,68,.35);background:rgba(239,68,68,.06);border-radius:10px;padding:10px 14px}' +
          '.ops-strip .t{font-size:11px;font-weight:800;color:var(--status-danger);letter-spacing:.04em;margin-bottom:5px}' +
          '.ops-strip .l{display:flex;flex-wrap:wrap;gap:2px 8px;align-items:baseline;font-size:14px;padding:4px 0;cursor:pointer}' +
          '.ops-strip .l b{color:var(--text-primary);flex:0 1 auto} .ops-strip .l span{color:var(--text-tertiary);font-size:11.5px;white-space:nowrap} .ops-strip .l>span:first-child{flex-shrink:0}' +
          '.ops-tiles{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px}' +
          '.ops-tile{flex:1 1 120px;min-width:120px;max-width:200px;padding:9px 12px;border-radius:10px;border:1px solid var(--border-subtle);background:var(--bg-panel)}' +
          '.ops-tile.miss{border-color:rgba(245,158,11,.5);background:rgba(245,158,11,.07)}' +
          '.ops-tile .n{font-size:14px;font-weight:800;display:flex;align-items:center;gap:6px}' +
          '.ops-tile .n i{width:7px;height:7px;border-radius:50%;display:inline-block}' +
          '.ops-tile .s{font-size:12.5px;margin-top:3px;color:var(--text-secondary)} .ops-tile.miss .s{color:#b45309;font-weight:700}' +
          '.ops-tile .m{font-size:10.5px;color:var(--text-tertiary);margin-top:2px}' +
          '.ops-day{padding:7px 18px;font-size:11px;font-weight:800;color:var(--text-tertiary);background:var(--bg-base);border-bottom:1px solid var(--border-subtle);letter-spacing:.04em}' +
          '.ops-card{padding:13px 18px;border-bottom:1px solid var(--border-subtle)} .ops-card:last-child{border-bottom:0}' +
          '.ops-head{display:flex;align-items:baseline;gap:8px;flex-wrap:wrap;margin-bottom:8px}' +
          '.ops-who{font-size:15.5px;font-weight:800;color:var(--text-primary)}' +
          '.ops-trade{font-size:11px;font-weight:700;padding:1px 7px;border-radius:999px;color:#fff}' +
          '.ops-at{font-family:var(--font-mono,monospace);font-size:11.5px;color:var(--text-tertiary)}' +
          '.ops-src{font-size:11px;color:var(--text-tertiary)}' +
          '.ops-sum{margin-left:auto;font-size:11px;color:var(--text-tertiary);white-space:nowrap}' +
          '.ops-body{display:flex;gap:14px;align-items:flex-start}@media(max-width:640px){.ops-body{flex-direction:column}}' +
          '.ops-photos{display:grid;grid-template-columns:repeat(2,176px);gap:6px;flex-shrink:0}' +
          '.ops-photos.one{grid-template-columns:320px} .ops-photos.three{grid-template-columns:repeat(3,150px)} .ops-photos.four{grid-template-columns:repeat(2,176px)}@media(max-width:640px){.ops-photos,.ops-photos.three,.ops-photos.four{grid-template-columns:repeat(2,1fr);width:100%}.ops-photos.one{grid-template-columns:1fr;width:100%;max-width:340px}.ops-line{flex-wrap:wrap}.ops-text{flex:1 1 180px}.ops-act{width:100%;justify-content:flex-end;padding-left:56px}}' +
          '.ops-ph{position:relative;width:100%;aspect-ratio:4/3;border-radius:8px;overflow:hidden;background:var(--bg-base);border:1px solid var(--border-subtle);cursor:zoom-in}' +
          '.ops-site{font-size:11px;font-weight:700;padding:1px 7px;border-radius:999px;background:var(--bg-base);border:1px solid var(--border-subtle);color:var(--text-secondary)}' +
          '.ops-strip .q{flex-basis:100%;padding:0 0 3px 46px;font-size:12px;color:#b45309;white-space:normal}@media(max-width:640px){.ops-strip .q{padding-left:0}}' +
          '.ops-text .chg.big{border-color:#f59e0b;color:#b45309}' +
          '.ops-ph img{width:100%;height:100%;object-fit:cover;display:block}' +
          '.ops-ph .more{position:absolute;inset:0;background:rgba(0,0,0,.55);color:#fff;font-weight:800;font-size:16px;display:flex;align-items:center;justify-content:center}' +
          '.ops-lines{flex:1;min-width:0}' +
          '.ops-line{display:flex;align-items:baseline;gap:8px;padding:5px 0;border-bottom:1px dashed var(--border-subtle)} .ops-line:last-of-type{border-bottom:0}' +
          '.ops-dot{width:8px;height:8px;border-radius:50%;flex-shrink:0;position:relative;top:-1px}' +
          '.ops-cat{font-size:11.5px;font-weight:800;flex-shrink:0;width:40px;white-space:nowrap}' +
          '.ops-text{font-size:14.5px;color:var(--text-primary);flex:1;min-width:0;line-height:1.55}' +
          '.ops-text small{display:block;font-size:11.5px;color:#b45309;margin-top:2px}' +
          '.ops-text .chg{display:inline-block;font-size:11px;color:var(--text-secondary);background:var(--bg-base);border:1px solid var(--border-subtle);border-radius:5px;padding:0 6px;margin-left:6px}' +
          '.ops-act{display:flex;align-items:center;gap:4px;flex-shrink:0;margin-left:auto}.ops-state{flex-shrink:0;font-size:11px;font-weight:700;white-space:nowrap}' +
          '.ops-state.ok{color:#16a34a} .ops-state.need{color:#b45309} .ops-state.info{color:var(--text-tertiary);font-weight:500} .ops-state.fail{color:var(--status-danger)}' +
          '.ops-btn{font-size:11px;font-weight:700;padding:3px 9px;border-radius:6px;border:1px solid var(--brand-primary);background:var(--brand-primary);color:#fff;cursor:pointer;white-space:nowrap}' +
          '.ops-btn.ghost{background:transparent;color:var(--text-secondary);border-color:var(--border-subtle);margin-left:4px}' +
          '.ops-raw{margin-top:8px} .ops-raw summary{font-size:11px;color:var(--text-tertiary);cursor:pointer;user-select:none}' +
          '.ops-raw pre{white-space:pre-wrap;word-break:break-word;font-family:inherit;font-size:12px;color:var(--text-secondary);background:var(--bg-base);border:1px solid var(--border-subtle);border-radius:8px;padding:9px 11px;margin:6px 0 0;max-height:220px;overflow:auto}' +
          '.ops-empty{padding:34px 18px;text-align:center;color:var(--text-tertiary);font-size:13px;line-height:1.7}' +
          '.ops-anal{font-size:11.5px;color:var(--brand-primary);font-weight:700;animation:opsPulse 1.4s ease-in-out infinite}' +
          '@keyframes opsPulse{0%,100%{opacity:1}50%{opacity:.45}}' +
          '.ops-lightbox{position:fixed;inset:0;background:rgba(0,0,0,.86);z-index:9999;display:flex;align-items:center;justify-content:center;cursor:zoom-out}' +
          '.ops-lightbox img{max-width:94vw;max-height:92vh;border-radius:8px;box-shadow:0 20px 60px rgba(0,0,0,.6)}';
        document.head.appendChild(st);
      }

      window.opsTogglePaste = function () {
        var p = document.getElementById('ops-paste'); if (!p) return;
        p.classList.toggle('ops-hide');
        if (!p.classList.contains('ops-hide')) { var t = document.getElementById('ops-input'); if (t) t.focus(); }
      };

      window.opsCloseZoom = function () { var lb = document.getElementById('ops-lightbox'); if (lb) lb.classList.add('ops-hide'); };
      window.opsZoom = function (url) {
        var lb = document.getElementById('ops-lightbox'); if (!lb) return;
        lb.querySelector('img').src = url; lb.classList.remove('ops-hide');
      };

      // 막힘·이슈 띠 — 카드 안에 묻히면 저녁에야 본다. 맨 위에 한 줄씩.
      function opsIssuesStrip(issues) {
        var host = document.getElementById('ops-issues'); if (!host) return;
        if (!issues || !issues.length) { host.innerHTML = ''; return; }
        host.innerHTML = '<div class="ops-strip"><div class="t"><i class="ph ph-warning"></i> 지금 봐야 할 것 ' + issues.length + '건</div>' +
          issues.map(function (x) {
            var c = OPS_CAT[x.category] || OPS_CAT.issue;
            var all = !window.currentSiteId || window.currentSiteId === 'ALL';
            return '<div class="l" onclick="window.opsJump(' + x.batchId + ')">' +
              '<span style="color:' + (x.needsInput ? '#b45309' : c.color) + ';font-weight:800;font-size:11px">' + (x.needsInput ? '답 필요' : opsEsc(OPS_SHORT[x.category] || c.label)) + '</span>' +
              (all && x.site ? '<span class="ops-site">' + opsEsc(x.site) + '</span>' : '') +
              '<b>' + opsEsc(x.summary || '') + '</b>' +
              (x.targetName ? '<span>— ' + opsEsc(x.targetName) + '</span>' : '') +
              (x.by ? '<span>· ' + opsEsc(x.by) + '</span>' : '') +
              (x.conflict ? '<span style="color:var(--status-danger)">· 공정표와 충돌</span>' : '') +
              (x.needsInput && x.question ? '<span class="q">' + opsEsc(x.question) + '</span>' : '') + '</div>';
          }).join('') + '</div>';
      }
      window.opsJump = function (batchId) {
        var el = document.getElementById('ops-card-' + batchId);
        if (el) { el.scrollIntoView({ behavior: 'smooth', block: 'center' }); el.style.transition = 'background .6s'; el.style.background = 'rgba(59,130,246,.10)'; setTimeout(function () { el.style.background = ''; }, 1600); }
      };

      // 공종별 보고 현황 — «누가 냈고 누가 안 냈나» 가 현장을 한눈에 보는 첫 줄이다.
      window.opsLoadTrades = async function () {
        var host = document.getElementById('ops-trades'); if (!host) return;
        if (window.apiCache) delete window.apiCache['api_getTradeReportBoard[]'];
        var d = null;
        try { d = await gsRun('api_getTradeReportBoard', [], null); } catch (e) { d = null; }
        if (!host.isConnected) return;
        if (!d || !d.success) { host.innerHTML = ''; return; }
        if (d.noSite) { host.innerHTML = '<div style="margin-bottom:14px;font-size:12px;color:#b45309"><i class="ph ph-info"></i> 위에서 현장을 고르면 공종별 보고 현황이 보입니다.</div>'; return; }
        if (!d.rows || !d.rows.length) { host.innerHTML = ''; return; }
        host.innerHTML = '<div class="ops-tiles">' + d.rows.map(function (r) {
          var color = OPS_TRADE_COLOR[r.trade] || 'var(--brand-primary)';
          var ok = !!r.submitted;
          var status = ok ? '제출 ' + opsEsc(r.submittedAt || '') : (r.entries ? '올린 것 ' + r.entries + '건 · 미제출' : '미제출');
          return '<div class="ops-tile ' + (ok ? 'ok' : 'miss') + '">' +
            '<div class="n"><i style="background:' + color + '"></i>' + opsEsc(r.trade) + (r.kind === 'office' ? ' <span style="font-weight:400;color:var(--text-tertiary);font-size:10.5px">부서</span>' : '') + '</div>' +
            '<div class="s">' + status + '</div>' +
            '<div class="m">' + (r.headcount || 0) + '명' + (r.photos ? ' · 📷 ' + r.photos : '') + (r.held ? ' · <span style="color:#b45309">확인 ' + r.held + '</span>' : '') + '</div>' +
            '</div>';
        }).join('') + '</div>';
      };

      // 피드 — 뭉치(보낸 것) 하나가 카드 하나. 사진이 먼저, 판독은 한 줄씩.
      var _opsFeedTimer = null;
      window._opsFeedIndex = {};
      window._opsApplicableIds = [];
      window.opsLoadFeed = async function (manual) {
        var host = document.getElementById('ops-feed'); if (!host) return;
        var analyzing = false, failed = false;
        try {
          await opsLoadFeedOnce(host, manual, function (a) { analyzing = a; });
        } catch (e) {
          failed = true;
          var live0 = document.getElementById('ops-feed-live');
          if (live0) live0.textContent = '연결 재시도 중…';
        } finally {
          // 한 번 실패했다고 새로고침이 영영 멈추면, 소장은 아침 화면을 저녁까지 본다.
          clearTimeout(_opsFeedTimer);
          _opsFeedTimer = setTimeout(function () { if (document.getElementById('ops-feed')) window.opsLoadFeed(); }, failed ? 8000 : (analyzing ? 4000 : 60000));
        }
      };
      async function opsLoadFeedOnce(host, manual, setAnalyzing) {
        if (window.apiCache) Object.keys(window.apiCache).forEach(function (k) { if (k.indexOf('api_getOpsFeed') === 0) delete window.apiCache[k]; });
        var d = await gsRun('api_getOpsFeed', [2], null);
        if (!host.isConnected) return;
        if (!d || !d.success) { throw new Error((d && d.error) || 'feed'); }

        opsIssuesStrip(d.issues);

        // «반영 가능 N건» — 0이면 단추 자체를 감춘다. 눌러도 아무 일 없는 단추가 «안 된다» 로 읽히던 원인.
        // 현장을 안 고른 상태면 «현장을 고르면 …» 이라고 먼저 말한다.
        var all = !window.currentSiteId || window.currentSiteId === 'ALL';
        window._opsApplicableIds = d.applicableIds || [];
        var btn = document.getElementById('ops-applyall-btn'), lab = document.getElementById('ops-applyall-label');
        if (btn) {
          btn.classList.toggle('ops-hide', !(d.applicable > 0));
          btn.classList.toggle('btn-primary', !all); btn.classList.toggle('btn-secondary', all);
          if (lab) lab.textContent = all ? '현장을 고르면 반영 가능 ' + d.applicable + '건' : (d.applicable === 1 ? '반영 가능 1건 반영' : '반영 가능 ' + d.applicable + '건 모두 반영');
        }

        var cards = d.cards || [];
        window._opsFeedIndex = {};
        cards.forEach(function (c) { (c.items || []).forEach(function (it) { window._opsFeedIndex[it.id] = it; }); });
        var todayN = cards.filter(function (c) { return c.day === d.today; }).length;
        var oldN = cards.filter(function (c) { return c.old; }).length;
        var yN = cards.length - todayN - oldN;
        var cnt = document.getElementById('ops-feed-count');
        if (cnt) {
          var bits = [];
          bits.push(todayN ? '오늘 ' + todayN + '건' : '오늘 아직 없음');
          if (yN) bits.push('어제 ' + yN + '건');
          if (oldN) bits.push('<span style="color:#b45309">이전 미처리 ' + oldN + '건</span>');
          if (d.needsInput) bits.push('<span style="color:#b45309">답 필요 ' + d.needsInput + '</span>');
          cnt.innerHTML = cards.length ? bits.join(' · ') : '';
        }

        if (!cards.length) {
          host.innerHTML = '<div class="ops-empty">아직 올라온 것이 없습니다.<br>반장들이 현장앱에서 보내면 사진과 함께 여기 쌓입니다.</div>';
        } else {
          var html = '', lastDay = null;
          cards.forEach(function (c) {
            if (c.day !== lastDay) { html += '<div class="ops-day">' + opsEsc(c.dayLabel) + '</div>'; lastDay = c.day; }
            html += opsCard(c);
          });
          host.innerHTML = html;
        }

        // 아직 읽는 중인 카드가 있으면 잠깐씩 다시 본다 — 반장이 보낸 것이 판독되는 순간을 놓치지 않게.
        var analyzing = cards.some(function (c) { return c.status === 'analyzing' && (c.ageMin === undefined || c.ageMin === null || c.ageMin < 15); });
        var live = document.getElementById('ops-feed-live');
        if (live) live.textContent = analyzing ? 'AI 읽는 중…' : '';
        setAnalyzing(analyzing);
      }

      function opsCard(c) {
        var tradeColor = OPS_TRADE_COLOR[c.trade] || 'var(--brand-primary)';
        var photos = c.photos || [];
        var shown = photos.slice(0, 4);
        var cls = ['', 'one', 'two', 'three', 'four'][shown.length] || '';
        var photoHtml = shown.length ? '<div class="ops-photos ' + cls + '">' + shown.map(function (p, i) {
          var more = (i === 3 && photos.length > 4) ? '<div class="more">+' + (photos.length - 4) + '</div>' : '';
          return '<div class="ops-ph" data-full="' + opsEsc(p.full) + '" onclick="window.opsZoom(this.dataset.full)"><img loading="lazy" src="' + opsEsc(p.thumb) + '" alt="">' + more + '</div>';
        }).join('') + '</div>' : '';

        var lines;
        if (c.status === 'analyzing') {
          lines = '<div class="ops-anal"><i class="ph ph-sparkle"></i> AI 가 읽는 중…</div>' +
            (c.preview ? '<div style="font-size:12.5px;color:var(--text-secondary);margin-top:4px">' + opsEsc(c.preview) + '</div>' : '');
        } else if (c.status === 'failed') {
          lines = '<div class="ops-state fail"><i class="ph ph-warning-circle"></i> 판독 실패 — ' + opsEsc(c.error || '') + '</div>' +
            (c.preview ? '<div style="font-size:12.5px;color:var(--text-secondary);margin-top:4px">' + opsEsc(c.preview) + '</div>' : '');
        } else if (!c.items.length) {
          lines = '<div style="font-size:12.5px;color:var(--text-secondary)">' + (c.preview ? opsEsc(c.preview) : '<span style="color:var(--text-tertiary)">사진만 보냄</span>') + '</div>' +
            (c.noise ? '<div style="font-size:11px;color:var(--text-tertiary);margin-top:3px">업무로 읽힌 것 없음</div>' : '');
        } else {
          lines = c.items.map(opsLine).join('');
        }

        var sum = [];
        if (c.applied) sum.push('반영 ' + c.applied);
        var needs = (c.items || []).filter(function (i) { return i.status === 'needs_input'; }).length;
        if (needs) sum.push('<span style="color:#b45309">확인 ' + needs + '</span>');

        var all = !window.currentSiteId || window.currentSiteId === 'ALL';
        return '<div class="ops-card" id="ops-card-' + c.id + '">' +
          '<div class="ops-head">' +
          (all && c.site ? '<span class="ops-site">' + opsEsc(c.site) + '</span>' : '') +
          '<span class="ops-who">' + opsEsc(c.by) + '</span>' +
          (c.trade ? '<span class="ops-trade" style="background:' + tradeColor + '">' + opsEsc(c.trade) + '</span>' : '') +
          '<span class="ops-at">' + (c.date ? opsEsc(c.date) + ' ' : '') + opsEsc(c.at) + '</span>' +
          '<span class="ops-src">' + opsEsc(c.source || '') + (photos.length ? ' · 📷 ' + photos.length : '') + '</span>' +
          (sum.length ? '<span class="ops-sum">' + sum.join(' · ') + '</span>' : '') +
          '</div>' +
          '<div class="ops-body">' + photoHtml + '<div class="ops-lines">' + lines +
          (c.raw && c.status !== 'analyzing' && c.items.length ? '<details class="ops-raw"><summary>원문 보기</summary><pre>' + opsEsc(c.raw) + '</pre></details>' : '') +
          '</div></div></div>';
      }

      // 판독 항목 한 줄 — «무슨 종류 · 무슨 뜻 · 지금 어떤 상태» 만. 확신도·코드·긴 인용은 뺐다.
      // 2026-09-09 → 9/9. 날짜 칩은 «언제» 만 보이면 된다.
      function opsFmt(v) {
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(v === null || v === undefined ? '' : v));
        return m ? (+m[2]) + '/' + (+m[3]) : (v === true ? '예' : (v === false ? '아니오' : v));
      }
      function opsBigMove(k, a, b) {
        if (a === undefined || a === null || a === '') return false;
        if (k === 'progress') return Number(b) < Number(a);
        var da = Date.parse(a), db = Date.parse(b);
        return !isNaN(da) && !isNaN(db) && Math.abs(db - da) > 7 * 86400000;
      }
      function opsLine(it) {
        var c = OPS_CAT[it.category] || OPS_CAT.todo;
        var prev = it.previous || {}, prop = it.proposed || {};
        var chg = Object.keys(prop).slice(0, 2).map(function (k) {
          var same = String(prev[k]) === String(prop[k]);
          var b = (!same && prev[k] !== undefined && prev[k] !== null && prev[k] !== '') ? opsEsc(opsFmt(prev[k])) + '→' : '';
          return '<span class="chg' + (opsBigMove(k, prev[k], prop[k]) ? ' big' : '') + '">' + opsEsc(OPS_FIELD[k] || k) + ' ' + b + opsEsc(opsFmt(prop[k])) + '</span>';
        }).join('');
        var state;
        if (it.status === 'applied') {
          state = '<span class="ops-state ok"><i class="ph ph-check-circle"></i> 반영됨</span><button class="ops-btn ghost" onclick="window.opsRevert(' + it.id + ')">되돌리기</button>';
        } else if (it.status === 'needs_input') {
          state = '<span class="ops-state need">답 필요</span><button class="ops-btn ghost" onclick="window.opsDismiss(' + it.id + ')">치우기</button>';
        } else if (it.applicable) {
          var what = it.targetType === 'submittal' ? '제출물' : (it.targetType === 'procurement' ? '조달' : '공정표');
          state = '<button class="ops-btn" onclick="window.opsApply(' + it.id + ')">' + what + '에 반영</button><button class="ops-btn ghost" onclick="window.opsDismiss(' + it.id + ')">치우기</button>';
        } else if (it.status === 'dismissed') {
          state = '<span class="ops-state info">치움</span>';
        } else if (it.category === 'issue' || it.category === 'inspection') {
          // 이슈에 «참고» 딱지를 붙이면 안 봐도 되는 걸로 읽힌다 — 본 사람이 «확인함» 만 누른다.
          state = '<button class="ops-btn ghost" onclick="window.opsDismiss(' + it.id + ')">확인함</button>';
        } else {
          state = '<span class="ops-state info">참고</span><button class="ops-btn ghost" onclick="window.opsDismiss(' + it.id + ')">치우기</button>';
        }
        return '<div class="ops-line">' +
          '<span class="ops-dot" style="background:' + c.color + '"></span>' +
          '<span class="ops-cat" style="color:' + c.color + '">' + opsEsc(OPS_SHORT[it.category] || c.label) + '</span>' +
          '<span class="ops-text">' + opsEsc(it.summary || it.raw || '') +
            (it.targetName ? ' <span style="color:var(--text-tertiary)">— ' + opsEsc(it.targetName) + '</span>' : '') + chg +
            (it.status === 'needs_input' && it.question ? '<small>' + opsEsc(it.question) + '</small>' : '') +
          '</span><span class="ops-act">' + state + '</span></div>';
      }

      async function renderOpsRoom() {
        const pc = document.getElementById('page-container');
        if (!pc) return;
        opsEnsureCss();
        var scope = window.currentSiteId || 'ALL';
        // 현장이 하나뿐인 회사는 고를 것도 없다 — 첫 진입 때 그 현장으로 들어간다.
        if ((scope === 'ALL' || scope === '') && !window._opsAutoSited) {
          window._opsAutoSited = true;
          var sel0 = document.getElementById('project-context-switcher');
          var opts = sel0 ? Array.prototype.filter.call(sel0.options, function (o) { return o.value && o.value !== 'ALL'; }) : [];
          if (opts.length === 1 && typeof window.setProjectContext === 'function') { sel0.value = opts[0].value; window.setProjectContext(opts[0].value); return; }
        }
        var scopeName = (scope === 'ALL' || scope === '') ? '' : ((window.SITE_NAMES && window.SITE_NAMES[scope]) || scope);
        var d = new Date();
        var dayName = ['일','월','화','수','목','금','토'][d.getDay()];
        pc.innerHTML =
          '<div class="header-section"><div>' +
          '<h1 class="page-title"><i class="ph ph-broadcast" style="color:#22c55e"></i> 현장 상황실</h1>' +
          '<p class="page-subtitle" id="ops-scope-line">' +
            (scopeName ? opsEsc(scopeName) + ' · ' : '<span style="color:#b45309">현장을 고르지 않음 · </span>') +
            (d.getMonth() + 1) + '월 ' + d.getDate() + '일 (' + dayName + ') · 현장앱·톡방에서 보낸 것이 여기 모입니다</p>' +
          '</div>' +
          '<div class="action-row">' +
          '<button class="btn-primary ops-hide" id="ops-applyall-btn" style="font-weight:700" onclick="window.opsApplyAll()"><i class="ph ph-lightning"></i> <span id="ops-applyall-label">반영</span></button>' +
          '<button class="btn-secondary" onclick="window.opsTogglePaste()" title="카카오톡 대화를 그대로 붙여넣을 때"><i class="ph ph-clipboard-text"></i> 직접 붙여넣기</button>' +
          '<button class="btn-secondary" onclick="window.opsGoBatches()"><i class="ph ph-scroll"></i> 원문 <span id="ops-batch-count"></span></button>' +
          (window.ERP_BOOT.meetingAllowed ? '<button class="btn-primary" onclick="window.loadView(\'meetings\')"><i class="ph ph-microphone"></i> 공정미팅</button>' : '') +
          '<button class="btn-primary" style="background:#0f766e;border-color:#0f766e" onclick="window.opsCloseDay()"><i class="ph ph-clipboard-text"></i> 일일 마감</button>' +
          '</div></div>' +

          // 직접 붙여넣기 — 접어 둔다. 이 화면의 본업은 «보는 것» 이고, 붙여넣기는 소장이 톡을 옮길 때만 쓴다.
          '<div class="panel ops-hide" id="ops-paste" style="margin-bottom:14px"><div class="panel-header">' +
          '<div class="panel-title"><i class="ph ph-note-pencil"></i> 직접 붙여넣기</div>' +
          '<span style="font-size:11.5px;color:var(--text-tertiary)">카카오톡 대화를 통째로 붙여넣어도 됩니다 · 반장들은 현장앱에서 보냅니다</span>' +
          '</div><div class="panel-body padded">' +
          '<textarea id="ops-input" placeholder="예)&#10;김철수: 천장 배관 20개 중 12개 했습니다&#10;이민준: 그레이바 자재 화요일 도착한대요" ' +
          'style="width:100%;height:120px;background:var(--bg-base);border:1px solid var(--border-subtle);border-radius:8px;color:var(--text-primary);font-family:inherit;font-size:13px;padding:12px;resize:vertical"></textarea>' +
          '<div style="margin-top:9px;display:flex;gap:12px;align-items:center;flex-wrap:wrap">' +
          '<input type="file" id="ops-photo-input" accept="image/*" multiple capture="environment" style="font-size:12px;color:var(--text-secondary);max-width:100%">' +
          '<div id="ops-photo-strip" style="display:flex;flex-wrap:wrap;gap:6px"></div>' +
          '</div>' +
          '<div style="display:flex;gap:10px;align-items:center;margin-top:10px;flex-wrap:wrap">' +
          '<button class="btn-primary" id="ops-read-btn" style="padding:8px 16px;font-weight:700"><i class="ph ph-sparkle"></i> AI 판독</button>' +
          '<span id="ops-read-msg" style="font-size:12px;color:var(--text-tertiary)">잡담은 자동으로 걸러집니다. 공정표는 확인 후 반영됩니다.</span>' +
          '</div></div></div>' +

          '<div id="ops-result"></div>' +
          '<div id="ops-digest" class="ops-hide"></div>' +
          '<div id="ops-issues"></div>' +
          '<div id="ops-trades"></div>' +

          '<div class="panel" style="margin-bottom:14px"><div class="panel-header">' +
          '<div class="panel-title"><i class="ph ph-chats-circle"></i> 올라온 것 <span id="ops-feed-count" style="font-size:11px;color:var(--text-tertiary);font-weight:400"></span></div>' +
          '<div style="display:flex;gap:7px;align-items:center">' +
          '<span id="ops-feed-live" style="font-size:11px;color:var(--text-tertiary)"></span>' +
          '<button class="btn-secondary" style="padding:4px 10px;font-size:11.5px" onclick="window.opsLoadFeed(true)"><i class="ph ph-arrows-clockwise"></i></button></div>' +
          '</div><div class="panel-body" id="ops-feed" style="padding:0"><div style="padding:28px;text-align:center;color:var(--text-tertiary);font-size:13px">불러오는 중…</div></div></div>' +

          '<div class="ops-two">' +
          '<div class="panel"><div class="panel-header">' +
          '<div class="panel-title"><i class="ph ph-check-square-offset"></i> 할 일</div>' +
          '<button class="btn-secondary" style="padding:4px 10px;font-size:11.5px" onclick="window.opsAddAction()"><i class="ph ph-plus"></i></button>' +
          '</div><div class="panel-body" id="ops-actions" style="padding:0"></div></div>' +
          '<div class="panel"><div class="panel-header">' +
          '<div class="panel-title"><i class="ph ph-users-three"></i> 출역 <span style="font-size:11px;color:var(--text-tertiary);font-weight:400">보고 vs QR</span></div>' +
          '<button class="btn-secondary" style="padding:4px 10px;font-size:11.5px" onclick="window.opsAddLabor()"><i class="ph ph-plus"></i></button>' +
          '</div><div class="panel-body" id="ops-labor" style="padding:0"></div></div>' +
          '</div>' +

          // 원문 기록 — 같은 글이 피드 밑에 또 서면 화면이 두 배로 길어진다. 고치거나 지울 사람만 연다.
          '<div class="panel ops-hide" id="ops-batches-panel" style="margin-top:14px"><div class="panel-header">' +
          '<div class="panel-title"><i class="ph ph-scroll"></i> 원문 기록</div>' +
          '<div style="display:flex;gap:8px;align-items:center"><span style="font-size:11.5px;color:var(--text-tertiary)">올라온 글 원문 그대로 · 수정·삭제 가능</span>' +
          '<button class="btn-secondary" style="padding:4px 10px;font-size:11.5px" onclick="window.opsGoBatches()">닫기</button></div>' +
          '</div><div class="panel-body" id="ops-batches" style="padding:0"></div></div>' +
          '<div id="ops-pending" class="ops-hide"></div>' +
          '<div id="ops-lightbox" class="ops-lightbox ops-hide" onclick="window.opsCloseZoom()"><img alt=""></div>';

        document.getElementById('ops-read-btn').addEventListener('click', window.opsRead);
        window._opsFiles = [];
        var photoInput = document.getElementById('ops-photo-input');
        if (photoInput) photoInput.addEventListener('change', function () { opsHandlePhotos(this.files); });
        window.opsLoadFeed();
        window.opsLoadTrades();
        window.opsLoadBatches();
        window.opsLoadLabor();
        window.opsLoadActions();
      }

      // 사진은 원본 파일 그대로 들고 있다가 한 장씩 업로드한다.
      // 브라우저에서 미리 줄이지 않는 이유: 사용자가 크기 걱정 없이 올릴 수 있어야 하고,
      // 줄이는 일은 AI 에 넘기기 직전에 서버가 한다(ImageDownscale).
      function opsHandlePhotos(fileList) {
        var files = Array.prototype.slice.call(fileList || []);
        window._opsFiles = window._opsFiles || [];
        var dropped = 0;
        files.forEach(function (file) {
          if (!/^image\//.test(file.type)) { return; }
          if (window._opsFiles.length >= 20) { dropped++; return; }
          window._opsFiles.push(file);
        });
        if (dropped) {
          var m = document.getElementById('ops-read-msg');
          if (m) m.textContent = '한 번에 20장까지 올릴 수 있어 ' + dropped + '장은 제외했습니다.';
        }
        opsRenderPhotoStrip();
      }

      function opsRenderPhotoStrip() {
        var strip = document.getElementById('ops-photo-strip');
        if (!strip) return;
        var files = window._opsFiles || [];
        strip.innerHTML = files.map(function (f, i) {
          return '<div style="position:relative;width:58px;height:58px;border-radius:7px;overflow:hidden;border:1px solid var(--border-subtle)">' +
            '<img id="ops-thumb-' + i + '" style="width:100%;height:100%;object-fit:cover">' +
            '<button onclick="window.opsRemovePhoto(' + i + ')" title="삭제" style="position:absolute;top:0;right:0;background:rgba(0,0,0,.6);color:#fff;border:none;width:17px;height:17px;line-height:1;cursor:pointer;font-size:11px">×</button></div>';
        }).join('');
        // 썸네일만 objectURL 로 띄운다 — 원본을 base64 로 복사하지 않아 메모리를 아낀다.
        files.forEach(function (f, i) {
          var el = document.getElementById('ops-thumb-' + i);
          if (el) { el.src = URL.createObjectURL(f); el.onload = function () { URL.revokeObjectURL(el.src); }; }
        });
      }
      window.opsRemovePhoto = function (i) { (window._opsFiles || []).splice(i, 1); opsRenderPhotoStrip(); };

      // ── 오늘 한 일 · 내일 할 일
      // 공정·자재·인원 어디에도 안 들어가는 것들(원청 지시, 승인, 의사결정, 준비물)이 여기 모인다.
      // 이걸 버리면 다음날 준비가 무너진다 — 실제 현장 대화의 절반이 이것들이다.
      var OPS_KIND_COLOR = { request: '#f59e0b', approval: '#22c55e', decision: '#a855f7', todo: 'var(--brand-primary)', info: 'var(--text-tertiary)' };

      window.opsLoadActions = async function () {
        var host = document.getElementById('ops-actions');
        if (!host) return;
        if (window.apiCache) delete window.apiCache['api_getOpsActions[]'];
        var d = await gsRun('api_getOpsActions', [], null);
        if (!d || !d.success) { host.innerHTML = '<div style="padding:20px;text-align:center;color:var(--text-tertiary);font-size:12.5px">불러오지 못했습니다.</div>'; return; }

        function row(a, done) {
          var color = OPS_KIND_COLOR[a.kind] || 'var(--text-tertiary)';
          return '<div style="display:flex;align-items:flex-start;gap:9px;padding:9px 18px;border-bottom:1px solid var(--border-subtle)">' +
            '<input type="checkbox"' + (done ? ' checked' : '') + ' onchange="window.opsToggleAction(' + a.id + ')" style="width:16px;height:16px;margin-top:2px;accent-color:#22c55e;cursor:pointer">' +
            '<div style="flex:1;min-width:0">' +
            '<div style="font-size:12.5px;color:var(--text-primary);' + (done ? 'text-decoration:line-through;opacity:.6' : '') + '">' +
              (a.isBlocker ? '<span style="color:var(--status-danger);font-weight:800">🔴 막힘 · </span>' : '') +
              opsEsc(a.title) + '</div>' +
            '<div style="font-size:10.5px;color:var(--text-tertiary);margin-top:2px">' +
              '<span style="color:' + color + ';font-weight:700">' + opsEsc(a.kindLabel) + '</span>' +
              (a.requester ? ' · 요청 ' + opsEsc(a.requester) : '') +
              (a.assignee ? ' · 담당 ' + opsEsc(a.assignee) : '') +
              (a.dueOn ? ' · 기한 ' + opsEsc(a.dueOn) : '') +
              (a.fromOps ? ' · 상황실' : '') + '</div></div>' +
            '<button class="btn-secondary" style="padding:2px 7px;font-size:10.5px;flex-shrink:0" onclick="window.opsDeleteAction(' + a.id + ')">삭제</button>' +
            '</div>';
        }

        function section(title, arr, color, done) {
          if (!arr || !arr.length) return '';
          return '<div style="padding:8px 18px 4px;font-size:11px;font-weight:800;color:' + color + ';background:var(--bg-base)">' +
            title + ' <span style="color:var(--text-tertiary);font-weight:400">' + arr.length + '건</span></div>' +
            arr.map(function (a) { return row(a, done); }).join('');
        }

        var html =
          section('⚠ 기한 지남', d.overdue, 'var(--status-danger)', false) +
          section('오늘 할 일', d.today, 'var(--brand-primary)', false) +
          section('내일 할 일', d.tomorrow, '#0f766e', false) +
          section('기한 미정', d.undated, 'var(--text-secondary)', false) +
          section('이후', d.later, 'var(--text-tertiary)', false) +
          section('✓ 오늘 한 일', d.doneToday, 'var(--status-success)', true);

        host.innerHTML = html || '<div style="padding:20px;text-align:center;color:var(--text-tertiary);font-size:12.5px">오늘 할 일이 아직 없습니다.</div>';
      };

      window.opsToggleAction = async function (id) {
        var r = await gsRun('api_completeOpsAction', [id], { success: false });
        if (!r || !r.success) { alert((r && r.error) || '처리에 실패했습니다.'); return; }
        opsClearCache();
        window.opsLoadActions();
      };

      window.opsDeleteAction = async function (id) {
        if (!confirm('이 항목을 삭제할까요?')) return;
        var r = await gsRun('api_deleteOpsAction', [id], { success: false });
        if (!r || !r.success) { alert((r && r.error) || '삭제에 실패했습니다.'); return; }
        opsClearCache();
        window.opsLoadActions();
      };

      window.opsAddAction = async function () {
        var title = prompt('할 일을 입력하세요 (예: 화기작업 승인 신청)');
        if (!title) return;
        var due = prompt('기한을 입력하세요 (YYYY-MM-DD, 없으면 비워두세요)') || '';
        var r = await gsRun('api_saveOpsAction', [{ title: title, dueOn: due, kind: 'todo' }], { success: false });
        if (!r || !r.success) { alert((r && r.error) || '저장에 실패했습니다.'); return; }
        opsClearCache();
        window.opsLoadActions();
      };

      // ── 일일 마감 — 버튼 한 번으로 그날 올라온 내용을 정리한 보고서를 만든다.
      window.opsCloseDay = async function () {
        if (!confirm('오늘 상황실에 올라온 내용으로 일일 마감 보고서를 만들까요?')) return;
        var host = document.getElementById('ops-result');
        host.innerHTML = '<div class="panel" style="margin-bottom:16px"><div class="panel-body padded" id="ops-closing-msg" style="font-size:13px;color:var(--text-secondary)">마감 보고서 작성 중…</div></div>';

        var r = await gsRun('api_startDailyClosing', [], { success: false });
        if (!r || !r.success) {
          document.getElementById('ops-closing-msg').innerHTML = '<span style="color:var(--status-danger)">' + opsEsc((r && r.error) || '마감을 시작하지 못했습니다.') + '</span>';
          return;
        }

        // 작성도 응답 후에 돈다 — 짧은 폴링으로 기다린다(게이트웨이 시간 제한과 무관).
        var started = Date.now(), delay = 1500;
        for (;;) {
          await new Promise(function (res) { setTimeout(res, delay); });
          delay = Math.min(delay * 1.25, 5000);
          var elapsed = Math.round((Date.now() - started) / 1000);
          var d = null;
          try {
            if (window.apiCache) delete window.apiCache['api_getDailyClosing' + JSON.stringify([r.reportId])];
            d = await gsRun('api_getDailyClosing', [r.reportId], null);
          } catch (e) { /* 재시도 */ }

          var msgEl = document.getElementById('ops-closing-msg');
          if (!d || !d.success) { if (msgEl) msgEl.textContent = '마감 보고서 작성 중… ' + elapsed + '초 경과'; continue; }
          if (d.status === 'writing') { if (msgEl) msgEl.textContent = '마감 보고서 작성 중… ' + elapsed + '초 경과'; continue; }
          if (d.status === 'failed') {
            if (msgEl) msgEl.innerHTML = '<span style="color:var(--status-danger)">마감 실패: ' + opsEsc(d.error || '') + '</span>';
            return;
          }
          window.opsRenderClosing(d);
          opsClearCache();
          window.opsLoadLabor();
          window.opsLoadActions();
          return;
        }
      };

      // 전문가용 일일 마감 보고서 — 숫자는 DB 집계, 문장은 AI 서술.
      window.opsRenderClosing = function (d) {
        var m = d.metrics || {}, n = d.narrative || {};
        var labor = m.labor || {}, ops = m.ops || {};

        // 현장소장이 현장앱에서 직접 쓴 부분. AI 서술과 섞지 않고 따로 보여준다 —
        // 섞으면 "이 문장 누가 썼나" 를 나중에 못 가린다.
        var f = d.field || m.field || null;
        function fieldBlock() {
          if (!f) {
            return '<div style="margin-bottom:14px;padding:10px 13px;border:1px dashed var(--border-subtle);border-radius:10px;' +
              'font-size:12px;color:var(--text-tertiary)">현장앱 일일보고가 아직 없습니다.</div>';
          }
          var chips = (f.trades || []).filter(function (t) { return (t.count || 0) > 0; })
            .map(function (t) {
              return '<span style="display:inline-block;padding:2px 8px;margin:0 5px 5px 0;border-radius:999px;' +
                'background:var(--bg-panel);border:1px solid var(--border-subtle);font-size:11px">' +
                opsEsc(t.name || '') + ' ' + (t.count || 0) + '명</span>';
            }).join('');
          var unsafe = Object.keys(f.safetyChecks || {}).filter(function (k) { return !f.safetyChecks[k]; });
          function para(label, text) {
            if (!text) return '';
            return '<div style="margin-top:9px"><div style="font-size:11px;font-weight:800;color:var(--text-tertiary)">' + label + '</div>' +
              '<div style="font-size:12.5px;line-height:1.7;color:var(--text-primary);white-space:pre-line">' + opsEsc(text) + '</div></div>';
          }
          return '<div style="margin-bottom:14px;padding:12px 14px;border-left:3px solid var(--brand-primary);' +
            'background:var(--bg-panel);border-radius:0 10px 10px 0">' +
            '<div style="font-size:11.5px;font-weight:800;color:var(--brand-primary);margin-bottom:6px">' +
            '<i class="ph ph-user-focus"></i> 현장이 쓴 보고' +
            (f.status === 'submitted' ? ' · 제출됨' : ' · 작성 중') +
            (f.weather ? ' · ' + opsEsc(f.weather) : '') + (f.temperature ? ' ' + opsEsc(f.temperature) : '') +
            ' · 진도 ' + (f.progressRate || 0) + '%' +
            (f.tbmCompleted ? '' : ' · <span style="color:var(--status-danger)">TBM 미완</span>') +
            (unsafe.length ? ' · <span style="color:var(--status-danger)">안전점검 ' + unsafe.length + '건 미확인</span>' : '') +
            '</div>' +
            (chips ? '<div style="margin-bottom:4px">' + chips + '</div>' : '') +
            (f.workTitle ? '<div style="font-size:13px;font-weight:700">' + opsEsc(f.workTitle) + '</div>' : '') +
            para('오늘 한 일 (현장)', f.workToday) +
            para('내일 할 일 (현장)', f.workTomorrow) +
            para('안전 특이사항', f.safetyNotes) +
            '</div>';
        }

        function list(title, arr, color) {
          if (!arr || !arr.length) return '';
          return '<div style="margin-top:14px"><div style="font-size:12px;font-weight:800;color:' + color + ';margin-bottom:6px">' + title + '</div>' +
            '<ul style="margin:0;padding-left:18px;font-size:12.5px;color:var(--text-secondary);line-height:1.8">' +
            arr.map(function (x) { return '<li>' + opsEsc(x) + '</li>'; }).join('') + '</ul></div>';
        }
        function stat(label, value, sub, color) {
          return '<div style="flex:1;min-width:104px;padding:11px 13px;background:var(--bg-panel);border:1px solid var(--border-subtle);border-radius:10px">' +
            '<div style="font-size:10.5px;color:var(--text-tertiary)">' + label + '</div>' +
            '<div style="font-size:21px;font-weight:800;color:' + color + ';line-height:1.15">' + value + '</div>' +
            (sub ? '<div style="font-size:10px;color:var(--text-tertiary)">' + sub + '</div>' : '') + '</div>';
        }

        var byCompany = (labor.byCompany || []).map(function (c) {
          return '<tr style="border-bottom:1px solid var(--border-subtle)">' +
            '<td style="padding:6px 0;font-size:12px">' + opsEsc(c.company) + (c.trade ? ' · ' + opsEsc(c.trade) : '') + '</td>' +
            '<td style="padding:6px 0;text-align:right;font-size:12.5px;font-weight:700">' + c.headcount + '명</td></tr>';
        }).join('');

        // ── 공종별 보고. 반장이 낸 것이 여기 모이고, 안 낸 공종은 안 낸 채로 보인다.
        // 옛 보고서에는 이 블록이 없다(키가 없으면 아무것도 안 그린다).
        var tr = m.tradeReports || {};
        function tradeBlock() {
          if (!tr.rows || !tr.rows.length) return '';
          var rows = tr.rows.map(function (t) {
            var ok = t.submitted;
            var badge = ok
              ? '<span style="color:var(--status-success);font-weight:700">✓ 제출</span>'
              : '<span style="color:var(--status-danger);font-weight:700">미제출</span>';
            var said = (t.highlights || []).slice(0, 3).map(opsEsc).join(' · ');
            return '<tr style="border-bottom:1px solid var(--border-subtle)' + (ok ? '' : ';background:rgba(239,68,68,.06)') + '">' +
              '<td style="padding:7px 0;font-size:12px;font-weight:700;white-space:nowrap">' + opsEsc(t.trade) +
                (t.kind === 'office' ? ' <span style="font-weight:400;color:var(--text-tertiary)">부서</span>' : '') + '</td>' +
              '<td style="padding:7px 8px;font-size:12px;white-space:nowrap">' + badge +
                (t.submittedAt ? ' <span style="color:var(--text-tertiary)">' + opsEsc(t.submittedAt) + '</span>' : '') + '</td>' +
              '<td style="padding:7px 8px;font-size:12px;color:var(--text-secondary);white-space:nowrap">' +
                (t.headcount || 0) + '명' + (t.submittedBy ? ' · ' + opsEsc(t.submittedBy) : '') + '</td>' +
              '<td style="padding:7px 8px;font-size:12px;color:var(--text-secondary);white-space:nowrap">' +
                (t.applied ? '반영 ' + t.applied : '') + (t.held ? ' · <span style="color:#b45309">확인 ' + t.held + '</span>' : '') + '</td>' +
              '<td style="padding:7px 0;font-size:11.5px;color:var(--text-tertiary);line-height:1.6">' + said + '</td></tr>';
          }).join('');
          return '<div style="margin-top:14px"><div style="font-size:12px;font-weight:800;margin-bottom:5px">' +
            '공종별 보고 <span style="font-weight:400;color:var(--text-tertiary)">' +
            (tr.submitted || 0) + ' / ' + (tr.total || 0) + ' 제출' +
            (tr.missingTrades && tr.missingTrades.length ? ' · 미제출 ' + tr.missingTrades.map(opsEsc).join(', ') : '') +
            '</span></div><table style="width:100%;border-collapse:collapse">' + rows + '</table></div>';
        }

        // ── 사무 업무. 제출물·청구·인허가·인사·행정 — 현장 실적과 같은 무게로.
        // 옛 보고서에는 이 블록이 없다(키가 없으면 아무것도 안 그린다).
        var office = m.office || {};
        function officeBlock() {
          if (!office.items || !office.items.length) return '';
          var stateColor = { '반영': 'var(--status-success)', '확인 대기': '#b45309', '참고': 'var(--text-tertiary)' };
          var rows = office.items.map(function (o) {
            return '<tr style="border-bottom:1px solid var(--border-subtle)">' +
              '<td style="padding:7px 0;font-size:12px;font-weight:700;white-space:nowrap">' + opsEsc(o.label || '') + '</td>' +
              '<td style="padding:7px 8px;font-size:12px;color:var(--text-secondary);line-height:1.6">' + opsEsc(o.summary || '') +
                (o.target ? ' <span style="color:var(--text-tertiary)">— ' + opsEsc(o.target) + '</span>' : '') + '</td>' +
              '<td style="padding:7px 8px;font-size:12px;white-space:nowrap;font-weight:700;color:' + (stateColor[o.state] || 'var(--text-secondary)') + '">' + opsEsc(o.state || '') + '</td>' +
              '<td style="padding:7px 0;font-size:11.5px;color:var(--text-tertiary);white-space:nowrap">' +
                opsEsc([o.dept, o.reportedBy].filter(Boolean).join(' · ')) + '</td></tr>';
          }).join('');
          return '<div style="margin-top:14px"><div style="font-size:12px;font-weight:800;margin-bottom:5px">' +
            '사무 업무 <span style="font-weight:400;color:var(--text-tertiary)">' + (office.total || 0) + '건' +
            (office.applied ? ' · 반영 ' + office.applied : '') +
            (office.held ? ' · <span style="color:#b45309">확인 대기 ' + office.held + '</span>' : '') +
            '</span></div><table style="width:100%;border-collapse:collapse">' + rows + '</table>' +
            (n.officeNote ? '<div style="font-size:12.5px;line-height:1.7;color:var(--text-secondary);margin-top:6px;white-space:pre-line">' + opsEsc(n.officeNote) + '</div>' : '') +
            '</div>';
        }

        document.getElementById('ops-result').innerHTML =
          '<div class="panel" style="margin-bottom:16px;border-left:3px solid #0f766e">' +
          '<div class="panel-header"><div class="panel-title" style="color:#0f766e"><i class="ph ph-clipboard-text"></i> 일일 마감 보고서 · ' + opsEsc(d.date) + '</div>' +
          '<div style="display:flex;gap:7px"><button class="btn-secondary" style="padding:5px 11px;font-size:12px" onclick="window.print()"><i class="ph ph-printer"></i> 인쇄</button></div></div>' +
          '<div class="panel-body padded">' +
          (n.headline ? '<div style="font-size:15px;font-weight:800;color:var(--text-primary);margin-bottom:12px">' + opsEsc(n.headline) + '</div>' : '') +
          (d.archiveUrl ? '<p style="margin-bottom:14px;color:#0f766e">문서함 · 일일 보고서에 저장되었습니다. <a target="_blank" rel="noopener" href="' + opsEsc(d.archiveUrl) + '">저장된 보고서 열기</a></p>' : '') +

          '<div style="display:flex;gap:9px;flex-wrap:wrap;margin-bottom:14px">' +
          stat('보고 인원', (labor.reported || 0) + '명', 'AI·현장 보고', 'var(--brand-primary)') +
          stat('QR 실적', (labor.actualQr || 0) + '명', '게이트 스캔', '#22c55e') +
          stat('차이', (labor.gap > 0 ? '+' : '') + (labor.gap || 0), labor.gap ? '확인 필요' : '일치', labor.gap ? 'var(--status-danger)' : 'var(--status-success)') +
          stat('직접고용 근무', (labor.directHours || 0) + 'h', '평균 ' + (labor.directAvgHours || 0) + 'h', '#4338ca') +
          stat('상황실 접수', (ops.batches || 0) + '건', '사진 ' + (ops.photos || 0) + '장', 'var(--text-primary)') +
          // 공정표에서 계산한 진척률(정본 산식). 현장이 손으로 적은 진도율과 나란히 두면
          // 어긋나는 날이 곧 관리 포인트다 — 합치면 그 어긋남이 보이지 않는다.
          ((m.schedule && m.schedule.rate !== null && m.schedule.rate !== undefined)
            ? stat('공정표 기준', m.schedule.rate + '%', (m.schedule.done || 0) + '/' + (m.schedule.tasks || 0) + ' 완료', '#0f766e') : '') +
          '</div>' +

          fieldBlock() +

          (n.summary ? '<div style="font-size:13px;line-height:1.8;color:var(--text-secondary);white-space:pre-line;margin-bottom:6px">' + opsEsc(n.summary) + '</div>' : '') +

          tradeBlock() +

          officeBlock() +

          (byCompany ? '<div style="margin-top:14px"><div style="font-size:12px;font-weight:800;margin-bottom:5px">업체별 출역</div>' +
            '<table style="width:100%;border-collapse:collapse">' + byCompany + '</table></div>' : '') +

          (n.laborNote ? '<div style="margin-top:14px"><div style="font-size:12px;font-weight:800;margin-bottom:4px">인원</div>' +
            '<div style="font-size:12.5px;line-height:1.75;color:var(--text-secondary)">' + opsEsc(n.laborNote) + '</div></div>' : '') +
          (n.progressNote ? '<div style="margin-top:14px"><div style="font-size:12px;font-weight:800;margin-bottom:4px">공정</div>' +
            '<div style="font-size:12.5px;line-height:1.75;color:var(--text-secondary)">' + opsEsc(n.progressNote) + '</div></div>' : '') +

          list('오늘 한 일', n.done, 'var(--status-success)') +
          list('⚠ 오늘 확인 필요', n.attention, 'var(--status-danger)') +
          list('이슈', n.issues, '#f59e0b') +
          list('내일 할 일', n.tomorrow, 'var(--brand-primary)') +

          '<div style="margin-top:16px;padding-top:10px;border-top:1px solid var(--border-subtle);font-size:11px;color:var(--text-tertiary)">' +
          '판독 ' + (ops.parsed || 0) + '건 · 반영 ' + (ops.applied || 0) + '건 · 대기 ' + (ops.pending || 0) + '건' +
          (ops.evidenceFiled ? ' · 증빙 ' + ops.evidenceFiled + '건 문서함 편철' : '') +
          (d.closedBy ? ' · 마감 ' + opsEsc(d.closedBy) : '') + (d.closedAt ? ' ' + opsEsc(d.closedAt) : '') +
          '</div></div></div>';

        document.getElementById('ops-result').scrollIntoView({ behavior: 'smooth', block: 'start' });
      };

      // ── 오늘 출역 인원 — 상황실 보고 vs 게이트 QR 실적
      // 두 값을 나란히 두는 게 핵심이다. 보고 3명 / QR 2명이면 그 1명이 관리 포인트다.
      window.opsLoadLabor = async function () {
        var host = document.getElementById('ops-labor');
        if (!host) return;
        if (window.apiCache) delete window.apiCache['api_getOpsLabor[]'];
        var d = await gsRun('api_getOpsLabor', [], null);
        if (!d || !d.success) { host.innerHTML = '<div style="padding:20px;text-align:center;color:var(--text-tertiary);font-size:12.5px">인원 현황을 불러오지 못했습니다.</div>'; return; }

        function gapChip(gap) {
          if (!gap) return '<span style="color:var(--status-success);font-weight:700">일치</span>';
          if (gap > 0) return '<span style="color:var(--status-danger);font-weight:700">미확인 ' + gap + '명</span>';
          return '<span style="color:#f59e0b;font-weight:700">보고누락 ' + Math.abs(gap) + '명</span>';
        }

        // 큰 숫자 타일은 치웠다 — «보고 12 · QR 11 · 미확인 1명» 한 줄이면 된다.
        var kpi = (d.reportedTotal || d.actualTotal)
          ? '<div style="padding:10px 18px;border-bottom:1px solid var(--border-subtle);font-size:14px;font-weight:700;color:var(--text-primary)">' +
            '보고 ' + (d.reportedTotal || 0) + '명 · QR ' + (d.actualTotal || 0) + '명' +
            (d.gap ? ' · ' + gapChip(d.gap) : ' · <span style="color:var(--status-success)">일치</span>') + '</div>'
          : '';

        var rows = (d.rows || []).map(function (r) {
          return '<tr style="border-bottom:1px solid var(--border-subtle)">' +
            '<td style="padding:9px 18px;font-size:12.5px">' + opsEsc(r.company) +
              (r.trade ? '<span style="font-size:10.5px;color:var(--text-tertiary)"> · ' + opsEsc(r.trade) + '</span>' : '') +
              (r.fromOps ? '<span style="font-size:10px;color:#22c55e"> · 상황실</span>' : '') + '</td>' +
            '<td style="padding:9px 0;text-align:right;font-size:13px;font-weight:700">' + r.reported + '</td>' +
            '<td style="padding:9px 0;text-align:right;font-size:13px;color:var(--text-secondary)">' + r.actualQr + '</td>' +
            '<td style="padding:9px 12px;text-align:right;font-size:11.5px">' + gapChip(r.gap) + '</td>' +
            '<td style="padding:9px 14px 9px 0;text-align:right"><button class="btn-secondary" style="padding:3px 8px;font-size:11px" onclick="window.opsDeleteLabor(' + r.id + ')">삭제</button></td>' +
            '</tr>';
        }).join('');

        var qrOnly = (d.qrOnly || []).map(function (q) {
          return '<tr style="border-bottom:1px solid var(--border-subtle);background:rgba(245,158,11,.05)">' +
            '<td style="padding:9px 18px;font-size:12.5px">' + opsEsc(q.company) + '<span style="font-size:10.5px;color:#f59e0b"> · 보고 없음</span></td>' +
            '<td style="padding:9px 0;text-align:right;font-size:13px;color:var(--text-tertiary)">—</td>' +
            '<td style="padding:9px 0;text-align:right;font-size:13px;font-weight:700">' + q.actualQr + '</td>' +
            '<td style="padding:9px 12px;text-align:right;font-size:11.5px"><span style="color:#f59e0b;font-weight:700">보고누락</span></td>' +
            '<td></td></tr>';
        }).join('');

        host.innerHTML = kpi + ((rows || qrOnly)
          ? '<table style="width:100%;border-collapse:collapse"><thead><tr style="border-bottom:1px solid var(--border-subtle)">' +
            '<th style="text-align:left;padding:7px 18px;font-size:10.5px;color:var(--text-tertiary)">업체</th>' +
            '<th style="text-align:right;font-size:10.5px;color:var(--text-tertiary)">보고</th>' +
            '<th style="text-align:right;font-size:10.5px;color:var(--text-tertiary)">QR</th>' +
            '<th style="text-align:right;padding-right:12px;font-size:10.5px;color:var(--text-tertiary)">확인</th><th></th>' +
            '</tr></thead><tbody>' + rows + qrOnly + '</tbody></table>'
          : '<div style="padding:20px;text-align:center;color:var(--text-tertiary);font-size:12.5px">오늘 인원 보고가 없습니다.</div>');
      };

      window.opsAddLabor = async function () {
        var company = prompt('업체명을 입력하세요 (예: 한빛전기)');
        if (!company) return;
        var n = prompt('인원수는 몇 명입니까?');
        if (n === null) return;
        var r = await gsRun('api_saveOpsLabor', [{ company: company, headcount: parseInt(n, 10) || 0 }], { success: false });
        if (!r || !r.success) { alert((r && r.error) || '저장에 실패했습니다.'); return; }
        opsClearCache();
        window.opsLoadLabor();
      };

      window.opsDeleteLabor = async function (id) {
        if (!confirm('이 인원 보고를 삭제할까요?')) return;
        var r = await gsRun('api_deleteOpsLabor', [id], { success: false });
        if (!r || !r.success) { alert((r && r.error) || '삭제에 실패했습니다.'); return; }
        opsClearCache();
        window.opsLoadLabor();
      };

      // 오늘 요약 — 저녁 다이제스트와 같은 집계를 화면에서도 바로 본다.
      window.opsLoadDigest = async function () {
        var host = document.getElementById('ops-digest');
        // 통계 타일은 새 화면에서 안 그린다(자리는 숨긴 채 남겨 옛 호출자와 호환).
        if (!host || host.classList.contains('ops-hide')) return;
        var d = await gsRun('api_getOpsDigest', [], { actionable: 0 });
        if (!d || !d.actionable) { host.innerHTML = ''; return; }
        function stat(label, value, color) {
          return '<div style="flex:1;min-width:96px;padding:10px 12px;background:var(--bg-panel);border:1px solid var(--border-subtle);border-radius:10px">' +
            '<div style="font-size:10.5px;color:var(--text-tertiary)">' + label + '</div>' +
            '<div style="font-size:20px;font-weight:800;color:' + color + '">' + value + '</div></div>';
        }
        host.innerHTML =
          '<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:16px">' +
          stat('오늘 인식', d.actionable, 'var(--brand-primary)') +
          stat('반영됨', d.applied || 0, '#22c55e') +
          stat('대기', d.pending || 0, '#f59e0b') +
          stat('확인 필요', d.needsInput || 0, (d.needsInput ? '#ef4444' : 'var(--text-tertiary)')) +
          stat('잡담 제외', d.noise || 0, 'var(--text-tertiary)') +
          '</div>';
      };

      // 사진을 한 장씩 따로 올린다 — 요청 하나가 작아 크기 제한이 사실상 사라지고 진행률도 보인다.
      window.opsUploadPhotos = async function (files, onProgress) {
        var tokens = [];
        for (var i = 0; i < files.length; i++) {
          if (onProgress) onProgress(i + 1, files.length);
          var fd = new FormData();
          fd.append('photo', files[i]);
          var res = await fetch(window.ERP_BOOT.opsPhotoUrl, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': (document.querySelector('meta[name=csrf-token]') || {}).content || '', 'Accept': 'application/json' },
            body: fd
          });
          var d = await res.json();
          if (!d || !d.success) { throw new Error((d && d.error) || '사진 업로드 실패'); }
          tokens.push(d.token);
        }
        return tokens;
      };

      window.opsRead = async function () {
        var box = document.getElementById('ops-input');
        var btn = document.getElementById('ops-read-btn');
        var msg = document.getElementById('ops-read-msg');
        var files = window._opsFiles || [];
        if ((!box || !box.value.trim()) && !files.length) { if (msg) msg.textContent = '내용이나 사진을 먼저 넣으세요.'; return; }
        var original = btn.innerHTML;
        btn.disabled = true;
        try {
          var tokens = [];
          if (files.length) {
            btn.innerHTML = '<i class="ph ph-spinner-gap"></i> 사진 올리는 중…';
            tokens = await window.opsUploadPhotos(files, function (n, total) {
              if (msg) msg.textContent = '사진 올리는 중 ' + n + '/' + total + '…';
            });
          }

          btn.innerHTML = '<i class="ph ph-spinner-gap"></i> AI 판독 중…';
          // 판독은 응답 후에 돈다 — 이 요청 자체는 즉시 끝나므로 504 가 나지 않는다.
          var r = await gsRun('api_opsIngest', [box ? box.value : '', tokens], { success: false });
          if (!r || !r.success) {
            if (msg) msg.innerHTML = '<span style="color:var(--status-danger)">' + opsEsc((r && r.error) || '판독 실패') + '</span>';
            return;
          }

          if (box) box.value = '';
          window._opsFiles = [];
          opsRenderPhotoStrip();
          var pin = document.getElementById('ops-photo-input'); if (pin) pin.value = '';
          opsClearCache();
          window.opsLoadBatches();

          await window.opsAwaitJob(r.batchId, msg);
        } catch (e) {
          if (msg) msg.innerHTML = '<span style="color:var(--status-danger)">오류: ' + opsEsc(e.message || e) + '</span>';
        } finally {
          btn.disabled = false; btn.innerHTML = original;
        }
      };

      // 판독이 끝날 때까지 상태만 짧게 되묻는다. 폴링 한 번은 수십 ms 라 시간 제한에 걸리지 않는다
      // — 이것이 "대기 시간 무제한" 의 실제 구현이다.
      window.opsAwaitJob = async function (batchId, msg) {
        var started = Date.now();
        var delay = 1500;
        for (;;) {
          await new Promise(function (r) { setTimeout(r, delay); });
          delay = Math.min(delay * 1.25, 5000);   // 길어질수록 간격을 늘려 서버 부담을 줄인다
          var elapsed = Math.round((Date.now() - started) / 1000);

          var j = null;
          try {
            if (window.apiCache) delete window.apiCache['api_getOpsJob' + JSON.stringify([batchId])];
            j = await gsRun('api_getOpsJob', [batchId], null);
          } catch (e) { /* 현장 네트워크가 끊겼다 붙어도 결과를 잃지 않게 계속 되묻는다 */ }

          if (!j || !j.success) {
            if (msg) msg.textContent = 'AI 판독 중… ' + elapsed + '초 경과 (연결 재시도 중)';
            continue;
          }
          if (j.status === 'analyzing') {
            if (msg) msg.textContent = 'AI 판독 중… ' + elapsed + '초 경과' + (j.imageCount ? ' · 사진 ' + j.imageCount + '장' : '');
            continue;
          }
          if (j.status === 'failed') {
            if (msg) msg.innerHTML = '<span style="color:var(--status-danger)">판독 실패: ' + opsEsc(j.error || '') + '</span>';
            return;
          }

          if (msg) msg.textContent = '판독 완료 (' + elapsed + '초) — 아래 카드에 들어갔습니다.' +
            (j.weekBoardUpdated ? ' 이번 주 작업판 ' + j.weekBoardUpdated + '줄도 바뀌었습니다.' : '');
          opsClearCache();
          window.opsLoadBatches();
          await window.opsLoadFeed(true);
          window.opsJump(batchId);
          return;
        }
      };

      window.opsLoadPending = async function () {
        // 옛 «확인 대기 목록» 은 피드에 합쳐졌다. 옛 호출자(판독 완료·반영·되돌리기)는 그대로 여기로 온다.
        return window.opsLoadFeed();
      };

      function opsRows(items, showNoise) {
        var list = showNoise ? items : items.filter(function (i) { return i.category !== 'noise'; });
        if (!list.length) return '<div style="padding:28px;text-align:center;color:var(--text-tertiary);font-size:13px">업무로 인식된 항목이 없습니다.</div>';
        return list.map(function (it) {
          var c = OPS_CAT[it.category] || OPS_CAT.noise;
          var needs = it.status === 'needs_input';
          var faded = it.category === 'noise' ? 'opacity:.5;' : '';
          var prev = it.previous || {};
          var changes = Object.keys(it.proposed || {}).map(function (k) {
            var before = (prev[k] !== undefined && prev[k] !== null && prev[k] !== '') ? opsEsc(prev[k]) + ' → ' : '';
            return '<span style="display:inline-block;background:var(--bg-base);border:1px solid var(--border-subtle);border-radius:6px;padding:2px 8px;font-size:11.5px;margin-right:5px">' +
              opsEsc(OPS_FIELD[k] || k) + ': ' + before + '<b style="color:var(--text-primary)">' + opsEsc(it.proposed[k]) + '</b></span>';
          }).join('');
          return '<div style="padding:14px 18px;border-bottom:1px solid var(--border-subtle);' + faded + '">' +
            '<div style="display:flex;align-items:center;gap:9px;flex-wrap:wrap;margin-bottom:6px">' +
            '<span style="display:inline-flex;align-items:center;gap:5px;font-size:11.5px;font-weight:800;color:' + c.color + '">' +
            '<i class="ph ' + c.icon + '"></i>' + opsEsc(c.label) + '</span>' +
            (it.targetName ? '<span style="font-size:12px;color:var(--text-primary);font-weight:600">' + opsEsc(it.targetName) + '</span>' : '') +
            (it.targetCode ? '<span style="font-size:10.5px;color:var(--text-tertiary);font-family:var(--font-mono,monospace)">' + opsEsc(it.targetCode) + '</span>' : '') +
            '<span style="margin-left:auto;font-size:11px;color:var(--text-tertiary)">확신도 ' + (it.confidence || 0) + '%</span>' +
            '</div>' +
            '<div style="font-size:13px;color:var(--text-primary);font-weight:600;margin-bottom:4px">' + opsEsc(it.summary || '') + '</div>' +
            (changes ? '<div style="margin:7px 0">' + changes + '</div>' : '') +
            (needs ? '<div style="margin:7px 0;padding:8px 11px;background:rgba(245,158,11,.10);border:1px solid rgba(245,158,11,.4);border-radius:7px;font-size:12px;color:#b45309">' +
              '<b>확인 필요</b> · ' + opsEsc(it.question || '대상을 특정하지 못했습니다.') + '</div>' : '') +
            '<div style="font-size:11.5px;color:var(--text-tertiary);font-style:italic;margin-top:5px">' +
            (it.speaker ? opsEsc(it.speaker) + ': ' : '') + '"' + opsEsc(it.raw || '') + '"' +
            (it.batchId ? ' <span style="cursor:pointer;color:var(--brand-primary);font-style:normal;font-weight:600" onclick="event.stopPropagation();window.opsShowBatch(' + it.batchId + ')">· 원문 보기</span>' : '') +
            '</div>' +
            (it.category !== 'noise' ? '<div style="margin-top:9px;display:flex;gap:7px;flex-wrap:wrap">' +
              (it.status === 'applied'
                ? '<span style="font-size:11.5px;font-weight:700;color:#22c55e;align-self:center"><i class="ph ph-check-circle"></i> 반영됨' + (it.appliedAt ? ' · ' + opsEsc(it.appliedAt) : '') + '</span>' +
                  '<button class="btn-secondary" style="padding:5px 11px;font-size:11.5px" onclick="window.opsRevert(' + it.id + ')"><i class="ph ph-arrow-counter-clockwise"></i> 되돌리기</button>'
                : ((it.targetCode && Object.keys(it.proposed || {}).length)
                    ? '<button class="btn-primary" style="padding:5px 13px;font-size:11.5px;font-weight:700" onclick="window.opsApply(' + it.id + ')"><i class="ph ph-check"></i> ' + (it.targetType === 'submittal' ? '제출물 대장에 반영' : (it.targetType === 'procurement' ? '조달에 반영' : '공정표에 반영')) + '</button>'
                    : '<span style="font-size:11px;color:var(--text-tertiary);align-self:center">대상·변경안이 없어 반영할 수 없습니다</span>') +
                  '<button class="btn-secondary" style="padding:5px 11px;font-size:11.5px" onclick="window.opsDismiss(' + it.id + ')"><i class="ph ph-x"></i> 무시</button>') +
              '</div>' : '') +
            '</div>';
        }).join('');
      }

      var OPS_FIELD = {
        progress: '진행률(%)', status: '상태', planned_start: '시작일', planned_end: '종료일',
        crew_size: '인원', eta: '납기(ETA)', name: '작업명',
        planned_on: '검사 계획일', submitted_on: '제출일', approved_on: '승인일',
        assignee: '담당·입회', notes: '메모'
      };

      // 상황실 응답 캐시 무효화 — gsRun 이 60초 캐시하므로, 변경 후엔 반드시 비워야
      // 화면이 예전 목록을 그대로 보여주지 않는다(무시/반영이 안 먹는 것처럼 보이던 원인).
      function opsClearCache() {
        Object.keys(window.apiCache || {}).forEach(function (k) {
          if (k.indexOf('api_getOps') === 0) delete window.apiCache[k];
        });
      }

      // 붙여넣은 원문 이력 — 대화 내용은 지워지지 않고 여기 쌓인다.
      window._opsCanManageBatches = false;

      // 헤더 버튼 → 원문 기록 패널로 스크롤. (페이지 맨 아래라 못 찾는 일이 잦았다.)
      window.opsGoBatches = function () {
        var panel = document.getElementById('ops-batches-panel'); if (!panel) return;
        panel.classList.toggle('ops-hide');
        if (!panel.classList.contains('ops-hide')) { window.opsLoadBatches(); panel.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
      };
      // 2026-09-08 21:33 → 오늘 21:33 / 어제 21:33 / 9/6 21:33
      function opsWhen(at) {
        var m = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2})/.exec(String(at || ''));
        if (!m) return at || '';
        var d = new Date(), pad = function (x) { return (x < 10 ? '0' : '') + x; };
        var today = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
        d.setDate(d.getDate() - 1);
        var yday = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
        var day = m[1] + '-' + m[2] + '-' + m[3];
        return (day === today ? '오늘' : (day === yday ? '어제' : (+m[2]) + '/' + (+m[3]))) + ' ' + m[4];
      }

      window.opsLoadBatches = async function () {
        var host = document.getElementById('ops-batches');
        if (!host) return;
        var d = await gsRun('api_getOpsBatches', [], { batches: [] });
        var list = (d && d.batches) || [];
        window._opsCanManageBatches = !!(d && d.canManage);
        var badge = document.getElementById('ops-batch-count');
        if (badge) badge.textContent = list.length ? '(' + list.length + ')' : '';
        if (!list.length) {
          host.innerHTML = '<div style="padding:24px;text-align:center;color:var(--text-tertiary);font-size:12.5px">아직 기록이 없습니다. 대화를 붙여넣으면 원문이 여기 보관됩니다.</div>';
          return;
        }
        host.innerHTML = list.map(function (b) {
          return '<div style="padding:12px 18px;border-bottom:1px solid var(--border-subtle);cursor:pointer" onclick="window.opsShowBatch(' + b.id + ')">' +
            '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:3px">' +
            '<span style="font-size:11px;color:var(--text-tertiary);font-family:var(--font-mono,monospace)">' + opsEsc(opsWhen(b.at)) + '</span>' +
            (b.by ? '<span style="font-size:11px;color:var(--text-secondary)">' + opsEsc(b.by) + '</span>' : '') +
            (b.imageCount ? '<span style="font-size:10.5px;color:#22c55e">📷 ' + b.imageCount + '</span>' : '') +
            (b.edited ? '<span style="font-size:10.5px;color:#f59e0b">✎ 수정됨</span>' : '') +
            (b.applied ? '<span style="font-size:10.5px;color:#22c55e">반영 ' + b.applied + '건</span>' : '') +
            '<span style="margin-left:auto;font-size:11px;color:var(--brand-primary);font-weight:600">원문 보기 ›</span>' +
            '</div>' +
            '<div style="font-size:12.5px;color:var(--text-secondary)">' + opsEsc(b.preview) + '</div></div>';
        }).join('');
      };

      // 원문 전체 + 그때 뽑힌 판독 결과를 함께 본다.
      window.opsShowBatch = async function (id) {
        var d = await gsRun('api_getOpsBatch', [id], { success: false });
        if (!d || d.success === false) { alert('원문을 불러오지 못했습니다.'); return; }
        var host = document.getElementById('ops-batches');
        if (!host) return;
        var panel0 = document.getElementById('ops-batches-panel');
        if (panel0 && panel0.classList.contains('ops-hide')) { panel0.classList.remove('ops-hide'); panel0.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
        window._opsBatch = d;
        var manage = window._opsCanManageBatches
          ? '<span style="margin-left:auto;display:flex;gap:6px">' +
            '<button class="btn-secondary" style="padding:4px 10px;font-size:11.5px" onclick="window.opsEditBatch(' + d.id + ')"><i class="ph ph-pencil-simple"></i> 수정</button>' +
            '<button class="btn-secondary" style="padding:4px 10px;font-size:11.5px;color:var(--status-danger)" onclick="window.opsDeleteBatch(' + d.id + ')"><i class="ph ph-trash"></i> 삭제</button>' +
            '</span>'
          : '';
        host.innerHTML =
          '<div style="padding:14px 18px">' +
          '<div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;flex-wrap:wrap">' +
          '<button class="btn-secondary" style="padding:4px 10px;font-size:11.5px" onclick="window.opsLoadBatches()">← 목록</button>' +
          '<span style="font-size:11.5px;color:var(--text-tertiary)">' + opsEsc(opsWhen(d.at)) + (d.by ? ' · ' + opsEsc(d.by) : '') +
          (d.imageCount ? ' · 사진 ' + d.imageCount + '장' : '') + '</span>' + manage + '</div>' +
          (d.editedAt ? '<div style="font-size:11px;color:#b45309;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;padding:7px 10px;margin-bottom:8px">' +
            '✎ ' + opsEsc(d.editedAt) + (d.editedBy ? ' · ' + opsEsc(d.editedBy) : '') + ' 수정됨 — 처음 올라온 원문은 아래 <b>최초 원문</b>에서 볼 수 있습니다.</div>' : '') +
          '<div style="font-size:11px;font-weight:700;color:var(--text-tertiary);margin-bottom:5px">붙여넣은 원문</div>' +
          '<pre style="white-space:pre-wrap;word-break:break-word;background:var(--bg-base);border:1px solid var(--border-subtle);border-radius:8px;padding:12px;font-size:12.5px;color:var(--text-primary);font-family:inherit;margin:0 0 14px;max-height:340px;overflow:auto">' +
          opsEsc(d.raw || '(사진만 첨부)') + '</pre>' +
          (d.originalText ? '<details style="margin-bottom:10px"><summary style="font-size:11px;font-weight:700;color:var(--text-tertiary);cursor:pointer">최초 원문 (수정 전) 보기</summary>' +
            '<pre style="white-space:pre-wrap;word-break:break-word;background:var(--bg-base);border:1px dashed var(--border-subtle);border-radius:8px;padding:10px;font-size:12px;color:var(--text-tertiary);margin-top:6px">' +
            opsEsc(d.originalText) + '</pre></details>' : '') +
          '<div style="font-size:11px;font-weight:700;color:var(--text-tertiary);margin-bottom:5px">이 원문에서 뽑은 항목 (' + (d.items || []).length + '건)</div>' +
          '</div>' + opsRows(d.items || [], true);
      };

      // 원문 수정 — 오타·사진 오인식을 고친다. (판독 결과는 그대로 두고 근거만 바로잡는다.)
      window.opsEditBatch = function (id) {
        var d = window._opsBatch;
        if (!d || d.id !== id) return;
        var host = document.getElementById('ops-batches');
        if (!host) return;
        host.innerHTML =
          '<div style="padding:14px 18px">' +
          '<div style="display:flex;align-items:center;gap:10px;margin-bottom:10px">' +
          '<button class="btn-secondary" style="padding:4px 10px;font-size:11.5px" onclick="window.opsShowBatch(' + id + ')">← 취소</button>' +
          '<span style="font-size:11.5px;color:var(--text-tertiary)">원문 수정 · ' + opsEsc(d.at || '') + '</span></div>' +
          '<textarea id="ops-edit-text" style="width:100%;height:220px;background:var(--bg-base);border:1px solid var(--border-subtle);border-radius:8px;color:var(--text-primary);font-family:inherit;font-size:13px;padding:12px;resize:vertical"></textarea>' +
          '<div style="font-size:11px;color:var(--text-tertiary);margin-top:6px">고치기 전 내용은 <b>최초 원문</b>으로 보관되고, 누가 언제 고쳤는지 남습니다. 이미 반영된 공정표 값은 바뀌지 않습니다.</div>' +
          '<div style="margin-top:10px;display:flex;gap:8px">' +
          '<button class="btn-primary" style="padding:7px 16px;font-size:12.5px;font-weight:700" onclick="window.opsSaveBatch(' + id + ')"><i class="ph ph-check"></i> 저장</button>' +
          '</div></div>';
        document.getElementById('ops-edit-text').value = d.raw || '';
      };

      window.opsSaveBatch = async function (id) {
        var el = document.getElementById('ops-edit-text');
        if (!el) return;
        var r = await gsRun('api_updateOpsBatch', [id, el.value], { success: false });
        if (!r || !r.success) { alert((r && r.error) || '원문 수정에 실패했습니다.'); return; }
        opsClearCache();
        if (window.showToast) window.showToast('원문을 수정했습니다.', 'success');
        window.opsShowBatch(id);
      };

      window.opsDeleteBatch = async function (id) {
        if (!confirm('이 원문 기록을 삭제할까요?\n대화 원문과 그때 뽑힌 판독 항목이 함께 지워집니다. (되돌릴 수 없습니다)')) return;
        var r = await gsRun('api_deleteOpsBatch', [id], { success: false });
        if (!r || !r.success) { alert((r && r.error) || '삭제에 실패했습니다.'); return; }
        opsClearCache();
        if (window.showToast) window.showToast('원문 기록을 삭제했습니다.', 'success');
        window.opsLoadBatches();
        window.opsLoadPending();
      };

      window.opsDismiss = async function (id) {
        var r = await gsRun('api_dismissOpsItem', [id], { success: false });
        if (!r || !r.success) { alert((r && r.error) || '무시 처리에 실패했습니다.'); return; }
        opsClearCache();
        window.opsLoadPending();
        window.opsLoadDigest();
      };

      window.opsApply = async function (id) {
        var r = await gsRun('api_applyOpsItem', [id], { success: false });
        if (!r || !r.success) { alert((r && r.error) || '반영에 실패했습니다.'); return; }
        var it0 = (window._opsFeedIndex || {})[id] || {};
        var what0 = it0.targetType === 'submittal' ? '제출물' : (it0.targetType === 'procurement' ? '조달' : '공정표');
        if (window.showToast) window.showToast(what0 + '에 반영했습니다.', false);
        opsClearCache();
        window.opsLoadDigest();
        window.opsLoadTrades();
        if (window.apiCache) Object.keys(window.apiCache).forEach(function (k) { if (k.indexOf('Wbs') >= 0 || k.indexOf('Procurement') >= 0) delete window.apiCache[k]; });
        window.opsLoadPending();
      };

      window.opsApplyAll = async function () {
        var scope = window.currentSiteId || 'ALL';
        if (scope === 'ALL' || scope === '') {
          if (window.showToast) window.showToast('위에서 현장을 먼저 고르세요. 「전체」 상태에서는 어느 현장에 반영되는지 알 수 없습니다.', 'warning');
          else alert('위에서 현장을 먼저 고르세요.');
          return;
        }
        var scopeName = (window.SITE_NAMES && window.SITE_NAMES[scope]) || scope;
        var lab = document.getElementById('ops-applyall-label');
        if (!confirm(scopeName + ' — ' + ((lab && lab.textContent) || '반영 가능한 항목을 모두 반영') + '할까요?\n확인 필요 항목은 그대로 둡니다. 되돌릴 수 있습니다.')) return;
        var btn = document.getElementById('ops-applyall-btn'); if (btn) btn.disabled = true;
        var r = await gsRun('api_applyAllOpsItems', [window._opsApplicableIds || []], { success: false });
        if (btn) btn.disabled = false;
        if (!r || !r.success) { alert((r && r.error) || '반영에 실패했습니다.'); return; }
        var parts = [];
        parts.push(r.applied ? r.applied + '건 반영' : '반영할 수 있는 항목이 없었습니다');
        if (r.failed) parts.push(r.failed + '건 실패');
        if (r.skippedNeedsInput) parts.push('답 필요 ' + r.skippedNeedsInput + '건은 남김');
        var msg = parts.join(' · ');
        if (window.showToast) window.showToast(msg, !!r.failed); else alert(msg);
        if ((r.failures || []).length) {
          var host = document.getElementById('ops-result');
          if (host) host.innerHTML = '<div class="panel" style="margin-bottom:14px;border-left:3px solid var(--status-danger)"><div class="panel-body padded" style="font-size:12.5px">' +
            '<b style="color:var(--status-danger)">반영 못 한 ' + r.failures.length + '건</b><ul style="margin:6px 0 0;padding-left:18px;line-height:1.7">' +
            r.failures.map(function (f) { return '<li>' + opsEsc(f.summary || ('#' + f.id)) + ' — <span style="color:var(--text-tertiary)">' + opsEsc(f.error || '') + '</span></li>'; }).join('') + '</ul></div></div>';
        }
        opsClearCache();
        window.opsLoadFeed(true);
        window.opsLoadTrades();
      };

      window.opsRevert = async function (id) {
        if (!confirm('이 반영을 되돌릴까요? 이전 값으로 복원됩니다.')) return;
        var r = await gsRun('api_revertOpsItem', [id], { success: false });
        if (!r || !r.success) { alert((r && r.error) || '되돌리기에 실패했습니다.'); return; }
        if (window.showToast) window.showToast('되돌렸습니다.', 'success');
        opsClearCache();
        window.opsLoadPending();
        window.opsLoadDigest();
      };

      // ═══════════════════════ 문서통합관리 (Integrated Document Management) ═══════════════════════
      // 공정관리 하위 SPA 페이지. 직원·협력사·현장 작업자가 올린 서류를 AI(GeminiDocumentAnalyzer)가
      // 종류 판별·9개 폴더 자동 분류·중복 감지하여 저장한다. 백엔드: /docs-api/* + api_doc* (SmartCompanyData).
      window._docsState = window._docsState || { view: 'dashboard', folder: '03', docId: null, query: '', queue: [], watching: {} };

      function docEsc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
          return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
      }
      function docCsrf() {
        var el = document.querySelector('meta[name="csrf-token"]');
        return el ? el.getAttribute('content') : '';
      }
      function docBadge(type) {
        var t = docEsc(type || 'DOC');
        return '<span class="doc-badge ' + t + '">' + t + '</span>';
      }
      window.docsGo = function (view, opts) {
        opts = opts || {};
        var st = window._docsState;
        st.view = view;
        if (opts.folder) st.folder = opts.folder;
        if (opts.docId != null) st.docId = opts.docId;
        if (typeof opts.query === 'string') st.query = opts.query;
        renderDocs();
      };

      // 문서 보관 디스크 점검 — 임시 로컬이면 유실 위험을 화면에 드러낸다.
      async function docsCheckStorage() {
        var host = document.getElementById('docs-storage-banner');
        if (!host) return;
        var h = await gsRun('api_getDocStorageHealth', [], { level: 'ok', message: '' });
        if (!h || h.level === 'ok') { host.innerHTML = ''; return; }
        var crit = h.level === 'critical';
        host.innerHTML =
          '<div style="display:flex;align-items:flex-start;gap:11px;margin-bottom:16px;padding:13px 16px;border-radius:12px;' +
          'background:' + (crit ? 'rgba(220,38,38,.10)' : 'rgba(245,158,11,.10)') + ';' +
          'border:1px solid ' + (crit ? 'rgba(220,38,38,.45)' : 'rgba(245,158,11,.45)') + '">' +
          '<span style="font-size:17px">' + (crit ? '\u26A0\uFE0F' : '\u2139\uFE0F') + '</span>' +
          '<div style="flex:1"><div style="font-size:13px;font-weight:800;color:' + (crit ? '#dc2626' : '#b45309') + '">' +
          (crit ? '문서 원본이 사라질 수 있습니다 (임시 저장소)' : '문서 보관 상태 주의') + '</div>' +
          '<div style="font-size:12.5px;color:var(--text-secondary);margin-top:3px;line-height:1.6">' + docEsc(h.message || '') +
          (crit ? '<br>관리자: 오브젝트 스토리지(S3) 연결 후 환경변수 <b>DOCUMENT_DISK=s3</b> 를 설정하세요.' : '') +
          '</div></div></div>';
      }

      function docsShell(bodyHtml) {
        var st = window._docsState;
        function tab(key, icon, label) {
          return '<button class="docs-tab' + (st.view === key || (key === 'browse' && st.view === 'detail') ? ' active' : '') +
            '" onclick="window.docsGo(\'' + key + '\')"><i class="ph ' + icon + '"></i>' + label + '</button>';
        }
        return '<div class="docs-wrap">' +
          '<div class="docs-head">' +
          '<div><h1><i class="ph ph-folders" style="color:#818cf8;margin-right:8px"></i>문서통합관리</h1>' +
          '<p>직원·협력사·현장 작업자가 올린 모든 서류를 AI가 분석·분류하여 자동 정리합니다.</p></div>' +
          '<div class="docs-live">문서 분석·분류</div>' +
          '</div>' +
          '<div id="docs-storage-banner"></div>' +
          '<div class="docs-tabs">' +
          tab('dashboard', 'ph-squares-four', '대시보드') +
          tab('upload', 'ph-upload-simple', '문서 업로드') +
          tab('browse', 'ph-folder-open', '폴더 브라우저') +
          tab('search', 'ph-magnifying-glass', '전체 검색') +
          '</div>' +
          '<div id="docs-body">' + (bodyHtml || '') + '</div>' +
          '</div>';
      }

      function docsLoading(msg) {
        return '<div style="padding:60px 20px;text-align:center;color:var(--text-tertiary)">' +
          '<i class="ph ph-circle-notch docs-spin" style="font-size:30px;color:var(--brand-primary)"></i>' +
          '<div style="margin-top:12px;font-size:13px">' + docEsc(msg || '불러오는 중...') + '</div></div>';
      }

      async function renderDocs() {
        var st = window._docsState;
        pageContainer.innerHTML = docsShell(docsLoading());
        docsCheckStorage();
        try {
          if (st.view === 'dashboard') return await docsRenderDashboard();
          if (st.view === 'upload') return docsRenderUpload();
          if (st.view === 'browse') return await docsRenderBrowse();
          if (st.view === 'detail') return await docsRenderDetail();
          if (st.view === 'search') return await docsRenderSearch();
        } catch (e) {
          console.warn('[docs] render error', e);
          var body = document.getElementById('docs-body');
          if (body) body.innerHTML = '<div class="docs-card" style="padding:30px;text-align:center;color:var(--status-danger)">문서 데이터를 불러오지 못했습니다: ' + docEsc(e.message || e) + '</div>';
        }
      }

      // ─────────── 대시보드 ───────────
      async function docsRenderDashboard() {
        var d = await gsRun('api_getDocDashboard', [], { stats: [], reviewQueue: [], dist: [], duplicates: 0, insight: '' });
        var body = document.getElementById('docs-body');
        if (!body) return;

        var statHtml = (d.stats || []).map(function (s) {
          return '<div class="docs-stat"><div class="label">' + docEsc(s.label) + '</div>' +
            '<div class="value">' + docEsc(s.value) + '</div><div class="sub">' + docEsc(s.sub) + '</div></div>';
        }).join('');

        var queueHtml = (d.reviewQueue || []).length ? (d.reviewQueue || []).map(function (r) {
          return '<div class="docs-row" onclick="window.docsGo(\'detail\',{docId:' + r.id + '})">' +
            docBadge(r.type) +
            '<div class="t"><div class="name">' + docEsc(r.title) + '</div><div class="meta">' + docEsc(r.sub) + ' · ' + docEsc(r.date) + '</div>' +
            (r.snippet ? '<div style="margin-top:5px;font-size:11.5px;color:var(--text-secondary);background:var(--bg-base);border-left:2px solid var(--brand-primary);padding:5px 9px;border-radius:5px;line-height:1.55">' + docEsc(r.snippet) + '</div>' : '') +
            '</div>' +
            '<div style="text-align:right"><div style="font-size:11px;color:var(--text-tertiary)">제안 폴더</div>' +
            '<div style="font-size:12px;color:var(--text-primary);font-weight:600">' + docEsc(r.suggest) +
            ' <span class="docs-conf" style="color:' + docEsc(r.confColor) + '">' + docEsc(r.conf) + '</span></div></div>' +
            (r.dup ? '<i class="ph ph-copy" title="중복 의심" style="color:#ea580c;font-size:15px"></i>' : '') +
            '</div>';
        }).join('') : '<div style="padding:28px;text-align:center;color:var(--text-tertiary);font-size:13px">검토 대기 문서가 없습니다. 문서를 업로드하면 AI가 자동 분류합니다.</div>';

        var distHtml = (d.dist || []).map(function (c) {
          return '<div style="margin-bottom:12px"><div style="display:flex;justify-content:space-between;font-size:12.5px;margin-bottom:5px">' +
            '<span style="color:var(--text-secondary);font-weight:600"><span style="font-family:var(--font-mono,monospace);color:var(--text-tertiary);font-size:11px">' + docEsc(c.code) + '</span> ' + docEsc(c.name) + '</span>' +
            '<span style="color:var(--text-tertiary)">' + docEsc(c.count) + '</span></div>' +
            '<div style="height:7px;background:var(--bg-subtle);border-radius:4px;overflow:hidden">' +
            '<div style="height:100%;width:' + (c.pct || 0) + '%;background:' + docEsc(c.color) + ';border-radius:4px"></div></div></div>';
        }).join('');

        body.innerHTML =
          '<div class="docs-stat-grid">' + statHtml + '</div>' +
          '<div class="docs-two-col" style="display:grid;grid-template-columns:1.55fr 1fr;gap:18px">' +
          '<div class="docs-card"><div class="docs-card-head"><div class="docs-card-title">AI 분류 검토 대기' +
          (d.duplicates ? ' <span style="font-size:11px;font-weight:700;color:#ea580c;background:#fff7ed;padding:2px 8px;border-radius:8px;margin-left:6px">중복 ' + d.duplicates + '건</span>' : '') +
          '</div><span style="font-size:12.5px;color:var(--brand-primary);cursor:pointer;font-weight:600" onclick="window.docsGo(\'browse\')">전체 보기 →</span></div>' + queueHtml + '</div>' +
          '<div class="docs-card" style="padding:16px 18px"><div class="docs-card-title" style="margin-bottom:4px">폴더별 문서 분포</div>' +
          '<div style="font-size:11.5px;color:var(--text-tertiary);margin-bottom:14px">AI 자동 분류 결과</div>' + distHtml + '</div>' +
          '</div>' +
          '<div id="docs-expiry-panel"></div>' +
          '<div class="docs-ai-panel" style="margin-top:18px;display:flex;align-items:center;gap:20px">' +
          '<div class="docs-ai-glow">✦</div>' +
          '<div style="flex:1"><div class="kicker">AI INSIGHT</div>' +
          '<div style="font-size:14px;font-weight:600;margin-top:4px;color:#fff">' + docEsc(d.insight || '문서함이 최신 상태입니다.') + '</div></div>' +
          '<button onclick="window.docsGo(\'search\')" style="background:#fff;color:#312e81;border:none;border-radius:9px;padding:9px 15px;font-size:12.5px;font-weight:700;cursor:pointer;font-family:inherit">자세히 보기</button>' +
          '</div>';
        docsRenderExpiry();
      }

      // 만료 임박/경과 문서 — 기한 있는 서류(COI·면허·인허가·비자)를 앞으로 끌어낸다.
      async function docsRenderExpiry() {
        var host = document.getElementById('docs-expiry-panel');
        if (!host) return;
        var d = await gsRun('api_getDocExpiring', [60], { items: [], expired: 0, critical: 0, soon: 0 });
        var items = (d && d.items) || [];
        if (!items.length) { host.innerHTML = ''; return; }
        var color = { expired: '#dc2626', critical: '#ea580c', soon: '#b45309' };
        var label = { expired: '만료됨', critical: '긴급', soon: '임박' };
        var rows = items.slice(0, 8).map(function (it) {
          var c = color[it.state], dl = it.daysLeft;
          var when = dl < 0 ? (Math.abs(dl) + '일 경과') : (dl === 0 ? '오늘 만료' : 'D-' + dl);
          return '<div class="docs-row" style="cursor:pointer" onclick="window.docsGo(\'detail\',{docId:' + it.id + '})">' +
            '<span style="min-width:52px;font-size:11px;font-weight:800;color:' + c + '">' + docEsc(label[it.state]) + '</span>' +
            '<div class="t"><div class="name">' + docEsc(it.title) + '</div>' +
            '<div class="meta">' + docEsc(it.type) + ' · ' + docEsc(it.folder) + ' · ' + docEsc(it.issuer) + '</div></div>' +
            '<span style="font-size:12px;color:var(--text-tertiary);font-family:var(--font-mono,monospace)">' + docEsc(it.expiresOn || '') + '</span>' +
            '<span style="font-size:12.5px;font-weight:800;color:' + c + ';min-width:64px;text-align:right">' + docEsc(when) + '</span></div>';
        }).join('');
        host.innerHTML =
          '<div class="docs-card" style="margin-top:18px;border-left:3px solid ' + (d.expired ? '#dc2626' : '#ea580c') + '">' +
          '<div class="docs-card-head"><div class="docs-card-title">\u23F0 기한 관리 — 만료 임박 문서' +
          (d.expired ? ' <span style="font-size:11px;font-weight:700;color:#dc2626;background:rgba(220,38,38,.1);padding:2px 8px;border-radius:8px;margin-left:6px">만료 ' + d.expired + '건</span>' : '') +
          (d.critical ? ' <span style="font-size:11px;font-weight:700;color:#ea580c;background:rgba(234,88,12,.1);padding:2px 8px;border-radius:8px;margin-left:6px">14일 내 ' + d.critical + '건</span>' : '') +
          '</div><span style="font-size:11.5px;color:var(--text-tertiary)">매일 아침 관리자 알림 발송</span></div>' + rows + '</div>';
      }

      // ─────────── 업로드 + AI 분석 ───────────
      function docsRenderUpload() {
        var body = document.getElementById('docs-body');
        if (!body) return;
        body.innerHTML =
          '<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:14px;padding:12px 16px;background:var(--bg-panel);border:1px solid var(--border-subtle);border-radius:12px">' +
          '<span style="font-size:12.5px;font-weight:700;color:var(--text-primary)"><i class="ph ph-folder"></i> 저장 폴더</span>' +
          '<select id="docs-target-folder" style="height:36px;padding:0 10px;background:var(--bg-base);color:var(--text-primary);border:1px solid var(--border-subtle);border-radius:9px;font-size:12.5px;font-family:inherit;min-width:180px">' +
          '<option value="">AI 자동 분류 (권장)</option></select>' +
          '<button class="btn-secondary" style="padding:6px 11px;font-size:12px" onclick="window.docsNewFolder()"><i class="ph ph-folder-plus"></i> 새 폴더</button>' +
          '<span id="docs-folder-hint" style="font-size:11.5px;color:var(--text-tertiary)">폴더를 고르면 AI 분류 대신 그 폴더에 바로 저장됩니다.</span>' +
          '</div>' +
          '<div class="docs-dropzone" id="docs-drop">' +
          '<div class="ic">⬆</div>' +
          '<div style="font-size:16px;font-weight:700;color:var(--text-primary)">파일을 여기에 끌어다 놓으세요</div>' +
          '<div style="font-size:13px;color:var(--text-tertiary);margin-top:7px">또는 클릭하여 파일 선택 · 여러 개 동시 업로드 가능</div>' +
          '<div style="display:flex;gap:8px;justify-content:center;margin-top:18px;flex-wrap:wrap">' +
          ['PDF', '사진 IMG', '스캔 SCAN', 'Word DOCX', 'Excel XLSX', 'PPT', 'CAD 도면'].map(function (x) { return '<span class="docs-chip">' + x + '</span>'; }).join('') +
          '</div>' +
          '<input type="file" id="docs-file-input" accept=".pdf,image/*,.docx,.xlsx,.pptx,.ppt,.dwg,.dxf" multiple style="display:none">' +
          '</div>' +
          '<div style="display:flex;align-items:center;gap:11px;margin-top:16px;padding:13px 16px;background:var(--bg-panel);border:1px solid var(--border-subtle);border-radius:12px">' +
          '<span style="font-size:16px;color:var(--brand-primary)">✦</span>' +
          '<span style="font-size:12.5px;color:var(--text-secondary)">협력사·현장 작업자가 올린 문서도 AI 분석 후 <b>검토 대기</b>에 모이며, 관리자가 확인·확정합니다. PDF·사진·Office(docx·xlsx·pptx)는 AI가 본문을 분석하고, CAD 도면(dwg·dxf)은 폴더에 바로 보관 등록됩니다.</span></div>' +
          '<div id="docs-queue" style="margin-top:16px"></div>';

        var drop = document.getElementById('docs-drop');
        var input = document.getElementById('docs-file-input');
        drop.addEventListener('click', function () { input.click(); });
        input.addEventListener('change', function () { docsHandleFiles(input.files); });
        ['dragover', 'dragenter'].forEach(function (ev) {
          drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('drag'); });
        });
        ['dragleave', 'drop'].forEach(function (ev) {
          drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('drag'); });
        });
        drop.addEventListener('drop', function (e) { if (e.dataTransfer && e.dataTransfer.files) docsHandleFiles(e.dataTransfer.files); });

        docsLoadFolderOptions();
        if ((window._docsState.queue || []).length) docsRenderQueue();
      }

      // 업로드 폴더 선택지 로드 (기본 폴더 + 사용자 폴더)
      async function docsLoadFolderOptions() {
        var sel = document.getElementById('docs-target-folder');
        if (!sel) return;
        var folders = await gsRun('api_getDocFolders', [], []);
        var keep = window._docsState.targetFolder || '';
        sel.innerHTML = '<option value="">AI 자동 분류 (권장)</option>' + (folders || []).map(function (f) {
          return '<option value="' + docEsc(f.code) + '"' + (f.code === keep ? ' selected' : '') + '>' + docEsc(f.code) + ' · ' + docEsc(f.name) + '</option>';
        }).join('');
        sel.addEventListener('change', function () {
          window._docsState.targetFolder = sel.value;
          var hint = document.getElementById('docs-folder-hint');
          if (hint) hint.textContent = sel.value
            ? '선택한 폴더에 바로 저장됩니다 (AI 분류 건너뜀).'
            : '폴더를 고르면 AI 분류 대신 그 폴더에 바로 저장됩니다.';
        });
      }

      // 새 폴더 만들기 — 문서함 어디서든 호출 가능
      window.docsNewFolder = async function () {
        var name = prompt('새 폴더 이름을 입력하세요 (예: 협력사 제출서류)');
        if (!name || !name.trim()) return;
        var res = await gsRun('api_createDocFolder', [name.trim(), ''], { success: false });
        if (!res || !res.success) { alert((res && res.error) || '폴더 생성에 실패했습니다.'); return; }
        clearDocCache();
        if (window.showToast) window.showToast('폴더 "' + name.trim() + '" 를 만들었습니다.', 'success');
        var sel = document.getElementById('docs-target-folder');
        if (sel) { await docsLoadFolderOptions(); sel.value = res.folder.code; window._docsState.targetFolder = res.folder.code; }
        else docsRender();
      };

      // 사용자 폴더 삭제 (기본 폴더는 서버에서 거부)
      window.docsDeleteFolder = async function (code, name) {
        if (!confirm('폴더 "' + name + '" 를 삭제할까요?\n(폴더 안에 문서가 있으면 삭제되지 않습니다.)')) return;
        var res = await gsRun('api_deleteDocFolder', [code], { success: false });
        if (!res || !res.success) { alert((res && res.error) || '폴더 삭제에 실패했습니다.'); return; }
        clearDocCache();
        window._docsState.folder = '03';
        docsRender();
      };

      function docsRenderQueue() {
        var box = document.getElementById('docs-queue');
        if (!box) return;
        var q = window._docsState.queue || [];
        if (!q.length) { box.innerHTML = ''; return; }
        var rows = q.map(function (it) {
          var right;
          if (it.status === 'uploading') right = '<span class="docs-conf" style="color:var(--text-tertiary)"><i class="ph ph-circle-notch docs-spin"></i> 업로드…</span>';
          else if (it.status === 'analyzing') right = '<span class="docs-conf" style="color:var(--brand-primary)"><i class="ph ph-sparkle docs-spin"></i> AI 분석중…</span>';
          else if (it.status === 'failed') right = '<span class="docs-conf" style="color:var(--status-danger)">실패</span>';
          else {
            right = '<span class="docs-conf" style="color:' + (it.dup ? '#ea580c' : 'var(--status-success)') + '">→ ' + docEsc(it.folder) + ' ' + docEsc(it.conf || '') + '</span>';
          }
          var sub;
          if (it.status === 'done') sub = docEsc(it.typeLabel || '') + (it.dup ? ' · ⚠ ' + docEsc(it.dupNote || '중복 의심') : (it.summary ? ' · ' + docEsc(it.summary) : ''));
          else if (it.status === 'failed') sub = '<span style="color:var(--status-danger)">' + docEsc(it.summary || '업로드/분석 실패') + '</span>';
          else sub = docEsc(it.sizeLabel || '');
          var click = it.status === 'done' && it.docId ? ' style="cursor:pointer" onclick="window.docsGo(\'detail\',{docId:' + it.docId + '})"' : '';
          return '<div class="docs-row"' + click + '>' + docBadge(it.badge) +
            '<div class="t"><div class="name">' + docEsc(it.name) + '</div><div class="meta">' + sub + '</div></div>' + right + '</div>';
        }).join('');
        var doneCount = q.filter(function (x) { return x.status === 'done'; }).length;
        box.innerHTML = '<div class="docs-card' + (doneCount ? ' docs-floatup' : '') + '"><div class="docs-card-head"><div class="docs-card-title">업로드 · AI 분석 (' + q.length + '건)</div>' +
          (doneCount === q.length ? '<span style="font-size:12.5px;color:var(--brand-primary);cursor:pointer;font-weight:600" onclick="window.docsGo(\'browse\')">폴더에서 보기 →</span>' : '') +
          '</div>' + rows + '</div>';
      }

      function docsHandleFiles(fileList) {
        var files = Array.prototype.slice.call(fileList || []);
        if (!files.length) return;
        var st = window._docsState;
        files.forEach(function (f) {
          var ext = (f.name.split('.').pop() || '').toLowerCase();
          var badge = ext === 'pdf' ? 'PDF'
            : (/(jpg|jpeg|png|webp)/.test(ext) ? 'IMG'
              : (/(dwg|dxf)/.test(ext) ? 'CAD'
                : (/(ppt|pptx)/.test(ext) ? 'PPT' : 'DOC')));
          var item = { name: f.name, badge: badge, sizeLabel: docHumanSize(f.size), status: 'uploading', file: f };
          st.queue.unshift(item);
          docsUploadOne(item);
        });
        docsRenderQueue();
      }

      function docHumanSize(bytes) {
        if (!bytes) return '';
        var u = ['B', 'KB', 'MB', 'GB'], i = Math.floor(Math.log(bytes) / Math.log(1024));
        return (bytes / Math.pow(1024, i)).toFixed(i ? 1 : 0) + ' ' + u[i];
      }

      async function docsUploadOne(item) {
        try {
          var fd = new FormData();
          fd.append('file', item.file);
          fd.append('site_id', _siteId());
          if (window.WBS_CURRENT_PROJECT) fd.append('project_code', window.WBS_CURRENT_PROJECT);
          if (window._docsState.targetFolder) fd.append('folder_code', window._docsState.targetFolder);
          var res = await fetch('/docs-api/upload', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': docCsrf(), 'Accept': 'application/json' }, body: fd
          });
          var json = await res.json();
          if (!json || !json.success || !json.document) {
            item.status = 'failed';
            item.summary = (json && (json.error || json.message)) || ('HTTP ' + res.status);
            docsRenderQueue(); return;
          }
          item.docId = json.document.id;
          // 보관 등록 형식(CAD·구형 오피스)은 서버가 즉시 needs_review 로 응답 — 바로 완료 처리.
          if (json.document.status === 'needs_review') {
            var dd = json.document;
            item.status = 'done';
            item.folder = dd.folder_name;
            item.conf = Math.min(dd.type_confidence, dd.folder_confidence) + '%';
            item.typeLabel = dd.type_label;
            item.dup = dd.duplicate;
            item.summary = (dd.summary || [])[0] || '';
            docsRenderQueue(); clearDocCache(); return;
          }
          item.status = 'analyzing';
          docsRenderQueue();
          docsWatch(item);
        } catch (e) {
          console.warn('[docs] upload failed', e);
          item.status = 'failed'; docsRenderQueue();
        }
      }

      async function docsWatch(item) {
        var tries = 0;
        while (tries < 80) { // 최대 ~4분 (3초 간격)
          await new Promise(function (r) { setTimeout(r, 3000); });
          tries++;
          var doc = null;
          try {
            var lr = await fetch('/docs-api/status?ids=' + item.docId, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
            var lj = await lr.json();
            (lj.documents || []).forEach(function (x) { if (x.id === item.docId) doc = x; });
          } catch (e) { /* 일시 오류 무시 */ }
          if (!doc) continue;
          if (doc.status === 'needs_review' || doc.status === 'confirmed') {
            item.status = 'done';
            item.folder = doc.folder_name;
            item.conf = Math.min(doc.type_confidence, doc.folder_confidence) + '%';
            item.typeLabel = doc.type_label;
            item.dup = doc.duplicate;
            item.dupNote = doc.duplicate_note;
            item.summary = (doc.summary || [])[0] || '';
            docsRenderQueue();
            clearDocCache();
            return;
          }
          if (doc.status === 'failed') { item.status = 'failed'; item.summary = doc.error || ''; docsRenderQueue(); return; }
        }
        item.status = 'failed'; item.summary = '분석 지연 — 잠시 후 폴더에서 확인하세요.'; docsRenderQueue();
      }

      function clearDocCache() {
        Object.keys(window.apiCache || {}).forEach(function (k) {
          if (k.indexOf('api_getDoc') === 0 || k.indexOf('api_searchDocs') === 0) delete window.apiCache[k];
        });
      }

      // ─────────── 폴더 브라우저 ───────────
      async function docsRenderBrowse() {
        var st = window._docsState;
        var results = await Promise.all([
          gsRun('api_getDocFolders', [], []),
          gsRun('api_getDocFolder', [st.folder], { folder: {}, docs: [] })
        ]);
        var folders = results[0] || [], data = results[1] || { folder: {}, docs: [] };
        var body = document.getElementById('docs-body');
        if (!body) return;

        var folderHtml = folders.map(function (f) {
          return '<div class="docs-folder' + (f.code === st.folder ? ' active' : '') + '" onclick="window.docsGo(\'browse\',{folder:\'' + f.code + '\'})">' +
            '<span class="swatch" style="background:' + docEsc(f.color) + '"></span>' +
            '<span class="fname"><span class="fcode">' + docEsc(f.code) + '</span> ' + docEsc(f.name) + '</span>' +
            '<span class="fcount">' + f.count + '</span></div>';
        }).join('');

        var rows = (data.docs || []).length ? (data.docs || []).map(function (dc) {
          return '<div class="docs-row" onclick="window.docsGo(\'detail\',{docId:' + dc.id + '})">' + docBadge(dc.type) +
            '<div class="t"><div class="name">' + docEsc(dc.title) + (dc.dup ? ' <i class="ph ph-copy" style="color:#ea580c;font-size:13px" title="중복 의심"></i>' : '') +
            '</div><div class="meta">' + docEsc(dc.sub) + ' · ' + docEsc(dc.from) + '</div></div>' +
            '<span style="font-size:12px;color:var(--text-tertiary);font-family:var(--font-mono,monospace)">' + docEsc(dc.date) + '</span>' +
            '<span class="docs-conf" style="color:' + docEsc(dc.confColor) + ';min-width:44px;text-align:right">' + docEsc(dc.conf) + '</span>' +
            (dc.status === 'confirmed' ? '<i class="ph ph-check-circle" style="color:var(--status-success);font-size:15px" title="확정됨"></i>' : '<span style="width:15px"></span>') +
            '</div>';
        }).join('') : '<div style="padding:40px;text-align:center;color:var(--text-tertiary);font-size:13px">이 폴더에 문서가 없습니다.</div>';

        body.innerHTML =
          '<div style="display:flex;gap:0;border:1px solid var(--border-subtle);border-radius:14px;overflow:hidden;background:var(--bg-panel)">' +
          '<div class="docs-folder-list">' +
          '<div style="display:flex;align-items:center;justify-content:space-between;padding:2px 8px 10px">' +
          '<span style="font-size:11px;font-weight:700;color:var(--text-tertiary);letter-spacing:.6px">폴더</span>' +
          '<button onclick="window.docsNewFolder()" title="새 폴더 만들기" style="background:none;border:none;color:var(--brand-primary);cursor:pointer;font-size:11.5px;font-weight:700;padding:0;font-family:inherit"><i class="ph ph-folder-plus"></i> 새 폴더</button>' +
          '</div>' + folderHtml + '</div>' +
          '<div style="flex:1;min-width:0;padding:20px 22px">' +
          '<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">' +
          '<div><h2 style="margin:0;font-size:18px;font-weight:800;color:var(--text-primary)">' + docEsc(data.folder.name || '') + '</h2>' +
          '<div style="font-size:12px;color:var(--text-tertiary);margin-top:3px">AI 자동 분류 · DB 저장됨 · 언제든 검색 가능</div></div>' +
          (Number(st.folder) > 9 ? '<button onclick="window.docsDeleteFolder(\'' + docEsc(st.folder) + '\',\'' + docEsc(data.folder.name || '') + '\')" style="background:none;border:1px solid var(--border-subtle);color:var(--status-danger);border-radius:9px;padding:6px 11px;font-size:12px;cursor:pointer;font-family:inherit"><i class="ph ph-trash"></i> 폴더 삭제</button>' : '') +
          '</div>' +
          '<div class="docs-card">' + rows + '</div></div></div>';
      }

      // 연결된 업무 대상(발주·협력사·작업자·공정) 표시 — 클릭하면 그 대상의 서류 일체로 이동
      function docsLinkHtml(doc) {
        var links = (doc && doc.links) || [];
        var chips = links.map(function (l) {
          return '<span onclick="window.docsEntityDocs(\'' + docEsc(l.type) + '\',\'' + docEsc(String(l.id)) + '\',\'' + docEsc(l.name) + '\')" ' +
            'style="cursor:pointer;display:inline-flex;align-items:center;gap:6px;background:var(--brand-primary-dim);border:1px solid var(--border-subtle);' +
            'border-radius:9px;padding:6px 11px;font-size:12px"><b style="color:var(--brand-primary)">' + docEsc(l.label) + '</b>' +
            '<span style="color:var(--text-primary)">' + docEsc(l.name) + '</span></span>';
        }).join('');
        return '<div class="docs-card" style="padding:16px 20px">' +
          '<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:' + (links.length ? '11px' : '0') + '">' +
          '<div style="font-size:13.5px;font-weight:700;color:var(--text-primary)">\uD83D\uDD17 업무 연결</div>' +
          '<span style="font-size:11.5px;color:var(--text-tertiary)">' + (links.length ? '클릭하면 관련 서류 일체를 봅니다' : '연결된 업무 대상이 없습니다 (발주번호·발행처로 자동 연결)') + '</span></div>' +
          (links.length ? '<div style="display:flex;gap:8px;flex-wrap:wrap">' + chips + '</div>' : '') + '</div>';
      }

      // 특정 업무 대상에 붙은 서류 목록 보기
      window.docsEntityDocs = async function (type, id, name) {
        var d = await gsRun('api_getDocsForEntity', [type, id], { success: false, docs: [] });
        if (!d || d.success === false) { alert('관련 서류를 불러오지 못했습니다.'); return; }
        var body = document.getElementById('docs-body');
        if (!body) return;
        var rows = (d.docs || []).length ? d.docs.map(function (dc) {
          return '<div class="docs-row" style="cursor:pointer" onclick="window.docsGo(\'detail\',{docId:' + dc.id + '})">' + docBadge(dc.type) +
            '<div class="t"><div class="name">' + docEsc(dc.title) + '</div><div class="meta">' + docEsc(dc.sub) + '</div></div>' +
            '<span style="font-size:12px;color:var(--text-tertiary);font-family:var(--font-mono,monospace)">' + docEsc(dc.date) + '</span></div>';
        }).join('') : '<div style="padding:36px;text-align:center;color:var(--text-tertiary);font-size:13px">이 대상에 연결된 서류가 없습니다.</div>';
        body.innerHTML =
          '<div style="font-size:12.5px;color:var(--text-tertiary);margin-bottom:12px">' +
          '<span style="cursor:pointer;color:var(--brand-primary);font-weight:600" onclick="window.docsGo(\'browse\')">← 폴더 브라우저</span> / ' +
          docEsc(d.label) + ' · ' + docEsc(name || '') + '</div>' +
          '<div class="docs-card"><div class="docs-card-head"><div class="docs-card-title">' + docEsc(d.label) + ' 관련 서류 (' + d.count + '건)</div></div>' + rows + '</div>';
      };

      // ─────────── 상세 (AI 추출 매핑) ───────────
      async function docsRenderDetail() {
        var st = window._docsState;
        var doc = await gsRun('api_getDocDetail', [st.docId], null);
        var body = document.getElementById('docs-body');
        if (!body) return;
        if (!doc) { body.innerHTML = '<div class="docs-card" style="padding:30px;text-align:center;color:var(--text-tertiary)">문서를 찾을 수 없습니다.</div>'; return; }

        var summaryHtml = (doc.summary || []).length ? (doc.summary || []).map(function (l) {
          return '<div style="display:flex;gap:10px;font-size:13px;color:var(--text-secondary);line-height:1.55;margin-bottom:8px"><span style="color:#818cf8">•</span><span>' + docEsc(l) + '</span></div>';
        }).join('') : '<div style="font-size:12.5px;color:var(--text-tertiary)">요약 없음</div>';

        var fieldsHtml = (doc.fields || []).length ? (doc.fields || []).map(function (f) {
          return '<div class="docs-meta-tile"><div class="k">' + docEsc(f.k) + '</div><div class="v">' + docEsc(f.v) + '</div></div>';
        }).join('') : '<div style="font-size:12.5px;color:var(--text-tertiary)">추출된 필드 없음</div>';

        var numbersHtml = (doc.numbers || []).map(function (n) {
          return '<div style="flex:1;min-width:120px;border:1px solid var(--border-subtle);background:var(--brand-primary-dim);border-radius:11px;padding:12px 14px">' +
            '<div style="font-size:11px;color:var(--brand-primary);font-weight:600">' + docEsc(n.label) + '</div>' +
            '<div style="font-size:16px;font-weight:800;color:var(--text-primary);margin-top:4px;font-family:var(--font-mono,monospace)">' + docEsc(n.v) + '</div></div>';
        }).join('');

        var tagsHtml = (doc.tags || []).map(function (t) { return '<span class="docs-chip">#' + docEsc(t) + '</span>'; }).join(' ');
        var folderOpts = (doc.folders || []).map(function (f) {
          return '<option value="' + f.code + '"' + (f.code === doc.folderCode ? ' selected' : '') + '>' + docEsc(f.code) + ' ' + docEsc(f.name) + '</option>';
        }).join('');

        var dupHtml = doc.dup ? '<div style="background:#fff7ed;border:1px solid #fed7aa;border-radius:13px;padding:14px 16px;display:flex;align-items:center;gap:12px">' +
          '<span style="width:30px;height:30px;border-radius:8px;background:#ea580c;color:#fff;display:flex;align-items:center;justify-content:center;font-size:15px;flex:0 0 30px">⚠</span>' +
          '<div><div style="font-size:12.5px;font-weight:700;color:#9a3412">중복 · 유사 문서 감지</div><div style="font-size:12px;color:#c2410c;margin-top:2px">' + docEsc(doc.dup.text) + '</div></div></div>' : '';

        body.innerHTML =
          '<div style="font-size:12.5px;color:var(--text-tertiary);margin-bottom:14px">' +
          '<span style="cursor:pointer;color:var(--brand-primary);font-weight:600" onclick="window.docsGo(\'browse\',{folder:\'' + doc.folderCode + '\'})">← 폴더 브라우저</span> / ' + docEsc(doc.folderName) + '</div>' +
          '<div class="docs-two-col" style="display:grid;grid-template-columns:1fr 1.35fr;gap:20px;align-items:start">' +
          // LEFT: 파일 정보 + 미리보기 링크
          '<div>' +
          '<div style="background:#334155;border-radius:14px 14px 0 0;padding:14px 18px;display:flex;align-items:center;gap:11px">' +
          '<span style="font-size:10px;font-weight:800;color:#fff;background:rgba(255,255,255,.16);padding:5px 8px;border-radius:7px">' + docEsc(doc.type || 'DOC') + '</span>' +
          '<span style="font-size:13px;color:#e2e8f0;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' + docEsc(doc.title) + '</span></div>' +
          '<div style="background:var(--bg-subtle);padding:24px;border-radius:0 0 14px 14px;min-height:220px;display:flex;align-items:center;justify-content:center;flex-direction:column;gap:14px">' +
          (doc.fileUrl ? '<a href="' + docEsc(doc.fileUrl) + '" target="_blank" style="text-decoration:none"><div style="width:130px;height:170px;background:var(--bg-panel);border:1px solid var(--border-subtle);border-radius:8px;display:flex;align-items:center;justify-content:center;font-size:44px;color:var(--brand-primary);box-shadow:0 8px 24px rgba(15,23,42,.12)"><i class="ph ph-file-text"></i></div></a>' +
            '<a href="' + docEsc(doc.fileUrl) + '" target="_blank" class="docs-chip" style="text-decoration:none"><i class="ph ph-arrow-square-out"></i> 바로 보기</a>' +
            // 오피스 파일의 "바로 보기" 는 서버가 그린 HTML 이다. 원본 그대로가 필요할 때를 위해 내려받기를 따로 둔다.
            '<a href="' + docEsc(doc.fileUrl) + (doc.fileUrl.indexOf('?') >= 0 ? '&' : '?') + 'download=1" class="docs-chip" style="text-decoration:none"><i class="ph ph-download-simple"></i> 원본 내려받기</a>'
            : (doc.fileMissing
              ? '<div style="text-align:center;color:var(--status-warning);font-size:12.5px;line-height:1.6"><i class="ph ph-warning-circle" style="font-size:26px;display:block;margin-bottom:8px"></i>원본 파일이 서버에 없습니다.<br>메타데이터는 보존되어 있으니<br><b>같은 문서를 다시 업로드</b>해 주세요.</div>'
              : '<div style="color:var(--text-tertiary);font-size:13px">원본 파일 없음</div>')) +
          '</div>' +
          '<div class="docs-card" style="margin-top:16px;padding:16px 18px">' +
          '<div style="font-size:12px;font-weight:700;color:var(--text-tertiary);letter-spacing:.4px;margin-bottom:12px">파일 정보</div>' +
          [['문서번호', doc.docno], ['발행처', doc.issuer || '—'], ['상대방', doc.counterparty || '—'], ['업로드', doc.by], ['용량', doc.size], ['관련 현장', doc.site], ['발행일', doc.issued_on || '—'], ['만료일', doc.expires_on || '—']].map(function (kv) {
            return '<div style="display:flex;justify-content:space-between;font-size:12.5px;margin-bottom:8px"><span style="color:var(--text-tertiary)">' + docEsc(kv[0]) + '</span><span style="font-weight:600;color:var(--text-primary)">' + docEsc(kv[1]) + '</span></div>';
          }).join('') + '</div></div>' +
          // RIGHT: AI 추출
          '<div style="display:flex;flex-direction:column;gap:16px">' +
          '<div class="docs-ai-panel">' +
          '<div style="display:flex;align-items:center;gap:9px;margin-bottom:14px"><span class="docs-ai-glow" style="width:30px;height:30px;font-size:16px">✦</span><span class="kicker">AI 자동 분석 결과</span></div>' +
          '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">' +
          '<div style="background:rgba(255,255,255,.06);border-radius:11px;padding:13px 15px"><div style="font-size:11px;color:#a5b4fc">문서 종류</div>' +
          '<div style="font-size:16px;font-weight:700;color:#fff;margin-top:4px">' + docEsc(doc.docType) + '</div><div style="font-size:11px;color:#c7d2fe;margin-top:4px">판별 신뢰도 ' + doc.typeConf + '%</div></div>' +
          '<div style="background:rgba(255,255,255,.06);border-radius:11px;padding:13px 15px"><div style="font-size:11px;color:#a5b4fc">자동 분류 폴더</div>' +
          '<div style="font-size:16px;font-weight:700;color:#fff;margin-top:4px">' + docEsc(doc.folderName) + '</div><div style="font-size:11px;color:#c7d2fe;margin-top:4px">매핑 신뢰도 ' + doc.folderConf + '%</div></div>' +
          '</div></div>' +
          docsLinkHtml(doc) +
          dupHtml +
          '<div class="docs-card" style="padding:18px 20px"><div style="font-size:13.5px;font-weight:700;margin-bottom:12px;color:var(--text-primary)">핵심 요약 <span style="font-size:10px;font-weight:700;color:var(--brand-primary);background:var(--brand-primary-dim);padding:2px 7px;border-radius:6px">AI 생성</span></div>' + summaryHtml + '</div>' +
          '<div class="docs-card" style="padding:18px 20px"><div style="font-size:13.5px;font-weight:700;margin-bottom:14px;color:var(--text-primary)">추출된 메타데이터</div><div style="display:grid;grid-template-columns:1fr 1fr;gap:11px">' + fieldsHtml + '</div></div>' +
          (numbersHtml ? '<div class="docs-card" style="padding:18px 20px"><div style="font-size:13.5px;font-weight:700;margin-bottom:14px;color:var(--text-primary)">금액 · 수량 추출</div><div style="display:flex;gap:11px;flex-wrap:wrap">' + numbersHtml + '</div></div>' : '') +
          (tagsHtml ? '<div class="docs-card" style="padding:18px 20px"><div style="font-size:13.5px;font-weight:700;margin-bottom:13px;color:var(--text-primary)">자동 생성 태그 · 키워드</div><div style="display:flex;gap:8px;flex-wrap:wrap">' + tagsHtml + '</div></div>' : '') +
          '<div style="display:flex;gap:10px;align-items:center">' +
          '<select id="docs-folder-sel" style="height:44px;padding:0 12px;background:var(--bg-panel);color:var(--text-primary);border:1px solid var(--border-subtle);border-radius:11px;font-size:13px;font-family:inherit">' + folderOpts + '</select>' +
          '<button onclick="window.docsConfirm(' + doc.id + ')" style="flex:1;height:44px;background:var(--brand-primary);color:#fff;border:none;border-radius:11px;font-size:13.5px;font-weight:700;cursor:pointer;font-family:inherit">' +
          (doc.status === 'confirmed' ? '폴더 변경 저장' : '분류 확정 · DB 저장') + '</button>' +
          '<button onclick="window.docsDelete(' + doc.id + ')" title="삭제" style="height:44px;padding:0 14px;background:var(--bg-panel);color:var(--status-danger);border:1px solid var(--border-subtle);border-radius:11px;font-size:13px;font-weight:600;cursor:pointer;font-family:inherit"><i class="ph ph-trash"></i></button>' +
          '</div></div></div>';
      }

      window.docsConfirm = async function (id) {
        var sel = document.getElementById('docs-folder-sel');
        var folder = sel ? sel.value : '';
        var r = await gsRun('api_confirmDoc', [id, folder], { success: false });
        clearDocCache();
        if (r && r.success) {
          if (window.showToast) window.showToast('문서 분류를 확정했습니다.', 'success');
          window.docsGo('browse', { folder: r.folder_code });
        } else {
          alert('확정 실패: ' + ((r && r.error) || '알 수 없는 오류'));
        }
      };

      window.docsDelete = async function (id) {
        if (!confirm('이 문서를 삭제할까요? 원본 파일도 함께 삭제됩니다.')) return;
        var r = await gsRun('api_deleteDoc', [id], { success: false });
        clearDocCache();
        if (r && r.success) { window.docsGo('browse'); } else { alert('삭제 실패'); }
      };

      // ─────────── 전체 검색 ───────────
      async function docsRenderSearch() {
        var body = document.getElementById('docs-body');
        if (!body) return;
        var st = window._docsState;
        body.innerHTML =
          '<div style="display:flex;align-items:center;gap:11px;background:var(--bg-panel);border:1px solid var(--border-subtle);border-radius:13px;padding:4px 6px 4px 16px;margin-bottom:14px">' +
          '<i class="ph ph-magnifying-glass" style="font-size:18px;color:var(--text-tertiary)"></i>' +
          '<input id="docs-search-input" value="' + docEsc(st.query) + '" placeholder="문서명 · 발신처 · 내용 · 태그 · 금액으로 검색" style="flex:1;border:none;outline:none;font-size:15px;padding:12px 0;font-family:inherit;color:var(--text-primary);background:transparent">' +
          '<span class="docs-chip">DB 전체 검색</span></div>' +
          '<div style="display:flex;gap:8px;margin-bottom:16px;flex-wrap:wrap;font-size:12px;color:var(--text-tertiary)"><span>추천:</span>' +
          ['계약', '영수증', '보험', '만료', '접지'].map(function (t) { return '<span style="color:var(--brand-primary);cursor:pointer" onclick="window.docsSearchNow(\'' + t + '\')">' + t + '</span>'; }).join('<span style="color:var(--border-strong)">·</span>') +
          '</div><div id="docs-search-results"></div>';

        var input = document.getElementById('docs-search-input');
        var timer = null;
        input.addEventListener('input', function () {
          clearTimeout(timer);
          timer = setTimeout(function () { docsDoSearch(input.value); }, 350);
        });
        input.focus();
        docsDoSearch(st.query);
      }

      window.docsSearchNow = function (q) {
        var input = document.getElementById('docs-search-input');
        if (input) input.value = q;
        window._docsState.query = q;
        docsDoSearch(q);
      };

      async function docsDoSearch(query) {
        window._docsState.query = query;
        var box = document.getElementById('docs-search-results');
        if (!box) return;
        box.innerHTML = docsLoading('검색 중...');
        var r = await gsRun('api_searchDocs', [query || ''], { count: 0, hits: [] });
        var hits = r.hits || [];
        var head = '<div style="font-size:13px;color:var(--text-secondary);margin-bottom:12px"><b style="color:var(--text-primary)">' + (r.count || 0) + '건</b>의 문서를 찾았습니다</div>';
        if (!hits.length) { box.innerHTML = head + '<div class="docs-card" style="padding:36px;text-align:center;color:var(--text-tertiary);font-size:13px">일치하는 문서가 없습니다.</div>'; return; }
        box.innerHTML = head + '<div style="display:flex;flex-direction:column;gap:10px">' + hits.map(function (d) {
          var tags = (d.tags || []).map(function (t) { return '<span style="font-size:11px;color:var(--brand-primary);background:var(--brand-primary-dim);padding:3px 9px;border-radius:14px">#' + docEsc(t) + '</span>'; }).join(' ');
          return '<div class="docs-card" style="padding:15px 17px;cursor:pointer;display:flex;gap:15px;align-items:flex-start" onclick="window.docsGo(\'detail\',{docId:' + d.id + '})">' + docBadge(d.type) +
            '<div style="flex:1;min-width:0"><div style="display:flex;align-items:center;gap:10px"><span style="font-size:14.5px;font-weight:700;color:var(--text-primary)">' + docEsc(d.title) + '</span><span style="font-size:11px;color:var(--text-tertiary)">' + docEsc(d.sub) + '</span></div>' +
            '<div style="font-size:12.5px;color:var(--text-secondary);margin-top:6px">' + docEsc(d.docType) + ' · ' + docEsc(d.from) + ' · ' + docEsc(d.date) + '</div>' +
            (tags ? '<div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:9px">' + tags + '</div>' : '') + '</div>' +
            '<span class="docs-conf" style="color:' + docEsc(d.confColor) + '">' + docEsc(d.conf) + '</span></div>';
        }).join('') + '</div>';
      }


      async function renderWbs() {
        var gen = ++_wbsRenderGen;
        pageContainer.innerHTML = skeleton();
        try {
          var projects = await window.API.getProjectList();
          if (gen !== _wbsRenderGen) return;
          projects = (Array.isArray(projects) ? projects : []).filter(function(p) { return p && p.code; });

          if (projects.length === 0) {
            pageContainer.innerHTML = wbsHeaderHtml('') + wbsNoProjectsHtml();
            return;
          }

          var codes = projects.map(function(p) { return p.code; });
          if (!window.WBS_CURRENT_PROJECT || codes.indexOf(window.WBS_CURRENT_PROJECT) < 0) {
            window.WBS_CURRENT_PROJECT = codes[0];
          }
          var projectId = window.WBS_CURRENT_PROJECT;
          var projOptions = projects.map(function(p) {
            return '<option value="' + wbsEsc(p.code) + '"' + (p.code === projectId ? ' selected' : '') + '>' + wbsEsc(p.code) + ' — ' + wbsEsc(p.name) + '</option>';
          }).join('');
          var headerHtml = wbsHeaderHtml(projOptions);

          var results = await Promise.all([
            window.API.getProjectWbsTree(projectId),
            window.API.getProjectProgressSummary(projectId),
            window.API.getTodayWbsWork(projectId),
            window.API.getProcurement(projectId)
          ]);
          if (gen !== _wbsRenderGen) return;
          var treeRes = results[0], sumRes = results[1], todayRes = results[2], procureRes = results[3];
          window._wbsProcure = procureRes; window._wbsToday = todayRes;

          // 서버 오류를 "WBS 없음"으로 위장하지 않는다 — 오류는 오류로 표시.
          if (!treeRes || treeRes.success !== true) {
            pageContainer.innerHTML = headerHtml +
              '<div class="panel"><div class="panel-body" style="padding:40px 24px;text-align:center">' +
              '<i class="ph ph-warning-circle" style="font-size:40px;color:#ef4444"></i>' +
              '<div style="font-size:15px;font-weight:700;color:var(--text-primary);margin:10px 0 6px">WBS 데이터를 불러오지 못했습니다</div>' +
              '<div style="font-size:12px;color:var(--text-secondary);margin-bottom:16px">' + wbsEsc((treeRes && treeRes.error) || '알 수 없는 오류') + '</div>' +
              '<button class="btn-secondary" onclick="window.refreshWbs()"><i class="ph ph-arrows-clockwise"></i> 다시 시도</button>' +
              '</div></div>';
            return;
          }

          var tree = treeRes.stages || [];
          var sumOk = !!(sumRes && sumRes.success);
          var sum = sumOk ? sumRes : { totalWbsCount: 0, progress: 0, completedCount: 0, inProgressCount: 0, stages: [] };
          var sumWarnHtml = sumOk ? '' :
            '<div style="background:rgba(245,158,11,0.12);border:1px solid rgba(245,158,11,0.4);border-radius:8px;padding:10px 14px;margin-bottom:14px;font-size:12px;color:#f59e0b">' +
            '<i class="ph ph-warning"></i> 진척률 요약을 불러오지 못했습니다' + ((sumRes && sumRes.error) ? ': ' + wbsEsc(sumRes.error) : '') + ' — 아래 진척률/KPI 수치는 실제와 다를 수 있습니다.</div>';

          if (tree.length === 0) {
            // 현장(site) 스코프 때문에 비어 보이는 경우와 진짜 WBS 가 없는 경우를 구분.
            var unscopedTotal = Number(treeRes.unscopedTotal) || 0;
            pageContainer.innerHTML = headerHtml + (unscopedTotal > 0 ? wbsSiteScopedHtml(projectId, unscopedTotal) : wbsEmptyTreeHtml(projectId));
            return;
          }

          // Stage별 진척률 맵 (서버 공수 가중 집계).
          var stageProgressMap = {};
          (sum.stages || []).forEach(function(s) { stageProgressMap[String(s.stage_no)] = s.progress; });

          // 통계 집계 + 편집 모달용 SubTask 인덱스.
          var totalSubTasks = 0, totalManhours = 0, ehsHigh = 0, tbmGatedCount = 0;
          var criticalCount = 0, criticalDone = 0, cardsToday = 0, plannedCost = 0;
          var byCompany = {};
          window._wbsSubIndex = {};
          tree.forEach(function(stage) {
            (stage.tasks || []).forEach(function(task) {
              (task.sub_tasks || []).forEach(function(sub) {
                totalSubTasks++;
                var mh = parseFloat(sub.manhours) || 0;
                totalManhours += mh;
                plannedCost += parseFloat(sub.plannedCost) || 0;
                var comp = sub.company || '';
                if (comp) {
                  if (!byCompany[comp]) byCompany[comp] = { mh: 0, doneMh: 0 };
                  byCompany[comp].mh += mh;
                  if (sub.status === '완료') byCompany[comp].doneMh += mh;
                }
                if (sub.ehs === 'high') ehsHigh++;
                if (sub.isCritical) { criticalCount++; if (sub.status === '완료') criticalDone++; }
                if (sub.hasCardToday) cardsToday++;
                if (sub.tbmGated) tbmGatedCount++;
                window._wbsSubIndex[sub.wbs_id] = sub;
              });
            });
          });
          var companies = Object.keys(byCompany).sort(function(a, b) { return byCompany[b].mh - byCompany[a].mh; });

          // KPI 는 딱 3장 — 얼마나 왔나, 준공을 쥔 작업은 어떤가, 오늘 막힌 건 없나.
          // 일곱 장이면 어느 숫자를 봐야 하는지부터 물어봐야 한다. 공수·고위험·진행중
          // 수는 상세(트리)와 안전 화면의 소관이다.
          var kpiHtml = '<div class="kpi-row" style="grid-template-columns:repeat(3,1fr)">' +
            '<div class="kpi-card" style="border-left:3px solid #7c3aed"><div class="kpi-label">전체 진척률</div><div class="kpi-value" style="color:#7c3aed">' + (sum.progress || 0) + '%</div>' +
            '<div style="height:4px;background:var(--bg-base);border-radius:2px;overflow:hidden;margin-top:6px"><div style="height:100%;width:' + (sum.progress || 0) + '%;background:linear-gradient(90deg,#7c3aed,#2563eb)"></div></div>' +
            '<div class="kpi-meta"><span style="color:var(--text-secondary)">작업 ' + (sum.completedCount || 0) + '/' + totalSubTasks + ' 완료' +
            window.WbsCostSummary.ledgerText(sum.cost) +
            '</span></div></div>' +
            '<div class="kpi-card" style="border-left:3px solid #ef4444"><div class="kpi-label">준공을 쥔 작업 (임계경로)</div><div class="kpi-value" style="color:#ef4444">' + criticalDone + '<span style="font-size:15px;color:var(--text-tertiary)"> / ' + criticalCount + '</span></div><div class="kpi-meta"><span style="color:var(--text-secondary)">' + (sum.projectedEnd ? '예상 준공 ' + sum.projectedEnd + ' — 이 작업이 늦으면 그대로 밀립니다' : '이 작업이 늦으면 준공일이 그대로 밀립니다') + '</span></div></div>' +
            '<div class="kpi-card"><div class="kpi-label">오늘 안전카드</div><div class="kpi-value" style="color:' + (cardsToday > 0 ? '#3b82f6' : 'var(--text-tertiary)') + '">' + cardsToday + '</div><div class="kpi-meta"><span style="color:' + (tbmGatedCount > 0 ? '#f59e0b' : 'var(--text-secondary)') + '">' + (tbmGatedCount > 0 ? 'TBM 대기 ' + tbmGatedCount + '건 — 서명해야 시작됩니다' : '오늘 계획됨') + '</span></div></div>' +
            '</div>';

          kpiHtml += window.WbsCostSummary.laborHtml(sum.labor_attribution);

          // 협력사 작업 부하 (DB 데이터 기반 동적 목록).
          var companyBars = companies.map(function(c) {
            var mh = byCompany[c].mh;
            var pct = totalManhours > 0 ? (mh / totalManhours * 100) : 0;
            var donePct = mh > 0 ? Math.round(byCompany[c].doneMh / mh * 100) : 0;
            var color = wbsCompanyColor(c, companies);
            return '<div style="margin-bottom:10px"><div style="display:flex;justify-content:space-between;align-items:center;font-size:12px;margin-bottom:4px">' +
              '<span style="color:var(--text-secondary);font-weight:600">' + wbsEsc(c) + '</span>' +
              '<span class="cell-mono" style="color:var(--text-tertiary)">' + mh.toLocaleString() + ' MH · ' + pct.toFixed(0) + '% <span style="color:' + color + '">(완료 ' + donePct + '%)</span></span></div>' +
              '<div style="height:8px;background:var(--bg-base);border-radius:4px;overflow:hidden"><div style="height:100%;width:' + pct + '%;background:' + color + ';opacity:0.9"></div></div></div>';
          }).join('');

          // Stage별 진척 요약.
          var stageBars = tree.map(function(stage, sIdx) {
            var pct = Number(stageProgressMap[String(stage.stage_no)]) || 0;
            var count = 0;
            (stage.tasks || []).forEach(function(t) { count += (t.sub_tasks || []).length; });
            var color = pct >= 100 ? '#10b981' : pct > 0 ? '#f59e0b' : 'var(--text-tertiary)';
            return '<div style="display:grid;grid-template-columns:auto 1fr auto;gap:10px;align-items:center;margin-bottom:10px">' +
              '<span class="cell-mono" style="font-size:11px;font-weight:700;color:#a78bfa;min-width:70px">S' + wbsEsc(stage.stage_no || sIdx + 1) + ' · ' + count + '개</span>' +
              '<div><div style="font-size:12px;color:var(--text-secondary);margin-bottom:3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:280px">' + wbsEsc(stage.stage_name || '') + '</div>' +
              '<div style="height:6px;background:var(--bg-base);border-radius:3px;overflow:hidden"><div style="height:100%;width:' + pct + '%;background:' + color + '"></div></div></div>' +
              '<span class="cell-mono" style="font-size:12px;font-weight:700;color:' + color + ';min-width:40px;text-align:right">' + pct + '%</span></div>';
          }).join('');

          // 보고서 성격의 두 패널은 접어 둔다 — 매일 보는 화면의 기본값은 얇아야 한다.
          var panelsHtml = '<details style="margin-bottom:18px"><summary style="cursor:pointer;font-size:13px;font-weight:700;color:var(--text-secondary);padding:8px 4px"><i class="ph ph-chart-bar"></i> 협력사 부하 · 단계별 진척 보고서 펼치기</summary>' +
            '<div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-top:10px">' +
            '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-buildings"></i> 협력사 작업 부하</div></div>' +
            '<div class="panel-body">' + (companyBars || '<div style="color:var(--text-tertiary);text-align:center;padding:20px;font-size:12px">협력사 배정 데이터가 없습니다</div>') + '</div></div>' +
            '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-steps"></i> 단계별 진척</div></div>' +
            '<div class="panel-body">' + stageBars + '</div></div></div></details>';

          // WBS 트리 — 컬럼 헤더 + Stage(접기) > Task > SubTask 행.
          var colHeader = '<div style="display:grid;grid-template-columns:' + WBS_GRID_COLS + ';gap:10px;align-items:center;padding:6px 12px;font-size:10px;font-weight:700;color:var(--text-tertiary);letter-spacing:0.05em">' +
            '<span>상태</span><span>작업명</span><span>공종 · 담당</span><span style="text-align:right">일수</span><span>진척</span><span style="text-align:right">액션</span></div>';

          var openAll = tree.length <= 4;
          var treeHtml = tree.map(function(stage, sIdx) {
            var stageMh = 0, subCount = 0, stageCompleted = 0;
            (stage.tasks || []).forEach(function(t) { (t.sub_tasks || []).forEach(function(s) {
              stageMh += parseFloat(s.manhours) || 0;
              subCount++;
              if (s.status === '완료') stageCompleted++;
            }); });
            var stagePct = Number(stageProgressMap[String(stage.stage_no)]) || 0;
            var stageColor = stagePct >= 100 ? '#10b981' : stagePct > 0 ? '#f59e0b' : '#7c3aed';

            var tasksHtml = (stage.tasks || []).map(function(task) {
              var taskTotal = (task.sub_tasks || []).length, taskCompleted = 0;
              (task.sub_tasks || []).forEach(function(s) { if (s.status === '완료') taskCompleted++; });
              var taskPct = taskTotal > 0 ? Math.round(taskCompleted / taskTotal * 100) : 0;

              var subHtml = (task.sub_tasks || []).map(function(sub) {
                var status = sub.status || '검수완료';
                var isDone = status === '완료';
                var isProg = status === '진행중';
                var ehsBadge = sub.ehs === 'high'
                  ? '<span style="background:rgba(239,68,68,0.15);color:#ef4444;font-size:10px;padding:2px 7px;border-radius:4px;font-weight:700;margin-left:8px;white-space:nowrap"><i class="ph ph-warning"></i> 고위험</span>'
                  : sub.ehs === 'medium'
                    ? '<span style="background:rgba(245,158,11,0.15);color:#f59e0b;font-size:10px;padding:2px 7px;border-radius:4px;font-weight:700;margin-left:8px;white-space:nowrap">주의</span>' : '';
                var safetyChip = wbsSafetyChip(sub);
                var compColor = wbsCompanyColor(sub.company, companies);
                var progColor = isDone ? '#10b981' : isProg ? '#f59e0b' : 'var(--text-tertiary)';
                var nameStyle = isDone ? 'color:var(--text-secondary);text-decoration:line-through;opacity:0.8' : 'color:var(--text-primary)';
                // 상태 워크플로: 검수완료/보류 → [시작] · 진행중 → [완료] · 완료 → [되돌리기]
                var actionBtn;
                if (isDone) {
                  actionBtn = '<button onclick="event.stopPropagation();window.toggleWbsComplete(\'' + wbsJsArg(sub.wbs_id) + '\',\'검수완료\')" style="background:none;border:1px solid var(--border-default);color:var(--text-secondary);border-radius:6px;padding:4px 10px;font-size:11px;font-weight:700;cursor:pointer;white-space:nowrap"><i class="ph ph-arrow-counter-clockwise"></i> 되돌리기</button>';
                } else if (isProg) {
                  actionBtn = '<button onclick="event.stopPropagation();window.toggleWbsComplete(\'' + wbsJsArg(sub.wbs_id) + '\',\'완료\')" style="background:#10b981;color:white;border:none;border-radius:6px;padding:4px 10px;font-size:11px;font-weight:700;cursor:pointer;white-space:nowrap"><i class="ph ph-check"></i> 완료</button>';
                } else if (!sub.hasCardToday) {
                  // 안전 없이 공정 없다 — 카드가 없으면 시작이 아니라 "안전계획"이 먼저다.
                  actionBtn = '<button onclick="event.stopPropagation();window.createWbsSafetyCard(\'' + wbsJsArg(sub.wbs_id) + '\')" title="오늘자 안전 작업카드를 만들고 인원·장비를 배정합니다" style="background:rgba(59,130,246,0.15);color:#3b82f6;border:1px solid rgba(59,130,246,0.4);border-radius:6px;padding:4px 10px;font-size:11px;font-weight:700;cursor:pointer;white-space:nowrap"><i class="ph ph-shield-plus"></i> 안전계획</button>';
                } else {
                  actionBtn = '<button onclick="event.stopPropagation();window.toggleWbsComplete(\'' + wbsJsArg(sub.wbs_id) + '\',\'진행중\')" ' + (sub.tbmGated ? 'title="TBM 미완료 — 오늘 안전카드의 TBM/서명 완료 후 시작할 수 있습니다" ' : '') + 'style="background:' + (sub.tbmGated ? 'var(--bg-base)' : 'rgba(245,158,11,0.15)') + ';color:#f59e0b;border:1px solid rgba(245,158,11,0.4);border-radius:6px;padding:4px 10px;font-size:11px;font-weight:700;cursor:pointer;white-space:nowrap"><i class="ph ' + (sub.tbmGated ? 'ph-lock-key' : 'ph-play') + '"></i> 시작</button>';
                }
                actionBtn += '<button onclick="event.stopPropagation();window.openWbsEditModal(\'' + wbsJsArg(sub.wbs_id) + '\')" title="상세 편집" style="background:none;border:none;color:var(--text-tertiary);cursor:pointer;padding:4px;font-size:14px"><i class="ph ph-pencil-simple"></i></button>';

                var rowBorder = sub.isCritical ? 'border-left:3px solid #ef4444;' : 'border-left:3px solid transparent;';

                // 6열 — ID·인원·공수는 이름 클릭(편집 모달)에서 본다. 표는 "무엇을,
                // 누가, 얼마나 됐고, 다음에 뭘 누르나"만 답하면 된다.
                return '<div class="wbs-subtask" data-wbsid="' + wbsEsc(sub.wbs_id) + '" style="display:grid;grid-template-columns:' + WBS_GRID_COLS + ';gap:10px;align-items:center;padding:7px 12px;border-radius:6px;' + rowBorder + 'background:' + (isDone ? 'rgba(16,185,129,0.05)' : 'transparent') + ';border-bottom:1px solid var(--border-subtle)">' +
                  '<span>' + wbsStatusPill(status) + '</span>' +
                  '<span style="font-size:13px;' + nameStyle + ';cursor:pointer;min-width:0" title="' + wbsEsc(sub.activity_id || sub.sub_no || '') + (sub.crewText ? ' · ' + wbsEsc(sub.crewText) : '') + '" onclick="window.openWbsEditModal(\'' + wbsJsArg(sub.wbs_id) + '\')">' + wbsEsc(sub.sub_name || '') + wbsCpBadge(sub) + ehsBadge + safetyChip + wbsPredsChip(sub) + '</span>' +
                  '<span style="font-size:11px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" title="공종: ' + wbsEsc(wbsTradeLabel(sub.trade)) + (sub.company ? ' / 협력사: ' + wbsEsc(sub.company) : ' / 협력사 미배정') + '"><span style="color:var(--text-secondary)">' + wbsEsc(wbsTradeLabel(sub.trade)) + '</span>' + (sub.company ? ' <span style="color:' + compColor + ';font-weight:700">· ' + wbsEsc(sub.company) + '</span>' : ' <span style="color:var(--text-tertiary);font-weight:400">· 미배정</span>') + '</span>' +
                  '<span class="cell-mono" style="font-size:11px;color:var(--text-secondary);text-align:right">' + (sub.days || 0) + '</span>' +
                  wbsProgressBar(sub.progress, progColor, 100) +
                  '<span style="display:flex;align-items:center;justify-content:flex-end;gap:2px">' + actionBtn + '</span>' +
                  '</div>';
              }).join('');

              return '<div style="margin-bottom:14px">' +
                '<div style="display:flex;align-items:center;gap:10px;margin-bottom:4px;padding:7px 12px;background:rgba(124,58,237,0.07);border-left:3px solid #7c3aed;border-radius:4px">' +
                '<span class="cell-mono" style="font-size:11px;color:#a78bfa;font-weight:700">Task ' + wbsEsc(task.task_no || '') + '</span>' +
                '<span style="font-size:13px;color:var(--text-primary);font-weight:600">' + wbsEsc(task.task_name || '') + '</span>' +
                '<span style="margin-left:auto;display:flex;align-items:center;gap:10px;font-size:11px;color:var(--text-tertiary)">' +
                '<span class="cell-mono">' + taskCompleted + '/' + taskTotal + '</span>' +
                '<div style="width:70px;height:5px;background:var(--bg-base);border-radius:3px;overflow:hidden"><div style="height:100%;width:' + taskPct + '%;background:#10b981"></div></div>' +
                '<span class="cell-mono" style="color:var(--text-secondary);font-weight:700;min-width:32px;text-align:right">' + taskPct + '%</span>' +
                '</span></div>' + colHeader + subHtml + '</div>';
            }).join('');

            return '<details ' + (openAll || sIdx === 0 ? 'open' : '') + ' style="margin-bottom:14px;border:1px solid var(--border-default);border-radius:10px;overflow:hidden">' +
              '<summary style="padding:13px 16px;background:var(--bg-surface-elevated);cursor:pointer;display:flex;align-items:center;gap:12px;list-style:none">' +
              '<i class="ph ph-caret-right" style="transition:transform 0.2s"></i>' +
              '<span style="background:' + stageColor + ';color:white;padding:3px 10px;border-radius:4px;font-size:11px;font-weight:700;white-space:nowrap">STAGE ' + wbsEsc(stage.stage_no || sIdx + 1) + '</span>' +
              '<span style="font-size:15px;font-weight:700;color:var(--text-primary)">' + wbsEsc(stage.stage_name || '') + '</span>' +
              '<div style="margin-left:auto;display:flex;align-items:center;gap:14px;font-size:12px;color:var(--text-secondary)">' +
              '<span class="cell-mono"><i class="ph ph-check-circle" style="color:#10b981"></i> ' + stageCompleted + '/' + subCount + '</span>' +
              '<span class="cell-mono"><i class="ph ph-clock"></i> ' + stageMh.toLocaleString() + ' MH</span>' +
              '<div style="display:flex;align-items:center;gap:8px"><div style="width:110px;height:7px;background:var(--bg-base);border-radius:4px;overflow:hidden"><div style="height:100%;width:' + stagePct + '%;background:' + stageColor + '"></div></div>' +
              '<span class="cell-mono" style="color:' + stageColor + ';font-weight:700;min-width:40px;text-align:right">' + stagePct + '%</span></div>' +
              '</div></summary>' +
              '<div style="padding:12px 16px;overflow-x:auto"><div style="min-width:900px">' + tasksHtml + '</div></div></details>';
          }).join('');

          var treePanel = '<div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-list-checks"></i> WBS 구조 — ' + wbsEsc(projectId) + '</div>' +
            '<div style="display:flex;align-items:center;gap:10px;font-size:11px;color:var(--text-tertiary)">' +
            Object.keys(WBS_STATUS_META).map(function(s) {
              return '<span style="display:inline-flex;align-items:center;gap:4px"><span style="width:8px;height:8px;border-radius:50%;background:' + WBS_STATUS_META[s].color + '"></span>' + s + '</span>';
            }).join('') +
            '</div></div>' +
            '<div class="panel-body">' + treeHtml + '</div></div>';

          // 뷰 전환: 공정표(간트) ↔ 상세(트리). 기본은 공정표.
          var vm = window._wbsViewMode || 'gantt';
          var viewToggle = '<div style="display:inline-flex;gap:2px;background:var(--bg-base);border:1px solid var(--border-default);border-radius:9px;padding:3px;margin-bottom:14px">' +
            '<button id="wbs-view-gantt-btn" onclick="window.setWbsView(\'gantt\')" style="border:none;border-radius:6px;padding:6px 14px;font-size:12px;font-weight:700;cursor:pointer;background:' + (vm === 'gantt' ? '#7c3aed' : 'transparent') + ';color:' + (vm === 'gantt' ? '#fff' : 'var(--text-secondary)') + '"><i class="ph ph-chart-bar-horizontal"></i> 공정표</button>' +
            '<button id="wbs-view-tree-btn" onclick="window.setWbsView(\'tree\')" style="border:none;border-radius:6px;padding:6px 14px;font-size:12px;font-weight:700;cursor:pointer;background:' + (vm === 'tree' ? '#7c3aed' : 'transparent') + ';color:' + (vm === 'tree' ? '#fff' : 'var(--text-secondary)') + '"><i class="ph ph-list-checks"></i> 상세</button>' +
            '</div>';
          var ganttHtml = wbsGanttPanel(tree, projectId);

          // 폰에서는 간트를 쓸 수 없다(가로 스크롤 2중 + 툴팁 의존). 현장의 실사용은
          // "오늘 뭘 하고 뭘 누르나"이므로 오늘 할 일만 남긴다. 전체 공정표는 PC 에서.
          if (window.innerWidth < 768) {
            pageContainer.innerHTML = headerHtml + sumWarnHtml + kpiHtml + wbsTodayPanel(todayRes) +
              '<div style="text-align:center;color:var(--text-tertiary);font-size:12px;padding:10px 16px">전체 공정표(간트)와 상세 목록은 PC 화면에서 보입니다.<br>보고는 K-TALK 현장 상황실 방에 쓰면 AI 가 반영을 제안합니다.</div>';
            return;
          }

          // 주간 계획(LPS) — 접혀 있다가 펼치면 그때 불러온다(화면 한 장 원칙 유지).
          var weeklyHtml = '<details id="wbs-weekly" style="margin:10px 0;border:1px solid var(--border-color);border-radius:10px;background:var(--bg-surface)" ontoggle="if(this.open) window.loadWeeklyPlan(\'' + projectId + '\')">' +
            '<summary style="cursor:pointer;padding:10px 14px;font-size:13px;font-weight:700;color:var(--text-primary)">📅 주간 계획 — 3주 선행 · 이번 주 약속(PPC)</summary>' +
            '<div id="wbs-weekly-body" style="padding:0 14px 12px;font-size:12px;color:var(--text-secondary)">불러오는 중…</div></details>';

          // 순서가 곧 우선순위다: 오늘 할 일 → 숫자 3개 → 주간 계획(접힘) → 공정표.
          pageContainer.innerHTML = headerHtml + sumWarnHtml + wbsOpsBlock(todayRes, procureRes) + kpiHtml + weeklyHtml + viewToggle +
            '<div id="wbs-view-gantt"' + (vm === 'gantt' ? '' : ' style="display:none"') + '>' + ganttHtml + '</div>' +
            '<div id="wbs-view-tree"' + (vm === 'tree' ? '' : ' style="display:none"') + '>' + panelsHtml + treePanel + '</div>';

        } catch (err) {
          if (gen !== _wbsRenderGen) return;
          renderError('WBS 데이터 로딩 실패: ' + err.message);
          console.error(err);
        }
      }

      window.changeWbsProject = function(projectId) {
        window.WBS_CURRENT_PROJECT = projectId;
        renderWbs();
      };

      window.refreshWbs = function() {
        if (window.apiCache) {
          Object.keys(window.apiCache).forEach(function(k) {
            if (k.indexOf('api_getProjectList') >= 0 || k.indexOf('api_getProjectWbsTree') >= 0 || k.indexOf('api_getProjectProgressSummary') >= 0 || k.indexOf('api_getSafetyWorkItems') >= 0 || k.indexOf('api_getTodayWbsWork') >= 0 || k.indexOf('api_getWbsLabor') >= 0) {
              delete window.apiCache[k];
            }
          });
        }
        renderWbs();
      };

      // ── 주간 계획(LPS) 패널 ─────────────────────────────────────────
      // 3주 선행 뷰: 주별 작업 + 시작 가능(ready)/제약, 이번 주 약속 토글, 지난주 PPC.
      window.loadWeeklyPlan = async function(projectId) {
        var body = document.getElementById('wbs-weekly-body');
        if (!body || body.dataset.loaded === projectId) return;
        body.dataset.loaded = projectId;
        try {
          var res = await window.API.getWeeklyPlan(projectId);
          if (!res || res.success === false) { body.textContent = (res && res.error) || '주간 계획을 불러오지 못했습니다.'; return; }

          var html = '';
          if (res.ppc) {
            var ppcColor = res.ppc.ppc >= 80 ? '#16a34a' : (res.ppc.ppc >= 60 ? '#f59e0b' : '#ef4444');
            html += '<div style="margin:8px 0;padding:8px 10px;background:var(--bg-base);border-radius:8px">' +
              '<b style="color:' + ppcColor + '">지난주 약속 이행률 ' + res.ppc.ppc + '%</b> — ' + res.ppc.done + '/' + res.ppc.committed + '건 완료' +
              (res.ppc.missed || []).map(function(m) {
                var opts = '<option value="">사유 선택…</option>' + Object.keys(res.reasons || {}).map(function(code) {
                  return '<option value="' + code + '"' + (m.reason === code ? ' selected' : '') + '>' + res.reasons[code] + '</option>';
                }).join('');
                return '<div style="margin-top:3px;color:var(--text-tertiary);display:flex;gap:6px;align-items:center">· 미완료: <span style="color:var(--text-primary)">' + m.name + '</span>' +
                  '<select onchange="window.setMissReason(\'' + m.wbs_id + '\', this.value, \'' + projectId + '\')" style="font-size:11px;border:1px solid var(--border-color);border-radius:6px;background:var(--bg-surface);color:var(--text-primary);padding:1px 4px">' + opts + '</select></div>';
              }).join('') + '</div>';
          } else {
            html += '<div style="margin:8px 0;color:var(--text-tertiary)">지난주 약속 기록이 없습니다. 월요일 아침에 자동으로 제안되고, 아래에서 직접 넣을 수도 있습니다.</div>';
          }

          (res.weeks || []).forEach(function(w) {
            html += '<div style="margin:10px 0 4px;font-weight:700;color:var(--text-primary)">' + w.week +
              ' <span style="font-weight:400;color:var(--text-tertiary)">시작가능 ' + w.readyCount + ' · 막힘 ' + w.blockedCount + '</span></div>';
            (w.items || []).forEach(function(it) {
              var chip = it.ready
                ? '<span style="color:#16a34a;font-weight:700">시작가능</span>'
                : '<span style="color:#ef4444" title="' + (it.constraints || []).join(', ') + '">막힘: ' + (it.constraints || []).join(' · ') + '</span>';
              html += '<div style="display:flex;gap:8px;align-items:center;padding:3px 0;border-bottom:1px dashed var(--border-color)">' +
                (w.week === res.thisWeek
                  ? '<button onclick="window.toggleWeekCommitRow(\'' + it.wbs_id + '\', \'' + projectId + '\')" style="border:1px solid var(--border-color);border-radius:6px;background:' + (it.committed ? '#FEE500' : 'transparent') + ';color:' + (it.committed ? 'rgba(0,0,0,.85)' : 'var(--text-secondary)') + ';font-size:11px;padding:2px 8px;cursor:pointer">' + (it.committed ? '약속됨' : '약속') + '</button>'
                  : '') +
                '<span style="flex:1;color:var(--text-primary)">' + (it.isCritical ? '<span style="color:#ef4444">★</span> ' : '') + it.name + '</span>' +
                '<span style="color:var(--text-tertiary)">' + (it.start || '') + '~' + (it.end || '') + '</span>' + chip + '</div>';
            });
          });
          if (!(res.weeks || []).length) html += '<div style="color:var(--text-tertiary)">앞으로 3주 안에 걸린 작업이 없습니다.</div>';
          body.innerHTML = html;
        } catch (e) {
          body.textContent = '주간 계획 로딩 오류: ' + e.message;
        }
      };

      // 미완료 사유 저장 — 표준 코드라 통계가 된다("왜 매주 늦는가"의 답).
      window.setMissReason = async function(wbsId, code, projectId) {
        var res = await window.API.updateWbsRow(wbsId, { '미완료사유': code });
        if (res && res.success) {
          if (window.apiCache) Object.keys(window.apiCache).forEach(function(k) { if (k.indexOf('api_getWeeklyPlan') >= 0) delete window.apiCache[k]; });
          if (window.showToast) window.showToast('사유를 기록했습니다.', false);
        } else if (window.showToast) {
          window.showToast((res && res.error) || '사유 저장에 실패했습니다.', true);
        }
      };

      window.toggleWeekCommitRow = async function(wbsId, projectId) {
        var res = await window.API.toggleWeekCommit(wbsId);
        if (res && res.success) {
          var body = document.getElementById('wbs-weekly-body');
          if (body) body.dataset.loaded = '';
          if (window.apiCache) Object.keys(window.apiCache).forEach(function(k) { if (k.indexOf('api_getWeeklyPlan') >= 0) delete window.apiCache[k]; });
          window.loadWeeklyPlan(projectId);
        } else if (window.showToast) {
          window.showToast((res && res.error) || '약속 변경에 실패했습니다.', true);
        }
      };

      window.openWbsManualFolder = function() {
        window.open('https://drive.google.com/drive/folders/1rC8RSb966nL3H_vaqKD-LkDLWsNdfnl3', '_blank');
      };

      // CPM 파급 알림 — 이 편집으로 후속 공정이 움직였으면 몇 건이, 준공이 언제로 바뀌는지 말해준다.
      // 조용히 바뀌면 "왜 날짜가 달라졌지?"가 되므로, 바뀐 순간에 말하는 것이 원칙이다.
      window.wbsCpmNotice = function(res) {
        var cpm = res && res.cpm;
        if (!cpm || cpm.skipped || !(Number(cpm.movedCount) > 0)) return;
        var msg = '일정 연동: 후속 ' + cpm.movedCount + '건이 함께 이동했습니다';
        if (cpm.projectedEnd) msg += ' · 예상 준공 ' + cpm.projectedEnd;
        if (window.showToast) window.showToast(msg, false);
      };

      // 빠른 상태 전환 (시작/완료/되돌리기) — TBM 게이트는 서버가 판정.
      window.toggleWbsComplete = async function(wbsId, newStatus) {
        if (window.apiCache) {
          Object.keys(window.apiCache).forEach(function(k) {
            if (k.indexOf('api_getProjectWbsTree') >= 0 || k.indexOf('api_getProjectProgressSummary') >= 0) {
              delete window.apiCache[k];
            }
          });
        }
        var safeId = (window.CSS && CSS.escape) ? CSS.escape(wbsId) : String(wbsId).replace(/["\\]/g, '\\$&');
        var row = document.querySelector('.wbs-subtask[data-wbsid="' + safeId + '"]');
        if (row) {
          row.style.opacity = '0.5';
          row.style.pointerEvents = 'none';
        }
        try {
          var res = await window.API.markWbsStatus(wbsId, newStatus);
          if (res && res.success) {
            window.wbsCpmNotice(res);
            renderWbs();
          } else {
            alert((res && res.error) || '상태 변경에 실패했습니다.');
            if (row) { row.style.opacity = ''; row.style.pointerEvents = ''; }
          }
        } catch (e) {
          alert('오류: ' + e.message);
          if (row) { row.style.opacity = ''; row.style.pointerEvents = ''; }
        }
      };

      // 공정 → 안전. "작업을 시작한다"는 곧 "오늘 이 작업의 안전계획을 세운다"는 뜻이다.
      //
      // 날짜는 반드시 서버가 정한다. 브라우저에서 계산하면(특히 toISOString 은 UTC) 현장 시간대와
      // 어긋나 "내일자" 카드가 만들어지고, 게이트가 오늘 카드를 못 찾아 안전 확인 없이 공정이 시작된다.
      window.createWbsSafetyCard = async function(wbsId) {
        var sub = (window._wbsSubIndex || {})[wbsId] || {};

        var lines = ['오늘자 안전 작업카드를 만들까요?', '', '작업: ' + (sub.sub_name || wbsId)];
        if (sub.crewText) lines.push('투입: ' + sub.crewText + (sub.crewSize ? ' (약 ' + sub.crewSize + '명)' : ''));
        if (sub.equipment && sub.equipment.length) lines.push('장비: ' + sub.equipment.join(', '));
        if (sub.ehs === 'high') lines.push('⚠ 고위험 작업입니다.');
        lines.push('', '카드 생성 후 안전관리 화면에서 계획서 → TBM/서명을 진행하세요.');
        lines.push('TBM 이 완료되어야 이 공정을 시작할 수 있습니다.');

        if (!confirm(lines.join('\n'))) return;

        try {
          var res = await window.API.createSafetyCardForWbs(wbsId, null); // null = 서버가 오늘을 정함
          if (res && res.success) {
            showToast(res.created
              ? res.date + ' 안전 작업카드 ' + res.work_code + ' 생성됨 — 안전관리에서 TBM 을 진행하세요.'
              : '이미 ' + res.date + ' 카드(' + res.work_code + ')가 있습니다.');
            window.refreshWbs();
          } else {
            alert((res && res.error) || '안전카드 생성에 실패했습니다.');
          }
        } catch (e) {
          alert('오류: ' + e.message);
        }
      };

      // 인원 모달 — 계획(공정표) 대비 실투입(안전카드 서명 → 출퇴근 → 급여)을 한 화면에서 본다.
      // 여기서 서명란에 실제 직원을 배정하면 그 사람의 그날 근무시간이 이 공정에 귀속된다.
      window.openWbsLaborModal = async function(wbsId) {
        var modal = document.createElement('div');
        modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.7);z-index:9999;display:flex;align-items:center;justify-content:center';
        modal.innerHTML = '<div style="background:var(--bg-panel);border:1px solid var(--border-default);border-radius:14px;padding:24px;width:680px;max-height:82vh;overflow-y:auto"><div style="text-align:center;padding:30px;color:var(--text-tertiary)">불러오는 중...</div></div>';
        document.body.appendChild(modal);
        modal.addEventListener('click', function(e) { if (e.target === modal) modal.remove(); });

        var box = modal.firstChild;
        try {
          var results = await Promise.all([window.API.getWbsLabor(wbsId), window.API.getAssignableEmployees()]);
          var labor = results[0];
          window._assignableEmployees = Array.isArray(results[1]) ? results[1] : [];

          if (!labor || !labor.success) {
            box.innerHTML = '<div style="padding:24px;text-align:center;color:var(--status-danger)">' + wbsEsc((labor && labor.error) || '불러오지 못했습니다.') + '</div>';
            return;
          }

          var pct = labor.consumedPct;
          var pctColor = pct === null ? 'var(--text-tertiary)' : pct > 100 ? '#ef4444' : pct > 80 ? '#f59e0b' : '#10b981';

          var daysHtml = (labor.days || []).length === 0
            ? '<div style="padding:24px;text-align:center;color:var(--text-tertiary);font-size:12px">아직 안전 작업카드가 없습니다.<br>공정 행의 <strong>안전계획</strong> 버튼으로 오늘자 카드를 만드세요.</div>'
            : labor.days.map(function(d) {
                var people = (d.people || []).map(function(p) {
                  var hrs = p.hours === null
                    ? '<span style="color:#f59e0b">' + wbsEsc(p.allocationReason || '기록 확인 필요') + '</span>'
                    : '<span class="cell-mono" style="color:#10b981">' + p.hours + 'h</span>';
                  return '<div style="display:flex;align-items:center;gap:8px;font-size:12px;padding:3px 0">' +
                    '<i class="ph ph-user-circle" style="color:var(--text-tertiary)"></i>' +
                    '<span style="color:var(--text-primary)">' + wbsEsc(p.name) + '</span>' +
                    '<span style="color:var(--text-tertiary);font-size:10px">' + wbsEsc(p.role || '') + '</span>' +
                    '<span style="margin-left:auto">' + hrs + '</span></div>' +
                    '<div style="font-size:11px;color:var(--text-tertiary);padding:0 0 5px 24px">노무원가 · ' + (p.cost == null ? wbsEsc(p.costReason || '근거 확인 필요') : '$' + Number(p.cost).toLocaleString()) + '</div>';
                }).join('') || '<div style="font-size:11px;color:var(--text-tertiary);padding:3px 0">서명한 인원이 없습니다.</div>';

                return '<div style="border:1px solid var(--border-default);border-radius:8px;padding:12px;margin-bottom:8px">' +
                  '<div style="display:flex;align-items:center;gap:10px;margin-bottom:8px">' +
                  '<span class="cell-mono" style="font-size:12px;font-weight:700;color:var(--text-primary)">' + wbsEsc(d.date) + '</span>' +
                  '<span class="cell-mono" style="font-size:10px;color:var(--text-tertiary)">' + wbsEsc(d.workCode) + '</span>' +
                  (d.tbmCleared
                    ? '<span style="background:rgba(16,185,129,0.15);color:#10b981;font-size:10px;padding:2px 7px;border-radius:4px;font-weight:700">TBM 완료</span>'
                    : '<span style="background:rgba(245,158,11,0.15);color:#f59e0b;font-size:10px;padding:2px 7px;border-radius:4px;font-weight:700">TBM 대기</span>') +
                  '<span style="margin-left:auto;font-size:11px;color:var(--text-secondary)">서명 ' + d.signedCount + '/' + d.slotCount + ' · 실근무 <strong class="cell-mono" style="color:var(--text-primary)">' + (d.hours == null ? '배분·기록 확인 필요' : d.hours + 'h') + '</strong></span>' +
                  '<button class="btn-secondary" style="padding:3px 9px;font-size:11px" onclick="window.openSignerAssign(\'' + wbsJsArg(d.workCode) + '\',\'' + wbsJsArg(d.date) + '\')"><i class="ph ph-user-plus"></i> 인원 배정</button>' +
                  '</div>' + people + '</div>';
              }).join('');

          box.innerHTML =
            '<h3 style="margin:0 0 4px 0;display:flex;align-items:center;gap:8px"><i class="ph ph-users-three" style="color:#3b82f6"></i> 인원 · 실투입</h3>' +
            '<div style="font-size:12px;color:var(--text-tertiary);margin-bottom:16px">' + wbsEsc(labor.name) + ' <span style="font-family:monospace">· ' + wbsEsc(wbsId) + '</span></div>' +
            '<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-bottom:16px">' +
            '<div style="background:var(--bg-base);border-radius:8px;padding:12px"><div style="font-size:11px;color:var(--text-tertiary)">계획 인원</div><div style="font-size:18px;font-weight:700;color:var(--text-primary)">' + (labor.plannedCrew !== null ? labor.plannedCrew + '명' : '-') + '</div></div>' +
            '<div style="background:var(--bg-base);border-radius:8px;padding:12px"><div style="font-size:11px;color:var(--text-tertiary)">계획 공수</div><div style="font-size:18px;font-weight:700;color:var(--text-primary)">' + labor.plannedHours + ' MH</div></div>' +
            '<div style="background:var(--bg-base);border-radius:8px;padding:12px"><div style="font-size:11px;color:var(--text-tertiary)">실투입 (출퇴근 기준)</div><div style="font-size:18px;font-weight:700;color:' + pctColor + '">' + (labor.actualHours == null ? '배분·기록 확인 필요' : labor.actualHours + 'h') + (pct !== null ? ' <span style="font-size:12px">(' + pct + '%)</span>' : '') + '</div></div>' +
            '</div>' +
            '<div style="font-size:12px;color:var(--text-secondary);margin-bottom:12px">확정 급여 기준 노무원가 · <strong>' + (labor.actualLaborCost == null ? '근거·배분 확인 필요' : '$' + Number(labor.actualLaborCost).toLocaleString()) + '</strong></div>' +
            (labor.hoursComplete === false ? '<p style="font-size:12px;color:#f59e0b">여러 작업의 참여 서명을 하루 전체 근무시간으로 중복 합산하지 않습니다. 작업별 시간 배분 또는 출퇴근 기록을 확인하세요.</p>' : '') +
            '<div style="font-size:12px;font-weight:700;color:var(--text-secondary);margin-bottom:8px">일자별 투입</div>' +
            daysHtml +
            '<button class="btn-secondary" style="width:100%;margin-top:10px" onclick="this.closest(\'div[style*=fixed]\').remove()">닫기</button>';
        } catch (e) {
          box.innerHTML = '<div style="padding:24px;text-align:center;color:var(--status-danger)">오류: ' + wbsEsc(e.message) + '</div>';
        }
      };

      // 서명란에 실제 직원 배정 — 여기가 "인원 몇 명"이 실제 사람이 되는 지점이다.
      window.openSignerAssign = async function(workCode, date) {
        var res = await gsRun('api_getSafetyWorkItems', [], null);
        var card = (res && res.items || []).filter(function(c) { return c.id === workCode; })[0];
        if (!card) { alert('안전카드를 찾을 수 없습니다: ' + workCode); return; }

        // 그날 출근한 사람(출근 기록 기준)을 우선 배정 — "실제로 누가 일했나"를 확정한다.
        var employees = await window.API.getAssignableEmployees(date || card.date || null);
        employees = Array.isArray(employees) ? employees : [];
        if (employees.length === 0) {
          alert('배정할 직원이 없습니다.\n관리자 → 인원관리에서 직원을 먼저 등록하세요.');
          return;
        }
        var present = employees.filter(function(e) { return e.present; });
        var absent = employees.filter(function(e) { return !e.present; });
        function signerOpt(e, showClock) { return '<option value="' + e.id + '">' + wbsEsc(e.name) + (showClock && e.clockIn ? ' · 출근 ' + wbsEsc(e.clockIn) : '') + (e.number ? ' (' + wbsEsc(e.number) + ')' : '') + '</option>'; }

        var modal = document.createElement('div');
        modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.75);z-index:10000;display:flex;align-items:center;justify-content:center';
        var opts = '<option value="">— 미배정 —</option>' +
          (present.length ? '<optgroup label="오늘 출근 (' + present.length + '명)">' + present.map(function(e) { return signerOpt(e, true); }).join('') + '</optgroup>' : '') +
          (absent.length ? '<optgroup label="미출근 / 기타">' + absent.map(function(e) { return signerOpt(e, false); }).join('') + '</optgroup>' : '');

        var rows = (card.signatures || []).map(function(s, i) {
          var locked = s.signed;
          return '<div style="display:grid;grid-template-columns:88px 1fr auto;gap:10px;align-items:center;padding:7px 0;border-bottom:1px solid var(--border-subtle)">' +
            '<span style="font-size:11px;color:var(--text-tertiary)">' + wbsEsc(s.role || ('인원 ' + (i + 1))) + '</span>' +
            (locked
              ? '<span style="font-size:12px;color:var(--text-primary)">' + wbsEsc(s.name) + '</span><span style="font-size:10px;color:#10b981;white-space:nowrap"><i class="ph ph-check-circle"></i> 서명완료 ' + wbsEsc(s.time) + '</span>'
              : '<select data-sigid="' + s.id + '" class="signer-select" style="background:var(--bg-base);border:1px solid var(--border-default);color:var(--text-primary);padding:6px;border-radius:6px;font-size:12px">' + opts + '</select>' +
                '<span style="font-size:10px;color:var(--text-tertiary);white-space:nowrap">미서명</span>') +
            '</div>';
        }).join('');

        modal.innerHTML = '<div style="background:var(--bg-panel);border:1px solid var(--border-default);border-radius:14px;padding:22px;width:480px;max-height:78vh;overflow-y:auto">' +
          '<h3 style="margin:0 0 4px 0;display:flex;align-items:center;gap:8px"><i class="ph ph-user-plus" style="color:#3b82f6"></i> 인원 배정</h3>' +
          '<div style="font-size:11px;color:var(--text-tertiary);margin-bottom:6px">' + wbsEsc(workCode) + ' · 한 작업만 서명한 날은 출퇴근 시간을 연결합니다. 여러 작업에 참여한 날은 공수 배분 확인이 필요합니다.</div>' +
          (present.length
            ? '<div style="font-size:11px;color:#10b981;margin-bottom:14px"><i class="ph ph-check-circle"></i> 오늘 출근 ' + present.length + '명 — 목록 상단에 표시됩니다.</div>'
            : '<div style="font-size:11px;color:#f59e0b;margin-bottom:14px"><i class="ph ph-warning"></i> 오늘 출근 기록이 없습니다 — 출퇴근이 등록되면 상단에 뜹니다.</div>') +
          (rows || '<div style="color:var(--text-tertiary);font-size:12px;padding:14px 0">서명란이 없습니다.</div>') +
          '<div style="display:flex;gap:8px;margin-top:16px"><button id="signer-close" class="btn-secondary" style="flex:1">닫기</button></div></div>';
        document.body.appendChild(modal);
        modal.addEventListener('click', function(e) { if (e.target === modal) modal.remove(); });
        modal.querySelector('#signer-close').addEventListener('click', function() { modal.remove(); });

        // 기존 배정 반영
        modal.querySelectorAll('.signer-select').forEach(function(sel, i) {
          var sig = (card.signatures || []).filter(function(s) { return !s.signed; })[i];
          if (sig && sig.employeeId) sel.value = String(sig.employeeId);
          sel.addEventListener('change', async function() {
            var sigId = parseInt(sel.getAttribute('data-sigid'), 10);
            var empId = sel.value ? parseInt(sel.value, 10) : null;
            try {
              var r = await window.API.assignSafetySigner(sigId, empId);
              if (r && r.success) { showToast(empId ? (r.name + ' 배정됨') : '배정 해제됨'); }
              else { alert((r && r.error) || '배정 실패'); }
            } catch (e) { alert('오류: ' + e.message); }
          });
        });
      };

      window.__wbsManualModal = async function() {
        var projectId = window.WBS_CURRENT_PROJECT || 'HFF-02';
        var siteId = window.currentSiteId || 'ALL';
        var tokenEl = document.querySelector('meta[name="csrf-token"]');
        var csrf = tokenEl ? tokenEl.getAttribute('content') : '';

        function clearWbsCache() {
          if (window.apiCache) Object.keys(window.apiCache).forEach(function (k) {
            if (k.indexOf('api_getProjectWbsTree') >= 0 || k.indexOf('api_getProjectProgressSummary') >= 0) delete window.apiCache[k];
          });
        }

        var modal = document.createElement('div');
        modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.75);z-index:9999;display:flex;align-items:center;justify-content:center;padding:20px';
        modal.innerHTML =
          '<div style="background:var(--bg-panel);border:1px solid var(--border-default);border-radius:16px;padding:24px;width:640px;max-width:100%;max-height:88vh;overflow-y:auto">' +
            '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">' +
              '<h2 style="font-size:18px;margin:0;display:flex;align-items:center;gap:8px"><i class="ph ph-robot" style="color:#7c3aed"></i> AI 메뉴얼 분석</h2>' +
              '<button id="wbsm-close" style="background:none;border:none;color:var(--text-tertiary);font-size:24px;line-height:1;cursor:pointer">&times;</button>' +
            '</div>' +
            '<div style="font-size:12px;color:var(--text-tertiary);margin-bottom:16px">현장/프로젝트: <b>' + projectId + '</b></div>' +
            '<div style="border:1px dashed var(--border-default);border-radius:12px;padding:16px;margin-bottom:18px">' +
              '<div style="font-size:13px;font-weight:700;margin-bottom:8px"><i class="ph ph-upload-simple"></i> 새 매뉴얼 업로드 → 분석</div>' +
              '<input type="file" id="wbsm-file" accept=".pdf,image/*" style="width:100%;color:var(--text-secondary);font-size:12px;margin-bottom:10px">' +
              '<div style="font-size:11px;color:var(--text-tertiary);margin-bottom:10px">PDF 또는 이미지(최대 32MB). 선택된 AI 엔진이 매뉴얼 본문을 직접 읽어 WBS를 생성합니다. (수 분 소요 가능)</div>' +
              '<button id="wbsm-analyze" style="width:100%;background:linear-gradient(135deg,#7c3aed,#2563eb);color:#fff;border:none;padding:11px;border-radius:8px;font-size:14px;font-weight:700;cursor:pointer">📄 업로드 &amp; 분석 실행</button>' +
            '</div>' +
            '<div style="font-size:13px;font-weight:700;margin-bottom:8px"><i class="ph ph-list-checks"></i> 분석된 매뉴얼</div>' +
            '<div id="wbsm-list" style="font-size:12px;color:var(--text-tertiary)">불러오는 중...</div>' +
          '</div>';
        document.body.appendChild(modal);

        function close() { modal.remove(); }
        modal.querySelector('#wbsm-close').addEventListener('click', close);
        modal.addEventListener('click', function (e) { if (e.target === modal) close(); });

        function statusPill(s) {
          var c = s === 'completed' ? 'var(--status-success)' : (s === 'failed' ? 'var(--status-danger)' : 'var(--status-warning)');
          var t = s === 'completed' ? '완료' : (s === 'failed' ? '실패' : '분석중');
          return '<span style="color:' + c + ';font-weight:700">' + t + '</span>';
        }

        async function loadList() {
          var box = modal.querySelector('#wbsm-list');
          try {
            var res = await fetch('/wbs-api/manuals?project=' + encodeURIComponent(projectId), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
            var json = await res.json();
            var items = (json && json.manuals) || [];
            if (!items.length) { box.innerHTML = '<div style="padding:12px 0;color:var(--text-tertiary)">아직 분석된 매뉴얼이 없습니다. 위에서 파일을 업로드하세요.</div>'; return; }
            box.innerHTML = items.map(function (m) {
              return '<div style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding:10px 0;border-bottom:1px solid var(--border-subtle)">' +
                '<div style="min-width:0">' +
                  '<div style="font-weight:600;color:var(--text-primary);white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><i class="ph ph-file-text"></i> ' + (m.original_name || '-') + '</div>' +
                  '<div style="font-size:11px;color:var(--text-tertiary);margin-top:2px">' + (m.engine ? (m.engine === 'claude' ? 'Claude' : 'Gemini') : '-') + ' · ' + (m.stages || 0) + ' Stages / ' + (m.tasks || 0) + ' Tasks / ' + (m.subtasks || 0) + ' Sub · ' + (m.analyzed_at || m.created_at || '') + ' · ' + statusPill(m.status) + '</div>' +
                '</div>' +
                '<div style="display:flex;gap:6px;flex-shrink:0">' +
                  '<a href="' + m.url + '" target="_blank" style="padding:6px 10px;font-size:11px;text-decoration:none;border:1px solid var(--border-default);border-radius:6px;color:var(--text-secondary)">보기</a>' +
                  '<button class="wbsm-apply" data-project="' + m.project_code + '" style="padding:6px 10px;font-size:11px;background:#7c3aed;color:#fff;border:none;border-radius:6px;cursor:pointer">적용</button>' +
                '</div>' +
              '</div>';
            }).join('');
            box.querySelectorAll('.wbsm-apply').forEach(function (btn) {
              btn.addEventListener('click', function () {
                window.WBS_CURRENT_PROJECT = btn.getAttribute('data-project');
                clearWbsCache();
                close();
                renderWbs();
              });
            });
          } catch (e) { box.innerHTML = '<div style="color:var(--status-danger)">리스트 로드 실패: ' + e.message + '</div>'; }
        }

        modal.querySelector('#wbsm-analyze').addEventListener('click', async function () {
          var input = modal.querySelector('#wbsm-file');
          if (!input.files || !input.files[0]) { alert('분석할 매뉴얼 파일을 선택하세요.'); return; }
          var btn = this; btn.disabled = true; var oldLabel = btn.textContent; btn.textContent = '⬆️ 업로드 중...';
          var fd = new FormData();
          fd.append('manual', input.files[0]);
          fd.append('project_code', projectId);
          fd.append('site_id', siteId);
          try {
            var res = await fetch('/wbs-api/upload-manual', { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' }, credentials: 'same-origin', body: fd });
            var json = await res.json();
            if (!json || !json.success || !json.manual) {
              alert('❌ 업로드 실패: ' + (json && json.error ? json.error : ('HTTP ' + res.status)));
              btn.disabled = false; btn.textContent = oldLabel; return;
            }
            // 분석은 응답 후 백그라운드로 진행된다(504 방지) — 상태를 폴링한다.
            var manualId = json.manual.id;
            loadList();
            btn.textContent = '🤖 분석 중... (백그라운드)';
            var done = false, tries = 0, maxTries = 150; // 약 10분 (4초 간격)
            while (!done && tries < maxTries) {
              await new Promise(function (r) { setTimeout(r, 4000); });
              tries++;
              var m = null;
              try {
                var lr = await fetch('/wbs-api/manuals?project=' + encodeURIComponent(projectId), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
                var lj = await lr.json();
                (lj.manuals || []).forEach(function (x) { if (x.id === manualId) m = x; });
              } catch (e) { /* 일시 오류는 무시하고 다음 폴링 */ }
              if (!m) continue;
              if (m.status === 'completed') {
                done = true;
                alert('✅ 분석 완료: ' + (m.stages || 0) + ' Stages · ' + (m.tasks || 0) + ' Tasks / ' + (m.subtasks || 0) + ' 작업');
                clearWbsCache(); loadList(); renderWbs();
              } else if (m.status === 'failed') {
                done = true;
                alert('❌ 분석 실패: ' + (m.error || '알 수 없는 오류'));
                loadList();
              } else {
                btn.textContent = '🤖 분석 중... (' + (tries * 4) + '초)';
              }
            }
            if (!done) {
              alert('⏳ 분석이 예상보다 오래 걸립니다. 잠시 후 "분석된 매뉴얼" 목록에서 완료 여부를 확인하세요.');
              loadList();
            }
          } catch (e) { alert('❌ 오류: ' + e.message); }
          btn.disabled = false; btn.textContent = oldLabel;
        });

        loadList();
      };
      window.runWbsAiAnalysis = function () { return window.__wbsManualModal(); };

      // 상세 편집 모달 — 현재 행 데이터를 프리필하고, 담당사는 현 트리의 협력사 목록을 제안.
      window.openWbsEditModal = function(wbsId) {
        var sub = (window._wbsSubIndex || {})[wbsId] || {};
        var statuses = ['AI생성', '검수완료', '진행중', '완료', '보류'];
        // 내부 용어를 그대로 보여주면 "시작도 안 했는데 검수완료?"가 된다 — 화면 표기와 같은 말로 접는다.
        var statusModalLabel = { 'AI생성': '대기 (AI생성)', '검수완료': '대기 (확정)', '진행중': '진행중', '완료': '완료', '보류': '보류' };
        var statusOptions = statuses.map(function(s) {
          return '<option value="' + s + '"' + (s === sub.status ? ' selected' : '') + '>' + (statusModalLabel[s] || s) + '</option>';
        }).join('');
        var companySet = {};
        Object.keys(window._wbsSubIndex || {}).forEach(function(k) {
          var c = window._wbsSubIndex[k].company;
          if (c) companySet[c] = true;
        });
        var companyOptions = Object.keys(companySet).sort().map(function(c) {
          return '<option value="' + wbsEsc(c) + '"></option>';
        }).join('');

        var modal = document.createElement('div');
        modal.id = 'wbs-edit-modal';
        modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.7);z-index:9999;display:flex;align-items:center;justify-content:center';
        var ehsVal = sub.ehs || '';
        var ehsOpts = [['', '— 없음 —'], ['high', '고위험'], ['medium', '주의'], ['low', '낮음']].map(function(o) {
          return '<option value="' + o[0] + '"' + (o[0] === ehsVal ? ' selected' : '') + '>' + o[1] + '</option>';
        }).join('');
        var LBL = 'font-size:12px;color:var(--text-primary);font-weight:600;display:block;margin-bottom:5px';
        var HINT = 'color:var(--text-tertiary);font-weight:400';
        var isProc = !!sub.isProcurement;

        // 조달과 현장작업은 묻는 것이 다르다 — 발주 행에 투입조·장비·EHS·공수를 물으면
        // 현장은 그 칸을 억지로 채우거나(가짜 데이터) 편집 자체를 피하게 된다.
        var formHtml;
        if (isProc) {
          formHtml =
            '<div class="wbs-edit-section" style="display:grid;gap:13px">' +
            '<div><label style="' + LBL + '">자재 / 품목명</label>' +
            '<input type="text" id="wbs-edit-name" class="wbs-edit-field" value="' + wbsEsc(sub.sub_name || '') + '"></div>' +
            '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">' +
            '<div><label style="' + LBL + '">상태 <span style="' + HINT + '">(완료 = 입고완료)</span></label>' +
            '<select id="wbs-edit-status" class="wbs-edit-field">' + statusOptions + '</select></div>' +
            '<div><label style="' + LBL + '">공급업체 <span style="' + HINT + '">(발주처)</span></label>' +
            '<input type="text" id="wbs-edit-company" class="wbs-edit-field" list="wbs-company-options" value="' + wbsEsc(sub.company || '') + '" placeholder="공급업체 선택/입력">' +
            '<datalist id="wbs-company-options">' + companyOptions + '</datalist></div>' +
            '</div>' +
            '<div><label style="' + LBL + '">공종 <span style="' + HINT + '">(AI 분류)</span></label>' +
            '<input type="text" id="wbs-edit-trade" class="wbs-edit-field" value="' + wbsEsc(sub.trade || '') + '" placeholder="예: ELEC / PLUMB / GC"></div>' +
            '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">' +
            '<div><label style="' + LBL + '">발주 예정일</label>' +
            '<input type="date" id="wbs-edit-start" class="wbs-edit-field" value="' + wbsEsc(sub.plannedStart || '') + '"></div>' +
            '<div><label style="' + LBL + '">납기 예정일 <span style="' + HINT + '">(현장 필요일)</span></label>' +
            '<input type="date" id="wbs-edit-end" class="wbs-edit-field" value="' + wbsEsc(sub.plannedEnd || '') + '"></div>' +
            '</div>' +
            '<div style="font-size:11px;color:var(--text-tertiary);line-height:1.6;padding:8px 10px;border:1px dashed var(--border-strong);border-radius:8px">' +
            '조달 항목은 공정률 계산에 들어가지 않습니다 — 공정률은 현장 작업(공기 기준)만 셉니다.<br>발주서·입고 사진은 오른쪽에 날짜별로 남겨 두세요.</div>' +
            '</div>';
        } else {
          formHtml =
          '<div class="wbs-edit-section" style="display:grid;gap:13px">' +
          '<div><label style="' + LBL + '">작업명</label>' +
          '<input type="text" id="wbs-edit-name" class="wbs-edit-field" value="' + wbsEsc(sub.sub_name || '') + '"></div>' +
          '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">' +
          '<div><label style="' + LBL + '">상태</label>' +
          '<select id="wbs-edit-status" class="wbs-edit-field">' + statusOptions + '</select></div>' +
          '<div><label style="' + LBL + '">담당사 <span style="' + HINT + '">(실제 계약사)</span></label>' +
          '<input type="text" id="wbs-edit-company" class="wbs-edit-field" list="wbs-company-options" value="' + wbsEsc(sub.company || '') + '" placeholder="계약 협력사 선택/입력">' +
          '<datalist id="wbs-company-options">' + companyOptions + '</datalist></div>' +
          '</div>' +
          '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">' +
          '<div><label style="' + LBL + '">공종 <span style="' + HINT + '">(AI 분류)</span></label>' +
          '<input type="text" id="wbs-edit-trade" class="wbs-edit-field" value="' + wbsEsc(sub.trade || '') + '" placeholder="예: ELEC / PLUMB / GC"></div>' +
          '<div><label style="' + LBL + '">안전 위험도 <span style="' + HINT + '">(EHS)</span></label>' +
          '<select id="wbs-edit-ehs" class="wbs-edit-field">' + ehsOpts + '</select></div>' +
          '</div>' +
          '<div><label style="' + LBL + '">투입조 / 인원 <span style="' + HINT + '">(안전카드 서명란 기준)</span></label>' +
          '<input type="text" id="wbs-edit-crew" class="wbs-edit-field" value="' + wbsEsc(sub.crewText || '') + '" placeholder="예: 2 electricians + 1 helper"></div>' +
          '<div><label style="' + LBL + '">장비 <span style="' + HINT + '">(쉼표로 구분)</span></label>' +
          '<input type="text" id="wbs-edit-equip" class="wbs-edit-field" value="' + wbsEsc((sub.equipment || []).join(', ')) + '" placeholder="예: 시저리프트, 용접기"></div>' +
          '<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:12px">' +
          '<div><label style="' + LBL + '">공수 (MH)</label>' +
          '<input type="number" step="0.5" min="0" id="wbs-edit-manhours" class="wbs-edit-field" value="' + (parseFloat(sub.manhours) || 0) + '"></div>' +
          '<div><label style="' + LBL + '">일수</label>' +
          '<input type="number" step="1" min="0" id="wbs-edit-days" class="wbs-edit-field" value="' + (parseInt(sub.days, 10) || 0) + '"></div>' +
          '<div><label style="' + LBL + '">진척률 (%) <span style="' + HINT + '">(보통은 상태 버튼과 AI 가 채웁니다 — 숫자를 직접 고치는 건 정정용)</span></label>' +
          '<input type="number" step="5" min="0" max="100" id="wbs-edit-progress" class="wbs-edit-field" value="' + (parseInt(sub.progress, 10) || 0) + '"></div>' +
          '</div>' +
          '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">' +
          '<div><label style="' + LBL + '">시작예정</label>' +
          '<input type="date" id="wbs-edit-start" class="wbs-edit-field" value="' + wbsEsc(sub.plannedStart || '') + '"></div>' +
          '<div><label style="' + LBL + '">종료예정</label>' +
          '<input type="date" id="wbs-edit-end" class="wbs-edit-field" value="' + wbsEsc(sub.plannedEnd || '') + '"></div>' +
          '</div>' +
          '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">' +
          '<div><label style="' + LBL + '">실적 시작 <span style="' + HINT + '">(진행중 전환 시 자동 기록)</span></label>' +
          '<input type="date" id="wbs-edit-astart" class="wbs-edit-field" value="' + wbsEsc(sub.actualStart || '') + '"></div>' +
          '<div><label style="' + LBL + '">실적 완료 <span style="' + HINT + '">(완료 전환 시 자동 기록)</span></label>' +
          '<input type="date" id="wbs-edit-aend" class="wbs-edit-field" value="' + wbsEsc(sub.actualEnd || '') + '"></div>' +
          '</div>' +
          '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">' +
          '<div><label style="' + LBL + '">선행작업 <span style="' + HINT + '">(액티비티 ID, 쉼표 구분)</span></label>' +
          '<input type="text" id="wbs-edit-preds" class="wbs-edit-field" value="' + wbsEsc((sub.preds || []).join(', ')) + '" placeholder="예: A020, C020">' +
          '<div id="wbs-preds-warn" style="display:none;margin-top:6px;font-size:12px;color:#f59e0b;line-height:1.5"></div></div>' +
          '<div><label style="' + LBL + '">배분원가 (USD)</label>' +
          '<input type="number" step="100" min="0" id="wbs-edit-cost" class="wbs-edit-field" value="' + (sub.plannedCost !== null && sub.plannedCost !== undefined ? sub.plannedCost : '') + '" placeholder="이 작업 몫의 직접비"></div>' +
          '</div>' +
          '<div style="border:1px solid var(--border-default);border-radius:10px;padding:12px;display:grid;gap:9px">' +
          '<label style="display:flex;gap:8px;align-items:center;font-size:13px;color:var(--text-primary);cursor:pointer;font-weight:600">' +
          '<input type="checkbox" id="wbs-edit-hold"' + (sub.holdPoint ? ' checked' : '') + ' style="width:15px;height:15px"> 검측 홀드포인트' +
          '<span style="' + HINT + '">(검측·시험 통과 전에는 완료 불가 — 예: 누기시험, 수분시험)</span></label>' +
          '<label style="display:flex;gap:8px;align-items:center;font-size:13px;color:var(--text-primary);cursor:pointer">' +
          '<input type="checkbox" id="wbs-edit-holdrel"' + (sub.holdReleased ? ' checked' : '') + ' style="width:15px;height:15px"> 홀드 해제' +
          '<span style="' + HINT + '">(검측 통과 후 체크하면 완료가 열립니다)</span></label>' +
          '<input type="text" id="wbs-edit-holdnote" class="wbs-edit-field" value="' + wbsEsc(sub.holdNote || '') + '" placeholder="예: 그리스덕트 누기시험 — 은폐 전 발주자 입회">' +
          '</div>' +
          '<div><label style="' + LBL + '">제출물 대장 연결 <span style="' + HINT + '">(대장 번호, 쉼표 — 문서 ▸ 제출물 대장)</span></label>' +
          '<input type="text" id="wbs-edit-submittals" class="wbs-edit-field" value="' + wbsEsc((sub.submittalSeqs || []).join(', ')) + '" placeholder="예: 158, 159"></div>' +
          '</div>' +
          '';
        }

        modal.innerHTML =
          '<div style="background:var(--bg-panel);border:1px solid var(--border-strong);border-radius:14px;padding:22px;width:1080px;max-width:96vw;max-height:92vh;overflow-y:auto;box-shadow:var(--shadow-pop)">' +
          '<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:4px">' +
            '<h3 style="margin:0;display:flex;align-items:center;gap:8px;font-size:16px;color:var(--text-primary)">' +
              (isProc ? '<i class="ph ph-package" style="color:#f59e0b"></i> 조달 상세 편집' : '<i class="ph ph-pencil-simple" style="color:#7c3aed"></i> WBS 상세 편집') + '</h3>' +
            '<button id="wbs-edit-cancel-x" style="background:none;border:none;color:var(--text-tertiary);font-size:22px;cursor:pointer;line-height:1">&times;</button>' +
          '</div>' +
          '<div style="font-size:12px;color:var(--text-tertiary);margin-bottom:16px;font-family:var(--font-mono)">' + wbsEsc(wbsId) + (sub.activity_id ? ' · ' + wbsEsc(sub.activity_id) : '') + (sub.safetyWorkCode ? ' · <i class="ph ph-shield-check" style="color:#10b981"></i> ' + wbsEsc(sub.safetyWorkCode) : '') + '</div>' +
          '<div style="display:flex;gap:20px;align-items:flex-start;flex-wrap:wrap">' +
          '<div style="flex:1 1 460px;min-width:320px">' +
          formHtml +
          '<div style="display:flex;gap:10px;margin-top:18px">' +
          '<button id="wbs-edit-cancel" class="btn-secondary" style="flex:1">취소</button>' +
          '<button class="btn-secondary" style="flex:1" onclick="document.getElementById(\'wbs-edit-modal\')&&document.getElementById(\'wbs-edit-modal\').remove();window.openWbsInsertRow(\'' + wbsJsArg(wbsId) + '\')">아래에 추가</button>' +
          '<button id="wbs-edit-save" class="btn-primary" style="flex:1;background:#7c3aed">저장</button>' +
          '</div>' +
          '</div>' +
          // 오른쪽: 날짜별 현장 사진 — 편집 폼과 독립적으로 스크롤된다.
          '<div id="wbs-photo-panel" style="flex:1 1 360px;min-width:300px"></div>' +
          '</div>' +
          '</div>';
        document.body.appendChild(modal);

        // 사진 패널은 별도 파일(public/js/wbs-photos.js)이 그린다.
        if (window.initWbsPhotoPanel) window.initWbsPhotoPanel(modal.querySelector('#wbs-photo-panel'), wbsId);

        // 담당사 후보를 "실제 계약사"(현장 계약사 + 등록 회사)로 채운다 — AI 임의 배정이 아니라 사람이 선택.
        gsRun('api_getWbsCompanyOptions', [window.currentSiteId || 'ALL'], []).then(function(opts) {
          var dl = modal.querySelector('#wbs-company-options');
          if (dl && Array.isArray(opts) && opts.length) {
            dl.innerHTML = opts.map(function(n) { return '<option value="' + wbsEsc(n) + '"></option>'; }).join('');
          }
        }).catch(function() {});

        modal.querySelector('#wbs-edit-cancel').addEventListener('click', function() { modal.remove(); });
        modal.querySelector('#wbs-edit-cancel-x').addEventListener('click', function() { modal.remove(); });
        modal.addEventListener('click', function(e) { if (e.target === modal) modal.remove(); });
        // 선행-날짜 불일치 경고 — 저장을 막지는 않는다(저장하면 CPM 이 다시 계산해 준다).
        (function() {
          var predsEl = document.getElementById('wbs-edit-preds');
          var startEl = document.getElementById('wbs-edit-start');
          var warn = document.getElementById('wbs-preds-warn');
          if (!predsEl || !startEl || !warn) return;
          var byAct = {};
          Object.keys(window._wbsSubIndex || {}).forEach(function(k) {
            var s = window._wbsSubIndex[k];
            if (s && s.activity_id) byAct[s.activity_id] = s;
          });
          function check() {
            var toks = predsEl.value.split(',').map(function(t) { return t.trim(); }).filter(Boolean);
            var maxEnd = '', maxTok = '', unknown = [];
            toks.forEach(function(t) {
              var p = byAct[t];
              if (!p) { if (t !== sub.activity_id) unknown.push(t); return; }
              if (p.plannedEnd && p.plannedEnd > maxEnd) { maxEnd = p.plannedEnd; maxTok = t; }
            });
            var msgs = [];
            if (toks.indexOf(sub.activity_id) !== -1) msgs.push('자기 자신(' + sub.activity_id + ')을 선행으로 걸 수 없습니다.');
            if (unknown.length) msgs.push('이 공정표에 없는 선행 ID: ' + unknown.join(', '));
            if (maxEnd && startEl.value && startEl.value <= maxEnd) {
              msgs.push('시작예정(' + startEl.value + ')이 선행 ' + maxTok + ' 종료(' + maxEnd + ')보다 빠릅니다 — 저장하면 CPM 이 후속 일정을 다시 계산합니다.');
            }
            warn.style.display = msgs.length ? 'block' : 'none';
            warn.textContent = msgs.join(' · ');
          }
          predsEl.addEventListener('input', check);
          startEl.addEventListener('input', check);
          check();
        })();

        modal.querySelector('#wbs-edit-save').addEventListener('click', async function() {
          var name = document.getElementById('wbs-edit-name').value.trim();
          if (!name) { alert('작업명은 비울 수 없습니다.'); return; }

          // 변경된 필드만 전송 — 담당사/시작예정/종료예정은 빈 값('')으로 배정 해제 가능.
          var elv = function (id, dflt) { var el = document.getElementById(id); return el ? el.value : dflt; };
          var current = {
            '작업명': name,
            '상태': elv('wbs-edit-status', sub.status || ''),
            '담당사': elv('wbs-edit-company', sub.company || '').trim(),
            '공종': elv('wbs-edit-trade', sub.trade || '').trim(),
            'EHS': elv('wbs-edit-ehs', sub.ehs || ''),
            '투입조': elv('wbs-edit-crew', sub.crewText || '').trim(),
            '장비': elv('wbs-edit-equip', (sub.equipment || []).join(', ')).trim(),
            '공수': elv('wbs-edit-manhours', String(parseFloat(sub.manhours) || 0)),
            '일수': elv('wbs-edit-days', String(parseInt(sub.days, 10) || 0)),
            '진척률': elv('wbs-edit-progress', String(parseInt(sub.progress, 10) || 0)),
            '시작예정': elv('wbs-edit-start', sub.plannedStart || ''),
            '종료예정': elv('wbs-edit-end', sub.plannedEnd || ''),
            '실적시작': elv('wbs-edit-astart', sub.actualStart || ''),
            '실적종료': elv('wbs-edit-aend', sub.actualEnd || ''),
            '선행작업': elv('wbs-edit-preds', (sub.preds || []).join(', ')).trim(),
            '배분원가': elv('wbs-edit-cost', sub.plannedCost !== null && sub.plannedCost !== undefined ? String(sub.plannedCost) : ''),
            '홀드포인트': (function() { var el = document.getElementById('wbs-edit-hold'); return el ? (el.checked ? '1' : '0') : (sub.holdPoint ? '1' : '0'); })(),
            '홀드해제': (function() { var el = document.getElementById('wbs-edit-holdrel'); return el ? (el.checked ? '1' : '0') : (sub.holdReleased ? '1' : '0'); })(),
            '홀드메모': elv('wbs-edit-holdnote', sub.holdNote || '').trim(),
            '제출물': elv('wbs-edit-submittals', (sub.submittalSeqs || []).join(', ')).trim()
          };
          var original = {
            '작업명': sub.sub_name || '',
            '상태': sub.status || '',
            '담당사': sub.company || '',
            '공종': sub.trade || '',
            'EHS': sub.ehs || '',
            '투입조': sub.crewText || '',
            '장비': (sub.equipment || []).join(', '),
            '공수': String(parseFloat(sub.manhours) || 0),
            '일수': String(parseInt(sub.days, 10) || 0),
            '진척률': String(parseInt(sub.progress, 10) || 0),
            '시작예정': sub.plannedStart || '',
            '종료예정': sub.plannedEnd || '',
            '실적시작': sub.actualStart || '',
            '실적종료': sub.actualEnd || '',
            '선행작업': (sub.preds || []).join(', '),
            '배분원가': sub.plannedCost !== null && sub.plannedCost !== undefined ? String(sub.plannedCost) : '',
            '홀드포인트': sub.holdPoint ? '1' : '0',
            '홀드해제': sub.holdReleased ? '1' : '0',
            '홀드메모': sub.holdNote || '',
            '제출물': (sub.submittalSeqs || []).join(', ')
          };
          var updates = {};
          Object.keys(current).forEach(function(k) {
            if (String(current[k]) !== String(original[k])) updates[k] = current[k];
          });
          // 숫자 입력이 비어 있으면(잘못된 입력) 조용히 되돌리지 말고 무시.
          if (updates['공수'] === '') delete updates['공수'];
          if (updates['일수'] === '') delete updates['일수'];
          if (updates['배분원가'] === '') delete updates['배분원가'];
          if (Object.keys(updates).length === 0) { modal.remove(); return; }
          try {
            var res = await window.API.updateWbsRow(wbsId, updates);
            if (res.success) {
              window.wbsCpmNotice(res);
              modal.remove();
              window.refreshWbs();
            } else {
              alert((res && res.error) || '저장에 실패했습니다.');
            }
          } catch (e) {
            alert('저장 오류: ' + e.message);
          }
        });
        modal.addEventListener('click', function(e) { if (e.target === modal) modal.remove(); });
      };

      // ── VEHICLE ──────────────────────────────────────────
      

      async function renderRental(force) {
        if (force && window.apiCache) {
          Object.keys(window.apiCache).forEach(function(k) {
            if (k.indexOf('api_getRentalList') >= 0 || k.indexOf('api_getRentalStats') >= 0) {
              delete window.apiCache[k];
            }
          });
        }
        pageContainer.innerHTML = skeleton();
        try {
          const [stats, rentals] = await Promise.all([
            window.API.getRentalStats(),
            window.API.getRentalList()
          ]);

          window.currentRentals = rentals; // Cache globally for detail modal lookup

          var rowsHtml = rentals.map(function(r) {
            var actionBtn = '';
            if (r.status === '대기중') {
              actionBtn = '<button class="btn-primary" style="background:var(--status-success);border:none;padding:4px 10px;font-size:11px;font-weight:700;cursor:pointer;" onclick="event.stopPropagation(); window.openAssignEquipmentModal(' + r.realId + ', \'' + r.model + '\')">배정</button>';
            } else if (r.status === '사용중') {
              actionBtn = '<button class="btn-secondary" style="background:var(--status-danger);border:none;color:#fff;padding:4px 10px;font-size:11px;font-weight:700;cursor:pointer;" onclick="event.stopPropagation(); window.openReturnEquipmentModal(' + r.realId + ', \'' + r.model + '\')">반납</button>';
            } else {
              actionBtn = '<span style="color:var(--text-tertiary)">-</span>';
            }

            var operator = r.operator || '<span style="color:var(--text-tertiary)">미배정</span>';

            return '<tr style="cursor:pointer;" onclick="window.openEquipmentDetailModal(' + r.realId + ')">'
              + '<td class="cell-mono">' + r.id + '</td>'
              + '<td class="cell-primary">' + r.equipType + '</td>'
              + '<td>' + r.model + '</td>'
              + '<td>' + r.vendor + '</td>'
              + '<td class="cell-mono">' + r.startDate + ' ~ ' + r.endDate + '</td>'
              + '<td>' + (r.company || '-') + '</td>'
              + '<td>' + (r.team || '-') + '</td>'
              + '<td>' + operator + '</td>'
              + '<td>' + statusPill(r.status) + '</td>'
              + '<td>' + actionBtn + '</td>'
              + '</tr>';
          }).join('');

          var byCompanyHtml = '';
          if (!stats.byCompany || stats.byCompany.length === 0) {
            byCompanyHtml = '<div style="color:var(--text-tertiary); text-align:center; padding:12px; font-size:12px;">사용중인 계약회사가 없습니다.</div>';
          } else {
            byCompanyHtml = stats.byCompany.map(function(c) {
              var pct = stats.active > 0 ? (c.count / stats.active * 100) : 0;
              return '<div style="margin-bottom:12px;">' +
                     '  <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">' +
                     '    <span style="font-size:12px; font-weight:600; color:var(--text-primary);">' + c.name + '</span>' +
                     '    <span style="font-size:12px; font-weight:700; color:#7c3aed;">' + c.count + '대 사용중</span>' +
                     '  </div>' +
                     '  <div style="height:6px; background:var(--bg-base); border-radius:3px; overflow:hidden;">' +
                     '    <div style="width:' + pct + '%; height:100%; background:linear-gradient(90deg, #7c3aed, #2563eb); border-radius:3px;"></div>' +
                     '  </div>' +
                     '</div>';
            }).join('');
          }

          pageContainer.innerHTML =
            '<div class="header-section"><div><h1 class="page-title">자재 / 장비 — 렌탈 계약</h1><p class="page-subtitle">중장비 단기 렌탈 현황 · 반납일/비용 추적</p></div>' +
            '<div class="action-row">' +
            '<button class="btn-secondary" onclick="window.downloadRentalExcel()"><i class="ph ph-file-xls"></i> 엑셀 다운로드</button>' +
            '<button class="btn-primary" style="background:linear-gradient(135deg,#7c3aed,#2563eb);border:none" onclick="window.openAiEquipmentRegModal()"><i class="ph ph-robot"></i> 🤖 AI 계약서 등록</button>' +
            '</div></div>' +
            window.inventoryTabsHtml('rental') +
            
            '<div style="display:grid; grid-template-columns: 7.2fr 2.8fr; gap:20px; align-items:start;">' +
            '  <div style="display:flex; flex-direction:column; gap:20px;">' +
            '    <div class="kpi-row" style="grid-template-columns:repeat(3,1fr); gap:12px;">' +
            '      <div class="kpi-card"><div class="kpi-label">전체 장비</div><div class="kpi-value">' + stats.total + '</div><div class="kpi-meta"><span style="color:var(--text-secondary)">등록 장비</span></div></div>' +
            '      <div class="kpi-card"><div class="kpi-label">사용중</div><div class="kpi-value" style="color:var(--status-success)">' + stats.active + '</div><div class="kpi-meta"><span style="color:var(--text-secondary)">현장 가동</span></div></div>' +
            '      <div class="kpi-card"><div class="kpi-label">대기중</div><div class="kpi-value" style="color:var(--status-warning)">' + stats.available + '</div><div class="kpi-meta"><span style="color:var(--text-secondary)">배정 대기</span></div></div>' +
            '    </div>' +
            '    <div class="panel"><div class="panel-header"><div class="panel-title"><i class="ph ph-bulldozer"></i> 렌탈 목록</div></div>' +
            '    <div class="panel-body" style="overflow-x:auto;"><table class="data-table"><thead><tr>' +
            '    <th>렌탈ID</th><th>장비종류</th><th>모델</th><th>벤더</th><th>기간</th>' +
            '    <th>배정회사</th><th>배정팀</th><th>운영자</th><th>상태</th><th>액션</th>' +
            '    </tr></thead><tbody>' + (rowsHtml || '<tr><td colspan="10" style="text-align:center;color:var(--text-tertiary);padding:32px">등록된 렌탈 없음</td></tr>') + '</tbody></table></div></div>' +
            '  </div>' +
            '  <div class="panel" style="position:sticky; top:20px;">' +
            '    <div class="panel-header"><div class="panel-title"><i class="ph ph-buildings"></i> 계약회사별 사용중인 장비 현황</div></div>' +
            '    <div class="panel-body padded" style="display:flex; flex-direction:column; gap:16px;">' +
                   byCompanyHtml +
            '    </div>' +
            '  </div>' +
            '</div>';

        } catch (err) { renderError('렌탈 데이터 로딩 실패'); console.error(err); }
      }

      // 신규 렌탈 등록 모달
      window.openRentalCreateModal = function() {
        var modal = document.createElement('div');
        modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.7);z-index:9999;display:flex;align-items:center;justify-content:center';
        modal.innerHTML =
          '<div style="background:var(--bg-panel);border:1px solid var(--border-default);border-radius:16px;padding:28px;width:480px;max-height:90vh;overflow-y:auto">' +
          '<h2 style="margin-bottom:16px;font-size:18px">🚧 신규 장비 렌탈 등록</h2>' +
          '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">' +
          '<label style="grid-column:span 2;font-size:12px">장비종류<select id="r-type" class="form-input" style="width:100%;margin-top:4px"><option>Excavator</option><option>Forklift</option><option>Boom Lift</option><option>Skid Steer</option><option>Generator</option><option>Compressor</option><option>Crane</option><option>Other</option></select></label>' +
          '<label style="font-size:12px">모델<input id="r-model" class="form-input" placeholder="CAT 320GC" style="width:100%;margin-top:4px"></label>' +
          '<label style="font-size:12px">벤더<input id="r-vendor" class="form-input" placeholder="United Rentals" style="width:100%;margin-top:4px"></label>' +
          '<label style="font-size:12px">시작일<input id="r-start" type="date" class="form-input" style="width:100%;margin-top:4px"></label>' +
          '<label style="font-size:12px">반납예정일<input id="r-end" type="date" class="form-input" style="width:100%;margin-top:4px"></label>' +
          '<label style="font-size:12px">일단가 ($)<input id="r-rate" type="number" class="form-input" placeholder="850" style="width:100%;margin-top:4px"></label>' +
          '<label style="font-size:12px">배송비 ($)<input id="r-delivery" type="number" class="form-input" placeholder="450" style="width:100%;margin-top:4px"></label>' +
          '<label style="grid-column:span 2;font-size:12px">운영자<input id="r-operator" class="form-input" style="width:100%;margin-top:4px"></label>' +
          '<label style="grid-column:span 2;font-size:12px">작업내용<input id="r-task" class="form-input" placeholder="기초공사 굴착" style="width:100%;margin-top:4px"></label>' +
          '<label style="grid-column:span 2;font-size:12px">비고<input id="r-notes" class="form-input" style="width:100%;margin-top:4px"></label>' +
          '</div>' +
          '<div style="display:flex;gap:8px;margin-top:20px">' +
          '<button onclick="this.closest(\'div[style]\').parentElement.remove()" class="btn-secondary" style="flex:1">취소</button>' +
          '<button onclick="window.submitRental()" class="btn-primary" style="flex:1">등록</button>' +
          '</div></div>';
        document.body.appendChild(modal);
      };

      window.submitRental = async function() {
        var payload = {
          siteId: window.currentSiteId || 'HFF-02',
          equipType: document.getElementById('r-type').value,
          model: document.getElementById('r-model').value,
          vendor: document.getElementById('r-vendor').value,
          startDate: document.getElementById('r-start').value,
          endDate: document.getElementById('r-end').value,
          dailyRate: parseFloat(document.getElementById('r-rate').value) || 0,
          deliveryFee: parseFloat(document.getElementById('r-delivery').value) || 0,
          operator: document.getElementById('r-operator').value,
          task: document.getElementById('r-task').value,
          notes: document.getElementById('r-notes').value
        };
        if (!payload.model || !payload.vendor || !payload.startDate || !payload.endDate) {
          alert('모델·벤더·시작일·반납예정일은 필수입니다.');
          return;
        }
        var res = await window.API.createRental(payload);
        if (res.success) {
          alert('등록 완료: ' + res.id);
          if (window.apiCache) {
            Object.keys(window.apiCache).forEach(function(k) {
              if (k.indexOf('api_getRentalList') >= 0 || k.indexOf('api_getRentalStats') >= 0) {
                delete window.apiCache[k];
              }
            });
          }
          document.querySelectorAll('div[style*="z-index:9999"]').forEach(function(el){ el.remove(); });
          window.loadView('rental');
        } else {
          alert('등록 실패: ' + (res.error || '알 수 없는 오류'));
        }
      };

      // Manual Return Modal
      window.openReturnEquipmentModal = function(equipmentId, modelName) {
        var modal = document.createElement('div');
        modal.id = 'equipment-return-modal';
        modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.8);z-index:10000;display:flex;align-items:center;justify-content:center;padding:20px;';
        
        modal.innerHTML =
          '<div style="background:var(--bg-panel);border:1px solid var(--border-default);border-radius:16px;padding:24px;width:400px;max-width:100%;box-shadow:0 10px 25px rgba(0,0,0,0.5);">' +
            '<h3 style="font-size:18px;font-weight:700;color:var(--text-primary);margin-bottom:16px;">장비 반납: ' + modelName + '</h3>' +
            '<form id="equipment-return-form" style="display:flex;flex-direction:column;gap:16px;">' +
              '<div>' +
                '<label style="display:block;font-size:13px;font-weight:600;color:var(--text-secondary);margin-bottom:6px;">반납 메모</label>' +
                '<textarea name="notes" placeholder="장비 반납 상태 또는 특이사항 입력" style="width:100%;height:80px;background:var(--bg-base);border:1px solid var(--border-default);border-radius:8px;padding:10px;color:var(--text-primary);resize:none;"></textarea>' +
              '</div>' +
              '<div style="display:flex;justify-content:flex-end;gap:12px;margin-top:8px;">' +
                '<button type="button" onclick="document.getElementById(\'equipment-return-modal\').remove()" class="btn-secondary" style="padding:8px 16px;">취소</button>' +
                '<button type="submit" class="btn-primary" style="background:var(--status-danger);border:none;padding:8px 20px;font-weight:700;cursor:pointer;">반납 완료</button>' +
              '</div>' +
            '</form>' +
          '</div>';

        document.body.appendChild(modal);

        modal.querySelector('#equipment-return-form').onsubmit = async function(e) {
          e.preventDefault();
          var payload = {
            equipment_id: equipmentId,
            notes: modal.querySelector('[name="notes"]').value
          };

          try {
            var tokenEl = document.querySelector('meta[name="csrf-token"]');
            var response = await fetch('/equipment-api/return', {
              method: 'POST',
              headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': tokenEl ? tokenEl.getAttribute('content') : ''
              },
              body: JSON.stringify(payload)
            });

            if (!response.ok) {
              var errData = await response.json();
              throw new Error(errData.error || '반납 처리 중 오류가 발생했습니다.');
            }

            modal.remove();
            var detailModal = document.getElementById('equipment-detail-modal');
            if (detailModal) detailModal.remove();
            
            showToast('장비가 반납되었습니다.');
            window.refreshCurrentEquipmentView();
          } catch (err) {
            alert('오류: ' + err.message);
          }
        };
      };

      // Manual Assignment Modal
      window.openAssignEquipmentModal = async function(equipmentId, modelName) {
        var modal = document.createElement('div');
        modal.id = 'equipment-assign-modal';
        modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.8);z-index:10000;display:flex;align-items:center;justify-content:center;padding:20px;';
        
        modal.innerHTML =
          '<div style="background:var(--bg-panel);border:1px solid var(--border-default);border-radius:16px;padding:24px;width:450px;max-width:100%;box-shadow:0 10px 25px rgba(0,0,0,0.5);">' +
            '<h3 style="font-size:18px;font-weight:700;color:var(--text-primary);margin-bottom:16px;">장비 배정: ' + modelName + '</h3>' +
            '<form id="equipment-assign-form" style="display:flex;flex-direction:column;gap:16px;">' +
              '<div>' +
                '<label style="display:block;font-size:13px;font-weight:600;color:var(--text-secondary);margin-bottom:6px;">배정 회사 <span style="color:var(--status-danger)">*</span></label>' +
                '<select name="company_id" required style="width:100%;background:var(--bg-base);border:1px solid var(--border-default);border-radius:8px;padding:10px;color:var(--text-primary);">' +
                  '<option value="">불러오는 중...</option>' +
                '</select>' +
              '</div>' +
              '<div>' +
                '<label style="display:block;font-size:13px;font-weight:600;color:var(--text-secondary);margin-bottom:6px;">배정 팀 (선택)</label>' +
                '<select name="team_id" style="width:100%;background:var(--bg-base);border:1px solid var(--border-default);border-radius:8px;padding:10px;color:var(--text-primary);">' +
                  '<option value="">회사 먼저 선택하세요</option>' +
                '</select>' +
              '</div>' +
              '<div>' +
                '<label style="display:block;font-size:13px;font-weight:600;color:var(--text-secondary);margin-bottom:6px;">운영자 / 담당 직원 (선택)</label>' +
                '<select name="employee_id" style="width:100%;background:var(--bg-base);border:1px solid var(--border-default);border-radius:8px;padding:10px;color:var(--text-primary);">' +
                  '<option value="">회사 먼저 선택하세요</option>' +
                '</select>' +
              '</div>' +
              '<div>' +
                '<label style="display:block;font-size:13px;font-weight:600;color:var(--text-secondary);margin-bottom:6px;">메모</label>' +
                '<textarea name="notes" placeholder="배정 메모를 입력하세요" style="width:100%;height:80px;background:var(--bg-base);border:1px solid var(--border-default);border-radius:8px;padding:10px;color:var(--text-primary);resize:none;"></textarea>' +
              '</div>' +
              '<div style="display:flex;justify-content:flex-end;gap:12px;margin-top:8px;">' +
                '<button type="button" onclick="document.getElementById(\'equipment-assign-modal\').remove()" class="btn-secondary" style="padding:8px 16px;">취소</button>' +
                '<button type="submit" class="btn-primary" style="background:var(--status-success);border:none;padding:8px 20px;font-weight:700;cursor:pointer;">배정 완료</button>' +
              '</div>' +
            '</form>' +
          '</div>';

        document.body.appendChild(modal);

        var companySelect = modal.querySelector('[name="company_id"]');
        var teamSelect = modal.querySelector('[name="team_id"]');
        var employeeSelect = modal.querySelector('[name="employee_id"]');

        var companyList = [];
        var teamList = [];
        var employeeList = [];

        try {
          const [companies, teams, employees] = await Promise.all([
            window.API.getCompanyList(),
            window.API.getTeamList(),
            window.API.getEmployeeList()
          ]);
          companyList = companies;
          teamList = teams;
          employeeList = employees;

          companySelect.innerHTML = '<option value="">-- 회사 선택 --</option>' + companyList.map(function(c) {
            return '<option value="' + c.id + '">' + c.name + '</option>';
          }).join('');
        } catch (err) {
          companySelect.innerHTML = '<option value="">회사 목록 불러오기 실패</option>';
        }

        companySelect.onchange = function() {
          var cid = companySelect.value;
          if (!cid) {
            teamSelect.innerHTML = '<option value="">회사 먼저 선택하세요</option>';
            employeeSelect.innerHTML = '<option value="">회사 먼저 선택하세요</option>';
            return;
          }

          teamSelect.innerHTML = '<option value="">-- 배정 팀 선택 --</option>' + teamList.map(function(t) {
            return '<option value="' + t.id + '">' + t.name + '</option>';
          }).join('');

          var filteredEmployees = employeeList.filter(function(e) {
            return e.company_id == cid;
          });

          if (filteredEmployees.length === 0) {
            employeeSelect.innerHTML = '<option value="">해당 회사의 직원이 없습니다.</option>';
          } else {
            employeeSelect.innerHTML = '<option value="">-- 운영자 선택 --</option>' + filteredEmployees.map(function(e) {
              return '<option value="' + e.id + '">' + e.name + '</option>';
            }).join('');
          }
        };

        modal.querySelector('#equipment-assign-form').onsubmit = async function(e) {
          e.preventDefault();
          var payload = {
            equipment_id: equipmentId,
            company_id: companySelect.value,
            team_id: teamSelect.value || null,
            employee_id: employeeSelect.value || null,
            notes: modal.querySelector('[name="notes"]').value
          };

          try {
            var tokenEl = document.querySelector('meta[name="csrf-token"]');
            var response = await fetch('/equipment-api/assign', {
              method: 'POST',
              headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': tokenEl ? tokenEl.getAttribute('content') : ''
              },
              body: JSON.stringify(payload)
            });

            if (!response.ok) {
              var errData = await response.json();
              throw new Error(errData.error || '배정 처리 중 오류가 발생했습니다.');
            }

            modal.remove();
            var detailModal = document.getElementById('equipment-detail-modal');
            if (detailModal) detailModal.remove();
            
            showToast('장비가 배정되었습니다.');
            window.refreshCurrentEquipmentView();
          } catch (err) {
            alert('오류: ' + err.message);
          }
        };
      };

      // Detailed Equipment Info & Chronological Rental History modal
      window.openEquipmentDetailModal = async function(equipmentId) {
        if (!window.currentRentals || window.currentRentals.length === 0) {
          try {
            window.currentRentals = await window.API.getRentalList() || [];
          } catch(e) {
            console.error(e);
          }
        }
        var r = (window.currentRentals || []).find(x => x.realId === equipmentId);
        if (!r) {
          try {
            window.currentRentals = await window.API.getRentalList() || [];
            r = (window.currentRentals || []).find(x => x.realId === equipmentId);
          } catch(e) {
            console.error(e);
          }
        }
        if (!r) return;

        function getSecureFileUrl(path) {
          if (!path) return '';
          if (path.indexOf('/storage/') === 0) {
            return '/equipment-api/file?path=' + encodeURIComponent(path.replace('/storage/', ''));
          }
          return path;
        }

        var modal = document.createElement('div');
        modal.id = 'equipment-detail-modal';
        modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.7);z-index:9999;display:flex;align-items:center;justify-content:center;padding:20px;';
        
        var photosHtml = '';
        var directions = [
          { path: r.photo_front, label: '전면 사진' },
          { path: r.photo_rear, label: '후면 사진' },
          { path: r.photo_left, label: '좌측 사진' },
          { path: r.photo_right, label: '우측 사진' }
        ];
        directions.forEach(function(d) {
          if (d.path) {
            var secureUrl = getSecureFileUrl(d.path);
            photosHtml += '<div style="background:var(--bg-base);border:1px solid var(--border-default);border-radius:8px;padding:6px;text-align:center;">' +
              '<a href="' + secureUrl + '" target="_blank">' +
                '<img src="' + secureUrl + '" style="width:100%;height:100px;object-fit:cover;border-radius:6px;margin-bottom:6px;border:1px solid var(--border-subtle);">' +
              '</a>' +
              '<span style="font-size:11px;font-weight:600;color:var(--text-secondary);">' + d.label + '</span>' +
            '</div>';
          }
        });

        if (photosHtml) {
          photosHtml = '<div style="margin-top:16px;">' +
            '<h4 style="font-size:13px;font-weight:700;color:var(--text-primary);margin-bottom:8px;">장비 사진 (4방향)</h4>' +
            '<div style="display:grid;grid-template-columns:repeat(4,1fr);gap:12px;">' + photosHtml + '</div>' +
          '</div>';
        }

        var contractHtml = r.contract_path 
          ? '<div style="margin-top:12px;"><a href="' + getSecureFileUrl(r.contract_path) + '" target="_blank" class="btn-secondary" style="display:inline-flex;align-items:center;gap:6px;padding:8px 14px;font-size:12px;"><i class="ph ph-file-pdf"></i> 렌트 계약서 파일 보기</a></div>'
          : '';

        var actionButton = '';
        if (r.status === '사용중') {
          actionButton = '<button onclick="window.openReturnEquipmentModal(' + r.realId + ', \'' + r.model + '\')" class="btn-primary" style="background:var(--status-danger);border:none;padding:10px 20px;font-weight:700;cursor:pointer;">장비 반납 처리</button>';
        } else {
          actionButton = '<button onclick="window.openAssignEquipmentModal(' + r.realId + ', \'' + r.model + '\')" class="btn-primary" style="background:var(--status-success);border:none;padding:10px 20px;font-weight:700;cursor:pointer;">장비 배정</button>';
        }

        // Calculate lease duration cost
        var leaseDays = 0;
        var totalLeaseCost = 0;
        if (r.startDate && r.endDate && r.startDate !== '-' && r.endDate !== '-') {
          var startD = new Date(r.startDate);
          var endD = new Date(r.endDate);
          var diffTime = Math.max(0, endD - startD);
          leaseDays = Math.ceil(diffTime / (1000 * 60 * 60 * 24)) + 1;
          totalLeaseCost = (r.dailyRate || 0) * leaseDays + (r.deliveryFee || 0);
        }

        var payload = r.payload || {};
        if (typeof payload === 'string') {
          try { payload = JSON.parse(payload); } catch(e) { payload = {}; }
        }
        var details = payload.details || {};
        
        var ratePeriodText = payload.rate_period ? ' (' + payload.rate_period + ')' : '';
        var returnFeeText = payload.return_fee ? ' (반납비: $' + parseInt(payload.return_fee).toLocaleString() + ')' : '';
        var rateAmountText = '$' + (r.dailyRate || 0).toLocaleString() + ratePeriodText;
        var deliveryFeeText = '$' + (r.deliveryFee || 0).toLocaleString() + returnFeeText;

        var aiDetailsHtml = '';
        if (details && typeof details === 'object' && Object.keys(details).length > 0) {
          aiDetailsHtml += '<div style="margin-top:16px;border:1px solid var(--border-subtle);border-radius:10px;overflow:hidden;background:var(--bg-base);">';
          aiDetailsHtml += '  <div style="background:rgba(255,255,255,0.02);padding:10px 16px;border-bottom:1px solid var(--border-subtle);display:flex;align-items:center;gap:6px;font-weight:700;color:#7c3aed;font-size:13px;">';
          aiDetailsHtml += '    <i class="ph ph-robot" style="font-size:16px;"></i> AI 계약 추출 추가 정보 (Contract Details)';
          aiDetailsHtml += '  </div>';
          aiDetailsHtml += '  <div style="padding:16px;display:flex;flex-direction:column;gap:12px;font-size:12px;color:var(--text-secondary);">';
          
          // Row 1: Document info
          aiDetailsHtml += '    <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px;padding-bottom:10px;border-bottom:1px dashed var(--border-subtle);">';
          aiDetailsHtml += '      <div><span style="color:var(--text-tertiary);display:block;font-size:10px;margin-bottom:2px;">Quote / 계약번호</span><strong>' + (details.quote_no || '-') + '</strong></div>';
          aiDetailsHtml += '      <div><span style="color:var(--text-tertiary);display:block;font-size:10px;margin-bottom:2px;">PO 번호</span><strong>' + (details.po_number || '-') + '</strong></div>';
          aiDetailsHtml += '      <div><span style="color:var(--text-tertiary);display:block;font-size:10px;margin-bottom:2px;">고객 계정번호</span><strong>' + (details.account_no || '-') + '</strong></div>';
          aiDetailsHtml += '    </div>';

          // Row 2: Dates and doc type
          aiDetailsHtml += '    <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px;padding-bottom:10px;border-bottom:1px dashed var(--border-subtle);">';
          aiDetailsHtml += '      <div><span style="color:var(--text-tertiary);display:block;font-size:10px;margin-bottom:2px;">계약일자</span><strong>' + (details.quote_date || '-') + '</strong></div>';
          aiDetailsHtml += '      <div><span style="color:var(--text-tertiary);display:block;font-size:10px;margin-bottom:2px;">만료일자</span><strong>' + (details.expiration_date || '-') + '</strong></div>';
          aiDetailsHtml += '      <div><span style="color:var(--text-tertiary);display:block;font-size:10px;margin-bottom:2px;">배송희망일</span><strong>' + (details.delivery_date || '-') + '</strong></div>';
          aiDetailsHtml += '    </div>';

          // Lessor and Lessee Details
          aiDetailsHtml += '    <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;padding-bottom:10px;border-bottom:1px dashed var(--border-subtle);">';
          
          // Lessor
          var lessor = details.lessor || {};
          aiDetailsHtml += '      <div>';
          aiDetailsHtml += '        <span style="color:var(--text-tertiary);display:block;font-size:10px;margin-bottom:4px;font-weight:700;">임대 회사 (Lessor)</span>';
          aiDetailsHtml += '        <div style="display:flex;flex-direction:column;gap:2px;">';
          aiDetailsHtml += '          <div><strong>' + (lessor.name || '-') + '</strong></div>';
          aiDetailsHtml += '          <div>연락처: ' + (lessor.phone || '-') + '</div>';
          aiDetailsHtml += '          <div>주소: ' + (lessor.address || '-') + '</div>';
          aiDetailsHtml += '        </div>';
          aiDetailsHtml += '      </div>';
          
          // Lessee
          var lessee = details.lessee || {};
          aiDetailsHtml += '      <div>';
          aiDetailsHtml += '        <span style="color:var(--text-tertiary);display:block;font-size:10px;margin-bottom:4px;font-weight:700;">임차 회사 (Lessee)</span>';
          aiDetailsHtml += '        <div style="display:flex;flex-direction:column;gap:2px;">';
          aiDetailsHtml += '          <div><strong>' + (lessee.name || '-') + '</strong></div>';
          aiDetailsHtml += '          <div>담당자: ' + (lessee.contact_name || '-') + ' (' + (lessee.contact_phone || '-') + ')</div>';
          aiDetailsHtml += '          <div>이메일: ' + (lessee.contact_email || '-') + '</div>';
          aiDetailsHtml += '          <div>주소: ' + (lessee.address || '-') + '</div>';
          aiDetailsHtml += '        </div>';
          aiDetailsHtml += '      </div>';
          
          aiDetailsHtml += '    </div>';

          // Addresses and sales rep
          var salesRep = details.sales_rep || {};
          aiDetailsHtml += '    <div style="display:grid;grid-template-columns:1.5fr 1fr;gap:20px;padding-bottom:10px;border-bottom:1px dashed var(--border-subtle);">';
          aiDetailsHtml += '      <div><span style="color:var(--text-tertiary);display:block;font-size:10px;margin-bottom:2px;">배송지 주소 (Ship-To)</span><strong>' + (details.ship_to_address || '-') + '</strong></div>';
          aiDetailsHtml += '      <div>';
          aiDetailsHtml += '        <span style="color:var(--text-tertiary);display:block;font-size:10px;margin-bottom:2px;">영업 담당자 (Sales Rep)</span>';
          aiDetailsHtml += '        <strong>' + (salesRep.name || '-') + '</strong>';
          if (salesRep.phone || salesRep.email) {
            aiDetailsHtml += '      <div style="font-size:11px;margin-top:2px;">' + (salesRep.phone || '') + ' ' + (salesRep.email || '') + '</div>';
          }
          aiDetailsHtml += '      </div>';
          aiDetailsHtml += '    </div>';

          // Specs and Scope of Work
          if (details.specs || details.scope_of_work) {
            aiDetailsHtml += '    <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;padding-bottom:10px;border-bottom:1px dashed var(--border-subtle);">';
            aiDetailsHtml += '      <div><span style="color:var(--text-tertiary);display:block;font-size:10px;margin-bottom:2px;">상세 규격 (Specs)</span><strong>' + (details.specs || '-') + '</strong></div>';
            aiDetailsHtml += '      <div><span style="color:var(--text-tertiary);display:block;font-size:10px;margin-bottom:2px;">작업 범위 (Scope of Work)</span><strong>' + (details.scope_of_work || '-') + '</strong></div>';
            aiDetailsHtml += '    </div>';
          }

          // Terms and Pricing
          var pricing = details.pricing || {};
          var terms = details.terms || {};
          aiDetailsHtml += '    <div style="display:grid;grid-template-columns:1.2fr 1fr;gap:20px;">';
          
          // Pricing Breakdown
          aiDetailsHtml += '      <div>';
          aiDetailsHtml += '        <span style="color:var(--text-tertiary);display:block;font-size:10px;margin-bottom:4px;font-weight:700;">세부 금액표 (Pricing Breakdown)</span>';
          aiDetailsHtml += '        <div style="display:grid;grid-template-columns:1fr 1.2fr;gap:6px 12px;background:rgba(255,255,255,0.02);padding:10px;border-radius:6px;border:1px solid var(--border-subtle);">';
          aiDetailsHtml += '          <div>주기별 렌트비:</div><div style="text-align:right;"><strong>$' + (pricing.recurring_per_cycle || 0).toLocaleString() + '</strong> <span style="font-size:10px;color:var(--text-tertiary);">(세후 $' + (pricing.recurring_with_tax || 0).toLocaleString() + ')</span></div>';
          aiDetailsHtml += '          <div>배송 요금:</div><div style="text-align:right;"><strong>$' + (pricing.delivery || 0).toLocaleString() + '</strong></div>';
          aiDetailsHtml += '          <div>반납 요금:</div><div style="text-align:right;"><strong>$' + (pricing.return || 0).toLocaleString() + '</strong></div>';
          aiDetailsHtml += '          <div style="border-top:1px solid var(--border-subtle);padding-top:4px;font-weight:700;color:var(--text-primary);">총 합계액:</div><div style="border-top:1px solid var(--border-subtle);padding-top:4px;text-align:right;font-weight:700;color:#7c3aed;">$' + (pricing.total || 0).toLocaleString() + ' <span style="font-size:10px;font-weight:normal;color:var(--text-tertiary);">(세후 $' + (pricing.total_with_tax || 0).toLocaleString() + ')</span></div>';
          aiDetailsHtml += '        </div>';
          aiDetailsHtml += '      </div>';
          
          // Contract Terms
          aiDetailsHtml += '      <div>';
          aiDetailsHtml += '        <span style="color:var(--text-tertiary);display:block;font-size:10px;margin-bottom:4px;font-weight:700;">계약 조건 (Lease Terms)</span>';
          aiDetailsHtml += '        <div style="display:flex;flex-direction:column;gap:4px;">';
          aiDetailsHtml += '          <div>청구 주기: <strong>' + (terms.billing_cycle || '-') + '</strong></div>';
          aiDetailsHtml += '          <div>지불 조건: <strong>' + (terms.payment_terms || '-') + '</strong></div>';
          aiDetailsHtml += '          <div>최소 임대기간: <strong>' + (terms.min_lease_term || '-') + '</strong></div>';
          aiDetailsHtml += '          <div>지연 이자율: <strong>' + (terms.late_interest || '-') + '</strong></div>';
          aiDetailsHtml += '          <div>계약 유형: <strong>' + (terms.lease_type || '-') + '</strong></div>';
          aiDetailsHtml += '          <div>세금 부담 주체: <strong>' + (terms.taxes_responsibility || '-') + '</strong></div>';
          aiDetailsHtml += '        </div>';
          aiDetailsHtml += '      </div>';
          
          aiDetailsHtml += '    </div>';

          // Addons
          if (details.addons && details.addons.length > 0) {
            aiDetailsHtml += '    <div style="margin-top:8px;border-top:1px dashed var(--border-subtle);padding-top:10px;">';
            aiDetailsHtml += '      <span style="color:var(--text-tertiary);display:block;font-size:10px;margin-bottom:6px;font-weight:700;">추가 옵션/액세서리 (Add-ons)</span>';
            aiDetailsHtml += '      <div style="display:flex;flex-wrap:wrap;gap:8px;">';
            details.addons.forEach(function(addon) {
              aiDetailsHtml += '        <span style="background:var(--bg-body);border:1px solid var(--border-subtle);border-radius:6px;padding:4px 10px;font-size:11px;color:var(--text-primary);font-weight:600;">' + addon.name + ' (x' + addon.quantity + ') - $' + (addon.price || 0).toLocaleString() + '</span>';
            });
            aiDetailsHtml += '      </div>';
            aiDetailsHtml += '    </div>';
          }
          
          aiDetailsHtml += '  </div>';
          aiDetailsHtml += '</div>';
        }

        modal.innerHTML =
          '<div style="background:var(--bg-panel);border:1px solid var(--border-default);border-radius:16px;padding:28px;width:700px;max-width:100%;max-height:90vh;overflow-y:auto;box-shadow:0 10px 25px rgba(0,0,0,0.5);">' +
            '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;border-bottom:1px solid var(--border-subtle);padding-bottom:12px;">' +
              '<h2 style="font-size:20px;font-weight:700;color:var(--text-primary);display:flex;align-items:center;gap:8px;margin:0;"><i class="ph ph-bulldozer" style="color:var(--brand-primary);"></i> 장비 상세 정보</h2>' +
              '<button onclick="this.closest(\'#equipment-detail-modal\').remove()" style="background:none;border:none;color:var(--text-secondary);font-size:20px;cursor:pointer;padding:0;"><i class="ph ph-x"></i></button>' +
            '</div>' +
            
            // Detail View Container
            '<div id="eq-detail-view" style="display:flex;flex-direction:column;gap:16px;">' +
              '<div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;background:var(--bg-base);border-radius:10px;padding:16px;border:1px solid var(--border-subtle);">' +
                '<div>' +
                  '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">장비 코드 / 종류</span><strong style="font-size:15px;color:var(--text-primary);">' + r.id + ' / ' + r.equipType + '</strong></div>' +
                  '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">모델명 / 렌트사 (Vendor)</span><strong style="font-size:15px;color:var(--text-primary);">' + r.model + ' / ' + r.vendor + '</strong></div>' +
                  '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">단가 / 배송 비용 (Rate & Delivery)</span><strong style="font-size:15px;color:var(--text-primary);">' + rateAmountText + ' / ' + deliveryFeeText + '</strong></div>' +
                  '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">계약 총 비용</span><strong style="font-size:15px;color:#7c3aed;">$' + totalLeaseCost.toLocaleString() + ' (' + leaseDays + '일 기준)</strong></div>' +
                  '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">Quote / 계약번호</span><strong style="font-size:15px;color:var(--text-primary);">' + (details.quote_no || '-') + '</strong></div>' +
                  '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">PO 번호</span><strong style="font-size:15px;color:var(--text-primary);">' + (details.po_number || '-') + '</strong></div>' +
                '</div>' +
                '<div>' +
                  '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">현재 배정회사 / 팀</span><strong style="font-size:15px;color:var(--text-primary);">' + (r.company || '-') + ' / ' + (r.team || '-') + '</strong></div>' +
                  '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">현재 운영자 / 담당자</span><strong style="font-size:15px;color:var(--text-primary);">' + (r.operator || '미배정') + '</strong></div>' +
                  '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">대여 기간</span><strong style="font-size:15px;color:var(--text-primary);">' + r.startDate + ' ~ ' + r.endDate + '</strong></div>' +
                  '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">장비 상태</span><div>' + statusPill(r.status) + '</div></div>' +
                  '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">상세 규격 (Specs)</span><strong style="font-size:15px;color:var(--text-primary);">' + (details.specs || '-') + '</strong></div>' +
                  '<div style="margin-bottom:10px;"><span style="font-size:12px;color:var(--text-tertiary);display:block;">반납 요금 (Return Fee)</span><strong style="font-size:15px;color:var(--text-primary);">' + (payload.return_fee ? '$' + parseInt(payload.return_fee).toLocaleString() : '-') + '</strong></div>' +
                '</div>' +
              '</div>' +
              photosHtml +
              contractHtml +
              aiDetailsHtml +
              '<div style="margin-top:20px;display:flex;justify-content:space-between;align-items:center;padding-top:16px;border-top:1px solid var(--border-subtle);">' +
                '<div style="display:flex;gap:10px;">' + 
                  actionButton + 
                  '<button type="button" class="btn-secondary btn-eq-edit-trigger" style="display:inline-flex;align-items:center;gap:6px;padding:10px 16px;font-weight:700;cursor:pointer;"><i class="ph ph-pencil"></i> 수정</button>' +
                  '<button type="button" class="btn-secondary btn-eq-delete-trigger" style="display:inline-flex;align-items:center;gap:6px;padding:10px 16px;font-weight:700;color:var(--status-danger);border-color:rgba(239,68,68,0.2);cursor:pointer;"><i class="ph ph-trash"></i> 삭제</button>' +
                '</div>' +
                '<button type="button" onclick="this.closest(\'#equipment-detail-modal\').remove()" class="btn-secondary" style="padding:10px 20px;">닫기</button>' +
              '</div>' +
              '<div style="margin-top:28px;">' +
                '<h3 style="font-size:16px;font-weight:700;color:var(--text-primary);margin-bottom:12px;display:flex;align-items:center;gap:6px;"><i class="ph ph-clock-counter-clockwise"></i> 대여 및 배정 이력 (Rental History)</h3>' +
                '<div id="equipment-history-timeline" style="max-height:220px;overflow-y:auto;border:1px solid var(--border-subtle);border-radius:8px;background:var(--bg-base);padding:14px;">' +
                  '<div style="color:var(--text-tertiary);text-align:center;padding:12px;">이력을 불러오는 중...</div>' +
                '</div>' +
              '</div>' +
            '</div>' +
            
            // Edit View Container
            '<div id="eq-edit-view" style="display:none;">' +
              '<form id="eq-edit-form" enctype="multipart/form-data" style="display:flex;flex-direction:column;gap:16px;">' +
                '<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">' +
                  '<div>' +
                    '<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:4px;">장비 종류 (Type) *</label>' +
                    '<select name="equipment_type" style="width:100%;padding:8px;border-radius:6px;background:var(--bg-base);border:1px solid var(--border-subtle);color:var(--text-primary);height:38px;" required>' +
                      '<option value="Power Tool (전동공구)">Power Tool (전동공구)</option>' +
                      '<option value="Hand Tool (수공구)">Hand Tool (수공구)</option>' +
                      '<option value="Pipes & Fittings (배관 자재)">Pipes & Fittings (배관 자재)</option>' +
                      '<option value="Conduit & Electrical (전선관/전기 자재)">Conduit & Electrical (전선관/전기 자재)</option>' +
                      '<option value="Wires & Cables (전선/케이블)">Wires & Cables (전선/케이블)</option>' +
                      '<option value="Valves & Controls (밸브/계측기)">Valves & Controls (밸브/계측기)</option>' +
                      '<option value="Fasteners & Anchors (체결류/피스)">Fasteners & Anchors (체결류/피스)</option>' +
                      '<option value="Generator & Power (발전기/동력원)">Generator & Power (발전기/동력원)</option>' +
                      '<option value="Welding Machine (용접기)">Welding Machine (용접기)</option>' +
                      '<option value="Heavy Equipment (중장비)">Heavy Equipment (중장비)</option>' +
                      '<option value="Safety & PPE (안전 용품)">Safety & PPE (안전 용품)</option>' +
                      '<option value="Other Materials (기타 자재/공구)">Other Materials (기타 자재/공구)</option>' +
                    '</select>' +
                  '</div>' +
                  '<div>' +
                    '<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:4px;">모델명 (Model) *</label>' +
                    '<input type="text" name="model" style="width:100%;padding:8px;border-radius:6px;background:var(--bg-base);border:1px solid var(--border-subtle);color:var(--text-primary);height:38px;" required>' +
                  '</div>' +
                '</div>' +
                '<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">' +
                  '<div>' +
                    '<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:4px;">렌트사 / 제조사 (Vendor)</label>' +
                    '<input type="text" name="vendor" style="width:100%;padding:8px;border-radius:6px;background:var(--bg-base);border:1px solid var(--border-subtle);color:var(--text-primary);height:38px;">' +
                  '</div>' +
                  '<div>' +
                    '<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:4px;">장비 상태 (Status) *</label>' +
                    '<select name="status" style="width:100%;padding:8px;border-radius:6px;background:var(--bg-base);border:1px solid var(--border-subtle);color:var(--text-primary);height:38px;" required>' +
                      '<option value="대기중">대기중</option>' +
                      '<option value="사용중">사용중</option>' +
                      '<option value="정비중">정비중</option>' +
                    '</select>' +
                  '</div>' +
                '</div>' +
                '<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">' +
                  '<div>' +
                    '<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:4px;">일단가 (Daily Rate)</label>' +
                    '<input type="number" name="daily_rate" style="width:100%;padding:8px;border-radius:6px;background:var(--bg-base);border:1px solid var(--border-subtle);color:var(--text-primary);height:38px;" min="0">' +
                  '</div>' +
                  '<div>' +
                    '<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:4px;">배송비 (Delivery Fee)</label>' +
                    '<input type="number" name="delivery_fee" style="width:100%;padding:8px;border-radius:6px;background:var(--bg-base);border:1px solid var(--border-subtle);color:var(--text-primary);height:38px;" min="0">' +
                  '</div>' +
                '</div>' +
                '<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">' +
                  '<div>' +
                    '<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:4px;">대여 시작일 (Start Date)</label>' +
                    '<input type="date" name="rent_start" style="width:100%;padding:8px;border-radius:6px;background:var(--bg-base);border:1px solid var(--border-subtle);color:var(--text-primary);height:38px;">' +
                  '</div>' +
                  '<div>' +
                    '<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:4px;">대여 종료일 (End Date)</label>' +
                    '<input type="date" name="rent_end" style="width:100%;padding:8px;border-radius:6px;background:var(--bg-base);border:1px solid var(--border-subtle);color:var(--text-primary);height:38px;">' +
                  '</div>' +
                '</div>' +
                
                '<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">' +
                  '<div>' +
                    '<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:4px;">현재 배정회사 (Assigned Company)</label>' +
                    '<select name="company_id" style="width:100%;padding:8px;border-radius:6px;background:var(--bg-base);border:1px solid var(--border-subtle);color:var(--text-primary);height:38px;"></select>' +
                  '</div>' +
                  '<div>' +
                    '<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:4px;">현재 배정팀 (Assigned Team)</label>' +
                    '<select name="team_id" style="width:100%;padding:8px;border-radius:6px;background:var(--bg-base);border:1px solid var(--border-subtle);color:var(--text-primary);height:38px;"></select>' +
                  '</div>' +
                '</div>' +
                '<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">' +
                  '<div>' +
                    '<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:4px;">현재 운영자 (Operator Select)</label>' +
                    '<select name="employee_id" style="width:100%;padding:8px;border-radius:6px;background:var(--bg-base);border:1px solid var(--border-subtle);color:var(--text-primary);height:38px;"></select>' +
                  '</div>' +
                  '<div>' +
                    '<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:4px;">현재 운영자 직접 입력 (Manual Operator Entry)</label>' +
                    '<input type="text" name="custom_operator" style="width:100%;padding:8px;border-radius:6px;background:var(--bg-base);border:1px solid var(--border-subtle);color:var(--text-primary);height:38px;" placeholder="직접 입력 시 선택이 해제됩니다.">' +
                  '</div>' +
                '</div>' +
                
                '<div>' +
                  '<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:6px;">장비 사진 변경 (4방향)</label>' +
                  '<div style="display:grid;grid-template-columns:repeat(4,1fr);gap:12px;">' +
                    '<div class="photo-edit-box" style="position:relative;background:var(--bg-base);border:1px dashed var(--border-strong);border-radius:8px;height:80px;display:flex;align-items:center;justify-content:center;cursor:pointer;overflow:hidden;" onclick="document.getElementById(\'eq-edit-photo-front\').click()">' +
                      '<img id="eq-edit-preview-front" style="position:absolute;inset:0;width:100%;height:100%;object-fit:cover;border-radius:8px;display:none;">' +
                      '<span style="font-size:10px;color:var(--text-tertiary);text-align:center;"><i class="ph ph-camera" style="font-size:18px;"></i><br>전면</span>' +
                      '<input type="file" id="eq-edit-photo-front" name="photo_front_file" accept="image/*" style="display:none;" onchange="window.previewFile(this, \'eq-edit-preview-front\')">' +
                    '</div>' +
                    '<div class="photo-edit-box" style="position:relative;background:var(--bg-base);border:1px dashed var(--border-strong);border-radius:8px;height:80px;display:flex;align-items:center;justify-content:center;cursor:pointer;overflow:hidden;" onclick="document.getElementById(\'eq-edit-photo-rear\').click()">' +
                      '<img id="eq-edit-preview-rear" style="position:absolute;inset:0;width:100%;height:100%;object-fit:cover;border-radius:8px;display:none;">' +
                      '<span style="font-size:10px;color:var(--text-tertiary);text-align:center;"><i class="ph ph-camera" style="font-size:18px;"></i><br>후면</span>' +
                      '<input type="file" id="eq-edit-photo-rear" name="photo_rear_file" accept="image/*" style="display:none;" onchange="window.previewFile(this, \'eq-edit-preview-rear\')">' +
                    '</div>' +
                    '<div class="photo-edit-box" style="position:relative;background:var(--bg-base);border:1px dashed var(--border-strong);border-radius:8px;height:80px;display:flex;align-items:center;justify-content:center;cursor:pointer;overflow:hidden;" onclick="document.getElementById(\'eq-edit-photo-left\').click()">' +
                      '<img id="eq-edit-preview-left" style="position:absolute;inset:0;width:100%;height:100%;object-fit:cover;border-radius:8px;display:none;">' +
                      '<span style="font-size:10px;color:var(--text-tertiary);text-align:center;"><i class="ph ph-camera" style="font-size:18px;"></i><br>좌측</span>' +
                      '<input type="file" id="eq-edit-photo-left" name="photo_left_file" accept="image/*" style="display:none;" onchange="window.previewFile(this, \'eq-edit-preview-left\')">' +
                    '</div>' +
                    '<div class="photo-edit-box" style="position:relative;background:var(--bg-base);border:1px dashed var(--border-strong);border-radius:8px;height:80px;display:flex;align-items:center;justify-content:center;cursor:pointer;overflow:hidden;" onclick="document.getElementById(\'eq-edit-photo-right\').click()">' +
                      '<img id="eq-edit-preview-right" style="position:absolute;inset:0;width:100%;height:100%;object-fit:cover;border-radius:8px;display:none;">' +
                      '<span style="font-size:10px;color:var(--text-tertiary);text-align:center;"><i class="ph ph-camera" style="font-size:18px;"></i><br>우측</span>' +
                      '<input type="file" id="eq-edit-photo-right" name="photo_right_file" accept="image/*" style="display:none;" onchange="window.previewFile(this, \'eq-edit-preview-right\')">' +
                    '</div>' +
                  '</div>' +
                '</div>' +
                
                '<div>' +
                  '<label style="display:block;font-size:11px;color:var(--text-tertiary);margin-bottom:4px;">렌트 계약서 파일 변경 (PDF/Image)</label>' +
                  '<input type="file" name="contract_file" accept=".pdf,image/*" style="width:100%;padding:8px;border-radius:6px;background:var(--bg-base);border:1px solid var(--border-subtle);color:var(--text-primary);height:38px;">' +
                '</div>' +

                '<div style="margin-top:16px;display:flex;justify-content:flex-end;gap:10px;padding-top:16px;border-top:1px solid var(--border-subtle);">' +
                  '<button type="button" class="btn-secondary btn-eq-edit-cancel" style="padding:10px 20px;cursor:pointer;">취소</button>' +
                  '<button type="submit" class="btn-primary" style="padding:10px 20px;cursor:pointer;">저장하기</button>' +
                '</div>' +
              '</form>' +
            '</div>' +
          '</div>';

        document.body.appendChild(modal);

        var detailView = modal.querySelector('#eq-detail-view');
        var editView = modal.querySelector('#eq-edit-view');
        var editForm = modal.querySelector('#eq-edit-form');

        // Preview helper
        window.previewFile = function(input, imgId) {
          var file = input.files[0];
          var preview = modal.querySelector('#' + imgId);
          if (file) {
            var reader = new FileReader();
            reader.onload = function(e) {
              preview.src = e.target.result;
              preview.style.display = 'block';
            }
            reader.readAsDataURL(file);
          }
        };

        // Switch to Edit
        modal.querySelector('.btn-eq-edit-trigger').onclick = async function() {
          var eqTypeSelect = editForm.querySelector('[name="equipment_type"]');
          var optionExists = Array.from(eqTypeSelect.options).some(function(opt) { return opt.value === r.equipType; });
          if (r.equipType && !optionExists) {
            var newOpt = document.createElement('option');
            newOpt.value = r.equipType;
            newOpt.textContent = r.equipType;
            eqTypeSelect.appendChild(newOpt);
          }
          eqTypeSelect.value = r.equipType || '';
          
          editForm.querySelector('[name="model"]').value = r.model || '';
          editForm.querySelector('[name="vendor"]').value = r.vendor === '-' ? '' : r.vendor;
          editForm.querySelector('[name="status"]').value = r.status || '대기중';
          editForm.querySelector('[name="daily_rate"]').value = r.dailyRate || 0;
          editForm.querySelector('[name="delivery_fee"]').value = r.deliveryFee || 0;
          editForm.querySelector('[name="rent_start"]').value = r.startDate === '-' ? '' : r.startDate;
          editForm.querySelector('[name="rent_end"]').value = r.endDate === '-' ? '' : r.endDate;

          // Fetch company, team, and employee lists
          var companies = [];
          var teams = [];
          var employees = [];
          try {
            var res = await Promise.all([
              gsRun('api_getCompanyList', [], []),
              gsRun('api_getTeamList', [], []),
              gsRun('api_getEmployeeList', [], [])
            ]);
            companies = res[0] || [];
            teams = res[1] || [];
            employees = res[2] || [];
          } catch(err) {
            console.error('Failed to load companies/teams/employees:', err);
          }

          // Populate selects
          var companySelect = editForm.querySelector('[name="company_id"]');
          companySelect.innerHTML = '<option value="">미배정 (Unassigned)</option>';
          companies.forEach(function(c) {
            var opt = document.createElement('option');
            opt.value = c.id;
            opt.textContent = c.name;
            companySelect.appendChild(opt);
          });
          companySelect.value = r.companyId || '';

          var teamSelect = editForm.querySelector('[name="team_id"]');
          teamSelect.innerHTML = '<option value="">미배정 (Unassigned)</option>';
          teams.forEach(function(t) {
            var opt = document.createElement('option');
            opt.value = t.id;
            opt.textContent = t.name;
            teamSelect.appendChild(opt);
          });
          teamSelect.value = r.teamId || '';

          var employeeSelect = editForm.querySelector('[name="employee_id"]');
          var customOperatorInput = editForm.querySelector('[name="custom_operator"]');

          var updateEmployees = function() {
            var selectedCompanyId = companySelect.value;
            employeeSelect.innerHTML = '<option value="">미배정 (Unassigned)</option>';
            employees.forEach(function(e) {
              if (!selectedCompanyId || String(e.company_id) === String(selectedCompanyId)) {
                var opt = document.createElement('option');
                opt.value = e.id;
                opt.textContent = e.name;
                employeeSelect.appendChild(opt);
              }
            });
          };

          updateEmployees();
          employeeSelect.value = r.operatorId || '';
          customOperatorInput.value = (payload && payload.custom_operator) || '';

          companySelect.onchange = function() {
            updateEmployees();
            employeeSelect.value = '';
          };

          employeeSelect.onchange = function() {
            if (employeeSelect.value) {
              customOperatorInput.value = '';
            }
          };

          customOperatorInput.oninput = function() {
            if (customOperatorInput.value.trim()) {
              employeeSelect.value = '';
            }
          };

          var setPreview = function(path, imgId) {
            var img = editForm.querySelector('#' + imgId);
            if (path) {
              img.src = getSecureFileUrl(path);
              img.style.display = 'block';
            } else {
              img.style.display = 'none';
            }
          };
          setPreview(r.photo_front, 'eq-edit-preview-front');
          setPreview(r.photo_rear, 'eq-edit-preview-rear');
          setPreview(r.photo_left, 'eq-edit-preview-left');
          setPreview(r.photo_right, 'eq-edit-preview-right');

          detailView.style.display = 'none';
          editView.style.display = 'block';
        };

        // Switch back to Detail
        modal.querySelector('.btn-eq-edit-cancel').onclick = function() {
          editView.style.display = 'none';
          detailView.style.display = 'flex';
        };

        // Submit Form
        editForm.onsubmit = async function(e) {
          e.preventDefault();
          var formData = new FormData(editForm);
          var saveBtn = editForm.querySelector('button[type="submit"]');
          var originalBtnText = saveBtn.textContent;
          saveBtn.disabled = true;
          saveBtn.textContent = '저장 중...';

          try {
            var tokenEl = document.querySelector('meta[name="csrf-token"]');
            var response = await fetch('/equipment-api/' + r.realId + '/update', {
              method: 'POST',
              headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': tokenEl ? tokenEl.getAttribute('content') : ''
              },
              body: formData
            });

            if (!response.ok) {
              var errData = await response.json();
              throw new Error(errData.error || '저장 중 오류가 발생했습니다.');
            }

            modal.remove();
            showToast('장비 정보가 수정되었습니다.');
            window.refreshCurrentEquipmentView();
          } catch(err) {
            alert('오류: ' + err.message);
            saveBtn.disabled = false;
            saveBtn.textContent = originalBtnText;
          }
        };

        // Delete Equipment
        modal.querySelector('.btn-eq-delete-trigger').onclick = async function() {
          if (!confirm('정말로 이 장비/자재를 삭제하시겠습니까?\n이 작업은 되돌릴 수 없습니다.')) {
            return;
          }

          try {
            var tokenEl = document.querySelector('meta[name="csrf-token"]');
            var response = await fetch('/equipment-api/' + r.realId + '/delete', {
              method: 'POST',
              headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': tokenEl ? tokenEl.getAttribute('content') : ''
              }
            });

            if (!response.ok) {
              var errData = await response.json();
              throw new Error(errData.error || '삭제 중 오류가 발생했습니다.');
            }

            modal.remove();
            showToast('장비가 삭제되었습니다.');
            window.refreshCurrentEquipmentView();
          } catch(err) {
            alert('오류: ' + err.message);
          }
        };

        try {
          var response = await fetch('/equipment-api/' + r.realId + '/history');
          if (!response.ok) throw new Error('이력 로딩 실패');
          var res = await response.json();
          var history = res.history || [];
          var timelineHtml = '';

          if (history.length === 0) {
            timelineHtml = '<div style="color:var(--text-tertiary);text-align:center;padding:12px;">배정 이력이 없습니다.</div>';
          } else {
            timelineHtml = history.map(function(h) {
              var period = h.returned_at ? h.rented_at + ' ~ ' + h.returned_at : h.rented_at + ' ~ <span style="color:var(--status-success);font-weight:700;">사용 중</span>';
              var notesText = h.notes ? '<div style="font-size:11px;color:var(--text-tertiary);margin-top:4px;background:rgba(255,255,255,0.05);padding:4px 8px;border-radius:4px;">' + h.notes.replace(/\\n/g, '<br>') + '</div>' : '';
              return '<div style="padding:10px 0;border-bottom:1px solid var(--border-subtle);font-size:13px;display:flex;flex-direction:column;gap:4px;">' +
                '<div style="display:flex;justify-content:space-between;align-items:center;">' +
                  '<span style="font-weight:700;color:var(--text-primary);">' + h.company + ' - ' + h.team + ' (' + h.operator + ')</span>' +
                  '<span style="font-size:11px;color:var(--text-secondary);">' + period + '</span>' +
                '</div>' +
                '<div style="display:flex;justify-content:space-between;font-size:12px;color:var(--text-secondary);">' +
                  '<span style="font-weight:600;color:' + (h.status === '대여중' ? 'var(--status-success)' : 'var(--text-tertiary)') + ';">' + h.status + '</span>' +

                '</div>' +
                notesText +
              '</div>';
            }).join('');
          }
          modal.querySelector('#equipment-history-timeline').innerHTML = timelineHtml;
        } catch (err) {
          modal.querySelector('#equipment-history-timeline').innerHTML = '<div style="color:var(--status-danger);text-align:center;padding:12px;">이력을 불러오지 못했습니다.</div>';
        }
      };


      // 🤖 AI Equipment Scanner Modal
      window.openAiEquipmentRegModal = function() {
        var modal = document.createElement('div');
        modal.id = 'ai-equipment-reg-modal';
        modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.7);z-index:9999;display:flex;align-items:center;justify-content:center;padding:20px;';
        
        modal.innerHTML =
          '<style>' +
            '#ai-equipment-reg-modal * { box-sizing: border-box; }' +
            '#ai-equipment-reg-modal .webcam-slot-card { transition: all 0.2s; }' +
            '#ai-equipment-reg-modal .webcam-slot-card:hover { background: rgba(124, 58, 237, 0.05) !important; border-color: var(--brand-primary) !important; }' +
            '#ai-equipment-reg-modal .active-target { box-shadow: 0 0 8px rgba(124, 58, 237, 0.4); animation: target-pulse 2s infinite ease-in-out; }' +
            '#ai-equipment-reg-modal input[type="text"],' +
            '#ai-equipment-reg-modal input[type="number"],' +
            '#ai-equipment-reg-modal input[type="date"] {' +
            '  width: 100%;' +
            '  background: var(--bg-base);' +
            '  border: 1px solid var(--border-strong);' +
            '  border-radius: 8px;' +
            '  padding: 10px 12px;' +
            '  color: var(--text-primary);' +
            '  font-size: 13px;' +
            '  outline: none;' +
            '  transition: border-color 0.2s, box-shadow 0.2s;' +
            '}' +
            '#ai-equipment-reg-modal input[type="text"]:focus,' +
            '#ai-equipment-reg-modal input[type="number"]:focus,' +
            '#ai-equipment-reg-modal input[type="date"]:focus {' +
            '  border-color: #7c3aed;' +
            '  box-shadow: 0 0 0 3px rgba(124, 58, 237, 0.15);' +
            '}' +
            '#ai-equipment-reg-modal label {' +
            '  display: block;' +
            '  font-size: 12px;' +
            '  font-weight: 600;' +
            '  color: var(--text-secondary);' +
            '  margin-bottom: 6px;' +
            '}' +
            '#ai-equipment-reg-modal .btn-primary {' +
            '  background: linear-gradient(135deg, #7c3aed, #2563eb);' +
            '  border: none;' +
            '  color: #fff;' +
            '  font-weight: 600;' +
            '  border-radius: 8px;' +
            '  height: 38px;' +
            '  transition: opacity 0.2s, transform 0.1s;' +
            '}' +
            '#ai-equipment-reg-modal .btn-primary:hover {' +
            '  opacity: 0.9;' +
            '}' +
            '#ai-equipment-reg-modal .btn-primary:active {' +
            '  transform: scale(0.98);' +
            '}' +
            '#ai-equipment-reg-modal .btn-secondary {' +
            '  background: var(--bg-base);' +
            '  border: 1px solid var(--border-strong);' +
            '  color: var(--text-primary);' +
            '  font-weight: 600;' +
            '  border-radius: 8px;' +
            '  height: 38px;' +
            '  transition: background 0.2s, transform 0.1s;' +
            '}' +
            '#ai-equipment-reg-modal .btn-secondary:hover {' +
            '  background: var(--bg-body);' +
            '}' +
            '#ai-equipment-reg-modal .btn-secondary:active {' +
            '  transform: scale(0.98);' +
            '}' +
            '#equipment-modal-close-btn {' +
            '  transition: color 0.2s, transform 0.2s;' +
            '}' +
            '#equipment-modal-close-btn:hover {' +
            '  color: var(--text-primary);' +
            '  transform: rotate(90deg);' +
            '}' +
            '@keyframes target-pulse { 0%, 100% { border-color: var(--brand-primary); } 50% { border-color: var(--border-strong); } }' +
            '@media (max-width: 640px) { #equipment-camera-area { grid-template-columns: 1fr !important; } }' +
          '</style>' +
          '<div style="background:var(--bg-panel);border:1px solid var(--border-default);border-radius:16px;padding:20px;width:520px;max-width:100%;max-height:90vh;overflow-y:auto;box-shadow:0 10px 25px rgba(0,0,0,0.5);position:relative;box-sizing:border-box;">' +
            '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;border-bottom:1px solid var(--border-subtle);padding-bottom:12px;">' +
              '<h2 style="font-size:16px;font-weight:700;color:var(--text-primary);display:flex;align-items:center;gap:8px;margin:0;"><i class="ph ph-robot" style="color:#7c3aed;font-size:22px;"></i> AI 장비렌탈 자동 등록</h2>' +
              '<button type="button" id="equipment-modal-close-btn" style="background:none;border:none;color:var(--text-secondary);font-size:20px;cursor:pointer;padding:0;"><i class="ph ph-x"></i></button>' +
            '</div>' +
            '<div style="font-size: 12px; color: var(--text-secondary); margin-bottom: 16px; line-height:1.5;">' +
              '렌트 계약서와 장비 사진들을 업로드하거나 실시간 카메라로 촬영하세요.<br>Gemini AI 엔진이 문서와 사진 정보를 자동으로 판독하여 장부에 등록합니다.' +
            '</div>' +
            '<input type="file" id="equipment-file-contract" style="display:none" accept="application/pdf,image/*">' +
            '<input type="file" id="equipment-file-photo_front" style="display:none" accept="image/*">' +
            '<input type="file" id="equipment-file-photo_rear" style="display:none" accept="image/*">' +
            '<input type="file" id="equipment-file-photo_left" style="display:none" accept="image/*">' +
            '<input type="file" id="equipment-file-photo_right" style="display:none" accept="image/*">' +
            '<div style="display: flex; gap: 8px; margin-bottom: 16px;">' +
              '<button type="button" id="equipment-btn-toggle-upload" class="btn-primary" style="flex: 1; justify-content: center; height: 38px; border-radius: 8px; cursor:pointer;">' +
                '<i class="ph ph-upload-simple"></i> 파일 업로드' +
              '</button>' +
              '<button type="button" id="equipment-btn-toggle-camera" class="btn-secondary" style="flex: 1; justify-content: center; height: 38px; border-radius: 8px; cursor:pointer;">' +
                '<i class="ph ph-camera"></i> 실시간 카메라' +
              '</button>' +
            '</div>' +
            '<div id="equipment-upload-area" style="display:flex; flex-direction:column; gap:12px; margin-bottom: 16px;">' +
              '<div id="equipment-card-contract" style="border: 2px dashed var(--border-strong); border-radius: var(--radius-md); padding: 16px; text-align: center; cursor: pointer; transition: 0.2s; position: relative; background: var(--bg-body); min-height: 75px; display: flex; align-items: center; justify-content: center; flex-direction: column;" onmouseover="this.style.borderColor=\'var(--brand-primary)\'" onmouseout="if(!this.dataset.hasFile) this.style.borderColor=\'var(--border-strong)\'">' +
                '<div class="empty-state" style="display:flex; flex-direction:column; align-items:center; gap:6px;">' +
                  '<i class="ph ph-file-text" style="font-size: 24px; color: var(--text-tertiary);"></i>' +
                  '<div style="font-weight: 600; font-size:13px; color:var(--text-primary);">렌트 계약서 파일 (PDF/이미지) <span style="color:var(--status-danger)">*</span></div>' +
                  '<div style="font-size: 11px; color: var(--text-tertiary);">클릭하여 파일 업로드</div>' +
                '</div>' +
                '<div class="preview-state" style="display: none; width:100%; text-align:center; position:relative;">' +
                  '<div class="preview-icon-wrapper" style="font-size: 24px; color: var(--brand-primary); margin-bottom: 4px;"><i class="ph ph-file-pdf"></i></div>' +
                  '<img class="preview-img" style="max-height: 50px; max-width: 100%; object-fit: contain; border-radius: 4px; display: none; margin: 0 auto 4px;">' +
                  '<div class="file-name" style="font-size: 12px; color: var(--text-primary); font-weight: 600; word-break: break-all; padding: 0 32px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;"></div>' +
                  '<button type="button" class="trash-btn" style="position: absolute; top: -8px; right: -8px; background: rgba(0,0,0,0.6); color: #fff; width:24px; height:24px; border-radius:50%; border:none; cursor:pointer; display:flex; align-items:center; justify-content:center; font-size:12px;"><i class="ph ph-trash"></i></button>' +
                '</div>' +
              '</div>' +
              '<div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">' +
                '<div id="equipment-card-photo_front" style="border: 2px dashed var(--border-strong); border-radius: var(--radius-md); text-align: center; cursor: pointer; transition: 0.2s; position: relative; background: var(--bg-body); height: 80px; display: flex; align-items: center; justify-content: center; flex-direction: column;" onmouseover="this.style.borderColor=\'var(--brand-primary)\'" onmouseout="if(!this.dataset.hasFile) this.style.borderColor=\'var(--border-strong)\'">' +
                  '<div class="empty-state" style="display:flex; flex-direction:column; align-items:center; gap:4px;">' +
                    '<i class="ph ph-camera" style="font-size: 20px; color: var(--text-tertiary);"></i>' +
                    '<div style="font-weight: 600; font-size:12px; color:var(--text-primary);">전면 사진</div>' +
                  '</div>' +
                  '<div class="preview-state" style="display: none; width: 100%; height: 100%;">' +
                    '<img class="preview-img" style="width: 100%; height: 100%; object-fit: cover; border-radius: 6px;">' +
                    '<button type="button" class="trash-btn" style="position: absolute; top: 4px; right: 4px; background: rgba(0,0,0,0.6); color: #fff; width:20px; height:20px; border-radius:50%; border:none; cursor:pointer; display:flex; align-items:center; justify-content:center; font-size: 11px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +
                '<div id="equipment-card-photo_rear" style="border: 2px dashed var(--border-strong); border-radius: var(--radius-md); text-align: center; cursor: pointer; transition: 0.2s; position: relative; background: var(--bg-body); height: 80px; display: flex; align-items: center; justify-content: center; flex-direction: column;" onmouseover="this.style.borderColor=\'var(--brand-primary)\'" onmouseout="if(!this.dataset.hasFile) this.style.borderColor=\'var(--border-strong)\'">' +
                  '<div class="empty-state" style="display:flex; flex-direction:column; align-items:center; gap:4px;">' +
                    '<i class="ph ph-camera" style="font-size: 20px; color: var(--text-tertiary);"></i>' +
                    '<div style="font-weight: 600; font-size:12px; color:var(--text-primary);">후면 사진</div>' +
                  '</div>' +
                  '<div class="preview-state" style="display: none; width: 100%; height: 100%;">' +
                    '<img class="preview-img" style="width: 100%; height: 100%; object-fit: cover; border-radius: 6px;">' +
                    '<button type="button" class="trash-btn" style="position: absolute; top: 4px; right: 4px; background: rgba(0,0,0,0.6); color: #fff; width:20px; height:20px; border-radius:50%; border:none; cursor:pointer; display:flex; align-items:center; justify-content:center; font-size: 11px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +
                '<div id="equipment-card-photo_left" style="border: 2px dashed var(--border-strong); border-radius: var(--radius-md); text-align: center; cursor: pointer; transition: 0.2s; position: relative; background: var(--bg-body); height: 80px; display: flex; align-items: center; justify-content: center; flex-direction: column;" onmouseover="this.style.borderColor=\'var(--brand-primary)\'" onmouseout="if(!this.dataset.hasFile) this.style.borderColor=\'var(--border-strong)\'">' +
                  '<div class="empty-state" style="display:flex; flex-direction:column; align-items:center; gap:4px;">' +
                    '<i class="ph ph-camera" style="font-size: 20px; color: var(--text-tertiary);"></i>' +
                    '<div style="font-weight: 600; font-size:12px; color:var(--text-primary);">좌측 사진</div>' +
                  '</div>' +
                  '<div class="preview-state" style="display: none; width: 100%; height: 100%;">' +
                    '<img class="preview-img" style="width: 100%; height: 100%; object-fit: cover; border-radius: 6px;">' +
                    '<button type="button" class="trash-btn" style="position: absolute; top: 4px; right: 4px; background: rgba(0,0,0,0.6); color: #fff; width:20px; height:20px; border-radius:50%; border:none; cursor:pointer; display:flex; align-items:center; justify-content:center; font-size: 11px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +
                '<div id="equipment-card-photo_right" style="border: 2px dashed var(--border-strong); border-radius: var(--radius-md); text-align: center; cursor: pointer; transition: 0.2s; position: relative; background: var(--bg-body); height: 80px; display: flex; align-items: center; justify-content: center; flex-direction: column;" onmouseover="this.style.borderColor=\'var(--brand-primary)\'" onmouseout="if(!this.dataset.hasFile) this.style.borderColor=\'var(--border-strong)\'">' +
                  '<div class="empty-state" style="display:flex; flex-direction:column; align-items:center; gap:4px;">' +
                    '<i class="ph ph-camera" style="font-size: 20px; color: var(--text-tertiary);"></i>' +
                    '<div style="font-weight: 600; font-size:12px; color:var(--text-primary);">우측 사진</div>' +
                  '</div>' +
                  '<div class="preview-state" style="display: none; width: 100%; height: 100%;">' +
                    '<img class="preview-img" style="width: 100%; height: 100%; object-fit: cover; border-radius: 6px;">' +
                    '<button type="button" class="trash-btn" style="position: absolute; top: 4px; right: 4px; background: rgba(0,0,0,0.6); color: #fff; width:20px; height:20px; border-radius:50%; border:none; cursor:pointer; display:flex; align-items:center; justify-content:center; font-size: 11px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +
              '</div>' +
            '</div>' +
            '<div id="equipment-camera-area" style="display: none; grid-template-columns: 1.2fr 1fr; gap: 12px; align-items: start; margin-bottom: 16px;">' +
              '<div style="background: var(--bg-body); border-radius: var(--radius-md); padding: 8px; border: 1px solid var(--border-strong);">' +
                '<div style="position: relative; border-radius: var(--radius-sm); overflow: hidden; background: #000; aspect-ratio: 4/3; display: flex; align-items: center; justify-content: center;">' +
                  '<video id="equipment-video-stream" autoplay playsinline style="width: 100%; height: 100%; object-fit: cover;"></video>' +
                  '<div id="equipment-camera-overlay-label" style="position: absolute; bottom: 8px; left: 8px; right: 8px; background: rgba(0,0,0,0.6); color: var(--text-primary); font-size: 11px; padding: 4px 6px; border-radius: 4px; text-align: center; font-weight: 600; border: 1px solid rgba(255,255,255,0.1);">' +
                    '촬영 대상: 계약서' +
                  '</div>' +
                '</div>' +
                '<div style="display: flex; gap: 8px; margin-top: 8px;">' +
                  '<button type="button" id="equipment-btn-capture" class="btn-primary" style="flex: 1; justify-content: center; height: 34px; font-size: 12px; font-weight: 600; cursor:pointer;">' +
                    '<i class="ph ph-camera"></i> 사진 촬영' +
                  '</button>' +
                '</div>' +
                '<div id="equipment-camera-select-container" style="margin-top: 8px; display: none; align-items:center; gap:6px;">' +
                  '<span style="font-size:10px; color:var(--text-secondary); font-weight:600; white-space:nowrap;">카메라:</span>' +
                  '<select id="equipment-camera-device-select" style="flex:1; padding: 4px; background: var(--bg-base); border: 1px solid var(--border-strong); border-radius: 4px; color: var(--text-primary); font-size: 10px; outline: none;"></select>' +
                '</div>' +
              '</div>' +
              '<div style="display: flex; flex-direction: column; gap: 8px; background: var(--bg-body); border-radius: var(--radius-md); padding: 8px; border: 1px solid var(--border-strong);">' +
                '<div style="font-size:11px; font-weight:700; color:var(--text-secondary); margin-bottom:2px; padding-bottom:4px; border-bottom:1px solid var(--border-subtle)">촬영 슬롯 선택</div>' +
                '<div class="webcam-slot-card active-target" data-slot="contract" style="display: flex; align-items: center; justify-content: space-between; border: 1px solid var(--border-strong); border-radius: var(--radius-md); padding: 6px 10px; cursor: pointer; transition: 0.2s; background: var(--bg-base);">' +
                  '<div style="display: flex; align-items: center; gap: 8px; overflow: hidden; width: 80%;">' +
                    '<div class="slot-thumbnail" style="width: 28px; height: 28px; border-radius: 4px; background: var(--bg-body); display: flex; align-items: center; justify-content: center; border: 1px solid var(--border-subtle); overflow: hidden; flex-shrink: 0;">' +
                      '<i class="ph ph-file-text" style="color: var(--text-tertiary); font-size: 14px;"></i>' +
                    '</div>' +
                    '<div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">' +
                      '<div style="font-size: 11px; font-weight: 600; color: var(--text-primary);">계약서 <span style="color:var(--status-danger)">*</span></div>' +
                      '<div class="slot-status" style="font-size: 9px; color: var(--text-tertiary);">선택된 파일 없음</div>' +
                    '</div>' +
                  '</div>' +
                  '<div style="display: flex; align-items: center; gap: 6px;">' +
                    '<span class="target-badge" style="font-size: 8px; padding: 1px 4px; border-radius: 8px; background: var(--brand-primary); color: #fff; font-weight: 700; display: inline-block;">TARGET</span>' +
                    '<button type="button" class="slot-delete-btn" style="background: none; border: none; color: var(--status-danger); cursor: pointer; display: none; font-size: 12px; padding: 2px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +
                '<div class="webcam-slot-card" data-slot="photo_front" style="display: flex; align-items: center; justify-content: space-between; border: 1px solid var(--border-strong); border-radius: var(--radius-md); padding: 6px 10px; cursor: pointer; transition: 0.2s; background: var(--bg-base);">' +
                  '<div style="display: flex; align-items: center; gap: 8px; overflow: hidden; width: 80%;">' +
                    '<div class="slot-thumbnail" style="width: 28px; height: 28px; border-radius: 4px; background: var(--bg-body); display: flex; align-items: center; justify-content: center; border: 1px solid var(--border-subtle); overflow: hidden; flex-shrink: 0;">' +
                      '<i class="ph ph-camera" style="color: var(--text-tertiary); font-size: 14px;"></i>' +
                    '</div>' +
                    '<div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">' +
                      '<div style="font-size: 11px; font-weight: 600; color: var(--text-primary);">전면 사진</div>' +
                      '<div class="slot-status" style="font-size: 9px; color: var(--text-tertiary);">선택된 사진 없음</div>' +
                    '</div>' +
                  '</div>' +
                  '<div style="display: flex; align-items: center; gap: 6px;">' +
                    '<span class="target-badge" style="font-size: 8px; padding: 1px 4px; border-radius: 8px; background: var(--brand-primary); color: #fff; font-weight: 700; display: none;">TARGET</span>' +
                    '<button type="button" class="slot-delete-btn" style="background: none; border: none; color: var(--status-danger); cursor: pointer; display: none; font-size: 12px; padding: 2px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +
                '<div class="webcam-slot-card" data-slot="photo_rear" style="display: flex; align-items: center; justify-content: space-between; border: 1px solid var(--border-strong); border-radius: var(--radius-md); padding: 6px 10px; cursor: pointer; transition: 0.2s; background: var(--bg-base);">' +
                  '<div style="display: flex; align-items: center; gap: 8px; overflow: hidden; width: 80%;">' +
                    '<div class="slot-thumbnail" style="width: 28px; height: 28px; border-radius: 4px; background: var(--bg-body); display: flex; align-items: center; justify-content: center; border: 1px solid var(--border-subtle); overflow: hidden; flex-shrink: 0;">' +
                      '<i class="ph ph-camera" style="color: var(--text-tertiary); font-size: 14px;"></i>' +
                    '</div>' +
                    '<div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">' +
                      '<div style="font-size: 11px; font-weight: 600; color: var(--text-primary);">후면 사진</div>' +
                      '<div class="slot-status" style="font-size: 9px; color: var(--text-tertiary);">선택된 사진 없음</div>' +
                    '</div>' +
                  '</div>' +
                  '<div style="display: flex; align-items: center; gap: 6px;">' +
                    '<span class="target-badge" style="font-size: 8px; padding: 1px 4px; border-radius: 8px; background: var(--brand-primary); color: #fff; font-weight: 700; display: none;">TARGET</span>' +
                    '<button type="button" class="slot-delete-btn" style="background: none; border: none; color: var(--status-danger); cursor: pointer; display: none; font-size: 12px; padding: 2px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +
                '<div class="webcam-slot-card" data-slot="photo_left" style="display: flex; align-items: center; justify-content: space-between; border: 1px solid var(--border-strong); border-radius: var(--radius-md); padding: 6px 10px; cursor: pointer; transition: 0.2s; background: var(--bg-base);">' +
                  '<div style="display: flex; align-items: center; gap: 8px; overflow: hidden; width: 80%;">' +
                    '<div class="slot-thumbnail" style="width: 28px; height: 28px; border-radius: 4px; background: var(--bg-body); display: flex; align-items: center; justify-content: center; border: 1px solid var(--border-subtle); overflow: hidden; flex-shrink: 0;">' +
                      '<i class="ph ph-camera" style="color: var(--text-tertiary); font-size: 14px;"></i>' +
                    '</div>' +
                    '<div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">' +
                      '<div style="font-size: 11px; font-weight: 600; color: var(--text-primary);">좌측 사진</div>' +
                      '<div class="slot-status" style="font-size: 9px; color: var(--text-tertiary);">선택된 사진 없음</div>' +
                    '</div>' +
                  '</div>' +
                  '<div style="display: flex; align-items: center; gap: 6px;">' +
                    '<span class="target-badge" style="font-size: 8px; padding: 1px 4px; border-radius: 8px; background: var(--brand-primary); color: #fff; font-weight: 700; display: none;">TARGET</span>' +
                    '<button type="button" class="slot-delete-btn" style="background: none; border: none; color: var(--status-danger); cursor: pointer; display: none; font-size: 12px; padding: 2px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +
                '<div class="webcam-slot-card" data-slot="photo_right" style="display: flex; align-items: center; justify-content: space-between; border: 1px solid var(--border-strong); border-radius: var(--radius-md); padding: 6px 10px; cursor: pointer; transition: 0.2s; background: var(--bg-base);">' +
                  '<div style="display: flex; align-items: center; gap: 8px; overflow: hidden; width: 80%;">' +
                    '<div class="slot-thumbnail" style="width: 28px; height: 28px; border-radius: 4px; background: var(--bg-body); display: flex; align-items: center; justify-content: center; border: 1px solid var(--border-subtle); overflow: hidden; flex-shrink: 0;">' +
                      '<i class="ph ph-camera" style="color: var(--text-tertiary); font-size: 14px;"></i>' +
                    '</div>' +
                    '<div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">' +
                      '<div style="font-size: 11px; font-weight: 600; color: var(--text-primary);">우측 사진</div>' +
                      '<div class="slot-status" style="font-size: 9px; color: var(--text-tertiary);">선택된 사진 없음</div>' +
                    '</div>' +
                  '</div>' +
                  '<div style="display: flex; align-items: center; gap: 6px;">' +
                    '<span class="target-badge" style="font-size: 8px; padding: 1px 4px; border-radius: 8px; background: var(--brand-primary); color: #fff; font-weight: 700; display: none;">TARGET</span>' +
                    '<button type="button" class="slot-delete-btn" style="background: none; border: none; color: var(--status-danger); cursor: pointer; display: none; font-size: 12px; padding: 2px;"><i class="ph ph-trash"></i></button>' +
                  '</div>' +
                '</div>' +
              '</div>' +
            '</div>' +
            '<div id="equipment-initial-controls" style="margin-top: 12px; display:flex; justify-content:flex-end; gap:12px;">' +
              '<button type="button" id="equipment-upload-cancel-btn" class="btn-secondary" style="padding:0 20px; cursor:pointer;">취소</button>' +
              '<button type="button" id="equipment-upload-submit-btn" class="btn-primary" style="padding:0 24px; cursor:pointer;">AI 분석 실행</button>' +
            '</div>' +
            '<div id="equipment-analysis-loading" style="display:none; flex-direction:column; align-items:center; justify-content:center; padding:30px 0; gap:12px;">' +
              '<div style="width:40px; height:40px; border:4px solid rgba(124,58,237,0.2); border-top-color:#7c3aed; border-radius:50%; animation:spin 1s linear infinite"></div>' +
              '<div style="color:var(--text-primary); font-size:14px; font-weight:700;">Gemini AI가 분석하는 중...</div>' +
              '<div style="color:var(--text-secondary); font-size:12px; text-align:center; max-width:320px; line-height:1.4;">계약서 및 장비 사진 정보를 추출하여 자동 매핑하고 있습니다. 잠시만 기다려주세요.</div>' +
            '</div>' +
            '<div id="equipment-analysis-result-container" style="display:none; flex-direction:column; gap:12px; margin-top:12px;">' +
              '<h3 style="font-size:14px; font-weight:700; color:var(--text-primary); margin:0; padding-top:12px; border-top:1px solid var(--border-subtle); display:flex; align-items:center; gap:6px;"><i class="ph ph-check-square" style="color:var(--status-success)"></i> AI 분석 결과 검증</h3>' +
              '<div style="font-size:11px; color:var(--text-secondary); background:rgba(124,58,237,0.06); border:1px solid rgba(124,58,237,0.15); border-radius:6px; padding:8px 10px; line-height:1.4;">AI가 추출한 정보입니다. 실제 계약서 내용과 대조 후 수정이 필요한 부분은 직접 변경하고 저장하세요.</div>' +
              '<form id="ai-equipment-save-form" style="display:flex; flex-direction:column; gap:12px;">' +
                '<input type="hidden" name="contract_path">' +
                '<input type="hidden" name="photo_front">' +
                '<input type="hidden" name="photo_rear">' +
                '<input type="hidden" name="photo_left">' +
                '<input type="hidden" name="photo_right">' +
                '<input type="hidden" name="details">' +
                '<input type="hidden" name="rate_period">' +
                '<input type="hidden" name="return_fee">' +
                '<div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">' +
                  '<div>' +
                    '<label>장비 종류 (Type)</label>' +
                    '<input type="text" name="equipment_type" required>' +
                  '</div>' +
                  '<div>' +
                    '<label>장비 모델명</label>' +
                    '<input type="text" name="model" required>' +
                  '</div>' +
                '</div>' +
                '<div style="display:grid; grid-template-columns:2fr 1fr; gap:10px;">' +
                  '<div>' +
                    '<label>렌트사 (Vendor)</label>' +
                    '<input type="text" name="vendor">' +
                  '</div>' +
                  '<div>' +
                    '<label>수량 (Qty)</label>' +
                    '<input type="number" name="quantity" min="1" value="1">' +
                  '</div>' +
                '</div>' +
                '<div id="ai-extracted-summary" style="display:none; font-size:11px; color:var(--text-secondary); background:rgba(124,58,237,0.06); border:1px solid rgba(124,58,237,0.15); border-radius:6px; padding:8px 10px; line-height:1.6;"></div>' +
                '<div style="display:grid; grid-template-columns:repeat(4,1fr); gap:8px;">' +
                  '<div style="grid-column:span 2;">' +
                    '<label>렌트 시작일</label>' +
                    '<input type="date" name="rent_start">' +
                  '</div>' +
                  '<div style="grid-column:span 2;">' +
                    '<label>렌트 종료일</label>' +
                    '<input type="date" name="rent_end">' +
                  '</div>' +
                '</div>' +
                '<div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">' +
                  '<div>' +
                    '<label>일단가 ($)</label>' +
                    '<input type="number" name="daily_rate" min="0">' +
                  '</div>' +
                  '<div>' +
                    '<label>배송비 ($)</label>' +
                    '<input type="number" name="delivery_fee" min="0">' +
                  '</div>' +
                '</div>' +
                '<div id="ai-uploaded-previews" style="display:grid; grid-template-columns:repeat(4, 1fr); gap:8px; margin-top:4px;"></div>' +
                '<div style="margin-top:8px; display:flex; justify-content:flex-end; gap:12px;">' +
                  '<button type="button" id="equipment-save-cancel-btn" class="btn-secondary" style="padding:0 20px;">취소</button>' +
                  '<button type="submit" class="btn-primary" style="background:var(--status-success) !important; padding:0 24px; border:none; cursor:pointer;">장비 등록 및 저장</button>' +
                '</div>' +
              '</form>' +
            '</div>' +
          '</div>';

        document.body.appendChild(modal);

        var equipmentFiles = {
          contract: null,
          photo_front: null,
          photo_rear: null,
          photo_left: null,
          photo_right: null
        };

        var currentActiveSlot = 'contract';
        var currentCameraMode = 'upload';
        var localVideoStream = null;
        var availableCameraDevices = [];

        var btnToggleUpload = modal.querySelector('#equipment-btn-toggle-upload');
        var btnToggleCamera = modal.querySelector('#equipment-btn-toggle-camera');
        var uploadArea = modal.querySelector('#equipment-upload-area');
        var cameraArea = modal.querySelector('#equipment-camera-area');
        var initialControls = modal.querySelector('#equipment-initial-controls');
        var loadingDiv = modal.querySelector('#equipment-analysis-loading');
        var resultDiv = modal.querySelector('#equipment-analysis-result-container');
        var saveForm = modal.querySelector('#ai-equipment-save-form');
        var deviceSelect = modal.querySelector('#equipment-camera-device-select');
        var deviceSelectContainer = modal.querySelector('#equipment-camera-select-container');

        function showUploadMode() {
          currentCameraMode = 'upload';
          btnToggleUpload.className = 'btn-primary';
          btnToggleCamera.className = 'btn-secondary';
          uploadArea.style.display = 'flex';
          cameraArea.style.display = 'none';
          stopCamera();
        }

        async function showCameraMode() {
          currentCameraMode = 'camera';
          btnToggleUpload.className = 'btn-secondary';
          btnToggleCamera.className = 'btn-primary';
          uploadArea.style.display = 'none';
          cameraArea.style.display = 'grid';
          await startCamera();
        }

        btnToggleUpload.onclick = showUploadMode;
        btnToggleCamera.onclick = showCameraMode;

        var cards = ['contract', 'photo_front', 'photo_rear', 'photo_left', 'photo_right'];
        cards.forEach(function(slot) {
          var card = modal.querySelector('#equipment-card-' + slot);
          if (card) {
            card.onclick = function(e) {
              if (e.target.closest('.trash-btn')) return;
              modal.querySelector('#equipment-file-' + slot).click();
            };
          }

          var fileInput = modal.querySelector('#equipment-file-' + slot);
          if (fileInput) {
            fileInput.onchange = function(e) {
              var file = e.target.files[0];
              if (file) {
                setFileSlot(slot, file);
              }
            };
          }
        });

        function setFileSlot(slot, file) {
          equipmentFiles[slot] = file;
          var url = URL.createObjectURL(file);

          var card = modal.querySelector('#equipment-card-' + slot);
          if (card) {
            card.dataset.hasFile = 'true';
            card.style.borderColor = 'var(--border-default)';
            var emptyState = card.querySelector('.empty-state');
            var previewState = card.querySelector('.preview-state');
            emptyState.style.display = 'none';
            previewState.style.display = 'block';

            if (slot === 'contract') {
              var isImg = file.type.startsWith('image/');
              var previewImg = previewState.querySelector('.preview-img');
              var iconWrapper = previewState.querySelector('.preview-icon-wrapper');
              if (isImg) {
                previewImg.src = url;
                previewImg.style.display = 'block';
                iconWrapper.style.display = 'none';
              } else {
                previewImg.style.display = 'none';
                iconWrapper.style.display = 'block';
              }
              previewState.querySelector('.file-name').innerText = file.name;
            } else {
              var img = previewState.querySelector('.preview-img');
              img.src = url;
            }
          }

          var slotRow = modal.querySelector('.webcam-slot-card[data-slot="' + slot + '"]');
          if (slotRow) {
            slotRow.querySelector('.slot-status').innerText = '완료';
            slotRow.querySelector('.slot-status').style.color = 'var(--status-success)';
            slotRow.querySelector('.slot-delete-btn').style.display = 'inline-block';
            
            var thumb = slotRow.querySelector('.slot-thumbnail');
            var isImg = file.type.startsWith('image/');
            if (isImg || slot !== 'contract') {
              thumb.innerHTML = '<img src="' + url + '" style="width:100%;height:100%;object-fit:cover;">';
            } else {
              thumb.innerHTML = '<i class="ph ph-file-pdf" style="color:var(--brand-primary); font-size:18px;"></i>';
            }
          }
        }

        function clearFileSlot(slot) {
          equipmentFiles[slot] = null;
          var fileInput = modal.querySelector('#equipment-file-' + slot);
          if (fileInput) fileInput.value = '';

          var card = modal.querySelector('#equipment-card-' + slot);
          if (card) {
            delete card.dataset.hasFile;
            card.style.borderColor = 'var(--border-strong)';
            var emptyState = card.querySelector('.empty-state');
            var previewState = card.querySelector('.preview-state');
            emptyState.style.display = 'flex';
            previewState.style.display = 'none';
          }

          var slotRow = modal.querySelector('.webcam-slot-card[data-slot="' + slot + '"]');
          if (slotRow) {
            var iconName = (slot === 'contract') ? 'ph-file-text' : 'ph-camera';
            slotRow.querySelector('.slot-thumbnail').innerHTML = '<i class="ph ' + iconName + '" style="color:var(--text-tertiary);"></i>';
            slotRow.querySelector('.slot-status').innerText = (slot === 'contract') ? '선택된 파일 없음' : '선택된 사진 없음';
            slotRow.querySelector('.slot-status').style.color = 'var(--text-tertiary)';
            slotRow.querySelector('.slot-delete-btn').style.display = 'none';
          }
        }

        cards.forEach(function(slot) {
          var card = modal.querySelector('#equipment-card-' + slot);
          if (card) {
            var trashBtn = card.querySelector('.trash-btn');
            if (trashBtn) {
              trashBtn.onclick = function(e) {
                e.stopPropagation();
                clearFileSlot(slot);
              };
            }
          }

          var slotRow = modal.querySelector('.webcam-slot-card[data-slot="' + slot + '"]');
          if (slotRow) {
            var delBtn = slotRow.querySelector('.slot-delete-btn');
            delBtn.onclick = function(e) {
              e.stopPropagation();
              clearFileSlot(slot);
            };
          }
        });

        var slotRows = modal.querySelectorAll('.webcam-slot-card');
        slotRows.forEach(function(row) {
          row.onclick = function() {
            var slot = row.dataset.slot;
            setActiveTargetSlot(slot);
          };
        });

        function setActiveTargetSlot(slot) {
          currentActiveSlot = slot;
          
          slotRows.forEach(function(row) {
            if (row.dataset.slot === slot) {
              row.classList.add('active-target');
              row.style.background = 'rgba(124,58,237,0.1)';
              row.style.borderColor = 'var(--brand-primary)';
              row.querySelector('.target-badge').style.display = 'inline-block';
            } else {
              row.classList.remove('active-target');
              row.style.background = 'var(--bg-base)';
              row.style.borderColor = 'var(--border-strong)';
              row.querySelector('.target-badge').style.display = 'none';
            }
          });

          var labelMap = {
            contract: '렌트 계약서',
            photo_front: '장비 전면 사진',
            photo_rear: '장비 후면 사진',
            photo_left: '장비 좌측 사진',
            photo_right: '장비 우측 사진'
          };
          modal.querySelector('#equipment-camera-overlay-label').innerText = '촬영 대상: ' + (labelMap[slot] || slot);
        }

        async function startCamera(preferredDeviceId) {
          stopCamera();
          var video = modal.querySelector('#equipment-video-stream');
          if (navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
            var constraints = {
              video: { facingMode: 'environment' }
            };
            if (preferredDeviceId) {
              constraints.video = { deviceId: { exact: preferredDeviceId } };
            }
            try {
              var stream = await navigator.mediaDevices.getUserMedia(constraints);
              localVideoStream = stream;
              video.srcObject = stream;
              
              if (availableCameraDevices.length === 0) {
                var devices = await navigator.mediaDevices.enumerateDevices();
                availableCameraDevices = devices.filter(function(d) { return d.kind === 'videoinput'; });
                if (availableCameraDevices.length > 1) {
                  deviceSelectContainer.style.display = 'flex';
                  deviceSelect.innerHTML = '';
                  availableCameraDevices.forEach(function(d, idx) {
                    var opt = document.createElement('option');
                    opt.value = d.deviceId;
                    opt.text = d.label || ('Camera ' + (idx + 1));
                    if (preferredDeviceId && d.deviceId === preferredDeviceId) {
                      opt.selected = true;
                    }
                    deviceSelect.appendChild(opt);
                  });
                  deviceSelect.onchange = function() {
                    startCamera(deviceSelect.value);
                  };
                }
              }
            } catch (err) {
              console.error('Camera stream error:', err);
              alert('카메라를 활성화할 수 없습니다: ' + err.message);
              showUploadMode();
            }
          } else {
            alert('이 브라우저에서는 카메라 스트리밍을 지원하지 않습니다. 파일 업로드 모드를 사용해 주세요.');
            showUploadMode();
          }
        }

        function stopCamera() {
          var video = modal.querySelector('#equipment-video-stream');
          if (video && video.srcObject) {
            var stream = video.srcObject;
            var tracks = stream.getTracks();
            tracks.forEach(function(track) { track.stop(); });
            video.srcObject = null;
          }
          localVideoStream = null;
        }

        modal.querySelector('#equipment-btn-capture').onclick = function() {
          var video = modal.querySelector('#equipment-video-stream');
          if (!video || !video.srcObject) return;

          var canvas = document.createElement('canvas');
          canvas.width = video.videoWidth || 640;
          canvas.height = video.videoHeight || 480;
          var ctx = canvas.getContext('2d');
          ctx.drawImage(video, 0, 0, canvas.width, canvas.height);

          var dataUrl = canvas.toDataURL('image/jpeg');
          var fileName = 'webcam_' + currentActiveSlot + '.jpg';
          var file = dataURLtoFile(dataUrl, fileName);

          setFileSlot(currentActiveSlot, file);

          var sequence = ['contract', 'photo_front', 'photo_rear', 'photo_left', 'photo_right'];
          var nextSlotIdx = sequence.indexOf(currentActiveSlot) + 1;
          
          var foundNext = false;
          for (var i = 0; i < sequence.length; i++) {
            var s = sequence[(nextSlotIdx + i) % sequence.length];
            if (!equipmentFiles[s]) {
              setActiveTargetSlot(s);
              foundNext = true;
              break;
            }
          }
          if (!foundNext) {
            showToast('모든 슬롯이 촬영되었습니다.');
          }
        };

        function dataURLtoFile(dataurl, filename) {
          var arr = dataurl.split(','),
              mime = arr[0].match(/:(.*?);/)[1],
              bstr = atob(arr[1]),
              n = bstr.length,
              u8arr = new Uint8Array(n);
          while (n--) {
            u8arr[n] = bstr.charCodeAt(n);
          }
          return new File([u8arr], filename, { type: mime });
        }

        function cleanUpAndClose() {
          stopCamera();
          modal.remove();
        }

        modal.querySelector('#equipment-modal-close-btn').onclick = cleanUpAndClose;
        modal.querySelector('#equipment-upload-cancel-btn').onclick = cleanUpAndClose;
        modal.querySelector('#equipment-save-cancel-btn').onclick = cleanUpAndClose;

        modal.querySelector('#equipment-upload-submit-btn').onclick = async function(e) {
          e.preventDefault();

          if (!equipmentFiles.contract) {
            alert('렌트 계약서는 필수 등록 항목입니다.');
            return;
          }

          uploadArea.style.display = 'none';
          cameraArea.style.display = 'none';
          btnToggleUpload.parentElement.style.display = 'none';
          initialControls.style.display = 'none';
          loadingDiv.style.display = 'flex';
          stopCamera();

          var formData = new FormData();
          formData.append('contract', equipmentFiles.contract);
          if (equipmentFiles.photo_front) formData.append('photo_front', equipmentFiles.photo_front);
          if (equipmentFiles.photo_rear) formData.append('photo_rear', equipmentFiles.photo_rear);
          if (equipmentFiles.photo_left) formData.append('photo_left', equipmentFiles.photo_left);
          if (equipmentFiles.photo_right) formData.append('photo_right', equipmentFiles.photo_right);

          try {
            var tokenEl = document.querySelector('meta[name="csrf-token"]');
            var response = await fetch('/equipment-api/scan-rental', {
              method: 'POST',
              headers: {
                'X-CSRF-TOKEN': tokenEl ? tokenEl.getAttribute('content') : ''
              },
              body: formData
            });

            if (!response.ok) {
              var errData = await response.json();
              throw new Error(errData.error || 'AI 분석 중 오류가 발생했습니다.');
            }

            var res = await response.json();
            loadingDiv.style.display = 'none';
            resultDiv.style.display = 'flex';

            var data = res.data || {};
            var files = res.files || {};

            saveForm.querySelector('[name="equipment_type"]').value = data.equipment_type || '';
            saveForm.querySelector('[name="model"]').value = data.model || '';
            saveForm.querySelector('[name="vendor"]').value = data.vendor || '';
            saveForm.querySelector('[name="quantity"]').value = data.quantity || 1;
            saveForm.querySelector('[name="rent_start"]').value = data.rent_start || '';
            saveForm.querySelector('[name="rent_end"]').value = data.rent_end || '';
            saveForm.querySelector('[name="daily_rate"]').value = data.daily_rate || 0;
            saveForm.querySelector('[name="delivery_fee"]').value = data.delivery_fee || 0;
            saveForm.querySelector('[name="rate_period"]').value = data.rate_period || '';
            saveForm.querySelector('[name="return_fee"]').value = data.return_fee || 0;
            saveForm.querySelector('[name="details"]').value = data.details ? JSON.stringify(data.details) : '';

            // Surface the rich extracted contract metadata (kept on save even if not editable here).
            var d = data.details || {};
            var sumRows = [];
            if (data.rate_amount) sumRows.push('<b>요금</b> $' + data.rate_amount + (data.rate_period ? ' / ' + data.rate_period : ''));
            if (d.quote_no) sumRows.push('<b>견적번호</b> ' + d.quote_no);
            if (d.ship_to_address) sumRows.push('<b>배송지</b> ' + d.ship_to_address);
            if (d.lessee && d.lessee.name) sumRows.push('<b>임차인</b> ' + d.lessee.name + (d.account_no ? ' (계정 ' + d.account_no + ')' : ''));
            if (d.sales_rep && d.sales_rep.name) sumRows.push('<b>영업담당</b> ' + d.sales_rep.name + (d.sales_rep.phone ? ' / ' + d.sales_rep.phone : ''));
            if (d.pricing && d.pricing.total_with_tax) sumRows.push('<b>총액(세포함)</b> $' + d.pricing.total_with_tax);
            if (d.terms && d.terms.payment_terms) sumRows.push('<b>지급조건</b> ' + d.terms.payment_terms);
            if (d.terms && d.terms.min_lease_term) sumRows.push('<b>최소임대</b> ' + d.terms.min_lease_term);
            if (d.scope_of_work) sumRows.push('<b>포함</b> ' + d.scope_of_work);
            var sumDiv = saveForm.querySelector('#ai-extracted-summary');
            if (sumRows.length && sumDiv) {
              sumDiv.innerHTML = '<div style="font-weight:700;color:var(--text-primary);margin-bottom:4px">📋 AI 추출 추가 정보 (저장됨)</div>' + sumRows.join(' &nbsp;·&nbsp; ');
              sumDiv.style.display = 'block';
            }

            saveForm.querySelector('[name="contract_path"]').value = files.contract || '';
            saveForm.querySelector('[name="photo_front"]').value = files.photo_front || '';
            saveForm.querySelector('[name="photo_rear"]').value = files.photo_rear || '';
            saveForm.querySelector('[name="photo_left"]').value = files.photo_left || '';
            saveForm.querySelector('[name="photo_right"]').value = files.photo_right || '';

            var previewsDiv = saveForm.querySelector('#ai-uploaded-previews');
            previewsDiv.innerHTML = '';
            var directions = [
              { key: 'photo_front', label: '전면' },
              { key: 'photo_rear', label: '후면' },
              { key: 'photo_left', label: '좌측' },
              { key: 'photo_right', label: '우측' }
            ];
            directions.forEach(function(d) {
              var src = '';
              if (equipmentFiles[d.key]) {
                src = URL.createObjectURL(equipmentFiles[d.key]);
              } else if (files[d.key]) {
                src = files[d.key];
              }

              if (src) {
                var previewCard = document.createElement('div');
                previewCard.style.cssText = 'text-align:center;background:var(--bg-base);border:1px solid var(--border-default);border-radius:6px;padding:4px;';
                previewCard.innerHTML = 
                  '<img src="' + src + '" style="width:100%;height:60px;object-fit:cover;border-radius:4px;margin-bottom:4px;">' +
                  '<span style="font-size:10px;color:var(--text-secondary);">' + d.label + '</span>';
                previewsDiv.appendChild(previewCard);
              }
            });

          } catch (err) {
            loadingDiv.style.display = 'none';
            btnToggleUpload.parentElement.style.display = 'flex';
            initialControls.style.display = 'flex';
            if (currentCameraMode === 'camera') {
              cameraArea.style.display = 'grid';
              startCamera();
            } else {
              uploadArea.style.display = 'flex';
            }
            alert('오류: ' + err.message);
          }
        };

        saveForm.onsubmit = async function(e) {
          e.preventDefault();
          var detailsRaw = saveForm.querySelector('[name="details"]').value;
          var detailsObj = null;
          if (detailsRaw) { try { detailsObj = JSON.parse(detailsRaw); } catch (e) { detailsObj = null; } }

          var payload = {
            equipment_type: saveForm.querySelector('[name="equipment_type"]').value,
            model: saveForm.querySelector('[name="model"]').value,
            vendor: saveForm.querySelector('[name="vendor"]').value,
            quantity: parseInt(saveForm.querySelector('[name="quantity"]').value, 10) || 1,
            rent_start: saveForm.querySelector('[name="rent_start"]').value || null,
            rent_end: saveForm.querySelector('[name="rent_end"]').value || null,
            daily_rate: parseInt(saveForm.querySelector('[name="daily_rate"]').value, 10) || 0,
            delivery_fee: parseInt(saveForm.querySelector('[name="delivery_fee"]').value, 10) || 0,
            return_fee: parseInt(saveForm.querySelector('[name="return_fee"]').value, 10) || 0,
            rate_period: saveForm.querySelector('[name="rate_period"]').value || null,
            details: detailsObj,
            contract_path: saveForm.querySelector('[name="contract_path"]').value || null,
            photo_front: saveForm.querySelector('[name="photo_front"]').value || null,
            photo_rear: saveForm.querySelector('[name="photo_rear"]').value || null,
            photo_left: saveForm.querySelector('[name="photo_left"]').value || null,
            photo_right: saveForm.querySelector('[name="photo_right"]').value || null
          };

          try {
            var tokenEl = document.querySelector('meta[name="csrf-token"]');
            var response = await fetch('/equipment-api/save', {
              method: 'POST',
              headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': tokenEl ? tokenEl.getAttribute('content') : ''
              },
              body: JSON.stringify(payload)
            });

            if (!response.ok) {
              var errData = await response.json();
              throw new Error(errData.error || '장비 정보를 저장하는 중 오류가 발생했습니다.');
            }

            modal.remove();
            showToast('장비가 성공적으로 등록되었습니다.');
            window.refreshCurrentEquipmentView();
          } catch (err) {
            alert('오류: ' + err.message);
          }
        };
      };

      // Expose renderRental on window so post-save/return/assign handlers can refresh the list
      // (these call window.renderRental(); the function declaration alone isn't attached to window).
      window.renderRental = renderRental;

            // 엑셀 다운로드
      window.downloadRentalExcel = function() {
        var rentals = window.currentRentals || [];
        if (rentals.length === 0) {
          alert('다운로드할 데이터가 없습니다.');
          return;
        }

        var headers = ['렌탈ID', '장비종류', '모델', '벤더', '시작일', '종료일', '일단가', '배송비', '배정회사', '배정팀', '운영자', '상태'];
        var rows = rentals.map(function(r) {
          return [
            r.id,
            r.equipType,
            r.model,
            r.vendor,
            r.startDate,
            r.endDate,
            r.dailyRate || 0,
            r.deliveryFee || 0,
            r.company || '-',
            r.team || '-',
            r.operator || '미배정',
            r.status
          ];
        });

        var csvContent = '\uFEFF'; // UTF-8 BOM
        csvContent += headers.map(function(h) { return '"' + h.replace(/"/g, '""') + '"'; }).join(',') + '\r\n';
        rows.forEach(function(row) {
          csvContent += row.map(function(v) { 
            var strVal = (v === null || v === undefined) ? '' : String(v);
            return '"' + strVal.replace(/"/g, '""') + '"'; 
          }).join(',') + '\r\n';
        });

        var blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
        var url = URL.createObjectURL(blob);
        var link = document.createElement('a');
        link.setAttribute('href', url);
        link.setAttribute('download', '장비_렌탈_현황_' + new Date().toISOString().slice(0, 10) + '.csv');
        link.style.visibility = 'hidden';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
      };

      // ── HOUSING ──────────────────────────────────────────
      async function renderHousing() {
        pageContainer.innerHTML = skeleton();
        try {
          const [stats, housings] = await Promise.all([window.API.getHousingStats(), window.API.getHousingList()]);
          if (!Array.isArray(housings) || !stats || stats.success === false) throw new Error('Housing response invalid');
          const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
          const money = value => Number(value || 0).toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2});
          const cards = housings.map(h => {
            const rate = h.beds > 0 ? Math.round(h.occupied / h.beds * 100) : 0;
            return '<div class="panel"><div class="panel-header"><div class="panel-title">' + esc(h.name || h.id) + '</div><span class="status-pill">' + esc(h.status) + '</span></div>' +
              '<div class="panel-body padded"><p>' + esc(h.address || '주소 미등록') + '</p><p>현장: ' + esc(h.site) + ' · 숙소 코드: ' + esc(h.id) + '</p>' +
              '<p>입주 ' + Number(h.occupied) + '명 / 정원 ' + Number(h.beds) + '명 · 입주율 ' + rate + '%</p>' +
              '<p>월 임대료 <strong>$' + money(h.monthlyRent) + '</strong></p></div></div>';
          }).join('');
          pageContainer.innerHTML = '<div class="header-section"><div><h1 class="page-title">숙소 관리</h1><p class="page-subtitle">주택별 입주 현황과 월 임대료</p></div><button class="btn-secondary" onclick="window.print()">현황 출력</button></div>' +
            '<div class="kpi-row" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr))">' +
            '<div class="kpi-card"><div class="kpi-label">등록 숙소</div><div class="kpi-value">' + stats.total + '</div></div>' +
            '<div class="kpi-card"><div class="kpi-label">입주 / 정원</div><div class="kpi-value">' + stats.currentOcc + ' / ' + stats.totalCapacity + '</div></div>' +
            '<div class="kpi-card"><div class="kpi-label">입주율</div><div class="kpi-value">' + stats.occupancyRate + '%</div></div>' +
            '<div class="kpi-card"><div class="kpi-label">월 임대료</div><div class="kpi-value">$' + money(stats.monthlyRentTotal) + '</div></div></div>' +
            '<div class="panel"><div class="panel-body padded">숙소 기준정보 조회 화면입니다. 계약서는 문서함에서 보관하며, 개인 입퇴거·수리 요청·NFC 배정은 아직 연결되어 있지 않습니다.</div></div>' +
            '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,300px),1fr));gap:16px">' + (cards || '<div class="panel"><div class="panel-body padded">등록된 숙소가 없습니다.</div></div>') + '</div>';
        } catch (err) { renderError('숙소 데이터 로딩 실패'); console.error(err); }
      }

      // ── 초기화 ──────────────────────────────────────────
      pageContainer.style.transition = 'opacity 0.15s';
      const urlParams = new URLSearchParams(window.location.search);
      const requestedView = urlParams.get('view');
      // 알림 링크가 실어 온 문서 번호 — 문서함 첫 렌더가 한 번 꺼내 쓴다.
      window.__docHubOpenDoc = urlParams.get('document');
      const initialView = requestedView && routes[requestedView] ? requestedView : 'dashboard';
      navItems.forEach(function (item) {
        item.classList.toggle('active', item.getAttribute('data-view') === initialView);
      });
      erpNavigation.start();

      // URL team_code 파라미터 체크 및 QR 출퇴근 자동 진입
      const teamCodeParam = urlParams.get('team_code');
      if (teamCodeParam) {
        const newUrl = new URL(window.location.href);
        newUrl.searchParams.delete('team_code');
        window.history.replaceState(window.history.state, '', newUrl);
        setTimeout(function() {
          if (typeof window.openMyCommuteModal === 'function') {
            window.openMyCommuteModal(teamCodeParam);
          }
        }, 500);
      }
    });

    // ── 문서 모달 제어 ──────────────────────────────────────────
    function showProjectDoc() {
      var modal = document.getElementById('doc-modal');
      modal.classList.add('active');
    }
    function closeProjectDoc() {
      document.getElementById('doc-modal').classList.remove('active');
    }

    window.showToast = function (msg, isError) {
      var toast = document.createElement('div');
      toast.innerText = msg;
      toast.style.position = 'fixed';
      toast.style.top = '20px';
      toast.style.left = '50%';
      toast.style.transform = 'translateX(-50%)';
      toast.style.padding = '12px 24px';
      toast.style.background = isError ? 'var(--status-danger)' : 'var(--status-success)';
      toast.style.color = '#fff';
      toast.style.borderRadius = '8px';
      toast.style.zIndex = '9999';
      toast.style.boxShadow = '0 4px 12px rgba(0,0,0,0.15)';
      toast.style.transition = 'opacity 0.3s ease';
      document.body.appendChild(toast);
      setTimeout(function () {
        toast.style.opacity = '0';
        setTimeout(function () { toast.remove(); }, 300);
      }, 4000);
    };



