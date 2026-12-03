<?php

namespace Tests\Feature;

use App\Services\Documents\DocumentAnalysisFailure;
use App\Services\Mail\MailAiModelPolicy;
use App\Support\OpenAiBrain;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenAiBrainTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openai.api_key' => 'synthetic', 'services.openai.endpoint' => 'https://api.openai.com']);
        $this->mock(MailAiModelPolicy::class)->shouldReceive('model')->andReturn('gpt-test');
        Http::preventStrayRequests();
    }

    public function test_verified_model_and_bounded_schema_are_used_without_storing_provider_data(): void
    {
        Http::fake(['*api.openai.com*' => Http::response(['model' => 'gpt-test-version', 'choices' => [[
            'finish_reason' => 'stop', 'message' => ['content' => '{"answer":"근거 확인","found":true,"sources":[42]}'],
        ]]])]);
        $brain = app(OpenAiBrain::class);
        $answer = $brain->json(['max_tokens' => 1200, 'system' => 'grounded rules',
            'messages' => [['role' => 'user', 'content' => 'approved synthetic fact']]]);
        $this->assertSame([42], $answer['sources']);
        $this->assertSame('gpt-test-version', $brain->model());
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['model'] === 'gpt-test' && $r['store'] === false
            && $r['max_completion_tokens'] === 1200 && $r['messages'][0]['role'] === 'system'
            && $r['response_format']['json_schema']['strict'] === true);
    }

    public function test_truncated_answer_is_not_saved_as_a_successful_answer(): void
    {
        Http::fake(['*api.openai.com*' => Http::response(['choices' => [[
            'finish_reason' => 'length', 'message' => ['content' => '{"answer":"partial"}'],
        ]]])]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('[AI_RESPONSE]');
        app(OpenAiBrain::class)->json(['messages' => []]);
    }

    public function test_payment_failure_has_safe_actionable_message_and_is_not_retried(): void
    {
        $error = new \RuntimeException('OpenAI API returned status 402: private-provider-detail');
        $this->assertStringContainsString('[AI_CREDIT]', DocumentAnalysisFailure::preflightMessage($error));
        $this->assertStringNotContainsString('private-provider-detail', DocumentAnalysisFailure::preflightMessage($error));
        $this->assertFalse(DocumentAnalysisFailure::retryWithText($error));
    }
}
