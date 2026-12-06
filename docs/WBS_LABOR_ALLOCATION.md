# 공정 근무시간과 급여 원가 배분

## 정본과 실행 순서

원인: 안전카드 참여 서명에는 공정별 시간이 없으므로 같은 직원의 하루 근태를 여러 공정에 복제할 수 없었다.

`/attendance-app/labor-allocations?site_id=2&date=2026-12-01`에서 승인된 근태를 선택하고 실제 공정별 REG/OT 분을 입력한다. 각 유형 합계는 원 근태 이하이며 나머지는 미배분으로 남긴다. 저장은 새 revision 초안이다. 급여 권한자가 저장된 근거를 검토하여 승인하면 직전 승인 revision은 superseded로 남는다. 원 근태·급여·지급 상태는 이 기능이 수정하지 않는다.

시급은 직원·회사·기간에 유일한 approved/paid Payslip의 현장별 REG/OT 단가를 쓴다. 고정급은 명시적 금액 또는 담당자가 선택한 기간 승인시간 비중으로 배분한다. 시간 비중은 시급 환산이 아니며 센트 미만은 미배분으로 보존한다. 명시금액 정정으로 잔액을 배분할 수 있다. 모든 날짜·현장의 승인 배분 합계는 동일 Payslip gross_pay를 넘을 수 없다. 승인시간 비중 선택은 기간 모든 근태가 승인돼 있어야 한다. USD 원가만 승인하며 외화 환산을 가정하지 않는다.

배분 승인에는 확정 급여와 근태 및 WBS 귀속의 fingerprint를 저장한다. 이후 정본이 달라지면 stale로 표시하고 WBS 원가는 미확정(null), 후속 추적은 미완료가 된다. 과거 직원 프로필 단가를 변경하는 것만으로 원가는 바뀌지 않는다. approved→paid는 금액 정정이 아니므로 배분을 무효화하지 않는다.

## 재무 연결

기존 PayrollExpenseConnector가 paid 급여에 만든 MobileExpense를 payroll_run_id로 읽어 표시한다. 공정 배분은 추가 지출이 아니라 동일 급여의 원가 귀속이다. 이 화면은 경비 생성·급여 승인·지급·송금을 하지 않는다. 세금·fringe·경비 환급의 공정별 배분은 gross wage 배분과 별개이며 자동 환산하지 않는다.

프로젝트 진행 API `api_getProjectProgressSummary`는 기존 `cost.actual`을 변경하지 않는다. 급여 열람 권한자에게만 별도 `labor_attribution`을 제공한다. `amount`는 검증된 공정 gross 배분 합계이며 원장 실적에 더하지 않는다. `payroll_marked_paid_amount`/`payroll_approved_unpaid_amount`는 급여 원장 상태이고 은행 실행 증거가 아니다. `ledger_expense_ids`와 연결 건수는 기존 gross 경비의 참조이며 별도 배분 경비를 생성하지 않는다. 미배분 근태는 프로젝트를 추정할 수 없어 현장 범위 경고로 표시한다. 정정된 배분액은 검증 합계에서 제외하고 stale 건수를 보인다.

같은 현장의 두 프로젝트에 125/150을 배분한 시험에서 site-only 급여 경비275의 project_id가 null이어도 각 프로젝트 배분액은 보인다. 경비 project_id를 첫 프로젝트로 지정해도 `cost.actual=275`, `labor_attribution.amount=125`를 별도로 유지하여 400으로 중복 합산하지 않는다. finance-only managed 계정과 비급여 현장 담당자는 API에 labor_attribution 키 자체가 없다.

## 후속 추적 계약

WbsTimeAllocationService::canAccess(?User): bool — 진입 버튼.
followupCandidates(User, siteId, afterId, limit=50): timesheet ID 오름차순(최대100), actor 범위 검사.
followupState(User, timesheetId): company_id/site_id/owner_id/title/stage/next_action/complete/cancelled/fingerprint/source_url/due_at.
상태 allocated/unallocated/cost_unallocated/stale. 제목·다음 행동에는 개인 급여 금액이 없다. complete는 근태 승인과 공수 배분 승인, 고정급 배분 잔액0을 뜻하며 은행 지급 완료를 뜻하지 않는다.

## 합성 수용 시험

2026-12-01 승인8REG+2OT, 정본 REG25/OT37.50, 급여275:
A공정5REG → 5h/$125; B공정3REG+2OT → 5h/$150; 공정합계10h/$275.
paid 급여에서 생성한 기존 5101 경비 ID와 금액은 배분 승인 전후 동일하다.
급여 REG 단가를 합성 정정하면 stale→공정원가null→추적 미완료.
고정급275, 같은시간 50/50 명시비중 →137.50/137.50; 명시금액100/175 승인 가능. 100/176은 초과 거부.
다른 날짜·현장에 이미 배분한200을 좁은 현장 권한으로 감춰 다시100을 배분하려는 경우도 총액275 초과로 거부한다.

실행 증거: WbsTimeAllocationTest와 관련 기존 WBS/급여/JobAccess 회귀. 외부 AI·실제 지급·운영 급여 수정 없음. 별도 work/launch-staging-labor.php는 정확한 staging host/environment 하드가드와 트랜잭션 롤백을 갖춘 실행용 합성 샘플이며 root가 배포 후 실행한다.
