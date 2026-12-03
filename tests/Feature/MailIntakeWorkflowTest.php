<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\EmailThread;
use App\Models\IntelligentDocument;
use App\Models\MailboxConnection;
use App\Models\Project;
use App\Models\Site;
use App\Models\User;
use App\Services\Mail\EmailMessageIngestor;
use App\Services\Mail\MailboxSyncService;
use App\Services\Mail\MailOneDriveArchive;
use App\Support\AiInformationAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MailIntakeWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private MailboxConnection $connection;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake(); Storage::fake('local');
        config(['document-intelligence.disk' => 'local', 'documents.disk' => 'local']);
        $company = Company::create(['code' => 'MAIL', 'name' => 'Mail test', 'status' => 'active']);
        $site = Site::create(['company_id' => $company->id, 'code' => '703K', 'name' => '703K', 'status' => 'active']);
        $this->project = Project::create(['company_id' => $company->id, 'site_id' => $site->id, 'project_code' => '703K', 'name' => '703K', 'construction_type' => 'commercial', 'project_stage' => 'awarded']);
        $this->owner = User::factory()->create(['access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active']);
        $this->connection = MailboxConnection::create(['user_id' => $this->owner->id, 'company_id' => $company->id,
            'provider' => 'microsoft', 'provider_user_id' => 'owner-id', 'email' => 'owner@example.test',
            'access_token' => 'fake', 'token_expires_at' => now()->addHour(), 'status' => 'active', 'granted_scopes' => 'Mail.Read Files.ReadWrite']);
    }

    private function ingest(string $id = 'm1', array $attachments = []): IntelligentDocument
    {
        $message = app(EmailMessageIngestor::class)->ingest($this->connection,
            ['id' => $id, 'conversationId' => 'same-thread', 'subject' => '703K inspection', 'bodyPreview' => 'private '.$id],
            "Subject: 703K\r\n\r\nBody {$id}", $attachments);
        return $message->document;
    }

    public function test_automatic_body_and_attachments_use_the_same_long_lease_mail_worker(): void
    {
        $doc = $this->ingest('routing', [['id' => 'a', 'name' => 'receipt.txt', 'bytes' => 'synthetic receipt']]);
        $attachment = IntelligentDocument::where('external_id', 'routing:a')->sole();
        foreach ([$doc, $attachment] as $record) {
            Bus::assertDispatched(\App\Jobs\AnalyzeIntelligentDocumentJob::class,
                fn ($job) => $job->documentId === $record->id && $job->queue === 'mail-intake'
                    && $job->connection === 'document-analysis' && $job->afterCommit
                    && config('queue.connections.document-analysis.retry_after') > $job->timeout);
        }
        Bus::assertDispatchedTimes(\App\Jobs\AnalyzeIntelligentDocumentJob::class, 2);
        $sync = new \App\Jobs\SyncMailboxJob($this->connection->id);
        $this->assertSame('mail-intake', $sync->queue);
        $this->assertSame('document-analysis', $sync->connection);
    }

    public function test_owner_sees_analysis_provenance_and_partial_read_limit_without_sharing(): void
    {
        $doc = $this->ingest();
        $doc->update(['ai_status' => 'review_required', 'ai_engine' => 'openai', 'ai_model' => 'gpt-test',
            'analyzed_at' => now(), 'key_facts' => ['source fact'],
            'ai_payload' => ['source_review_reason' => 'Only part of the source was read.',
                'action_items' => [['title' => 'Check remaining pages', 'source_excerpt' => 'source fact']]]]);
        $this->actingAs($this->owner)->getJson('/email-ai/threads/'.$doc->email_thread_id)->assertOk()
            ->assertJsonPath('thread.documents.0.model', 'gpt-test')
            ->assertJsonPath('thread.documents.0.reviewReason', 'Only part of the source was read.')
            ->assertJsonPath('thread.documents.0.proposedActions.0.source_excerpt', 'source fact')
            ->assertJsonPath('thread.documents.0.accessLevel', 'private');
        $this->assertFalse(AiInformationAccess::documents($this->owner, null)->whereKey($doc)->exists());
    }

    public function test_oauth_uses_canonical_erp_origin_in_authorization_and_token_exchange(): void
    {
        config(['app.url' => 'https://erp.example.test', 'services.microsoft_mail.redirect' => 'https://retired.example.test/callback',
            'services.microsoft_mail.client_id' => 'synthetic-id', 'services.microsoft_mail.client_secret' => 'synthetic-secret']);
        $client = app(\App\Services\Mail\MicrosoftMailboxClient::class);
        parse_str(parse_url($client->authorizationUrl('synthetic-state', true), PHP_URL_QUERY), $query);
        $this->assertSame('https://erp.example.test/email-ai/microsoft/callback', $query['redirect_uri']);
        Http::fake(['*/oauth2/v2.0/token' => Http::response(['access_token' => 'synthetic'])]);
        $client->exchangeCode('synthetic-code', true);
        Http::assertSent(fn ($request) => $request['redirect_uri'] === $query['redirect_uri']);
    }

    public function test_email_preview_decodes_original_and_only_links_its_own_attachments(): void
    {
        $subject = '703K 한글 메일';
        $encoded = base64_encode(mb_convert_encoding($subject, 'UHC', 'UTF-8'));
        $raw = "Subject: =?ks_c_5601-1987?B?{$encoded}?=\r\nFrom: sender@example.test\r\nTo: owner@example.test\r\nDate: Fri, 6 Nov 2026 19:01:18 +0000\r\nContent-Type: multipart/mixed; boundary=parts\r\n\r\n--parts\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n<p>실제 본문입니다.</p><script>alert(1)</script><img src=\"https://tracker.example.test/pixel\"><p>&lt;script&gt;표시만&lt;/script&gt;</p>\r\n--parts\r\nContent-Type: text/plain; name=checklist.txt\r\nContent-Disposition: attachment; filename=checklist.txt\r\n\r\nattachment-only-content\r\n--parts--\r\n";
        $message = app(EmailMessageIngestor::class)->ingest($this->connection,
            ['id' => 'one', 'conversationId' => 'same-thread', 'subject' => $subject], $raw,
            [['id' => 'file', 'name' => 'checklist.txt', 'bytes' => 'attachment-only-content']]);
        $this->ingest('one-other', [['id' => 'other', 'name' => 'other-message.txt', 'bytes' => 'other message attachment']]);
        $doc = $message->document;
        $attachment = IntelligentDocument::where('external_id', 'one:file')->sole();
        $response = $this->actingAs($this->owner)->get(route('document-intelligence.preview', $doc));
        $response->assertOk()->assertSee($subject)->assertSee('sender@example.test')->assertSee('6 Nov 2026')
            ->assertSee('실제 본문입니다.')->assertSee('&lt;script&gt;표시만&lt;/script&gt;', false)
            ->assertSee('checklist.txt')->assertSee(route('document-intelligence.preview', $attachment))
            ->assertDontSee('other-message.txt')->assertDontSee('alert(1)')->assertDontSee('tracker.example.test')
            ->assertDontSee('attachment-only-content')->assertDontSee('multipart/mixed');
        $this->assertStringContainsString("default-src 'none'", $response->headers->get('Content-Security-Policy'));
        $this->actingAs($this->owner)->get(route('document-intelligence.download', $doc))->assertOk()->assertStreamedContent($raw);
        $this->actingAs($this->owner)->get(route('document-intelligence.download', $attachment))->assertOk()->assertStreamedContent('attachment-only-content');
        $other = User::factory()->create(['access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active']);
        $this->actingAs($other)->get(route('document-intelligence.preview', $doc))->assertNotFound();
        $this->actingAs($other)->get(route('document-intelligence.download', $attachment))->assertNotFound();
    }

    public function test_malformed_email_shows_download_recovery_without_dumping_raw_mime(): void
    {
        $doc = $this->ingest();
        Storage::disk($doc->disk)->put($doc->file_path, 'malformed-secret-raw');
        $this->actingAs($this->owner)->get(route('document-intelligence.preview', $doc))
            ->assertOk()->assertSee('메일 본문을 표시하지 못했습니다')->assertSee('원본 이메일 다운로드')->assertDontSee('malformed-secret-raw');
    }

    public function test_embedded_original_contains_full_body_and_keeps_original_permissions(): void
    {
        $body = str_repeat('Full original body. ', 100).'END-OF-ORIGINAL';
        $message = app(EmailMessageIngestor::class)->ingest($this->connection,
            ['id' => 'inline', 'conversationId' => 'inline-thread', 'subject' => 'Inline original', 'bodyPreview' => 'Short snippet'],
            "Subject: Inline original\r\nFrom: sender@example.test\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n".$body, []);
        $url = route('document-intelligence.preview', $message->document).'?embed=1';
        $this->actingAs($this->owner)->get($url)->assertOk()->assertSee('END-OF-ORIGINAL')
            ->assertSee('원본 이메일 다운로드')->assertDontSee('Short snippet');
        $this->actingAs($this->owner)->get('/email-ai')->assertOk()->assertSee('js/mail-originals.js')
            ->assertDontSee('원문 열기');
        $other = User::factory()->create(['access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active']);
        $this->actingAs($other)->get($url)->assertNotFound();
    }

    public function test_token_expiry_preserves_instant_with_a_different_database_timezone(): void
    {
        \Illuminate\Support\Facades\DB::statement("SET LOCAL TIME ZONE 'UTC'");
        $expires = \Carbon\Carbon::now('America/Phoenix')->addHour()->startOfSecond();
        $this->connection->update(['token_expires_at' => $expires]);
        $fresh = $this->connection->fresh();
        $this->assertSame($expires->timestamp, $fresh->token_expires_at->timestamp);
        Http::preventStrayRequests();
        app(\App\Services\Mail\MicrosoftMailboxClient::class)->refreshWhenNeeded($fresh);
        Http::assertNothingSent();
    }

    public function test_retry_recovers_attachments_after_body_was_already_saved(): void
    {
        $this->ingest();
        Http::fake([
            '*/messages/m1/$value' => Http::response('original'),
            '*/messages/m1/attachments' => Http::response(['value' => [['id' => 'a1', 'name' => 'inspection.txt', 'contentType' => 'text/plain', 'contentBytes' => base64_encode('inspection attachment')]]]),
        ]);
        app(MailboxSyncService::class)->ingestRemote($this->connection, ['id' => 'm1', 'hasAttachments' => true]);
        app(MailboxSyncService::class)->ingestRemote($this->connection, ['id' => 'm1', 'hasAttachments' => true]);
        $this->assertSame(1, IntelligentDocument::where('source', 'email_attachment')->count());
        $doc = IntelligentDocument::where('source', 'email_attachment')->sole();
        $this->assertSame('inspection attachment', Storage::disk('local')->get($doc->file_path));
    }

    public function test_long_opaque_attachment_identity_is_preserved_and_deduplicated(): void
    {
        $id = str_repeat('message-id-', 20);
        $attachmentId = bin2hex(random_bytes(2000));
        $attachment = ['id' => $attachmentId, 'name' => 'checklist.txt', 'bytes' => 'synthetic inspection checklist'];
        $this->ingest($id, [$attachment]);
        $this->ingest($id, [$attachment]);
        $doc = IntelligentDocument::where('source', 'email_attachment')->sole();
        $this->assertSame($id.':'.$attachmentId, $doc->external_id);
        $this->assertSame('synthetic inspection checklist', Storage::disk('local')->get($doc->file_path));
    }

    public function test_failed_attachment_request_is_not_reported_as_success(): void
    {
        Http::fake(['*/$value' => Http::response('raw'), '*/attachments' => Http::response([], 403)]);
        $this->expectException(\Illuminate\Http\Client\RequestException::class);
        app(MailboxSyncService::class)->ingestRemote($this->connection, ['id' => 'm1', 'hasAttachments' => true]);
    }

    public function test_new_private_reply_is_not_returned_to_project_reader_after_earlier_share(): void
    {
        $doc = $this->ingest();
        $thread = $doc->emailThread;
        $this->actingAs($this->owner)->patchJson('/email-ai/threads/'.$thread->id.'/share', [
            'visibility' => 'project', 'project_id' => $this->project->id, 'document_ids' => [$doc->id],
        ])->assertOk();
        $new = $this->ingest('m2');
        $reader = User::factory()->create(['access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active']);
        $result = $this->actingAs($reader)->getJson('/email-ai/threads/'.$thread->id)->assertOk();
        $result->assertJsonCount(1, 'thread.messages')->assertJsonCount(1, 'thread.documents')->assertDontSee('private m2');
        $this->assertSame('private', $new->access_level);
    }

    public function test_company_analysis_excludes_unapproved_mail_even_for_owner_and_revoke_removes_it(): void
    {
        $doc = $this->ingest(); $doc->update(['ai_status' => 'ready']);
        $this->assertFalse(AiInformationAccess::documents($this->owner, null)->whereKey($doc)->exists());
        $this->actingAs($this->owner)->patchJson('/email-ai/threads/'.$doc->email_thread_id.'/share', [
            'visibility' => 'project', 'project_id' => $this->project->id, 'document_ids' => [$doc->id],
        ])->assertOk();
        $this->assertTrue(AiInformationAccess::documents($this->owner, null)->whereKey($doc)->exists());
        $this->patchJson('/email-ai/threads/'.$doc->email_thread_id.'/share', ['visibility' => 'private'])->assertOk();
        $this->assertFalse(AiInformationAccess::documents($this->owner, null)->whereKey($doc)->exists());
    }

    public function test_review_does_not_share_and_other_user_cannot_review_or_archive(): void
    {
        $doc = $this->ingest();
        $this->actingAs($this->owner)->patchJson('/email-ai/documents/'.$doc->id.'/review', [
            'summary' => '검사 준비', 'category' => 'quality', 'project_id' => $this->project->id,
        ])->assertOk();
        $this->assertSame('private', $doc->fresh()->access_level);
        $this->assertSame('검사 준비', $doc->fresh()->summary);
        $other = User::factory()->create(['access_role' => 'super_admin', 'account_status' => 'active']);
        $this->actingAs($other)->postJson('/email-ai/documents/'.$doc->id.'/archive')->assertForbidden();
        $this->patchJson('/email-ai/documents/'.$doc->id.'/review', [])->assertForbidden();
    }

    public function test_archive_verifies_bytes_and_reuses_existing_original(): void
    {
        $doc = $this->ingest(); $bytes = Storage::disk('local')->get($doc->file_path); $puts = 0;
        Http::fake(function ($request) use (&$puts, $bytes) {
            $url = $request->url();
            if (str_ends_with($url, '/permissions')) return Http::response(['value' => [['grantedToV2' => ['user' => ['id' => 'owner-id']], 'roles' => ['owner']]]]);
            if ($request->method() === 'PUT') { $puts++; return Http::response(['id' => 'file', 'webUrl' => 'https://example.sharepoint.com/private', 'size' => strlen($bytes)]); }
            if (str_ends_with($url, '/content')) return Http::response($bytes);
            if (str_contains($url, '.eml')) return $puts ? Http::response(['id' => 'file']) : Http::response([], 404);
            return Http::response(['id' => 'folder', 'folder' => (object) []]);
        });
        $first = app(MailOneDriveArchive::class)->store($doc);
        $second = app(MailOneDriveArchive::class)->store($doc);
        $this->assertSame('verified', $first['status']);
        $this->assertSame($doc->sha256, $second['sha256']);
        $this->assertSame(1, $puts);
    }

    public function test_archive_refuses_shared_folder_before_upload(): void
    {
        $doc = $this->ingest();
        Http::fake(['*/permissions' => Http::response(['value' => [['link' => ['scope' => 'organization']]]]), '*' => Http::response(['id' => 'root'])]);
        try { app(MailOneDriveArchive::class)->store($doc); $this->fail('Shared folder accepted'); }
        catch (\RuntimeException $e) { $this->assertStringContainsString('공유 권한', $e->getMessage()); }
        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
        $this->assertNull($doc->fresh()->mail_archive);
    }

    public function test_private_mail_never_harvests_company_knowledge(): void
    {
        $doc = $this->ingest();
        $doc->update(['key_facts' => ['Private inspection instructions'], 'ai_status' => 'ready']);
        Http::preventStrayRequests();
        $this->assertSame(0, app(\App\Services\Documents\KnowledgeKeeper::class)->harvest($doc));
        $this->assertDatabaseMissing('knowledge_facts', ['intelligent_document_id' => $doc->id]);
    }

    public function test_analysis_is_queued_once_on_the_dedicated_mail_queue(): void
    {
        $doc = $this->ingest();
        Bus::fake();
        $this->actingAs($this->owner)->postJson('/email-ai/documents/'.$doc->id.'/analyze')->assertStatus(202);
        $this->postJson('/email-ai/documents/'.$doc->id.'/analyze')->assertStatus(202);
        Bus::assertDispatchedTimes(\App\Jobs\AnalyzeIntelligentDocumentJob::class, 1);
        Bus::assertDispatched(\App\Jobs\AnalyzeIntelligentDocumentJob::class, fn ($job) => $job->documentId === $doc->id && $job->queue === 'mail-intake' && $job->connection === 'document-analysis');
        $this->assertSame('private', $doc->fresh()->access_level);
    }

    public function test_archive_does_not_claim_success_when_remote_bytes_differ(): void
    {
        $doc = $this->ingest();
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/permissions')) return Http::response(['value' => []]);
            if (str_ends_with($request->url(), '/content')) return Http::response('wrong bytes');
            if (str_contains($request->url(), '.eml')) return Http::response(['id' => 'file']);
            return Http::response(['id' => 'folder', 'folder' => (object) []]);
        });
        try { app(MailOneDriveArchive::class)->store($doc); $this->fail('Corrupt archive accepted'); }
        catch (\RuntimeException $e) { $this->assertStringContainsString('해시가 다릅니다', $e->getMessage()); }
        $this->assertNull($doc->fresh()->mail_archive);
    }
}
