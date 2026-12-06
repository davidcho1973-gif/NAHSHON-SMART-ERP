# 개인 OneDrive 원본 보관

회사 Outlook 로그인과 다른 개인 Microsoft 계정에 원본을 보관하기 위한 연결이다. `/personal-drive`에서 본인 계정과 비공개 폴더를 선택하고 최근 50개 본인 전용 이메일 원본·첨부 중 보관할 파일을 요청한다. 이메일 분석함에 진입 링크가 있다. 최초 제공 범위는 이미 ERP에 접수된 파일의 명시적인 개별 복사이며, Slack 자동 수신이나 과거 자료 일괄 이관은 포함하지 않는다.

## 관리자 설정

1. Microsoft 앱 등록에서 개인 Microsoft 계정을 지원하는 별도 앱을 준비한다. 이 경로는 `consumers` 권한 서버를 사용한다. 회사 Outlook 앱의 계정 유형·권한·기존 비밀값을 변경하거나 재사용하지 않는다.
2. Web 리디렉션 URI를 운영 환경의 `APP_URL`과 정확히 맞춘다. NAHSHON은 `https://erp.nahshonmep.com/personal-drive/microsoft/callback`이다. 시험 환경은 해당 호스트의 별도 URI를 등록한다.
3. 위임 권한은 `User.Read`, `Files.ReadWrite`와 로그인·갱신용 `openid profile offline_access`다. 메일 읽기·발송이나 `Files.ReadWrite.All` 권한은 요청하지 않는다. 앱 비밀값의 만료일을 운영 담당자가 관리한다.
4. 해당 환경의 비밀 설정에 `MICROSOFT_FILES_CLIENT_ID`, `MICROSOFT_FILES_CLIENT_SECRET`을 등록하고 설정을 반영한다. 비밀값을 저장소·PR·채팅에 넣지 않는다. 두 값이 없으면 연결·보관 버튼은 비활성 상태다.
5. 본인이 ERP에 로그인해 개인 OneDrive 연결을 승인한다. 본인 소유의 비공개 하위 폴더를 선택한다. 루트·공유 링크·공유받은 바로가기는 보관 대상으로 허용하지 않는다. 폴더명만으로 비공개 여부를 판단하지 않는다.

Microsoft 공식 문서: [지원 계정 유형](https://learn.microsoft.com/en-us/entra/identity-platform/supported-accounts-validation), [인증 코드와 PKCE](https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-auth-code-flow), [Files.ReadWrite 권한](https://learn.microsoft.com/en-us/graph/permissions-reference#filesreadwrite), [파일 권한 조회](https://learn.microsoft.com/en-us/graph/api/driveitem-list-permissions?view=graph-rest-1.0).

개인 Graph의 실제 응답에서는 공유하지 않은 새 폴더의 소유자 권한에도 `shareId`와 `link.webUrl`이 포함될 수 있다. OneDrive 접근 관리 화면에서 소유자 1명·공유 링크 없음, 전체 항목에서 `shared` 없음으로 독립 확인한 형태에 한해 처리한다. 완전한 권한 목록이 정확히 `owner` 1개이고 모든 신·구 수신자 표현이 연결 소유자와 일치하며, 링크가 HTTPS `1drv.ms`의 `webUrl` 한 필드만 가져야 한다. 다른 사람·그룹·앱, 공유 항목, 초대, 추가 역할·권한·링크 필드가 있으면 거부한다. `scope`가 없다는 이유만으로 비공개로 판단하지 않는다. 이 형태는 공식 스키마의 보장으로 일반화하지 않고 실제 공급자 호환 사례로 검사한다.

## 보관과 재시도

- 파일당 50MB까지 지원한다. 원본은 ERP에 그대로 보존하며 개인 OneDrive에 복사한다. 연결하거나 폴더를 선택하는 것만으로 파일 복사·AI 분석·메일 동기화가 시작되지 않는다.
- 요청 시 연결 신원·드라이브·폴더·파일명·SHA-256을 먼저 기록한다. 실패 후 재시도해도 최초 대상에 보관하며, 기본 폴더 변경이 이전 요청을 다른 위치로 돌리지 않는다.
- 기존 `document-analysis` 연결의 유한 `chat-files` 작업자가 처리한다. `queued → saving → verified` 또는 `failed`로 표시한다. 업로드 결과를 다시 다운로드해 원본 SHA-256과 일치해야 `저장 확인 완료`다. 같은 이름의 다른 파일을 덮어쓰지 않는다.
- 연결 해제는 자격증명을 제거한다. 기존 파일·검증 기록을 삭제하지 않는다. 같은 연결로 재인증할 때는 같은 Microsoft 계정을 사용한다. 다른 계정은 별도 연결로 등록하며 기존 보관 요청을 이전하지 않는다.
- 개인 보관 기록은 일반 문서 JSON 응답에서 숨기고 원본 소유자만 조회한다. 기존 회사 보관 대상과 `mail_archive` 증거는 유지한다. 개인 보관이 회사 공개나 회계 확정을 뜻하지 않는다.
- 기존 메일·회사 채팅·개인 보관은 `OneDriveVerifiedStorage`의 동일한 충돌 방지·저장본 검증 로직을 사용하며 각각의 권한 정책과 폴더 구조를 유지한다.

## 실제 자료 검증 완료 기준

`/personal-drive` 위쪽의 **Slack 원본 보관 기록**은 본인 소유의 기존 보관 결과를 보여 준다. 보관 폴더, 원본명·크기, 마지막 검증 시각과 검증된 저장본의 OneDrive 링크를 확인할 수 있다. 최근 보관 기록 20건과 기록당 최근 원본 20개까지 표시하며, 합계는 이전 버전을 포함한다. 연결을 해제해도 소유 신원이 일치하는 기존 기록은 유지된다. 페이지를 여는 것은 외부 파일 재검증이나 새 보관 요청이 아니다. 저장된 전체 수집 검증과 접수된 파일만의 검증을 구분하며, 새 Slack 메시지 자동 수신은 아직 제공하지 않는다.

2026-12-05 나손 실제 검증에서 지정 Ashley DM의 첨부 1개와 대화 원문 1개를 개인 비공개 폴더에 저장했다. 별도 재다운로드·원본 대조와 중복 없는 반복 실행, OneDrive PDF 열람을 확인했다. 구체적인 사용자·자료·원격 식별자와 해시는 비공개 운영 증거에만 기록하며 저장소에 자격증명이나 원문을 남기지 않는다.

코드 검사와 모의 Graph 검사는 실제 Microsoft 로그인·저장 성공을 증명하지 않는다. 운영 설정 반영 후 본인 로그인, 비공개 폴더 선택, 소유자 지정 시험 원본 1건의 작업 완료와 SHA-256 일치, 본인 권한으로 저장본 열람을 확인해야 한다. 계정 토큰이나 서명 다운로드 URL은 증거 기록에 포함하지 않는다.

현재 개발 범위에는 새 AI 호출·일일보고 생성·회계 분개·Slack 수신이 없다. 사용자의 “문서분석은 나중에...” 지시에 따라 후속 분석 개발은 보류한다. 기존 자동 분석 서비스의 중지 여부는 별도 운영 결정이며 이 변경은 작업자 정책을 변경하지 않는다.
