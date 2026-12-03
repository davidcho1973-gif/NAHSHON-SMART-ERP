<?php

namespace Tests\Feature;

use App\Models\CommunicationMessage;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\Employee;
use App\Models\IntelligentDocument;
use App\Models\Site;
use App\Models\User;
use App\Models\WbsItem;
use App\Services\Communication\ChatAssistant;
use App\Services\Communication\CommunicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChatAssistantOpenAiTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Site $site;

    private User $actor;

    private CommunicationRoom $room;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openai.api_key' => 'synthetic-chat-key', 'services.anthropic.api_key' => '',
            'ai_assistant.enabled' => true, 'ai_assistant.user_daily_requests' => 20,
            'ai_assistant.company_daily_requests' => 200, 'ai_assistant.max_output_tokens' => 4096]);
        Http::preventStrayRequests();
        $this->company = Company::create(['code' => 'CHAT-GPT', 'name' => 'Chat fixture', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $this->company->id, 'code' => 'CHAT-GPT', 'name' => 'Fixture site', 'status' => 'active']);
        $employee = Employee::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'name' => 'Fixture foreman', 'employment_status' => 'active']);
        $this->actor = User::factory()->create(['employee_id' => $employee->id, 'access_role' => 'foreman',
            'access_scope' => 'site', 'allowed_company_id' => $this->company->id,
            'allowed_site_id' => $this->site->id, 'account_status' => 'active']);
        $this->room = CommunicationRoom::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'type' => CommunicationRoom::TYPE_GROUP, 'name' => 'Fixture group', 'status' => 'active']);
        app(CommunicationService::class)->addMember($this->room, $this->actor, 'owner');
    }

    private function message(string $body, ?int $parent = null): CommunicationMessage
    {
        return CommunicationMessage::create(['communication_room_id' => $this->room->id,
            'company_id' => $this->company->id, 'site_id' => $this->room->site_id,
            'sender_user_id' => $this->actor->id, 'sender_employee_id' => $this->actor->employee_id,
            'kind' => CommunicationMessage::KIND_MESSAGE, 'body' => $body, 'status' => 'active', 'parent_id' => $parent]);
    }

    private function text(string $text): array
    {
        return ['status' => 'completed', 'output' => [['type' => 'message', 'role' => 'assistant',
            'content' => [['type' => 'output_text', 'text' => $text]]]]];
    }

    private function tool(string $name, array $arguments, string $callId = 'call_fixture'): array
    {
        return ['status' => 'completed', 'output' => [['type' => 'function_call', 'call_id' => $callId,
            'name' => $name, 'arguments' => json_encode((object) $arguments, JSON_UNESCAPED_UNICODE)]]];
    }

    private function requestBodies(): string
    {
        return Http::recorded()->map(fn (array $record): string => $record[0]->body())->implode("\n");
    }

    private function document(): IntelligentDocument
    {
        return IntelligentDocument::create(['uuid' => (string) Str::uuid(), 'company_id' => $this->company->id,
            'site_id' => $this->site->id, 'source' => 'upload', 'disk' => 'local',
            'file_path' => 'synthetic/not-a-public-link.pdf', 'original_file_name' => 'valve-spec.pdf',
            'stored_file_name' => 'valve-spec.pdf', 'mime_type' => 'application/pdf', 'extension' => 'pdf',
            'file_size' => 100, 'sha256' => hash('sha256', 'synthetic valve specification'),
            'owner_user_id' => $this->actor->id, 'access_level' => 'site', 'confidentiality' => 'internal',
            'title' => '밸브 설치 시방', 'document_type' => 'specification', 'status' => 'received', 'ai_status' => 'ready',
            'search_text' => '밸브 설치 VALVE-SOURCE-EXCERPT', 'extracted_text' => '밸브 설치 VALVE-SOURCE-EXCERPT']);
    }

    public function test_role_help_and_general_questions_work_in_a_group_without_a_site(): void
    {
        $this->room->update(['site_id' => null]);
        WbsItem::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'project_code' => 'CHAT-PRIVATE-P', 'wbs_code' => 'CHAT-PRIVATE-1', 'name' => 'UNREQUESTED-SITE-FACT', 'progress' => 73]);
        Http::fake(['*api.openai.com/v1/responses' => Http::response($this->text('질문에 답하고 허용된 업무 자료를 찾는 것을 도와드립니다.'))]);
        foreach (['@AI 너는 어떤 일을 할 수 있어?', '@AI 거래처에 보낼 정중한 영어 인사말을 알려줘'] as $question) {
            $reply = app(ChatAssistant::class)->answer($this->message($question));
            $this->assertNotNull($reply);
            $this->assertStringContainsString('도와드립니다', $reply->body);
            $this->assertStringNotContainsString('/attendance-app/ask', $reply->body);
        }
        Http::assertSentCount(2);
        $this->assertStringNotContainsString('UNREQUESTED-SITE-FACT', $this->requestBodies());
        $this->assertSame('foreman', $this->actor->fresh()->access_role);
    }

    public function test_document_search_then_read_returns_verified_citations_and_original_text(): void
    {
        $this->actor->update(['access_role' => 'site_manager']);
        $doc = $this->document();
        Http::fake(['*api.openai.com/v1/responses' => Http::sequence()
            ->push($this->tool('document_search', ['query' => '밸브'], 'call_find'))
            ->push($this->tool('document_read', ['id' => $doc->id], 'call_read'))
            ->push($this->text('밸브 설치 시방에서 확인했습니다.'))]);
        $reply = app(ChatAssistant::class)->answer($this->message('@AI 밸브 도면과 시방을 찾아 내용을 알려줘'));
        $this->assertNotNull($reply);
        Http::assertSentCount(3);
        $this->assertStringContainsString('VALVE-SOURCE-EXCERPT', $this->requestBodies());
        $sources = collect($reply->payload['sources'] ?? []);
        $this->assertContains('doc:'.$doc->id, $sources->pluck('id')->all());
        $source = $sources->firstWhere('id', 'doc:'.$doc->id);
        $this->assertNotEmpty($source['url']);
        $this->assertStringNotContainsString('synthetic/not-a-public-link.pdf', $source['url']);
        $this->assertSame('ready', $doc->fresh()->ai_status);
        $this->assertDatabaseCount('ai_assistant_requests', 3);
    }

    public function test_long_korean_document_reads_keep_a_single_excerpt_within_the_provider_budget(): void
    {
        config(['ai_assistant.max_input_bytes' => 131072]);
        $this->actor->update(['access_role' => 'site_manager']);
        $doc = $this->document();
        $doc->update(['extracted_text' => str_repeat('밸브 설치 기준을 확인합니다. ', 1500).'검수기준 LONG-KOREAN-RESULT 75도.']);
        Http::fake(['*api.openai.com/v1/responses' => Http::sequence()
            ->push($this->tool('document_search', ['query' => '밸브'], 'find_long'))
            ->push($this->tool('document_read', ['id' => $doc->id, 'query' => '검수기준'], 'read_long'))
            ->push($this->text('검수기준은 75도입니다. [doc:'.$doc->id.']'))]);
        $reply = app(ChatAssistant::class)->answer($this->message('@AI 밸브 검수기준을 확인해줘'));
        $this->assertStringContainsString('75도', $reply->body);
        Http::assertSentCount(3);
        $last = Http::recorded()->last()[0];
        $this->assertStringContainsString('LONG-KOREAN-RESULT', $last->body());
        foreach (Http::recorded() as [$request]) {
            $this->assertLessThan(131072, strlen($request->body()));
        }
    }

    public function test_personal_assistant_answers_without_a_mention_and_keeps_authorized_financial_sources_private(): void
    {
        $this->actor->update(['access_role' => 'admin']);
        $this->room->update(['type' => CommunicationRoom::TYPE_ASSISTANT, 'created_by_id' => $this->actor->id, 'site_id' => null]);
        $doc = $this->document();
        $doc->update(['access_level' => 'private', 'confidentiality' => 'confidential', 'document_type' => 'invoice',
            'title' => '본인 영수증', 'summary' => '합계 $123', 'search_text' => '본인 영수증 $123', 'extracted_text' => '합계 $123']);
        Http::fake(['*api.openai.com/v1/responses' => Http::sequence()
            ->push($this->tool('document_read', ['id' => $doc->id], 'read_private'))
            ->push($this->text('영수증 합계는 $123입니다. [doc:'.$doc->id.']'))]);
        $question = $this->message('내 영수증 금액을 알려줘');
        $reply = app(ChatAssistant::class)->answer($question);
        $this->assertStringContainsString('$123', $reply->body);
        $this->assertArrayHasKey($this->actor->id, $reply->payload['reader_access']);
        $this->assertCount(1, $reply->payload['reader_access']);
        $this->assertContains('doc:'.$doc->id, array_column($reply->payload['sources'], 'id'));
        Http::assertSentCount(2);
    }

    public function test_current_room_file_can_be_found_without_republishing_it_to_the_document_hub(): void
    {
        $original = $this->message('밸브 도면을 첨부했습니다.');
        $file = CommunicationMessageFile::create(['communication_message_id' => $original->id,
            'disk' => 'local', 'path' => 'private-secret-storage-key/valve.pdf', 'original_name' => '밸브 도면.pdf',
            'mime_type' => 'application/pdf', 'extension' => 'pdf', 'file_size' => 100, 'kind' => 'document']);
        Http::fake(['*api.openai.com/v1/responses' => Http::sequence()
            ->push($this->tool('room_files', ['query' => '밸브']))
            ->push($this->text('이 대화에 올린 밸브 도면입니다.'))]);
        $reply = app(ChatAssistant::class)->answer($this->message('@AI 여기 올린 밸브 도면 파일 찾아줘'));
        $this->assertNotNull($reply);
        $source = collect($reply->payload['sources'] ?? [])->firstWhere('id', 'file:'.$file->id);
        $this->assertNotNull($source);
        $this->assertSame(route('communication.file', [$this->room, $file], false), $source['url']);
        $this->assertStringNotContainsString('private-secret-storage-key', $this->requestBodies());
        $this->assertDatabaseCount('intelligent_documents', 0);
        Http::assertSentCount(2);
    }

    public function test_a_follow_up_can_retrieve_the_current_thread_without_other_room_history(): void
    {
        $prior = $this->message('밸브는 목요일 입고 예정입니다. CURRENT-ROOM-DELIVERY');
        $elsewhere = $this->room->replicate();
        $elsewhere->name = 'Other private room';
        $elsewhere->save();
        CommunicationMessage::create(['communication_room_id' => $elsewhere->id, 'company_id' => $this->company->id,
            'sender_user_id' => $this->actor->id, 'kind' => 'text', 'body' => 'OTHER-ROOM-SECRET', 'status' => 'active']);
        Http::fake(['*api.openai.com/v1/responses' => Http::sequence()
            ->push($this->tool('room_history', ['query' => '밸브']))
            ->push($this->text('말씀하신 목요일 입고 후 수량과 상태를 확인하세요.'))]);
        $question = $this->message('@AI 그러면 입고 후 무엇부터 하면 되지?', $prior->id);
        $reply = app(ChatAssistant::class)->answer($question);
        $this->assertNotNull($reply);
        $this->assertSame($prior->id, $reply->parent_id);
        $this->assertStringContainsString('CURRENT-ROOM-DELIVERY', $this->requestBodies());
        $this->assertStringNotContainsString('OTHER-ROOM-SECRET', $this->requestBodies());
        Http::assertSentCount(2);
    }

    public function test_unknown_mutation_tool_cannot_change_business_records(): void
    {
        $work = WbsItem::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'project_code' => 'CHAT-P', 'wbs_code' => 'CHAT-1', 'name' => '배관 설치', 'progress' => 25]);
        $before = DB::table('ops_intake_items')->count();
        Http::fake(['*api.openai.com/v1/responses' => Http::sequence()
            ->push($this->tool('update_wbs', ['id' => $work->id, 'progress' => 100]))
            ->push($this->text('조회만 할 수 있으므로 공정은 변경하지 않았습니다.'))]);
        $reply = app(ChatAssistant::class)->answer($this->message('@AI 배관 설치 완료 처리해줘'));
        $this->assertNotNull($reply);
        $this->assertSame(25.0, (float) $work->fresh()->progress);
        $this->assertSame($before, DB::table('ops_intake_items')->count());
        $this->assertStringContainsString('function_call_output', $this->requestBodies());
        Http::assertSentCount(2);
    }

    public function test_provider_failure_leaves_one_useful_reply_without_exposing_error_contents(): void
    {
        Http::fake(['*api.openai.com/v1/responses' => Http::response(['error' => ['message' => 'synthetic-private-provider-token']], 503)]);
        $question = $this->message('@AI 어떻게 도와줄 수 있어?');
        $reply = app(ChatAssistant::class)->answer($question);
        $this->assertNotNull($reply);
        $this->assertMatchesRegularExpression('/다시|잠시|지금|요청/u', $reply->body);
        $this->assertStringNotContainsString('synthetic-private-provider-token', $reply->body);
        $this->assertNull(app(ChatAssistant::class)->answer($question->fresh()));
        Http::assertSentCount(1);
        $this->assertDatabaseHas('ai_assistant_requests', ['feature' => 'chat_ask', 'status' => 'failed']);
    }

    public function test_general_capability_explanation_can_mention_cost_and_claim_work_without_exposing_amounts(): void
    {
        $answer = '도면과 대화를 찾아 공정, 구매, 비용, 기성 업무를 이해하고 정리하는 것을 도와드립니다.';
        Http::fake(['*api.openai.com/v1/responses' => Http::response($this->text($answer))]);
        $reply = app(ChatAssistant::class)->answer($this->message('@AI 너는 어떤 일을 도와줄 수 있어?'));
        $this->assertSame($answer, $reply?->body);
        $this->assertStringNotContainsString('/attendance-app/ask', $reply->body);
        Http::assertSentCount(1);
    }

    public function test_each_tool_round_uses_a_budget_reservation_before_another_provider_call(): void
    {
        config(['ai_assistant.user_daily_requests' => 1]);
        Http::fake(['*api.openai.com/v1/responses' => Http::response($this->tool('room_files', []))]);
        $reply = app(ChatAssistant::class)->answer($this->message('@AI 여기 올린 자료를 찾아줘'));
        $this->assertNotNull($reply);
        $this->assertStringContainsString('한도', $reply->body);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('ai_assistant_requests', 1);
    }

    public function test_repeated_tool_requests_are_bounded_and_do_not_start_background_work(): void
    {
        $calls = 0;
        $before = DB::table('jobs')->count();
        Http::fake(['*api.openai.com/v1/responses' => function () use (&$calls) {
            return Http::response($this->tool('room_files', [], 'call_repeat_'.++$calls));
        }]);
        $reply = app(ChatAssistant::class)->answer($this->message('@AI 계속 자료를 찾아줘'));
        $this->assertNotNull($reply);
        $this->assertSame(4, $calls);
        $this->assertSame($calls, DB::table('ai_assistant_requests')->count());
        $this->assertSame($before, DB::table('jobs')->count());
    }

    public function test_document_access_changed_during_generation_withholds_answer_and_citations(): void
    {
        $doc = $this->document();
        $calls = 0;
        Http::fake(['*api.openai.com/v1/responses' => function () use (&$calls, $doc) {
            if (++$calls === 1) {
                return Http::response($this->tool('document_read', ['id' => $doc->id]));
            }
            $doc->update(['access_level' => 'private']);

            return Http::response($this->text('WITHHOLD-REVOKED-DOCUMENT'));
        }]);
        $reply = app(ChatAssistant::class)->answer($this->message('@AI 밸브 시방 내용을 알려줘'));
        $this->assertNotSame('WITHHOLD-REVOKED-DOCUMENT', $reply?->body);
        $this->assertDatabaseMissing('communication_messages', ['body' => 'WITHHOLD-REVOKED-DOCUMENT']);
        $this->assertNotContains('doc:'.$doc->id, array_column($reply?->payload['sources'] ?? [], 'id'));
        Http::assertSentCount(2);
    }
}
