# ERP 업무 비서

개인 AI 화면은 `/attendance-app/ai`, 현장별 화면은 `/attendance-app/sites/{site}/ai`다. 본인의 이메일·비밀번호 또는 Google 계정으로 로그인한다.

## 사용 흐름

1. **통합 물어보기**에서 문서·대화·현장 자료를 질문한다. 답변은 현재 사용자에게 허용된 출처를 표시한다. 분석 전 파일은 등록 상태와 파일명만 확인한다.
2. **업무 초안·자료**를 열어 회사·현장을 선택한다. 보고서 조회와 엑셀 내보내기는 기존 권한을 따른다.
3. **문서함·파일 등록**은 기존 개인 문서 화면을 새 창으로 연다. 채팅이나 작성 중인 초안은 유지된다. 파일 등록과 내용 분석 완료는 서로 다른 상태다.
4. **변경 미리보기**에서 할 일, 일일 계획·보고, 검토 대기 경비, 기술 문서 분류 중 작업을 선택하고 내용을 적는다. **입력 내용 제안**은 OpenAI가 빈 필드를 채우도록 요청한다. 문서 ID만 입력했다고 첨부를 자동으로 읽거나 OCR하지 않는다.
5. 사람이 필드를 확인하고 **변경안 만들기 → 승인 후 반영**을 수행한다. 모델 출력만으로 ERP 기록을 확정하지 않는다. 지급·발주·급여 승인·외부 메시지 발송은 이 비서의 실행 도구가 아니다.

대화상자를 닫거나 Escape를 눌러도 같은 페이지에 머무는 동안 폼 입력은 유지된다. 페이지 이동/새로고침까지 미저장 입력을 보장하는 기능은 아니다.

## 연결 방식

이 기능은 ERP에 포함된 **OpenAI API 업무 비서**다. Codex 데스크톱, Dots, ChatGPT 구독 세션 또는 개인 ChatGPT 대화 내역을 임베드하는 기능이 아니다. API 사용량은 서버에 연결된 OpenAI 계정에 기록된다.

개인 질문마다 `AssistantMcpClient`가 Laravel MCP `AssistantReadServer`에 `initialize`, `notifications/initialized`, `tools/list`, `tools/call` JSON-RPC 메시지를 전달한다. 프로토콜은 `2025-11-25`, 전송은 같은 서버 프로세스 안의 `AssistantTransport`다. MCP는 [사용자 정의 전송](https://modelcontextprotocol.io/specification/2025-11-25/basic/transports)을 허용한다. OpenAI에는 발견한 도구를 function calling으로 제공하고 ERP 백엔드가 MCP 호출 결과를 반환한다. 이는 OpenAI가 원격 MCP URL을 직접 호출하는 방식과 다르다.

도구 목록과 조회·권한·출처 규칙은 기존 `ChatKnowledgeTools` 한 곳을 재사용한다. 조회 도구는 `document_search`, `document_read`, `room_files`, `room_history`, `conversation_search`, `erp_lookup`이다. 서버는 질문의 개인 방과 소유자에 고정되며 모델이 사용자·회사 권한을 지정할 수 없다. 기존 공유 채팅은 종전의 전체 참여자 권한 검사를 유지한다. 별도 `/mcp/erp` OAuth 서버와 CAD 연결의 활성화·허용 사용자·클라이언트 설정을 변경하지 않는다.

## 운영 설정과 확인

- `OPENAI_API_KEY`: 기존 서버 키를 재사용한다. 브라우저나 저장소에 노출하지 않는다.
- `OPENAI_CHAT_MODEL`: 기존 개인 채팅 모델을 초안 제안에도 사용한다.
- `AI_ASSISTANT_ENABLED=true`: 기존 요청·토큰 예산을 적용한다.
- `AI_ASSISTANT_MUTATIONS_ENABLED=true`: 초안 필드 제안과 사람이 승인한 변경안 반영을 사용하려면 **해당 배포 환경에서** 필요하다. 기본값은 `false`이고, 꺼져 있으면 화면에 비활성 상태를 표시한다. 배포 자체가 이 설정을 켜지는 않는다.
- 정기 확인과 문서 분석 큐 설정은 별도다. 이 변경으로 활성화하지 않는다.

배포 후 나손 환경에서 본인 계정으로 로그인하여 개인 AI 질문의 실제 응답·출처, 초안 필드 제안과 미리보기를 확인한다. 합성 요청과 운영 문서를 구분하며, 시험을 위해 실제 원장을 확정하거나 다른 사용자 방에 메시지를 보내지 않는다. 코드/모의 API 검사 통과, 배포 완료, 실제 OpenAI 요청 성공은 각각 증거를 남긴다.

회귀검사: `AssistantMcpChatTest`, `ChatAssistantWorkspaceUiTest`, `AssistantDraftSuggestionTest`, 기존 개인/공유 AI·권한·제안 검사 및 `tests/js/assistant-workspace-dialog.test.cjs`. 같은 체크아웃의 `Storage::fake`는 DB를 나누어도 파일 경로를 공유하므로 PHP 스위트를 동시에 실행하지 않는다.
