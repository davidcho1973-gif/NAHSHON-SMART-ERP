# Slack 연동 — 통합 알림을 Slack 으로 받고 버튼으로 처리

## 무엇을 하나

- ERP 의 **통합 알림(`unified_alerts`)** 이 새로 생기면, 경로가 맞는 Slack 채널에 버튼 달린 메시지로 올라간다.
- 메시지의 **[처리중] [완료] [무시]** 를 누르면 ERP 알림 상태가 바뀐다. 누른 사람의 **ERP 권한**으로 다시 판단한다
  (알림센터 화면과 같은 규칙, `UnifiedAlertService::updateStatus`). 권한이 없으면 본인에게만 안내가 간다.
- 누가 언제 어디서(Slack/ERP) 바꿨는지는 알림의 `metadata.last_status_change` 한 곳에 남는다.
- 상태가 바뀌면 원래 Slack 메시지를 고친다(새로 올리지 않는다). 닫힌 알림은 버튼이 사라진다.

Slack 은 알림의 **전달 통로**일 뿐이다. 알림을 따로 저장하지 않는다 — 같은 사실을 두 곳에 두지 않기 위해서다.

## 켜는 순서

배포만으로는 켜지지 않는다. 아래 두 값이 모두 있어야 동작한다(`SlackClient::enabled()`).

1. **Slack 앱 만들기** — api.slack.com/apps → *Create New App* → *From a manifest* → 워크스페이스 선택 →
   [`docs/slack-app-manifest.yml`](./slack-app-manifest.yml) 내용을 붙여 넣기 → *Create* → *Install to Workspace*.
2. **Laravel Cloud 환경변수** (나손: 앱 `nahshon-smart-erp` → 환경 `nahshon-mep` → Settings → Environment variables)
   - `SLACK_BOT_USER_OAUTH_TOKEN` = 앱의 *OAuth & Permissions* → **Bot User OAuth Token** (`xoxb-…`)
   - `SLACK_SIGNING_SECRET` = 앱의 *Basic Information* → **Signing Secret**
   - 저장 후 재배포(또는 환경변수 적용).
3. **봇을 채널에 초대** — 알림 받을 채널에서 `/invite @NAHSHON ERP`
4. **경로 등록** (Laravel Cloud → Commands)
   ```
   php artisan slack:route C0C4CJDJ7L5 --module=PROC --site=<현장코드> --name=703k-kitchen
   php artisan slack:route --list
   ```
   `--module` 을 비우면 모든 모듈, `--site` 를 비우면 모든 현장. `--severity` 기본은 `warning`(주의 이상).
5. **계정 연결** — 처음 버튼을 누르면 Slack 이메일과 같은 ERP 로그인에 자동 연결된다.
   이메일이 다르면 한 번 연결해 준다:
   ```
   php artisan slack:link-user davidcho@dasolusa.com U0C1T16DFGW
   ```
6. **시험** — `php artisan slack:test-alert <채널ID>` → 메시지의 [완료] 를 눌러 알림센터에서 완료로 바뀌는지 본다.

## 모듈 코드 (`unified_alerts.source_module`)

`PROC` 조달 지연 · `OPS` 현장 운영 · `DOC` 문서 조치 · `CONTRACT` 계약 · `FIN` 재무 · `PAYROLL` 급여 ·
`HR` 인사 만료 · `ATT` 근태 · `INV` 재고·장비 · `WBS` 공정 · `SAFETY` 안전 · `SYS` 시스템/테스트 (2026-12-04 기준).
새 값은 `emit(` 호출부의 `source_module` 을 본다.

## 전달 시간

알림 발송은 큐(`document-analysis` 연결, `slack-alerts` 큐)로 간다. 매분 도는 기존 워커가 처리하므로
알림이 생긴 뒤 **최대 1분 안**에 Slack 에 올라간다. 버튼을 누른 결과는 그 자리에서 바로 메시지에 반영된다.

## 아직 안 하는 것 (설계서 v0.1 의 3·4단계)

- Slack 채널 메시지·사진을 ERP 로 가져오기(Events API)
- 슬래시 명령(`/erp 현황`)
- K-BRAIN 제안 승인 — 제안은 `AssistantProposalService` 가 미리보기 토큰·버전·15분 만료로 지키고 있어,
  Slack 승인을 붙이려면 그 규칙을 그대로 쓰는 별도 설계가 필요하다.
