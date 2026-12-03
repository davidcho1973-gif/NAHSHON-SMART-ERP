<?php

namespace Tests\Unit;

use App\Support\OpenAiChat;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Env;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class OpenAiChatTest extends TestCase
{
    private Container $previousContainer;

    private Factory $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $container = new Container;
        $container->instance('config', new Repository(['services' => ['openai' => [
            'api_key' => 'test-key-not-real', 'model' => 'configured-general-model',
            'chat_model' => 'configured-chat-model', 'endpoint' => 'https://openai.example', 'timeout' => 30,
        ]]]));
        Container::setInstance($container);
        $this->http = new Factory;
        $this->http->preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function test_configuration_is_reused_and_missing_credentials_never_send_a_request(): void
    {
        $chat = new OpenAiChat($this->http);
        $this->assertTrue($chat->available());
        $this->assertSame('configured-chat-model', $chat->model());
        config(['services.openai.chat_model' => ' ']);
        $this->assertSame('gpt-6.2-astra', $chat->model());
        config(['services.openai.api_key' => ' ']);
        $this->assertFalse($chat->available());

        try {
            $chat->raw(['input' => 'hello', 'max_tokens' => 200]);
            $this->fail('An unconfigured provider must not be called.');
        } catch (RuntimeException $e) {
            $this->assertSame('OpenAI is not configured.', $e->getMessage());
        }
        $this->http->assertNothingSent();
    }

    public function test_chat_model_configuration_is_independent_from_ocr_and_can_be_overridden(): void
    {
        $env = Env::getRepository();
        $originalChat = $env->get('OPENAI_CHAT_MODEL');
        $originalGeneral = $env->get('OPENAI_MODEL');
        try {
            $env->clear('OPENAI_CHAT_MODEL');
            $env->set('OPENAI_MODEL', 'separate-ocr-model');
            $services = require __DIR__.'/../../config/services.php';
            $this->assertSame('gpt-6.2-astra', $services['openai']['chat_model']);
            $this->assertSame('separate-ocr-model', $services['openai']['model']);
            $env->set('OPENAI_CHAT_MODEL', 'explicit-chat-model');
            $services = require __DIR__.'/../../config/services.php';
            $this->assertSame('explicit-chat-model', $services['openai']['chat_model']);
            $this->assertSame('separate-ocr-model', $services['openai']['model']);
        } finally {
            $originalChat === null ? $env->clear('OPENAI_CHAT_MODEL') : $env->set('OPENAI_CHAT_MODEL', $originalChat);
            $originalGeneral === null ? $env->clear('OPENAI_MODEL') : $env->set('OPENAI_MODEL', $originalGeneral);
        }
    }

    public function test_request_preserves_instructions_input_and_tools_with_the_reserved_output_limit(): void
    {
        $response = self::answer();
        $this->http->fake(['https://openai.example/v1/responses' => Factory::response($response)]);
        $chat = new OpenAiChat($this->http);
        $payload = [
            'instructions' => 'Use only accessible ERP evidence.',
            'input' => [['role' => 'user', 'content' => 'Find the delivery record.']],
            'tools' => [[
                'type' => 'function', 'name' => 'find_records', 'strict' => true,
                'parameters' => ['type' => 'object', 'properties' => new \stdClass, 'required' => [], 'additionalProperties' => false],
            ]],
            'tool_choice' => 'auto', 'parallel_tool_calls' => false,
            'max_tokens' => 321, 'max_output_tokens' => 90000,
            'model' => 'not-the-configured-model', 'store' => true, 'stream' => true, 'background' => true,
        ];

        $this->assertSame($response, $chat->raw($payload));
        $this->assertSame('Here is the answer.', $chat->outputText($response));
        $this->assertSame([], $chat->functionCalls($response));
        $this->http->assertSent(function (Request $request) use ($payload): bool {
            $this->assertSame('POST', $request->method());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer test-key-not-real'));
            $data = $request->data();
            foreach (['instructions', 'input', 'tools', 'tool_choice', 'parallel_tool_calls'] as $key) {
                $this->assertEquals($payload[$key], $data[$key]);
            }
            $this->assertSame('configured-chat-model', $data['model']);
            $this->assertSame(321, $data['max_output_tokens']);
            $this->assertArrayNotHasKey('max_tokens', $data);
            $this->assertFalse($data['store']);
            $this->assertFalse($data['stream']);
            $this->assertFalse($data['background']);
            $this->assertSame(['effort' => 'low'], $data['reasoning']);
            $this->assertContains('reasoning.encrypted_content', $data['include']);

            return true;
        });
        $this->http->assertSentCount(1);
    }

    public function test_tool_continuation_preserves_reasoning_and_call_ids_without_exposing_them_as_text(): void
    {
        config(['services.openai.endpoint' => 'https://openai.example/v1/']);
        $first = ['status' => 'completed', 'output' => [
            ['id' => 'rs_1', 'type' => 'reasoning', 'summary' => [], 'encrypted_content' => 'opaque-private-context'],
            ['id' => 'fc_1', 'type' => 'function_call', 'name' => 'find_records', 'call_id' => 'call_1', 'arguments' => '{"query":"delivery"}'],
            ['id' => 'fc_2', 'type' => 'function_call', 'name' => 'find_documents', 'call_id' => 'call_2', 'arguments' => '{}'],
        ]];
        $this->http->fake(['https://openai.example/v1/responses' => $this->http->sequence()->push($first)->push(self::answer())]);
        $chat = new OpenAiChat($this->http);
        $original = [['role' => 'user', 'content' => 'Find the delivery record.']];
        $response = $chat->raw(['input' => $original, 'max_tokens' => 400]);

        $this->assertSame('', $chat->outputText($response));
        $this->assertSame(array_slice($first['output'], 1), $chat->functionCalls($response));
        $this->assertSame($first['output'], $chat->continuationOutput($response));
        $input = [...$original, ...$chat->continuationOutput($response),
            ['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => '{"records":[]}'],
            ['type' => 'function_call_output', 'call_id' => 'call_2', 'output' => '{"documents":[]}'],
        ];
        $final = $chat->raw(['input' => $input, 'max_tokens' => 400]);

        $this->assertSame('Here is the answer.', $chat->outputText($final));
        $this->assertSame($input, $this->http->recorded()[1][0]->data()['input']);
        $this->http->assertSentCount(2);
        $this->http->assertSequencesAreEmpty();
    }

    #[DataProvider('httpFailures')]
    public function test_provider_errors_are_safe_and_never_retried(int $status): void
    {
        $this->http->fake(['*' => Factory::response(['error' => ['message' => 'PRIVATE prompt and sk-secret']], $status)]);

        try {
            (new OpenAiChat($this->http))->raw(['input' => 'private', 'max_tokens' => 50]);
            $this->fail('Provider errors must not become successful empty answers.');
        } catch (RuntimeException $e) {
            $this->assertSame('OpenAI API returned HTTP '.$status.'.', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
        $this->http->assertSentCount(1);
    }

    public static function httpFailures(): array
    {
        return [[302], [401], [429], [500]];
    }

    public function test_connection_errors_do_not_expose_credentials_or_repeat_paid_calls(): void
    {
        $attempts = 0;
        $this->http->fake(function () use (&$attempts): never {
            $attempts++;
            throw new ConnectionException('sk-secret and private prompt');
        });

        try {
            (new OpenAiChat($this->http))->raw(['input' => 'private', 'max_tokens' => 50]);
            $this->fail('Connection errors must be raised.');
        } catch (RuntimeException $e) {
            $this->assertSame('OpenAI request could not be completed.', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
        $this->assertSame(1, $attempts);
    }

    #[DataProvider('invalidResponses')]
    public function test_incomplete_refused_or_malformed_output_cannot_be_used_as_a_normal_answer(mixed $response): void
    {
        $this->http->fake(['*' => Factory::response($response)]);
        try {
            (new OpenAiChat($this->http))->raw(['input' => 'private', 'max_tokens' => 50]);
            $this->fail('Malformed provider output must be rejected.');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('OpenAI ', $e->getMessage());
            $this->assertStringNotContainsString('PRIVATE', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
        $this->http->assertSentCount(1);
    }

    public static function invalidResponses(): array
    {
        $function = ['type' => 'function_call', 'name' => 'find_records', 'call_id' => 'call_1', 'arguments' => '{}'];

        return [
            'html instead of json' => ['<html>PRIVATE</html>'],
            'missing status' => [['output' => self::answer()['output']]],
            'partial text' => [array_replace(self::answer(), ['status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens']])],
            'error despite completed status' => [array_replace(self::answer(), ['error' => ['message' => 'PRIVATE']])],
            'empty output' => [['status' => 'completed', 'output' => []]],
            'non item' => [['status' => 'completed', 'output' => ['PRIVATE']]],
            'refusal' => [['status' => 'completed', 'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'refusal', 'refusal' => 'PRIVATE']]]]]],
            'reasoning without an answer' => [['status' => 'completed', 'output' => [['type' => 'reasoning', 'summary' => []]]]],
            'invalid json arguments' => [['status' => 'completed', 'output' => [array_replace($function, ['arguments' => '{PRIVATE'])]]],
            'array instead of object arguments' => [['status' => 'completed', 'output' => [array_replace($function, ['arguments' => '[]'])]]],
            'duplicate call id' => [['status' => 'completed', 'output' => [$function, $function]]],
            'incomplete function' => [['status' => 'completed', 'output' => [array_replace($function, ['status' => 'incomplete'])]]],
        ];
    }

    public function test_output_limit_must_come_from_the_reserved_budget(): void
    {
        try {
            (new OpenAiChat($this->http))->raw(['input' => 'hello', 'max_output_tokens' => 500]);
            $this->fail('A raw API limit must not bypass the reserved budget.');
        } catch (RuntimeException $e) {
            $this->assertSame('OpenAI requires a reserved output token budget.', $e->getMessage());
        }
        $this->http->assertNothingSent();
    }

    private static function answer(): array
    {
        return ['status' => 'completed', 'output' => [[
            'type' => 'message', 'role' => 'assistant', 'status' => 'completed',
            'content' => [['type' => 'output_text', 'text' => 'Here is the answer.']],
        ]]];
    }
}
