<?php

namespace Tests\Feature;

use App\Services\Mail\MailAiModelPolicy;
use App\Services\Ocr\OpenAiOcrEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MailAiModelPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openai.api_key' => 'fake-test-key', 'services.openai.endpoint' => 'https://api.openai.com']);
        Http::preventStrayRequests();
    }

    public function test_newest_stable_astra_is_verified_and_reused_without_daily_duplicate_calls(): void
    {
        Http::fake([
            '*/v1/models' => Http::response(['data' => array_map(fn ($id) => ['id' => $id], ['gpt-6.2-astra', 'gpt-6.3-astra', 'gpt-7-sol', 'gpt-9-astra-preview', 'gpt-6.3-astra-2026-12-01'])]),
            '*/v1/chat/completions' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => '{"quantity":42,"date":"2026-12-11"}']]]]),
        ]);
        $policy = app(MailAiModelPolicy::class);
        $this->assertSame('gpt-6.3-astra', $policy->model());
        $this->assertSame('gpt-6.3-astra', $policy->model());
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r['model'] === 'gpt-6.3-astra' && $r['store'] === false);
    }

    public function test_failed_candidate_keeps_previous_verified_model(): void
    {
        DB::table('mail_ai_model_policy')->insert(['purpose' => 'mail', 'model' => 'gpt-6.2-astra', 'status' => 'verified', 'checked_at' => now()->subDays(2)->toIso8601String()]);
        Http::fake(['*/v1/models' => Http::response(['data' => [['id' => 'gpt-6.3-astra']]]), '*/v1/chat/completions' => Http::response(['error' => 'unsupported'], 400)]);
        $this->assertSame('gpt-6.2-astra', app(MailAiModelPolicy::class)->model());
        $this->assertDatabaseHas('mail_ai_model_policy', ['status' => 'retained_previous', 'candidate' => 'gpt-6.3-astra']);
    }

    public function test_initial_failure_does_not_silently_use_old_model(): void
    {
        Http::fake(['*' => Http::response([], 401)]);
        $this->expectException(\RuntimeException::class);
        app(MailAiModelPolicy::class)->model();
    }

    public function test_openai_pdf_uses_native_file_part_and_selected_model(): void
    {
        Http::fake(['*/v1/chat/completions' => Http::response(['model' => 'gpt-6.2-astra', 'choices' => [['message' => ['content' => '{"ok":true}']]]])]);
        $engine = new OpenAiOcrEngine(app(\Illuminate\Http\Client\Factory::class), 'gpt-6.2-astra');
        $result = $engine->analyze([['mime_type' => 'application/pdf', 'data' => base64_encode('%PDF-test')]], 'Read', ['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']]]);
        $this->assertTrue($result['data']['ok']);
        Http::assertSent(fn ($r) => $r['model'] === 'gpt-6.2-astra' && data_get($r->data(), 'messages.0.content.0.type') === 'file'
            && data_get($r->data(), 'messages.0.content.0.file.file_data') === 'data:application/pdf;base64,'.base64_encode('%PDF-test'));
    }

    public function test_mail_preflight_never_calls_ai_or_model_catalog(): void
    {
        $doc = new \App\Models\IntelligentDocument(['source' => 'email', 'extension' => 'eml', 'mime_type' => 'message/rfc822']);
        app(\App\Services\Documents\DocumentIntelligenceAnalyzer::class)->prepare($doc, "Subject: 703K\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nSynthetic checklist.");
        Http::assertNothingSent();
    }

    public function test_nested_partial_required_list_is_completed_for_strict_output(): void
    {
        $schema = \App\Services\Ocr\JsonSchemaNormalizer::strict(['type' => 'OBJECT', 'properties' => [
            'actions' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT', 'properties' => [
                'title' => ['type' => 'STRING'], 'related_module' => ['type' => 'STRING']], 'required' => ['title']]],
        ]]);
        $this->assertSame(['title', 'related_module'], $schema['properties']['actions']['items']['required']);
        $this->assertFalse($schema['properties']['actions']['items']['additionalProperties']);
    }
}
