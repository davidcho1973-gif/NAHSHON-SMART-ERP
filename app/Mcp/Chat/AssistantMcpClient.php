<?php

namespace App\Mcp\Chat;

use App\Models\CommunicationRoom;
use App\Models\User;
use App\Services\Communication\ChatKnowledgeTools;
use RuntimeException;

/** OpenAI function calling adapter for the ERP's in-process MCP transport. */
final class AssistantMcpClient
{
    private readonly AssistantTransport $transport;

    private readonly array $tools;

    public function __construct(ChatKnowledgeTools $knowledge, CommunicationRoom $room, User $actor)
    {
        $this->transport = new AssistantTransport;
        $server = new AssistantReadServer($this->transport, $knowledge, $room, $actor);
        $server->start();
        $hello = $this->transport->request('initialize', ['protocolVersion' => '2025-11-25',
            'capabilities' => (object) [], 'clientInfo' => ['name' => 'Nahshon OpenAI assistant', 'version' => '1.0.0']]);
        if (($hello['protocolVersion'] ?? null) !== '2025-11-25' || ! isset($hello['capabilities']['tools'])) {
            throw new RuntimeException('Assistant MCP negotiation failed.');
        }
        $this->transport->initialized();
        $listed = $this->transport->request('tools/list');
        if (! is_array($listed['tools'] ?? null) || isset($listed['nextCursor'])) {
            throw new RuntimeException('Assistant MCP catalog is incomplete.');
        }
        $this->tools = array_map(fn (array $tool): array => ['type' => 'function', 'name' => $tool['name'],
            'description' => $tool['description'], 'parameters' => $tool['inputSchema'], 'strict' => false], $listed['tools']);
    }

    public function schemas(): array
    {
        return $this->tools;
    }

    public function call(string $name, array $arguments): array
    {
        if (! in_array($name, array_column($this->tools, 'name'), true)) {
            return ['ok' => false, 'error' => '지원하지 않는 조회입니다.'];
        }
        $result = $this->transport->request('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        if (($result['isError'] ?? true) || ! is_array($result['structuredContent'] ?? null)) {
            return ['ok' => false, 'error' => '자료 조회를 완료하지 못했습니다. 조회 조건과 현재 권한을 확인해 주세요.'];
        }

        return $result['structuredContent'];
    }
}
