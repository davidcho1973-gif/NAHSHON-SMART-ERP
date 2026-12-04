<?php

namespace Tests\Feature;

use App\Models\CommunicationMessage;
use App\Models\CommunicationRoom;
use App\Models\CommunicationRoomMember;
use App\Models\Company;
use App\Models\DocumentActionItem;
use App\Models\DocumentQuestion;
use App\Models\Employee;
use App\Models\IntelligentDocument;
use App\Models\KnowledgeFact;
use App\Models\Site;
use App\Models\User;
use App\Models\WbsItem;
use App\Services\Communication\ChatAssistant;
use App\Services\Communication\CommunicationService;
use App\Services\Documents\DocumentAsk;
use App\Services\Mail\MailAiModelPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChatAssistantPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Site $site;

    private CommunicationRoom $room;

    private User $asker;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.anthropic.api_key' => 'synthetic-test-key', 'ai_assistant.enabled' => true]);
        config(['services.openai.api_key' => 'synthetic-test-key', 'services.openai.endpoint' => 'https://api.openai.com']);
        $this->mock(MailAiModelPolicy::class)->shouldReceive('model')->andReturn('gpt-test');
        Http::preventStrayRequests();
        $this->company = Company::create(['code' => 'PRIVATE', 'name' => 'Private fixture', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $this->company->id, 'code' => 'PRIVATE-SITE', 'name' => 'Private site', 'status' => 'active']);
        $this->room = CommunicationRoom::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'type' => CommunicationRoom::TYPE_SITE_CHAT, 'name' => 'Site room', 'status' => 'active']);
        $this->asker = $this->user($this->company, 'site_manager');
        $this->user($this->company, 'worker');
    }

    private function user(Company $company, string $role, bool $join = true): User
    {
        $employee = Employee::create(['company_id' => $company->id, 'site_id' => $this->site->id,
            'name' => 'Audience fixture', 'employment_status' => 'active']);
        $user = User::factory()->create(['employee_id' => $employee->id, 'account_status' => 'active',
            'access_role' => $role, 'access_scope' => 'site', 'allowed_company_id' => $company->id, 'allowed_site_id' => $this->site->id]);
        if ($join) {
            app(CommunicationService::class)->ensureRoomMember($this->room, $employee);
        }

        return $user;
    }

    private function question(string $body = '@AI 배관 공정 진행률 알려줘'): CommunicationMessage
    {
        return CommunicationMessage::create(['communication_room_id' => $this->room->id, 'company_id' => $this->company->id,
            'site_id' => $this->site->id, 'sender_user_id' => $this->asker->id, 'sender_employee_id' => $this->asker->employee_id,
            'kind' => CommunicationMessage::KIND_MESSAGE, 'body' => $body, 'status' => 'active']);
    }

    private function privateSource(): IntelligentDocument
    {
        $doc = IntelligentDocument::create(['uuid' => (string) Str::uuid(), 'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'owner_user_id' => $this->asker->id, 'access_level' => 'private',
            'source' => 'dropzone', 'disk' => 'local', 'file_path' => 'docs/private.pdf', 'original_file_name' => 'private.pdf',
            'stored_file_name' => 'private.pdf', 'mime_type' => 'application/pdf', 'extension' => 'pdf', 'file_size' => 100,
            'sha256' => hash('sha256', 'private fixture'), 'title' => '배관 공정 시방 PRIVATE-DOC', 'document_type' => 'specification',
            'confidentiality' => 'internal', 'status' => 'received', 'ai_status' => 'ready', 'search_text' => '배관 공정 PRIVATE-EXCERPT']);
        KnowledgeFact::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'intelligent_document_id' => $doc->id, 'document_type' => 'specification',
            'doc_title' => $doc->title, 'fact' => '배관 공정 PRIVATE-KNOWLEDGE']);

        return $doc;
    }

    private function textResponse(string $text): array
    {
        return ['status' => 'completed', 'output' => [['type' => 'message', 'role' => 'assistant',
            'content' => [['type' => 'output_text', 'text' => $text]]]]];
    }

    private function fake(): void
    {
        Http::fake(['*api.openai.com/v1/responses' => Http::response($this->textResponse('일반적인 업무 안내입니다.'))]);
    }

    private function fakeTool(string $name, array $arguments, string $answer = '자료의 열람 범위를 확인해 주세요.'): void
    {
        Http::fake(['*api.openai.com/v1/responses' => Http::sequence()
            ->push(['status' => 'completed', 'output' => [['type' => 'function_call', 'call_id' => 'call_privacy',
                'name' => $name, 'arguments' => json_encode($arguments, JSON_UNESCAPED_UNICODE)]]])
            ->push($this->textResponse($answer))]);
    }

    private function requestBodies(): string
    {
        return Http::recorded()->map(fn (array $record): string => $record[0]->body())->implode("\n");
    }

    private function sensitiveProgress(): void
    {
        WbsItem::create(['company_id' => $this->company->id, 'site_id' => $this->site->id, 'project_code' => 'PRIVATE-P',
            'wbs_code' => 'PRIVATE-1', 'name' => '배관 SITE-ONLY-PROGRESS', 'progress' => 73]);
    }

    public function test_verified_shared_operational_answer_excludes_private_documents_knowledge_and_old_history(): void
    {
        $this->privateSource();
        WbsItem::create(['company_id' => $this->company->id, 'site_id' => $this->site->id, 'project_code' => 'P1',
            'wbs_code' => 'P1-1', 'name' => '배관', 'progress' => 62]);
        $legacy = $this->question('LEGACY-PRIVATE-HISTORY');
        $legacy->update(['kind' => CommunicationMessage::KIND_SYSTEM, 'sender_user_id' => null,
            'payload' => ['bot' => ChatAssistant::BOT_MARKER, 'question_id' => $legacy->id]]);
        $this->fakeTool('erp_lookup', ['question' => '배관 공정 진행률 알려줘'], '공정표 기준 62% 입니다.');
        $reply = app(ChatAssistant::class)->answer($this->question());
        $this->assertSame('공정표 기준 62% 입니다.', $reply->body);
        Http::assertSentCount(2);
        $prompt = $this->requestBodies();
        $this->assertStringNotContainsString('PRIVATE-DOC', $prompt);
        $this->assertStringNotContainsString('PRIVATE-EXCERPT', $prompt);
        $this->assertStringNotContainsString('PRIVATE-KNOWLEDGE', $prompt);
        $this->assertStringNotContainsString('LEGACY-PRIVATE-HISTORY', $prompt);
        $this->assertStringContainsString('62', $prompt);
    }

    public function test_shared_inspection_facts_exclude_private_document_actions(): void
    {
        $doc = $this->privateSource();
        DocumentActionItem::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'intelligent_document_id' => $doc->id, 'action_type' => 'inspection',
            'title' => 'PRIVATE-INSPECTION-ACTION', 'recommended_action' => 'PRIVATE-ACTION-INSTRUCTION']);
        $this->fakeTool('erp_lookup', ['question' => '검사 일정 알려줘']);
        $reply = app(ChatAssistant::class)->answer($this->question('@AI 검사 일정 알려줘'));
        $this->assertNotNull($reply);
        Http::assertSentCount(2);
        $this->assertStringNotContainsString('PRIVATE-INSPECTION-ACTION', $this->requestBodies());
        $this->assertStringNotContainsString('PRIVATE-ACTION-INSTRUCTION', $this->requestBodies());
    }

    public function test_private_inspection_answer_tracks_action_source_for_history_reauthorization(): void
    {
        $doc = $this->privateSource();
        DocumentActionItem::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'intelligent_document_id' => $doc->id, 'action_type' => 'inspection', 'title' => 'PRIVATE-INSPECTION-ACTION']);
        // Keep the action source outside the separate recent-document fallback.
        for ($i = 0; $i < 6; $i++) {
            $decoy = $doc->replicate();
            $decoy->uuid = (string) Str::uuid();
            $decoy->sha256 = hash('sha256', 'decoy '.$i);
            $decoy->title = 'Unrelated recent source '.$i;
            $decoy->search_text = 'Unrelated source';
            $decoy->save();
        }
        Http::fake(['*api.openai.com/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => '{"answer":"검사 기한을 확인했습니다","found":true,"sources":[]}'], 'finish_reason' => 'stop']]])]);
        $this->assertTrue(app(DocumentAsk::class)->ask($this->asker, '검사 일정 알려줘')['success']);
        $this->assertContains($doc->id, DocumentQuestion::query()->sole()->source_document_ids);
        $this->assertCount(1, app(DocumentAsk::class)->recent($this->asker));
        $doc->update(['owner_user_id' => User::where('access_role', 'worker')->value('id')]);
        $this->assertSame([], app(DocumentAsk::class)->recent($this->asker));
    }

    public function test_document_and_attendance_tools_never_send_private_sources_to_the_provider(): void
    {
        $doc = $this->privateSource();
        $sequence = Http::sequence();
        foreach ([['document_search', ['query' => '배관']], ['erp_lookup', ['question' => '오늘 출근 인원 몇 명이야?']],
            ['document_read', ['id' => $doc->id]]] as [$name, $arguments]) {
            $sequence->push(['status' => 'completed', 'output' => [['type' => 'function_call', 'call_id' => 'call_'.$name,
                'name' => $name, 'arguments' => json_encode($arguments, JSON_UNESCAPED_UNICODE)]]])
                ->push($this->textResponse('자료의 열람 범위를 확인해 주세요.'));
        }
        Http::fake(['*api.openai.com/v1/responses' => $sequence]);
        foreach (['@AI 배관 도면 알려줘', '@AI 오늘 출근 인원 몇 명이야?', '@AI 개인 자료 알려줘'] as $body) {
            $reply = app(ChatAssistant::class)->answer($this->question($body));
            $this->assertNotNull($reply);
            $this->assertStringContainsString('열람 범위', $reply->body);
        }
        Http::assertSentCount(6);
        $this->assertDatabaseCount('ai_assistant_requests', 6);
        foreach (['PRIVATE-DOC', 'PRIVATE-EXCERPT', 'PRIVATE-KNOWLEDGE'] as $private) {
            $this->assertStringNotContainsString($private, $this->requestBodies());
            $this->assertDatabaseMissing('communication_messages', ['body' => $private]);
        }
    }

    public function test_cross_company_member_is_not_given_askers_site_facts(): void
    {
        $other = Company::create(['code' => 'OTHER', 'name' => 'Other', 'status' => 'active']);
        $this->user($other, 'vendor_admin');
        $this->sensitiveProgress();
        $this->fakeTool('erp_lookup', ['question' => '배관 공정 진행률 알려줘']);
        $reply = app(ChatAssistant::class)->answer($this->question());
        $this->assertStringContainsString('열람 범위', $reply->body);
        Http::assertSentCount(2);
        $this->assertStringNotContainsString('SITE-ONLY-PROGRESS', $this->requestBodies());
    }

    public function test_unlinked_member_blocks_erp_facts_but_allows_a_useful_reply(): void
    {
        $employee = Employee::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'name' => 'Unlinked fixture', 'employment_status' => 'active']);
        CommunicationRoomMember::create(['communication_room_id' => $this->room->id, 'employee_id' => $employee->id, 'status' => 'active']);
        $this->sensitiveProgress();
        $this->fakeTool('erp_lookup', ['question' => '배관 공정 진행률 알려줘']);
        $this->assertStringContainsString('열람 범위', app(ChatAssistant::class)->answer($this->question())->body);
        Http::assertSentCount(2);
        $this->assertStringNotContainsString('SITE-ONLY-PROGRESS', $this->requestBodies());
    }

    public function test_legacy_all_sites_worker_cannot_read_a_foreign_company_room(): void
    {
        $other = Company::create(['code' => 'OTHER', 'name' => 'Other', 'status' => 'active']);
        $reader = $this->user($other, 'worker', false);
        $reader->update(['access_scope' => 'all_sites']);
        $this->assertFalse(app(CommunicationService::class)->sitesForUser($reader)->whereKey($this->site->id)->exists());
        $this->sensitiveProgress();
        $this->fakeTool('erp_lookup', ['question' => '배관 공정 진행률 알려줘']);
        $this->assertStringContainsString('열람 범위', app(ChatAssistant::class)->answer($this->question())->body);
        Http::assertSentCount(2);
        // The unassigned outsider is excluded from the room audience, not a recipient of its answer.
        $this->assertFalse(app(CommunicationService::class)->roomsForUser($reader)->contains('id', $this->room->id));
    }

    public function test_membership_changed_during_provider_call_withholds_the_generated_answer(): void
    {
        Http::fake(['*api.openai.com/v1/responses' => function () {
            $other = Company::create(['code' => 'OTHER', 'name' => 'Other', 'status' => 'active']);
            $this->user($other, 'vendor_admin');

            return Http::response($this->textResponse('WITHHOLD-GENERATED-ANSWER'));
        }]);
        $reply = app(ChatAssistant::class)->answer($this->question());
        $this->assertNotSame('WITHHOLD-GENERATED-ANSWER', $reply?->body);
        $this->assertDatabaseMissing('communication_messages', ['body' => 'WITHHOLD-GENERATED-ANSWER']);
        Http::assertSentCount(1);
    }

    public function test_room_scope_change_during_provider_call_withholds_the_generated_answer(): void
    {
        Http::fake(['*api.openai.com/v1/responses' => function () {
            $this->room->update(['site_id' => null]);

            return Http::response($this->textResponse('WITHHOLD-CHANGED-ROOM'));
        }]);
        $reply = app(ChatAssistant::class)->answer($this->question());
        $this->assertNotSame('WITHHOLD-CHANGED-ROOM', $reply?->body);
        $this->assertDatabaseMissing('communication_messages', ['body' => 'WITHHOLD-CHANGED-ROOM']);
    }

    public function test_room_without_explicit_site_does_not_use_askers_private_site(): void
    {
        $this->room->update(['site_id' => null]);
        $this->sensitiveProgress();
        $this->fakeTool('erp_lookup', ['question' => '배관 공정 진행률 알려줘']);
        $this->assertStringContainsString('열람 범위', app(ChatAssistant::class)->answer($this->question())->body);
        Http::assertSentCount(2);
        $this->assertStringNotContainsString('SITE-ONLY-PROGRESS', $this->requestBodies());
    }

    public function test_sender_suspended_during_provider_call_does_not_publish_generated_answer(): void
    {
        Http::fake(['*api.openai.com/v1/responses' => function () {
            User::whereKey($this->asker->id)->update(['account_status' => 'suspended']);

            return Http::response($this->textResponse('WITHHOLD-SUSPENDED-ANSWER'));
        }]);
        app(ChatAssistant::class)->answer($this->question());
        $this->assertDatabaseMissing('communication_messages', ['body' => 'WITHHOLD-SUSPENDED-ANSWER']);
    }

    public function test_exhausted_budget_cannot_call_embedding_provider_during_fact_retrieval(): void
    {
        $this->privateSource();
        config(['services.gemini.api_key' => 'synthetic-gemini-key', 'ai_assistant.company_daily_requests' => 0]);
        Http::fake();
        $result = app(DocumentAsk::class)->ask($this->asker, '배관 공정 알려줘');
        $this->assertFalse($result['success']);
        Http::assertNothingSent();
        $this->assertDatabaseCount('ai_assistant_requests', 0);
    }

    public function test_available_budget_makes_exactly_one_provider_call_even_with_embedding_key(): void
    {
        $this->privateSource();
        config(['services.gemini.api_key' => 'synthetic-gemini-key']);
        Http::fake(['*api.openai.com/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => '{"answer":"확인했습니다","found":true,"sources":[]}'], 'finish_reason' => 'stop']]])]);
        $this->assertTrue(app(DocumentAsk::class)->ask($this->asker, '배관 공정 알려줘')['success']);
        Http::assertSentCount(1);
        $this->assertSame(1, DB::table('ai_assistant_requests')->count());
    }
}
