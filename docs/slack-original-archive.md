# Slack 원본 보관의 첫 검증 단위

`slack:archive-thread`는 서버에 지정한 **본인과 상대방의 일대일 DM에서 명시한 메시지 한 개와 그 답글·첨부**를 본인의 개인 OneDrive에 보관한다. 기본값은 비활성이다. 보관 결과는 `/personal-drive`에서 본인만 확인한다. 전체 Slack의 과거 자료 이관, 실시간 이벤트 수신, 자동 반복 수집, 문서 AI 분석은 아직 연결되지 않았다.

목적은 Ashley와 주고받은 업무 자료로 원본 수신부터 개인 저장본 검증까지 확인할 수 있는 경로를 먼저 만드는 것이다. 출처·원본 바이트·보관 증명만 기록하며 기존 업무·채팅·문서 원장을 만들거나 복제하지 않는다. 실제 업무 검증이 끝나기 전에는 “Slack 연동 완료” 또는 “모든 파일 이전 완료”라고 표시하지 않는다.

## 연결 준비

기존 Slack 알림 발송용 봇과 별개로, 본인이 권한에 동의한 전용 Slack 앱의 **사용자 토큰**이 필요하다. 최소 사용자 범위는 `im:read`, `im:history`, `files:read`다. 다른 직원 DM을 검색하거나 모든 채널을 나열하는 API는 사용하지 않는다. API 권한 자체는 단일 DM으로 제한되지 않을 수 있으므로 ERP가 고정한 대화·본인·상대·워크스페이스를 다시 검증한다.

운영 비밀 설정에 다음 항목을 등록한다. 토큰은 소스·채팅·명령행 인자에 넣지 않는다.

| 설정 | 의미 |
| --- | --- |
| `SLACK_INTAKE_ENABLED` | 기본 `false`. 준비가 끝난 지정 검증에만 `true` |
| `SLACK_INTAKE_OWNER_USER_ID` | 자료 소유자인 활성 ERP 사용자 ID |
| `SLACK_INTAKE_TEAM_ID` | 동의한 Slack 워크스페이스 ID |
| `SLACK_INTAKE_USER_ID` | 토큰을 발급받은 본인의 Slack 사용자 ID |
| `SLACK_INTAKE_PEER_USER_ID` | 초기 검증 상대 Ashley의 확인된 Slack 사용자 ID |
| `SLACK_INTAKE_CHANNEL_ID` | 본인과 Ashley의 확인된 일대일 DM ID |
| `SLACK_INTAKE_USER_TOKEN` | 해당 본인의 전용 읽기 사용자 토큰 |

시작 시 `auth.test`의 워크스페이스·사용자를 대조하고 봇 토큰을 거부한다. `conversations.info`에서 일대일 DM 및 상대를 확인한다. 이름이나 ID 접두사만으로 판정하지 않는다. 전용 토큰이 만료·철회되면 작업은 실패하며, 다른 계정으로 우회하지 않는다. OAuth 설치 화면·토큰 자동 갱신은 후속 연결 단계다.

별도로 [개인 OneDrive 연결](personal-onedrive.md)의 앱 설정, 본인 로그인, 비공개 하위 폴더 선택을 완료해야 한다. 회사 Outlook의 인증·보관 폴더를 바꾸지 않는다.

## 명시한 메시지로 검증

먼저 원문 루트 메시지의 정확한 Slack `ts`와 본인 `MicrosoftFileConnection` ID를 확인한다. 아래 값은 예시이며 운영 값이 아니다.

```bash
php artisan slack:archive-thread 1796397408.000001 --connection=12
```

`--store`가 없으면 로컬 설정과 소유 관계만 확인한다. Slack 조회, 파일 다운로드, 보관 기록 생성, OneDrive 업로드는 하지 않는다. 이 성공은 실제 연결 성공을 뜻하지 않는다.

```bash
php artisan slack:archive-thread 1796397408.000001 --connection=12 --store
```

이 요청만 지정 DM의 루트와 답글을 읽고 파일을 받는다. 원문 루트가 없거나 다른 대화·스레드·계정이 반환되면 중단한다. API의 반복 커서·불완전 페이지·요청 제한·연결 실패도 완료로 처리하지 않는다. 자동 재시도 루프나 스케줄러는 등록하지 않는다.

검증자는 원문에 표시된 메시지와 파일 수, 선택한 개인 OneDrive 파일, 수신 원본과 저장본의 SHA-256을 대조하고 본인 계정으로 파일을 열어본다. 같은 명령을 다시 실행해 중복 복사와 덮어쓰기가 없음을 확인한다. 수정된 대화·파일은 새로운 바이트 버전으로 남으며 이전 버전을 지우지 않는다. 삭제되기 전의 자료나 두 실행 사이에 사라진 버전을 복구하는 기능은 아니다.

이미 원본을 받았지만 OneDrive 복사가 실패했고 Slack에서 자료가 사라졌거나 사용자 토큰이 만료됐다면, 저장된 원본만 재시도한다.

```bash
php artisan slack:archive-thread 1796397408.000001 --connection=12 --retry-stored --store
```

이 모드는 기존 수신 기록과 최초 개인 폴더를 사용하며 Slack을 조회하지 않는다. 활성 소유자·고정 출처·개인 연결·통합 활성 상태는 계속 확인한다. 한 번에 최대 21개 저장 항목·100MB를 처리하고 남은 항목이 있으면 `partial`로 표시한다. `stored_verified`는 **이미 받은 바이트의 보관 완료**이며 누락된 Slack 자료까지 수신했다는 뜻이 아니다. 결과의 `source_refreshed=false`, `source_complete=false`가 이를 구분한다. 기본 폴더를 지우거나 바꿔도 최초 목적지를 사용한다.

## 보관 내용과 한도

- 메시지는 원문 텍스트·메시지/작성자/스레드/편집 식별자·파일 참조를 담은 정규화 JSON 스냅샷이다. Slack API 응답 전체나 실시간 이벤트 원장을 의미하지 않는다. 다운로드 주소 등 전송용 메타데이터를 보관 증명에 넣지 않는다.
- 첨부는 수신 바이트 그대로 보존하며 사진을 재압축하거나 DWG/ZIP 등을 분석하지 않는다. 확장자로 원본을 건너뛰지 않으며 0바이트 파일도 유효하다.
- 한 요청은 최대 메시지 100개·페이지 10개·고유 파일 20개, 파일당 50MB·스냅샷 포함 합계 100MB다. 한도를 넘으면 미완료로 남긴다. 이 제한으로 “모든 과거 첨부를 이관했다”고 주장할 수 없다.
- 정상 재수신에서도 이전에 받은 미보관 버전을 함께 확인한다. 현재 원문만 저장한 뒤 과거 실패 항목을 완료로 숨기지 않는다. 합계 한도를 넘으면 먼저 `--retry-stored`로 지정 원문의 저장분을 처리한다.
- 외부 서비스 링크, 삭제·권한 제한된 첨부, 허용되지 않은 다운로드 대상은 원본을 받았다고 표시하지 않는다. 본문 스냅샷과 이미 받은 원본은 남고 요청은 실패한다. 모든 원본과 합계 한도 검증 전에는 OneDrive에 쓰지 않는다.
- Slack 파일 URL의 호스트를 검증한 뒤에만 토큰을 보낸다. HTTPS `files.slack.com`, `files-origin.slack.com`의 비공개 파일 경로만 지원하고 리디렉션은 따르지 않는다. 다른 다운로드 경로는 실물 확인 후 별도 지원한다.

## 저장 증명과 권한

같은 원문의 최초 보관과 저장분 재시도는 기존 `database` 캐시 저장소의 공유 잠금을 사용한다. 전역 기본 캐시가 `file`이어도 이 두 경로의 잠금은 같은 PostgreSQL `cache_locks`에 남으므로 잠금이 유효한 동안 별도 서버 인스턴스가 동일 원문을 동시에 처리하지 않는다. 잠금 DB나 테이블을 사용할 수 없으면 원문 조회·파일 쓰기 전에 실패하며 로컬 잠금으로 우회하지 않는다. 운영 설정의 데이터베이스 잠금 연결·테이블은 모든 보관 실행에서 같아야 한다.

현재 수동 명령의 잠금 수명은 3,600초, 기다리는 시간은 3초이며 정상 종료·예외 뒤 소유자가 자신의 잠금을 해제한다. 이 수명은 자동 작업의 재시도 정책이 아니다. 향후 600초 제한 작업을 연결할 때는 잠금 만료를 재수신 간격보다 짧게 조정하고, 잠금 대기로 재시도를 소진하지 않도록 별도 검증해야 한다. 다른 실행의 잠금을 강제로 지우지 않는다.

`slack_original_archives`는 출처와 처음 지정한 개인 계정·드라이브·폴더를 고정한다. `slack_original_archive_items`는 버전별 로컬 원본, 해시, 원격 저장본 검증을 기록한다. 재시도에서 기본 폴더나 연결이 바뀌어도 자료를 새 대상으로 보내지 않는다. 비공개 원본 저장 실패 시 로컬 임시 디스크로 우회하지 않는다.

기존 `MicrosoftFileClient`의 본인·드라이브·비공개 권한 검증과 `OneDriveVerifiedStorage`의 충돌 방지·저장본 재다운로드 해시 비교를 재사용한다. 서버 원본 저장 성공, 원본 재읽기 일치, 개인 폴더와 파일의 비공개 확인, OneDrive 바이트 일치를 모두 통과한 항목만 `verified`다. 상태 엔드포인트나 모의 테스트 통과는 실제 계정 보관 증명이 아니다.

이 수신 기록은 `IntelligentDocument`를 생성하지 않는다. 기존 문서 접수의 `defer_analysis`는 나중의 분석 재처리 대상과 완전히 분리되는 보장을 주지 않기 때문이다. 따라서 사용자 지시 “문서분석은 나중에...”를 지키며 새 AI 작업·공정보고·회계 초안을 만들지 않는다. 기존 자동 분석 정책과 의도적으로 중지된 문서 큐는 그대로다.

## 후속 단계

개인 OneDrive 실제 원본 저장·해시 대조와 `/personal-drive`의 본인 보관 기록 조회는 PR #301/#302에서 확인했다. 다음은 아래의 제한된 원문 탐색을 영속 진행 위치와 유한 보관 작업에 연결하는 단계다. 초기 지정 범위는 Ashley와의 확인된 DM 한 개이며, 다른 DM을 검색하거나 수신하지 않는다. 별도 Slack OAuth 설치/갱신과 과거 스레드의 답글·수정 재확인도 필요하다. 분석·일일공정보고·회계 초안 연결은 사용자 재개 지시 후 기존 서비스를 재사용한다.

## 제한된 원문 탐색

`slack:inspect-window <oldest> <latest>`는 고정 DM에서 **명시한 양 끝 시각을 포함한 구간**을 읽는다. 시각은 Slack의 10자리 초와 6자리 소수 형식이며 조회 기간은 최대 7일이다. 상한은 조회를 시작한 서버 시각보다 미래일 수 없다. 활성 ERP 소유자와 기존 전용 Slack 읽기 연결이 필요하며 개인 OneDrive 로그인이나 파일 쓰기는 이 조회에 사용하지 않는다.

`SlackOriginalClient::historyWindow`는 `auth.test`·`conversations.info`의 동일한 신원/DM 검증 뒤 `conversations.history`를 호출한다. 모든 페이지를 확인해야 `complete=true`와 시간순 원문 시각 목록을 반환한다. 최대 100개 고유 원문·10페이지 한도, 제한 응답, 누락된 다음 페이지, 반복/충돌, 범위 밖 메시지, 다른 작성자와 잘못 연결된 답글은 실패로 처리한다. 구간을 완전히 읽기 전에 최신 시각으로 진행 위치를 옮기면 중간 원문을 누락할 수 있으므로 부분 성공 결과는 내보내지 않는다.

출력은 구간·개수·원문 식별자뿐이며 본문·첨부 URL·토큰을 출력하지 않는다. `originals_saved=false`, `cursor_advanced=false`를 명시한다. **이 명령의 성공은 조회 성공이며 자동 보관·전체 대화 백업 완료가 아니다.** 원본 보관은 기존 `slack:archive-thread`의 별도 검증 경로다. 탐색에서 얻은 파일 ID는 다운로드 허가로 사용하지 않는다.

이 reader는 자동 수신의 전제만 구현한다. 신규 원문용 진행 위치와 기존 원문 재확인 회전을 구분하고, 최초 목적지를 접수 경계에서 고정하며, 작업 등록과 진행 기록의 원자성·시간 초과 뒤 잠금 복구를 검증한 다음 반복 작업에 연결한다. 조회 전에 삭제된 메시지와 첨부의 복구까지 보장할 수는 없다. 사용자 `message.im` 구독은 다른 DM 본문도 전달할 수 있어 현재 승인 범위에서는 활성화하지 않는다.

조회 근거: [conversations.history의 시간 범위·페이지 처리](https://docs.slack.dev/reference/methods/conversations.history/), [Events API의 사용자 가시 범위](https://docs.slack.dev/apis/events-api/), [내부 앱의 API 제한](https://docs.slack.dev/changelog/2025/05/29/rate-limit-changes-for-non-marketplace-apps/).

API 근거: [auth.test의 POST 신원 확인](https://docs.slack.dev/reference/methods/auth.test/), [conversations.info](https://docs.slack.dev/reference/methods/conversations.info/), [conversations.replies](https://docs.slack.dev/reference/methods/conversations.replies/), [파일 객체와 비공개 다운로드](https://docs.slack.dev/reference/objects/file-object/).
