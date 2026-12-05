<?php

namespace Tests\Feature;

use App\Jobs\RunPurchaseAnalysis;
use App\Models\AiJob;
use App\Models\Site;
use App\Models\User;
use App\Services\Procurement\GeminiProductResearch;
use App\Services\Procurement\PurchaseDraftAnalyzer;
use App\Services\Procurement\PurchaseResearchException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class GeminiProductResearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_credit_failure_has_actionable_message_without_exposing_provider_response(): void
    {
        config(['services.gemini.api_key' => 'test']);
        Http::fakeSequence()->push(['error' => ['message' => 'private provider diagnostics']], 402);
        try {
            app(GeminiProductResearch::class)->research('coupling');
            $this->fail('Credit failure must not produce candidates.');
        } catch (PurchaseResearchException $e) {
            $this->assertStringContainsString('크레딧이 소진', $e->getMessage());
            $this->assertStringNotContainsString('private provider', $e->getMessage());
            $job = AiJob::create(['kind' => 'purchase_draft', 'status' => 'running', 'label' => 'Synthetic']);
            (new RunPurchaseAnalysis($job->id))->failed($e);
            $this->assertSame($e->getMessage(), $job->fresh()->error);
        }
    }

    private function response(string $text, array $extra = []): array
    {
        return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => $text]]]] + $extra]];
    }

    public function test_search_uses_gemini_and_only_provider_sources_become_product_links(): void
    {
        config(['services.gemini.api_key' => 'test', 'services.anthropic.api_key' => 'also-configured']);
        Http::preventStrayRequests();
        Http::fakeSequence()->push($this->response('Maker TEST-075 coupling', ['groundingMetadata' => [
            'groundingChunks' => [['web' => ['uri' => 'https://example.com/product', 'title' => 'Maker']]],
            'searchEntryPoint' => ['renderedContent' => '<div>Search</div>'],
        ]]))->push($this->response(json_encode(['candidates' => [
            ['product' => 'Coupling', 'model_number' => 'TEST-075', 'source_index' => 0, 'url' => 'https://invented.example/fake'],
            ['product' => 'Invented', 'source_index' => 99],
        ]])));
        $result = app(PurchaseDraftAnalyzer::class)->analyze(new AiJob(['params' => ['mode' => 'search', 'text' => 'coupling']]));
        $this->assertSame('gemini', $result['engine']);
        $this->assertCount(1, $result['candidates']);
        $this->assertSame('https://example.com/product', $result['candidates'][0]['url']);
        $this->assertSame('<div>Search</div>', $result['search_entry_html']);
        Http::assertSent(fn ($r) => isset($r['tools'][0]['google_search']) && $r->hasHeader('x-goog-api-key', 'test'));
        $this->assertDatabaseCount('purchase_requests', 0);
        $this->assertDatabaseCount('purchase_request_orders', 0);
    }

    public function test_unreadable_link_cannot_be_presented_as_a_read_product(): void
    {
        config(['services.gemini.api_key' => 'test']);
        Http::fakeSequence()->push($this->response('Made-up product', ['urlContextMetadata' => ['urlMetadata' => [
            ['retrievedUrl' => 'https://example.com/product', 'urlRetrievalStatus' => 'URL_RETRIEVAL_STATUS_ERROR'],
        ]]]));
        $result = app(GeminiProductResearch::class)->research('', 'https://example.com/product');
        $this->assertSame([], $result['candidates']);
        $this->assertNotEmpty($result['notice']);
        Http::assertSentCount(1);
    }

    public function test_link_mode_reads_exact_url_and_keeps_purchase_unconfirmed(): void
    {
        config(['services.gemini.api_key' => 'test']);
        Http::fakeSequence()->push($this->response('Model ABC', ['urlContextMetadata' => ['urlMetadata' => [
            ['retrievedUrl' => 'https://example.com/product', 'urlRetrievalStatus' => 'URL_RETRIEVAL_STATUS_SUCCESS'],
        ]]]))->push($this->response('{"candidates":[{"product":"ABC","source_index":0}]}'));
        $result = app(PurchaseDraftAnalyzer::class)->analyze(new AiJob(['params' => [
            'mode' => 'link', 'text' => 'Previously purchased', 'product_url' => 'https://example.com/product',
        ]]));
        $this->assertSame('https://example.com/product', $result['candidates'][0]['url']);
        $this->assertTrue($result['draft']);
        Http::assertSent(fn ($r) => isset($r['tools'][0]['url_context']));
        $this->assertDatabaseCount('purchase_request_orders', 0);
    }

    public function test_redirected_links_use_successful_retrieval_metadata_and_preserve_the_input(): void
    {
        config(['services.gemini.api_key' => 'test']);
        Http::preventStrayRequests();
        $destinations = ['https://example.com/products/new-name/ABC', 'https://manufacturer.example/products/ABC'];
        $sequence = Http::fakeSequence();
        foreach ($destinations as $destination) {
            $sequence->push($this->response('Maker ABC 3/4 inch', ['urlContextMetadata' => ['urlMetadata' => [
                ['retrievedUrl' => $destination, 'urlRetrievalStatus' => 'URL_RETRIEVAL_STATUS_SUCCESS'],
            ]]]))->push($this->response('{"candidates":[{"product":"Coupling","model_number":"ABC","specification":"3/4 inch","source_index":0,"url":"https://invented.example/fake"}]}'));
        }
        foreach ($destinations as $destination) {
            $result = app(PurchaseDraftAnalyzer::class)->analyze(new AiJob(['params' => [
                'mode' => 'link', 'text' => 'Read this product', 'product_url' => 'https://example.com/old-product',
            ]]));
            $this->assertSame($destination, $result['sources'][0]['url']);
            $this->assertSame('https://example.com/old-product', $result['sources'][0]['requested_url']);
            $this->assertSame($destination, $result['candidates'][0]['url']);
            $this->assertSame('ABC', $result['candidates'][0]['model_number']);
            $this->assertSame('3/4 inch', $result['candidates'][0]['specification']);
            $this->assertTrue($result['draft']);
        }
        $this->assertDatabaseCount('purchase_requests', 0);
        $this->assertDatabaseCount('purchase_request_orders', 0);
    }

    public function test_failed_or_non_public_redirect_metadata_never_creates_product_candidates(): void
    {
        config(['services.gemini.api_key' => 'test']);
        Http::preventStrayRequests();
        $metadata = [];
        foreach (['http://127.0.0.1/p', 'http://10.0.0.1/p', 'https://service.internal/p', 'https://user:pass@example.com/p', 'javascript:alert(1)', '', null, ['invalid']] as $url) {
            $metadata[] = ['retrievedUrl' => $url, 'urlRetrievalStatus' => 'URL_RETRIEVAL_STATUS_SUCCESS'];
        }
        $metadata[] = ['retrievedUrl' => 'https://manufacturer.example/product', 'urlRetrievalStatus' => 'URL_RETRIEVAL_STATUS_ERROR'];
        Http::fakeSequence()->push($this->response('Invented product https://manufacturer.example/product', ['urlContextMetadata' => ['urlMetadata' => $metadata]]));
        $result = app(GeminiProductResearch::class)->research('', 'https://example.com/old-product');
        $this->assertSame([], $result['sources']);
        $this->assertSame([], $result['candidates']);
        $this->assertNotEmpty($result['notice']);
        Http::assertSentCount(1);
    }

    public function test_link_intake_validates_public_url_and_idempotency_includes_url(): void
    {
        Queue::fake();
        $site = Site::create(['code' => 'URLTEST', 'name' => 'Synthetic', 'status' => 'active']);
        $user = User::factory()->create(['access_role' => 'site_manager', 'account_status' => 'active', 'access_scope' => 'site', 'allowed_site_id' => $site->id]);
        $user->forceFill(['purchase_request_enabled' => true])->save();
        $this->actingAsPurchaseUser($user);
        $payload = ['site_id' => $site->id, 'mode' => 'link', 'request_key' => (string) Str::uuid()];
        $this->postJson('/purchase-requests/analyze', $payload)->assertUnprocessable();
        foreach (['http://127.0.0.1/p', 'http://10.1.2.3/p', 'https://user:pass@example.com/p', 'javascript:alert(1)', 'https://service.internal/p'] as $url) {
            $this->postJson('/purchase-requests/analyze', $payload + ['product_url' => $url])->assertUnprocessable();
        }
        $this->postJson('/purchase-requests/analyze', $payload + ['product_url' => 'https://example.com/product'])->assertAccepted();
        $this->postJson('/purchase-requests/analyze', $payload + ['product_url' => 'https://example.com/different'])->assertConflict();
        $this->assertSame('https://example.com/product', AiJob::sole()->params['product_url']);
    }
}
