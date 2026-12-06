# OneDrive 회사 영수증 접수 운영

## 범위와 시작

- 화면: `/attendance-app/messages/receipt-inboxes` (기존 공용자료 연결 화면에서 진입).
- 기존 `ChatDriveDestination` 회사용 연결만 재사용한다. 개인 이메일·Slack 보관 연결이나 다른 OneDrive 루트를 자동 탐색하지 않는다.
- 현재 회사·현장·공개 대화방에 접근할 수 있는 시스템 관리자가 전용 하위 폴더를 선택한다. 서로 겹치는 접수 폴더는 허용하지 않는다. 하위 폴더 수집은 별도 선택이다.
- 최초 활성화는 선택 폴더의 `delta?token=latest`로 시작한다. 기존 파일 전체를 가져오지 않는다. 일시 중지 후 재개는 저장된 커서를 사용한다.
- 연결 권한 변경·계정 중지·폴더 접근 실패는 상태/사유로 표시한다. 커서 410 만료 시 자동으로 최신 시점으로 뛰지 않는다. 누락될 범위를 담당자가 확인해야 한다.

## 실제 처리

1. `receipts:scan-inboxes`가 매분 명시적으로 활성화된 설정을 전용 큐에 넣는다. 한 작업은 최대 5 페이지를 읽고 각 페이지의 항목과 다음 커서를 같은 DB 트랜잭션에 저장한다.
2. `(inbox, drive, item, eTag)` 식별자로 재접수를 막는다. Graph 다운로드 후 eTag를 재확인하고 비공개 영구 저장소에 원본 바이트와 SHA-256을 검증해 보존한다. 원격 삭제는 감사 표시이며 원장/보존 원본 삭제 명령이 아니다.
3. 일반 모드에서는 해당 공개 현장방의 첨부와 정본 DocumentIntake/DocumentIntelligenceService로 연결한다. 기존 OpenAI 문서 분석 정책·스키마를 재사용한다. `source_ref=document:{id}`의 재무 pending 초안만 만들며 담당자 확정이 필요하다.
4. 샘플 모드는 같은 DocumentIntelligenceAnalyzer의 실제 분석을 호출하되 문서/장비/업무/재무 원장을 생성하지 않는다. 접수 항목의 `analysis_preview`로 미확정 추출 결과를 표시한다. 샘플 모드가 실제 원장 등록 검증을 대신하지 않는다.
5. 같은 원격 항목의 변경 버전은 별도 원본과 AI 미리보기를 남기고 담당자 대조를 요구한다. 기존 승인 내역을 바꾸거나 두 번째 지출을 자동 생성하지 않는다. 새 버전 다운로드 전에 이미 덮어쓴 과거 버전은 보존했다고 주장하지 않는다.
6. 기존 해시 중복 문서가 분석 대기라면 연결만 하고 기존 작업을 재개하지 않는다. ERP가 OneDrive에 보관한 첨부는 재접수에서 제외한다.

## 지원/제한

- PDF/JPEG/PNG/WebP/TIFF, 20 MB 이하. HEIC/바로가기/다른 형식/0 byte/초과 파일은 지원 불가로 표시하며 AI 처리 성공을 가장하지 않는다. 지원 불가 파일은 원격 원본 위치와 메타데이터만 기록하므로 ERP 원본 다운로드 링크가 없다.
- Graph 커서는 HTTPS graph.microsoft.com의 같은 drive/folder/path만 허용한다. `b!`와 `b%21`의 같은 ID 인코딩 차이는 정규화하며 인코딩된 슬래시·경로 탈출·외부 주소는 거부한다.
- 다운로드용 signed SharePoint URL에는 OAuth Bearer를 전달하지 않는다.
- 샘플/변경본은 초안 미리보기이다. 정상 AI 분석만으로 업무가 완료되지 않으며 재무 확정까지 followup 상태를 유지한다. 반려는 보완 필요다. 재무행 없는 항목만 관리자가 사유와 함께 업무대상 제외할 수 있다.

## 큐·실패 복구

- 연결 `document-analysis`, 큐 `receipt-inbox`, timeout 720초, retry_after 기존 900초 이상, 자동 최대 3회 (60/300초 간격).
- 스케줄러 전용 worker: `queue:work document-analysis --queue=receipt-inbox --stop-when-empty --max-time=50 --tries=3 --timeout=720`.
- 기존 `documents` 및 중지된 과거 문서 작업을 소비하지 않는다. 원본이 저장된 뒤 실패하면 원본을 다시 받지 않고 이 접수 항목만 재시도한다. 항목 lease와 자기 분석 run token으로 중복 worker/중단된 실행을 구분한다.
- 운영 확인은 설정의 `last_scanned_at`, 큐의 실제 소비, 항목의 `status/error`, 문서의 실제 ai_status, 정본 MobileExpense 상태를 사용한다. 컨테이너 로컬 cache를 운영 성공 증거로 쓰지 않는다.

## 배포 전 실제 샘플 체크

- migration 적용, 회사 연결 소유자·공용 root·현장·공개방 매핑, 비공개 S3 등 영구 디스크, OpenAI 검증 모델과 키 상태, scheduler와 receipt-inbox 큐 소비를 확인한다.
- 샘플 전용 하위 폴더를 설정/활성화한 **뒤** 명확히 표시된 영수증 한 장을 업로드한다. 실제 delta 발견 → 다운로드 SHA → 실제 AI 금액/계정 미리보기 → 원장 0행을 확인한다.
- 일반 모드 전체 연결은 격리된 테스트 회사/현장에서 동일한 실제 AI → 정본 pending 생성 → 자동 승인 없음, 같은 파일 재검사 시 1행 유지로 검증한다.
- 운영 중지 documents 작업 수, 기존 원장 수/확정 상태, 외부 공유 권한을 전후 대조한다. 샘플 업로드나 폴더 생성은 지정된 범위에서만 수행한다.

## 로컬 검증 증거 (실제 외부 API 아님)

- ReceiptInboxTest 26 tests / 101 assertions 통과: 실제 canonical DB/서비스, Graph와 AI 응답은 mock. 신규 HTTP 설정, 시작 watermark, 페이지/오류 커서, 인코딩, 권한 회수 전/분석 중, 원본/수정본/중복/수출본, 샘플 격리, 정상 재무 pending, 재시도/lease/한도, 명시 제외를 검증했다.
- 이전 관련 회귀와 합산 67 tests / 361 assertions 통과 (ChatDriveArchive, DocumentScopeReliability, DocumentIntelligenceHub 및 당시 ReceiptInbox 24개).
- 실제 연결·AI·브라우저·배포 검증은 별도 root acceptance 결과로 기록한다. 이 문서의 로컬 시험은 운영 성공 주장이 아니다.
