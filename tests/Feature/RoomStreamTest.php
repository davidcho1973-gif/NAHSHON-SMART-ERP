<?php

namespace Tests\Feature;

use App\Models\CommunicationMessage;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\Employee;
use App\Models\IntelligentDocument;
use App\Models\MobileExpense;
use App\Models\Site;
use App\Models\User;
use App\Services\Communication\ChatAssistant;
use App\Services\Communication\ChatDocumentReplyConnector;
use App\Services\Communication\CommunicationService;
use App\Services\Communication\DecisionReplyConnector;
use App\Services\Communication\MessageSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 새로고침 없이 대화가 흐른다.
 *
 * 새로고침해야 새 글이 보이는 대화창은 대화창이 아니다. 그렇다고 방 전체를 몇 초마다
 * 다시 내려받으면 현장 통신망과 요금이 함께 죽는다 — 마지막으로 받은 번호 이후만 준다.
 *
 * 폴링 간격을 서버가 정하는 것도 여기서 지킨다. 화면에 3초를 박아 두면 조용한 방까지
 * 3초마다 두드리고, 앱이 잠들 수 있는 배포에서는 그것이 곧 요금이다.
 */
class RoomStreamTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Site $site;

    private Employee $employee;

    private User $user;

    private CommunicationRoom $room;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['code' => 'STREAM-CO', 'name' => 'Stream Co', 'status' => 'active']);
        $this->site = Site::create([
            'company_id' => $this->company->id, 'code' => 'STREAM-SITE', 'name' => '현장', 'status' => 'active',
        ]);
        $this->employee = Employee::create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'first_name' => 'Kim', 'last_name' => 'Stream',
            'email' => 'stream@example.com', 'employment_status' => 'active',
        ]);
        $this->user = User::factory()->create([
            'employee_id' => $this->employee->id, 'access_role' => 'foreman', 'access_scope' => 'self', 'account_status' => 'active',
        ]);
        $this->room = CommunicationRoom::query()->create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'type' => CommunicationRoom::TYPE_SITE_CHAT, 'name' => '현장 채팅방', 'status' => 'active',
        ]);
        app(CommunicationService::class)->ensureRoomMember($this->room, $this->employee);
    }

    private function say(string $body): CommunicationMessage
    {
        return CommunicationMessage::query()->create([
            'communication_room_id' => $this->room->id,
            'sender_employee_id' => $this->employee->id,
            'kind' => CommunicationMessage::KIND_MESSAGE,
            'body' => $body,
            'status' => 'active',
        ]);
    }

    private function stream(int $after)
    {
        return $this->actingAsPersonalAppUser($this->user)
            ->getJson(route('communication.stream', ['room' => $this->room, 'after' => $after]));
    }

    public function test_deleted_source_retracts_ai_content_but_preserves_the_audit_record(): void
    {
        $parent = $this->say('원문');
        $reply = CommunicationMessage::create(['communication_room_id' => $this->room->id, 'parent_id' => $parent->id,
            'kind' => 'system', 'status' => 'active', 'body' => 'Sensitive receipt analysis', 'payload' => ['bot' => 'chat_document_reply']]);
        $first = $this->stream(0)->assertOk()->json();
        $this->travel(3)->seconds();
        app(CommunicationService::class)->removeMessage($this->user, $parent);
        $delta = $this->getJson(route('communication.stream', ['room' => $this->room, 'after' => $reply->id, 'changed' => $first['cursor']]))->assertOk();
        $row = collect($delta->json('messages'))->firstWhere('id', $reply->id);
        $this->assertTrue($row['removed']);
        $this->assertTrue($row['sourceWithdrawn']);
        $this->assertStringNotContainsString('Sensitive', $row['body']);
        $this->assertSame('Sensitive receipt analysis', $reply->fresh()->body);
        $this->assertSame([], $row['files']);
        $this->assertSame([], app(MessageSearch::class)->search($this->user, 'Sensitive', $this->room));
        $this->assertStringNotContainsString('Sensitive', $reply->fresh()->visibleBody());
    }

    public function test_file_only_parent_context_is_available_outside_the_current_page(): void
    {
        $parent = $this->say('');
        CommunicationMessageFile::create(['communication_message_id' => $parent->id, 'original_name' => 'receipt.pdf', 'kind' => 'document']);
        $reply = CommunicationMessage::create(['communication_room_id' => $this->room->id, 'parent_id' => $parent->id,
            'kind' => 'system', 'status' => 'active', 'body' => '분석', 'payload' => ['bot' => 'chat_document_reply']]);
        $this->stream($parent->id)->assertOk()->assertJsonPath('messages.0.parentContext.fileNames.0', 'receipt.pdf');
    }

    public function test_document_summary_uses_live_expense_status_and_keeps_decision_snapshot(): void
    {
        $parent = $this->say('영수증');
        $document = IntelligentDocument::create(['uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id, 'site_id' => $this->site->id, 'source' => 'chat', 'disk' => 'local',
            'file_path' => 'receipt.pdf', 'original_file_name' => 'receipt.pdf', 'stored_file_name' => 'receipt.pdf',
            'mime_type' => 'application/pdf', 'extension' => 'pdf', 'file_size' => 100, 'sha256' => hash('sha256', 'test'),
            'title' => 'Receipt', 'document_type' => 'receipt', 'received_at' => now(), 'ai_status' => 'ready', 'access_level' => 'company']);
        CommunicationMessageFile::create(['communication_message_id' => $parent->id, 'intelligent_document_id' => $document->id,
            'original_name' => 'receipt.pdf', 'kind' => 'document']);
        $expense = MobileExpense::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'employee_id' => $this->employee->id, 'payment_type' => 'corporate', 'category' => 'Material', 'description' => 'Receipt',
            'amount' => 83.60, 'expense_date' => now()->toDateString(), 'status' => 'pending', 'source_ref' => 'document:'.$document->id]);
        app(ChatDocumentReplyConnector::class)->sync($document);
        $bot = CommunicationMessage::where('parent_id', $parent->id)->sole();
        $this->assertStringContainsString('승인대기', $bot->body);
        $first = $this->stream(0)->assertOk()->json();
        $this->travel(3)->seconds();
        $expense->update(['status' => 'approved', 'reviewed_by_user_id' => $this->user->id, 'reviewed_at' => now()]);
        app(DecisionReplyConnector::class)->expenseDecided($expense);
        app(DecisionReplyConnector::class)->expenseDecided($expense);
        $decision = CommunicationMessage::where('payload->bot', 'decision_reply')->sole();
        $this->assertSame($this->user->name, $decision->payload['decision_audit']['actor_name']);
        $delta = $this->getJson(route('communication.stream', ['room' => $this->room, 'after' => $bot->id, 'changed' => $first['cursor']]))->assertOk();
        $row = collect($delta->json('messages'))->firstWhere('id', $bot->id);
        $this->assertSame('ERP 승인 완료', $row['recordStatus']);
        $this->assertStringContainsString($this->user->name, $row['recordAudit']);
        $this->assertStringContainsString('승인완료', $row['body']);
        $this->assertStringNotContainsString('승인대기', $row['body']);
        $this->assertStringContainsString('승인대기', $bot->fresh()->body);
        $expense->update(['status' => 'paid', 'paid_at' => now(), 'paid_by_user_id' => $this->user->id]);
        $rows = collect($this->stream(0)->assertOk()->json('messages'));
        $this->assertSame('ERP 지급 완료', $rows->firstWhere('id', $decision->id)['recordStatus']);
        $this->assertStringContainsString('처리 당시 기록', $rows->firstWhere('id', $decision->id)['body']);
    }

    public function test_only_what_arrived_after_the_last_one_comes_back(): void
    {
        $first = $this->say('첫 번째');
        $second = $this->say('두 번째');

        $response = $this->stream($first->id)->assertOk();

        $this->assertCount(1, $response->json('messages'), '이미 본 글까지 다시 내려왔습니다 — 통신망과 요금이 함께 샙니다.');
        $this->assertSame('두 번째', $response->json('messages.0.body'));
        $this->assertSame($second->id, $response->json('lastId'));
    }

    public function test_nothing_new_returns_an_empty_list_not_an_error(): void
    {
        $only = $this->say('하나뿐');

        $response = $this->stream($only->id)->assertOk();

        $this->assertSame([], $response->json('messages'));
        $this->assertSame($only->id, $response->json('lastId'), '새 글이 없다고 커서가 0으로 되돌아가면 전부 다시 내려옵니다.');
    }

    public function test_the_server_decides_how_soon_to_ask_again(): void
    {
        // 방금 대화가 오갔으면 빨리, 조용하면 천천히 — 화면이 정하지 않는다.
        $message = $this->say('방금 왔다');
        $hot = $this->stream(0)->assertOk()->json('nextPollMs');
        $this->assertSame(8000, $hot);

        // 오래 조용한 방은 간격이 길어져야 한다.
        $this->room->update(['last_message_at' => now()->subHours(6)]);
        $cold = $this->stream($message->id)->assertOk()->json('nextPollMs');

        $this->assertGreaterThan($hot, $cold, '조용한 방까지 3초마다 두드리면 그대로 요금이 됩니다.');
    }

    public function test_attachments_come_with_the_message_so_photos_appear_live(): void
    {
        $message = $this->say('영수증입니다');
        CommunicationMessageFile::query()->create([
            'communication_message_id' => $message->id,
            'disk' => 'local',
            'path' => 'document-intelligence/inbox/x/receipt.jpg',
            'original_name' => 'receipt.jpg',
            'kind' => CommunicationMessageFile::KIND_IMAGE,
            'file_size' => 2048,
        ]);

        $file = $this->stream(0)->assertOk()->json('messages.0.files.0');

        $this->assertSame('receipt.jpg', $file['name']);
        $this->assertTrue($file['isImage']);
        $this->assertNotNull($file['url']);
    }

    public function test_receiving_the_messages_counts_as_reading_them(): void
    {
        // 화면에 떠 있는데 안 읽음으로 남으면 미읽음 숫자가 영원히 줄지 않는다.
        $this->say('읽음 처리되어야 한다');

        $this->stream(0)->assertOk();

        $this->assertSame(0, app(CommunicationService::class)->unreadCountsForUser($this->user)[$this->room->id] ?? 0);
    }

    public function test_someone_outside_the_room_cannot_listen_in(): void
    {
        $this->say('현장 내부 이야기');
        $outsider = User::factory()->create(['access_role' => 'foreman', 'access_scope' => 'self', 'account_status' => 'active']);

        $this->actingAsPersonalAppUser($outsider)
            ->getJson(route('communication.stream', ['room' => $this->room, 'after' => 0]))
            ->assertForbidden();
    }

    public function test_assistant_sources_preserve_plain_titles_and_only_link_authorized_relative_routes(): void
    {
        $message = $this->say('근거를 확인했습니다.');
        $title = '<img src=x onerror="alert(1)"> 도면 & 시방';
        $message->update(['kind' => CommunicationMessage::KIND_SYSTEM, 'payload' => [
            'bot' => ChatAssistant::BOT_MARKER, 'assistant_provider' => 'openai', 'sources' => [
                ['id' => 'doc:1', 'title' => $title, 'url' => '/document-hub/documents/1/preview', 'can_open' => true],
                ['id' => 'file:2', 'title' => '첨부', 'url' => '/attendance-app/messages/1/files/2', 'can_open' => true],
                ['id' => 'message:3', 'title' => '대화', 'url' => '/attendance-app/messages/1?focus=3', 'can_open' => true],
                ['id' => 'erp:4', 'title' => '공정', 'url' => '/attendance-app/messages/1', 'can_open' => true],
                ['id' => 'doc:5', 'title' => '외부', 'url' => 'https://outside.example/steal', 'can_open' => true],
                ['id' => 'doc:6', 'title' => '외부 호스트', 'url' => '//outside.example/steal', 'can_open' => true],
                ['id' => 'doc:7', 'title' => '실행 금지', 'url' => 'javascript:alert(1)', 'can_open' => true],
                ['id' => 'doc:8', 'title' => '열람 불가', 'url' => '/document-hub/documents/8/preview', 'can_open' => false],
                ['id' => 'doc:9', 'title' => '허용되지 않은 경로', 'url' => '/logout', 'can_open' => true],
                ['id' => 'doc:10', 'title' => '쿼리 삽입', 'url' => '/document-hub/documents/10/preview?return_to=https://outside.example', 'can_open' => true],
                ['id' => '<script>', 'title' => '잘못된 식별자', 'url' => '/attendance-app/messages/1', 'can_open' => true],
                'not a source',
            ],
        ]]);
        $sources = collect($this->stream(0)->assertOk()->json('messages.0.sources'))->keyBy('id');
        $this->assertCount(10, $sources);
        $this->assertSame($title, $sources['doc:1']['title'], 'JSON carries plain text; the renderer must escape it.');
        $this->assertSame('/document-hub/documents/1/preview', $sources['doc:1']['url']);
        $this->assertSame('/attendance-app/messages/1/files/2', $sources['file:2']['url']);
        $this->assertSame('/attendance-app/messages/1?focus=3', $sources['message:3']['url']);
        $this->assertSame('/attendance-app/messages/1', $sources['erp:4']['url']);
        foreach ([5, 6, 7, 8, 9, 10] as $id) {
            $this->assertNull($sources['doc:'.$id]['url']);
        }
    }

    public function test_deleted_and_nonassistant_messages_do_not_publish_source_payloads(): void
    {
        $source = ['id' => 'doc:1', 'title' => 'Hidden evidence', 'url' => '/document-hub/documents/1/preview', 'can_open' => true];
        $plain = $this->say('보통 메시지');
        $plain->update(['payload' => ['sources' => [$source]]]);
        $old = $this->say('예전 답변');
        $old->update(['kind' => CommunicationMessage::KIND_SYSTEM,
            'payload' => ['bot' => ChatAssistant::BOT_MARKER, 'sources' => [$source]]]);
        $removed = $this->say('삭제할 AI 답변');
        $removed->update(['kind' => CommunicationMessage::KIND_SYSTEM, 'removed_at' => now(),
            'payload' => ['bot' => ChatAssistant::BOT_MARKER, 'assistant_provider' => 'openai', 'sources' => [$source]]]);
        $rows = collect($this->stream(0)->assertOk()->json('messages'))->keyBy('id');
        foreach ([$plain, $old, $removed] as $message) {
            $this->assertSame([], $rows[$message->id]['sources']);
        }
        $this->assertStringNotContainsString('Hidden evidence', json_encode($rows));
    }
}
