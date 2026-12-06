# 자재 수불과 공급사 반품 정정

확정 `MaterialReceiptLine`이 입고 lot 정본이다. `MaterialStockMovement`는 사용, 같은 회사 현장 이동, 공급사 반품, 전체 역거래만 추가한다. 입고를 복제하거나 자재를 장비 원장으로 옮기지 않는다. 입고 수량과 모든 이동을 천분 단위 정수로 계산하며 입고 행 잠금 아래 잔량을 재검사한다. 요청자 UUID와 내용 지문으로 중복 제출을 방지한다.

직원 화면은 `/attendance-app/material-stock`이다. 입고별 원입고·사용·반품·잔량, 접근 가능한 현장의 보유량, 실제 사용 공정별 수량을 조회하고 사용/이동/반품/역거래를 기록한다. 실제 사용 공정이 구매 계획과 다르면 명시한다. 공정률은 바꾸지 않으며 사용 또는 이동마다 경비를 만들지 않는다.

재무 열람 권한자에게만 입고액·사용 참조액·잔량 참조액·반품 참조액이 표시된다. 이 참조액은 입고 단가를 재사용한 설명용이며 별도 비용 인식이 아니다. 재무 원장은 기존 입고 경비와 명시 승인된 차감/상쇄만 사용한다.

## 반품 금융 흐름

1. 물리 반품은 재고만 차감한다. 공급사 credit 원문이 늦게 오거나 부분적으로 오면 수량과 후속 확인 상태가 남는다.
2. 재무 수정 권한자가 원경비·공급업체·통화·증빙 수량과 실제 증빙 금액을 확인한다. 세금·배송·restocking 때문에 금액을 수량×단가로 자동 확정하지 않는다. 현재 USD 원장으로 처리할 수 있는 증빙만 허용한다.
3. `MaterialReturnCredit`이 원문과 원경비 관계를 보존하고 기존 `MobileExpense`에 음수 pending 차감 한 건을 만든다. `ExpenseReviewService`의 승인 권한과 감사 기록을 그대로 사용한다. 원승인경비는 변경하지 않는다. 부분 credit 수량 합계가 반품 수량을 채우고 모두 승인되어야 반품 재무 확인이 완료된다. 이는 현금 환급 수령 완료와 별개다.
4. 미승인 credit 취소는 반려 처리한다. 기승인 credit 취소는 양수 상쇄 초안을 추가하며 상쇄 승인 후에만 물리 반품을 역거래한다. 상쇄가 반려되면 사유를 보완해 새 상쇄 초안을 추가하고 이전 반려 기록을 보존한다.
5. 원경비 계정·공정·금액 또는 mixed 헤더의 실제 반환품 구매배분이 바뀌면 완료 근거가 무효화된다. 기존 승인 차감은 보존하고 상쇄·재대조가 필요하다. 여러 공정의 금액을 임의 배분하지 않는다.

증빙은 `document-intelligence.disk`의 비공개 저장소에 보관한다. production의 로컬 드라이버와 public 디스크는 거부한다. 저장 및 승인·다운로드 시 SHA-256을 확인한다. 원문은 credit 정본이 소유하며 문서 AI에 새 영수증으로 다시 보내 중복 비용을 만들지 않는다.

## 자동 후속 업무 계약

- `MaterialReturnFinanceService::followupCandidates(User, siteId, afterId, limit)`는 현재 권한을 확인한 후 ID 오름차순 원장 ID를 반환한다.
- `followupState(User, movementId)`는 company_id/site_id/owner_id/title/stage/next_action/complete/cancelled/fingerprint/source_url/due_at을 반환한다. 승인 취소나 귀속 정정으로 지문과 완료 상태가 바뀐다.
- `MaterialStockService::pendingExceptions(siteId)`는 내부 발견용이며 사용자 응답에는 권한 확인 메서드를 사용해야 한다.

## 롤백 샘플과 검증

`php artisan material-stock:sample --allow-synthetic`

허용 호스트는 `MATERIAL_STOCK_SAMPLE_HOSTS`의 쉼표 구분 정확한 호스트명으로 설정한다. 기본값은 루프백만 허용한다. 스테이징은 확인된 해당 호스트를 명시해야 하며, production 환경에서는 허용 목록에 있어도 실행하지 않는다.

local/testing/staging 및 비운영 APP_URL에서만 실행한다. 고유 SYN-STOCK 접두사의 합성 회사·현장·사용자·구매·입고를 만들고 실제 서비스로 10입고@$5 → 사용6 → 다른현장2이동 → 공급사1반품 → 출발현장1/도착현장2를 확인한다. credit -5 승인 후 순승인원가45, 차감 상쇄와 물리 역거래 후 원가50, 공정률0을 출력한다. 동일 요청 재시도도 검사한다. DB는 항상 rollback하고 샘플 원문 파일을 삭제한다. 외부 작업 큐는 fake이며 실제 Gemini·주문·공급사 연락을 실행하지 않는다. 출력 ID는 롤백되므로 운영 조회용 ID가 아니다.

`MaterialStockWorkflowTest`, `MaterialStockConcurrencyTest`, `MaterialStockSampleCommandTest`가 실제 HTTP/서비스·두 PostgreSQL 연결의 잠금·권한·부분 처리·정정·원문 보존과 샘플 정리를 검증한다.
