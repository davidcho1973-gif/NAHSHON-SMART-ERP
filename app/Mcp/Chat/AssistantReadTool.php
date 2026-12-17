<?php

namespace App\Mcp\Chat;

use App\Models\CommunicationRoom;
use App\Models\User;
use App\Services\Communication\ChatKnowledgeTools;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;

/** MCP and the existing chat use one catalog, one scope policy and one citation tracker. */
final class AssistantReadTool extends Tool
{
    public function __construct(
        private readonly array $definition,
        private readonly ChatKnowledgeTools $knowledge,
        private readonly CommunicationRoom $room,
        private readonly User $actor,
    ) {
        $this->name = $definition['name'];
        $this->description = $definition['description'];
    }

    public function toArray(): array
    {
        return ['name' => $this->name, 'description' => $this->description,
            'inputSchema' => $this->definition['parameters'],
            'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false]];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $arguments = $request->all();
        $schema = $this->definition['parameters'];
        if (array_diff(array_keys($arguments), array_keys($schema['properties']))
            || array_diff($schema['required'], array_keys($arguments))) {
            return Response::error('조회 조건을 확인해 주세요.');
        }
        foreach ($arguments as $key => $value) {
            $field = $schema['properties'][$key];
            $valid = match ($field['type']) {
                'string' => is_string($value) && mb_strlen($value) <= ($field['maxLength'] ?? 300),
                'integer' => is_int($value) && $value >= ($field['minimum'] ?? 0) && $value <= ($field['maximum'] ?? PHP_INT_MAX),
                default => false,
            };
            if (! $valid) {
                return Response::error('조회 조건을 확인해 주세요.');
            }
        }

        try {
            $room = $this->room->fresh();
            $actor = $this->actor->fresh(['employee']);
            if (! $room || ! $actor || $room->type !== CommunicationRoom::TYPE_ASSISTANT
                || (int) $room->created_by_id !== (int) $actor->id
                || ! $this->knowledge->stillAuthorized($room, $actor)) {
                return Response::error('대화방 또는 자료 권한이 변경되어 조회를 중단했습니다.');
            }

            return Response::structured($this->knowledge->execute($this->name, $arguments, $room, $actor));
        } catch (Throwable) {
            return Response::error('자료 조회를 완료하지 못했습니다. 범위와 권한을 확인해 주세요.');
        }
    }
}
