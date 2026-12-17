<?php

namespace Tests\Feature;

use App\Mcp\Chat\AssistantMcpClient;
use App\Mcp\Chat\AssistantReadServer;
use App\Mcp\Chat\AssistantTransport;
use App\Models\CommunicationMessage;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\IntelligentDocument;
use App\Models\Site;
use App\Models\User;
use App\Services\Communication\ChatKnowledgeTools;
use App\Services\Communication\CommunicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AssistantMcpChatTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private CommunicationRoom $room;

    private IntelligentDocument $document;

    private ChatKnowledgeTools $knowledge;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $company = Company::create(['code' => 'MCP-CHAT', 'name' => 'Synthetic company', 'status' => 'active']);
        $site = Site::create(['company_id' => $company->id, 'code' => 'MCP-CHAT', 'name' => 'Synthetic site', 'status' => 'active']);
        $this->actor = User::factory()->create(['access_role' => 'admin', 'access_scope' => 'site', 'account_status' => 'active',
            'allowed_company_id' => $company->id, 'allowed_site_id' => $site->id]);
        $this->actor->companies()->attach($company);
        $this->room = CommunicationRoom::create(['company_id' => $company->id, 'type' => CommunicationRoom::TYPE_ASSISTANT,
            'created_by_id' => $this->actor->id, 'name' => 'Private assistant', 'status' => 'active', 'scope' => 'personal']);
        app(CommunicationService::class)->addMember($this->room, $this->actor, 'owner');
        $message = CommunicationMessage::create(['communication_room_id' => $this->room->id, 'company_id' => $company->id,
            'sender_user_id' => $this->actor->id, 'kind' => CommunicationMessage::KIND_MESSAGE, 'body' => '내 문서 찾아줘', 'status' => 'active']);
        $this->document = IntelligentDocument::create(['uuid' => (string) Str::uuid(), 'company_id' => $company->id,
            'site_id' => $site->id, 'source' => 'upload', 'disk' => 'local', 'file_path' => 'not-exposed/source.pdf',
            'original_file_name' => 'private-invoice.pdf', 'stored_file_name' => 'private-invoice.pdf', 'mime_type' => 'application/pdf',
            'extension' => 'pdf', 'file_size' => 100, 'sha256' => hash('sha256', 'synthetic invoice'),
            'owner_user_id' => $this->actor->id, 'access_level' => 'private', 'confidentiality' => 'confidential',
            'title' => 'Private invoice', 'document_type' => 'invoice', 'status' => 'received', 'ai_status' => 'ready',
            'search_text' => 'MCP-OWNER-ONLY-TEXT', 'extracted_text' => 'MCP-OWNER-ONLY-TEXT total $123']);
        $this->knowledge = app(ChatKnowledgeTools::class);
        $this->knowledge->context($this->room, $this->actor, $message);
    }

    private function client(): AssistantMcpClient
    {
        return new AssistantMcpClient($this->knowledge, $this->room, $this->actor);
    }

    public function test_mcp_negotiation_discovery_and_call_preserve_private_scope_and_citations(): void
    {
        $transport = new AssistantTransport;
        (new AssistantReadServer($transport, $this->knowledge, $this->room, $this->actor))->start();
        $hello = $transport->request('initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => (object) [],
            'clientInfo' => ['name' => 'Synthetic test', 'version' => '1']]);
        $this->assertSame('2025-11-25', $hello['protocolVersion']);
        $transport->initialized();
        $listed = $transport->request('tools/list');
        $this->assertCount(6, $listed['tools']);
        foreach ($listed['tools'] as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint']);
            $this->assertFalse($tool['inputSchema']['additionalProperties']);
            $this->assertArrayNotHasKey('actor_id', $tool['inputSchema']['properties']);
        }
        $read = $transport->request('tools/call', ['name' => 'document_read', 'arguments' => ['id' => $this->document->id]]);
        $this->assertFalse($read['isError']);
        $this->assertStringContainsString('MCP-OWNER-ONLY-TEXT', json_encode($read['structuredContent']));
        $this->assertStringNotContainsString('not-exposed', json_encode($read));
        $this->assertContains('doc:'.$this->document->id, array_column($this->knowledge->sources(), 'id'));
        $this->assertDatabaseCount('assistant_proposals', 0);
        Http::assertNothingSent();
    }

    public function test_client_keeps_another_owners_private_document_out_of_the_result(): void
    {
        $client = $this->client();
        $this->document->update(['owner_user_id' => User::factory()->create()->id]);
        $result = $client->call('document_read', ['id' => $this->document->id]);
        $this->assertFalse($result['ok']);
        $this->assertStringNotContainsString('MCP-OWNER-ONLY-TEXT', json_encode($result));
        $this->assertSame([], $this->knowledge->sources());
    }

    public function test_account_revocation_after_discovery_stops_the_next_read(): void
    {
        $client = $this->client();
        $this->actor->update(['account_status' => 'inactive']);
        $result = $client->call('document_read', ['id' => $this->document->id]);
        $this->assertFalse($result['ok']);
        $this->assertStringNotContainsString('MCP-OWNER-ONLY-TEXT', json_encode($result));
    }

    public function test_private_mcp_cannot_be_reused_in_a_shared_room(): void
    {
        $this->room->update(['type' => CommunicationRoom::TYPE_GROUP]);
        $this->expectException(HttpException::class);
        $this->client();
    }

    #[DataProvider('invalidCalls')]
    public function test_unlisted_actions_and_scope_injection_do_not_reach_business_records(string $name, array $arguments): void
    {
        $before = $this->document->fresh()->toArray();
        $result = $this->client()->call($name, $arguments + ['id' => $this->document->id]);
        $this->assertFalse($result['ok']);
        $this->assertSame($before, $this->document->fresh()->toArray());
        $this->assertDatabaseCount('assistant_proposals', 0);
        $this->assertSame([], $this->knowledge->sources());
        Http::assertNothingSent();
    }

    public static function invalidCalls(): array
    {
        return [
            'write' => ['document.delete', []],
            'company injection' => ['document_read', ['company_id' => 999]],
            'actor injection' => ['document_read', ['actor_id' => 999]],
            'wrong type' => ['document_read', ['id' => '1']],
            'nested value' => ['document_read', ['query' => ['sql' => 'select *']]],
            'unbounded text' => ['document_read', ['query' => str_repeat('x', 301)]],
        ];
    }
}
