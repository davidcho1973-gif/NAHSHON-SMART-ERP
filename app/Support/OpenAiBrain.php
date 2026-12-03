<?php

namespace App\Support;

use App\Services\Mail\MailAiModelPolicy;
use Illuminate\Http\Client\Factory as HttpFactory;
use RuntimeException;

/** Grounded company answers use the same verified OpenAI policy as mail analysis. */
class OpenAiBrain
{
    private ?string $usedModel = null;

    public function __construct(private readonly HttpFactory $http, private readonly MailAiModelPolicy $policy) {}

    public function available(): bool
    {
        return filled(config('services.openai.api_key'));
    }

    public function model(): string
    {
        return $this->usedModel ??= $this->policy->model();
    }

    public function json(array $payload): array
    {
        $response = $this->http->withToken((string) config('services.openai.api_key'))
            ->timeout((int) config('services.openai.timeout', 180))
            ->post(rtrim((string) config('services.openai.endpoint', 'https://api.openai.com'), '/').'/v1/chat/completions', [
                'model' => $this->model(), 'store' => false, 'reasoning_effort' => 'low',
                'max_completion_tokens' => (int) ($payload['max_tokens'] ?? 1200),
                'messages' => [['role' => 'system', 'content' => $payload['system'] ?? ''], ...($payload['messages'] ?? [])],
                'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'company_answer', 'strict' => true,
                    'schema' => ['type' => 'object', 'additionalProperties' => false,
                        'properties' => ['answer' => ['type' => 'string'], 'found' => ['type' => 'boolean'],
                            'sources' => ['type' => 'array', 'items' => ['type' => 'integer']]],
                        'required' => ['answer', 'found', 'sources']]]],
            ]);
        if ($response->failed()) {
            throw new RuntimeException('OpenAI company answer HTTP '.$response->status());
        }
        if ($response->json('choices.0.finish_reason') !== 'stop' || $response->json('choices.0.message.refusal')) {
            throw new RuntimeException('[AI_RESPONSE] OpenAI answer incomplete or refused.');
        }
        $answer = json_decode((string) $response->json('choices.0.message.content'), true);
        if (! is_array($answer) || ! is_string($answer['answer'] ?? null) || trim($answer['answer']) === ''
            || ! is_bool($answer['found'] ?? null) || ! is_array($answer['sources'] ?? null)
            || array_filter($answer['sources'], fn ($id) => ! is_int($id))) {
            throw new RuntimeException('[AI_RESPONSE] OpenAI answer was not valid JSON.');
        }
        $this->usedModel = (string) $response->json('model', $this->usedModel);

        return $answer;
    }
}
