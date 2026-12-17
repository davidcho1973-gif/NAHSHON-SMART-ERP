<?php

namespace App\Mcp\Chat;

use Closure;
use Laravel\Mcp\Server\Contracts\Transport;
use RuntimeException;

/** Request-local JSON-RPC transport. No listening port, bearer token or shared session. */
final class AssistantTransport implements Transport
{
    private ?Closure $receiver = null;

    private ?array $response = null;

    private int $sequence = 0;

    public function onReceive(Closure $handler): void
    {
        $this->receiver = $handler;
    }

    public function run(): void {}

    public function stream(Closure $stream): void
    {
        $stream();
    }

    public function send(string $message): void
    {
        if (strlen($message) > 262144 || $this->response !== null) {
            throw new RuntimeException('Invalid assistant MCP response size or count.');
        }
        $this->response = json_decode($message, true, 512, JSON_THROW_ON_ERROR);
    }

    public function request(string $method, array $params = []): array
    {
        if ($this->receiver === null) {
            throw new RuntimeException('Assistant MCP server is not started.');
        }
        $id = ++$this->sequence;
        $this->response = null;
        $message = json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($message) > 8192) {
            throw new RuntimeException('Assistant MCP request is too large.');
        }
        ($this->receiver)($message);
        $response = $this->response;
        $this->response = null;
        if (($response['jsonrpc'] ?? null) !== '2.0' || ($response['id'] ?? null) !== $id || ! is_array($response['result'] ?? null)) {
            // Never forward protocol/SQL/debug errors or model-supplied names to the provider.
            throw new RuntimeException('Assistant MCP request could not be completed.');
        }

        return $response['result'];
    }

    public function initialized(): void
    {
        ($this->receiver)(json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], JSON_THROW_ON_ERROR));
    }
}
