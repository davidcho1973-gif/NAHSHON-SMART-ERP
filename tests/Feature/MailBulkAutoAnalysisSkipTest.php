<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeIntelligentDocumentJob;
use App\Models\Company;
use App\Models\IntelligentDocument;
use App\Models\MailboxConnection;
use App\Models\User;
use App\Services\Mail\EmailMessageIngestor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 대량 발송·자동 안내 메일은 보관만 하고 자동 분석하지 않는다.
 *
 * 2026-12-06 운영 점검: 연결된 메일함의 모든 수신 메일이 최신 GPT 자동 분석에
 * 올라가, 뉴스레터·계정 안내·Slack 가입 확인 메일이 비용을 쓰며 분석되고 실패
 * 알림까지 남겼다. 원본 보존 원칙은 그대로 — 원문·기록·문서는 남기고 분석만 건너뛴다.
 *
 * 지키는 것:
 *  1. 표준 대량 발송 헤더(Precedence·List-Unsubscribe·Auto-Submitted)가 있으면
 *     문서는 'uploaded' 로 남고 분석 작업이 나가지 않는다. 원문은 저장된다.
 *  2. 사람이 쓴 메일은 지금처럼 바로 분석에 올라간다.
 *  3. 업무 플랫폼 도메인(설정)은 대량 발송 표시가 있어도 계속 분석한다.
 *  4. 대량 발송 메일의 첨부는 그대로 분석에 올라간다(청구서 등 업무 파일).
 *  5. 건너뛴 메일도 이메일 분석함의 [분석] 으로 요청할 수 있다.
 */
class MailBulkAutoAnalysisSkipTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private MailboxConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Storage::fake('local');
        config(['document-intelligence.disk' => 'local', 'documents.disk' => 'local',
            'document-intelligence.mail_always_analyze_domains' => ['procore.com']]);
        $company = Company::create(['code' => 'MAIL', 'name' => 'Mail test', 'status' => 'active']);
        $this->owner = User::factory()->create(['access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active']);
        $this->connection = MailboxConnection::create(['user_id' => $this->owner->id, 'company_id' => $company->id,
            'provider' => 'microsoft', 'provider_user_id' => 'owner-id', 'email' => 'owner@example.test',
            'access_token' => 'fake', 'token_expires_at' => now()->addHour(), 'status' => 'active', 'granted_scopes' => 'Mail.Read']);
    }

    private function ingest(string $id, string $from, string $headers, array $attachments = []): IntelligentDocument
    {
        $message = app(EmailMessageIngestor::class)->ingest($this->connection, [
            'id' => $id, 'conversationId' => 'thread-'.$id, 'subject' => 'Subject '.$id,
            'from' => ['emailAddress' => ['address' => $from]],
        ], "From: {$from}\r\nSubject: Subject {$id}\r\n{$headers}\r\nBody {$id}", $attachments);

        return $message->document;
    }

    private function dispatchedFor(IntelligentDocument $doc): bool
    {
        return Bus::dispatched(AnalyzeIntelligentDocumentJob::class, fn ($job) => $job->documentId === $doc->id)->isNotEmpty();
    }

    public function test_bulk_and_automated_mail_is_stored_but_not_auto_analyzed(): void
    {
        $cases = [
            'news' => ["List-Unsubscribe: <https://news.example.test/u>\r\n", 'mailing_list'],
            'promo' => ["Precedence: bulk\r\n", 'bulk_precedence'],
            'slack' => ["Auto-Submitted: auto-generated\r\n", 'auto_submitted'],
            'folded' => ["List-Id:\r\n <updates.example.test>\r\n", 'mailing_list'],
        ];
        foreach ($cases as $id => [$headers, $reason]) {
            $doc = $this->ingest($id, 'no-reply@example.test', $headers);

            $this->assertSame('uploaded', $doc->ai_status, "{$id}: 대량 발송 메일은 자동 분석 대기열에 올리지 않습니다.");
            $this->assertSame($reason, $doc->ai_payload['auto_analysis_skipped'] ?? null);
            $this->assertFalse($this->dispatchedFor($doc), "{$id}: 분석 작업이 나가면 안 됩니다.");
            Storage::disk('local')->assertExists($doc->file_path);
        }
    }

    public function test_person_written_mail_is_analyzed_as_before(): void
    {
        $doc = $this->ingest('human', 'pm@gc.example.test', "Auto-Submitted: no\r\n");

        $this->assertSame('queued', $doc->ai_status);
        $this->assertTrue($this->dispatchedFor($doc));
    }

    public function test_configured_business_platform_domain_is_always_analyzed(): void
    {
        $doc = $this->ingest('rfi', 'notifications@app.procore.com', "List-Unsubscribe: <https://procore.example.test/u>\r\n");

        $this->assertSame('queued', $doc->ai_status, '업무 플랫폼 알림은 대량 발송 표시가 있어도 분석합니다.');
        $this->assertTrue($this->dispatchedFor($doc));
    }

    public function test_attachments_of_bulk_mail_are_still_analyzed(): void
    {
        $this->ingest('billing', 'billing@vendor.example.test', "Auto-Submitted: auto-generated\r\n",
            [['id' => 'inv', 'name' => 'invoice.txt', 'bytes' => 'synthetic invoice']]);

        $attachment = IntelligentDocument::query()->where('external_id', 'billing:inv')->sole();
        $this->assertSame('queued', $attachment->ai_status);
        $this->assertTrue($this->dispatchedFor($attachment), '청구서 같은 첨부는 업무 파일이므로 분석합니다.');
    }

    public function test_skipped_mail_can_still_be_analyzed_on_request(): void
    {
        $doc = $this->ingest('later', 'no-reply@example.test', "Precedence: list\r\n");

        $this->actingAs($this->owner)
            ->postJson('/email-ai/documents/'.$doc->id.'/analyze')
            ->assertStatus(202);

        $this->assertSame('queued', $doc->fresh()->ai_status);
        $this->assertTrue($this->dispatchedFor($doc));
    }
}
