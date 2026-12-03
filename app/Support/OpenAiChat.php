<?php

namespace App\Support;

use Illuminate\Http\Client\Factory as HttpFactory;
use JsonException;
use RuntimeException;
use stdClass;
use Throwable;

/** One budget reservation makes one stateless Responses API request, with no fallback. */
class OpenAiChat
{
    public function __construct(private readonly HttpFactory $http) {}

    public function available(): bool
    {
        return trim((string) config('services.openai.api_key')) !== '';
    }

    public function model(): string
    {
        return trim((string) config('services.openai.chat_model')) ?: 'gpt-6.2-astra';
    }

    /**
     * The caller supplies the payload received from AiAssistantBudget::run().
     *
     * @param  array<string, mixed>  $budgetPayload
     * @return array<string, mixed>
     */
    public function raw(array $budgetPayload): array
    {
        if (! $this->available()) {
            throw new RuntimeException('OpenAI is not configured.');
        }
        if (! is_int($budgetPayload['max_tokens'] ?? null) || $budgetPayload['max_tokens'] < 1) {
            throw new RuntimeException('OpenAI requires a reserved output token budget.');
        }

        $payload = $budgetPayload;
        $payload['max_output_tokens'] = $payload['max_tokens'];
        unset($payload['max_tokens']);
        $payload['model'] = $this->model();
        $payload['store'] = false;
        $payload['stream'] = false;
        $payload['background'] = false;
        $payload['reasoning'] ??= ['effort' => 'low'];
        $include = $payload['include'] ?? [];
        if (! is_array($include) || ! array_is_list($include) || array_filter($include, fn ($value): bool => ! is_string($value))) {
            throw new RuntimeException('OpenAI request options are invalid.');
        }
        // Stateless tool turns must replay the opaque reasoning items alongside function calls.
        // https://developers.openai.com/api/docs/guides/conversation-state
        $payload['include'] = array_values(array_unique([...$include, 'reasoning.encrypted_content']));

        $base = rtrim((string) config('services.openai.endpoint', 'https://api.openai.com'), '/');
        $endpoint = $base.(str_ends_with($base, '/v1') ? '/responses' : '/v1/responses');

        try {
            $response = $this->http
                ->connectTimeout(10)
                ->timeout(max(1, (int) config('services.openai.timeout', 180)))
                ->withOptions(['allow_redirects' => false])
                ->acceptJson()
                ->asJson()
                ->withToken((string) config('services.openai.api_key'))
                ->post($endpoint, $payload);
        } catch (Throwable) {
            // Provider exceptions may include bearer keys, private prompts or a proxy response.
            throw new RuntimeException('OpenAI request could not be completed.');
        }

        if (! $response->successful()) {
            throw new RuntimeException('OpenAI API returned HTTP '.$response->status().'.');
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('OpenAI returned an invalid response.');
        }
        $this->validatedOutput($json);

        return $json;
    }

    /** @param array<string, mixed> $response */
    public function outputText(array $response): string
    {
        $text = '';
        foreach ($this->validatedOutput($response) as $item) {
            if ($item['type'] === 'message') {
                foreach ($item['content'] as $part) {
                    $text .= $part['text'];
                }
            }
        }

        return trim($text);
    }

    /**
     * Arguments remain their original JSON string; the tool executor enforces its schema/permissions.
     *
     * @param  array<string, mixed>  $response
     * @return list<array<string, mixed>>
     */
    public function functionCalls(array $response): array
    {
        return array_values(array_filter($this->validatedOutput($response), fn (array $item): bool => $item['type'] === 'function_call'));
    }

    /**
     * Replay every item, in order, before appending function_call_output items to the next input.
     * Opaque reasoning content stays server-side and must never be shown as assistant text.
     *
     * @param  array<string, mixed>  $response
     * @return list<array<string, mixed>>
     */
    public function continuationOutput(array $response): array
    {
        return $this->validatedOutput($response);
    }

    /**
     * @param  array<string, mixed>  $response
     * @return list<array<string, mixed>>
     */
    private function validatedOutput(array $response): array
    {
        if (($response['status'] ?? null) !== 'completed'
            || ($response['error'] ?? null) !== null
            || ($response['incomplete_details'] ?? null) !== null) {
            throw new RuntimeException('OpenAI did not complete its response.');
        }
        $output = $response['output'] ?? null;
        if (! is_array($output) || ! array_is_list($output) || $output === []) {
            throw new RuntimeException('OpenAI returned an invalid response.');
        }

        $usable = false;
        $callIds = [];
        foreach ($output as $item) {
            if (! is_array($item) || ! is_string($item['type'] ?? null)
                || (isset($item['status']) && $item['status'] !== 'completed')) {
                throw new RuntimeException('OpenAI returned an invalid output item.');
            }
            if ($item['type'] === 'reasoning') {
                if (! is_array($item['summary'] ?? null)
                    || (isset($item['encrypted_content']) && ! is_string($item['encrypted_content']))) {
                    throw new RuntimeException('OpenAI returned invalid reasoning context.');
                }

                continue;
            }
            if ($item['type'] === 'function_call') {
                foreach (['call_id', 'name', 'arguments'] as $field) {
                    if (! is_string($item[$field] ?? null) || trim($item[$field]) === '') {
                        throw new RuntimeException('OpenAI returned an invalid function call.');
                    }
                }
                try {
                    $arguments = json_decode($item['arguments'], false, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw new RuntimeException('OpenAI returned invalid function arguments.');
                }
                if (! $arguments instanceof stdClass || isset($callIds[$item['call_id']])) {
                    throw new RuntimeException('OpenAI returned an invalid function call.');
                }
                $callIds[$item['call_id']] = true;
                $usable = true;

                continue;
            }
            if ($item['type'] !== 'message' || ($item['role'] ?? null) !== 'assistant'
                || ! is_array($item['content'] ?? null) || ! array_is_list($item['content']) || $item['content'] === []) {
                throw new RuntimeException('OpenAI returned an unsupported output item.');
            }
            foreach ($item['content'] as $part) {
                if (is_array($part) && ($part['type'] ?? null) === 'refusal') {
                    throw new RuntimeException('OpenAI declined the request.');
                }
                if (! is_array($part) || ($part['type'] ?? null) !== 'output_text' || ! is_string($part['text'] ?? null)) {
                    throw new RuntimeException('OpenAI returned invalid message content.');
                }
                $usable = $usable || trim($part['text']) !== '';
            }
        }
        if (! $usable) {
            throw new RuntimeException('OpenAI returned no usable output.');
        }

        return $output;
    }
}
