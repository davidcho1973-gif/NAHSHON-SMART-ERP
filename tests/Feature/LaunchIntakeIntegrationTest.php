<?php

namespace Tests\Feature;

use App\Jobs\ProcessChatAttachmentJob;
use App\Models\AiJob;
use App\Models\CommunicationMessage;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\IntelligentDocument;
use App\Models\Site;
use App\Models\User;
use App\Models\WorkFollowup;
use App\Services\Communication\ChatAttachmentService;
use App\Services\Communication\ChatReceiptStatus;
use App\Services\Documents\DocumentIntake;
use App\Services\Documents\DocumentIntelligenceService;
use App\Services\WorkFollowup\WorkFollowupService;
use App\Services\WorkIntake\WorkFollowupIntake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class LaunchIntakeIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        Queue::fake();
        Storage::fake('local');
        config(['document-intelligence.disk' => 'local', 'work_followup.enabled' => true]);
        $company = Company::create(['name' => 'Synthetic intake', 'code' => 'INTAKE', 'status' => 'active']);
        $site = Site::create(['company_id' => $company->id, 'name' => 'Synthetic site', 'code' => 'INTAKE', 'status' => 'active']);
        $actor = User::factory()->create(['access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active']);
        $room = CommunicationRoom::create(['company_id' => $company->id, 'site_id' => $site->id, 'name' => 'Material', 'type' => 'topic', 'status' => 'active',
            'payload' => ['work_followup_enabled' => true, 'work_followup_started_at' => now()->subMinute()->toIso8601String()]]);
        $message = CommunicationMessage::create(['communication_room_id' => $room->id, 'company_id' => $company->id, 'site_id' => $site->id,
            'sender_user_id' => $actor->id, 'kind' => 'message', 'body' => '', 'payload' => ['receipt_intake' => true]]);

        return [$actor, $room, $message];
    }

    private function document(CommunicationMessage $message): IntelligentDocument
    {
        $doc = IntelligentDocument::create(['uuid' => Str::uuid(), 'company_id' => $message->company_id, 'site_id' => $message->site_id,
            'uploaded_by' => $message->sender_user_id, 'source' => 'chat', 'disk' => 'local', 'file_path' => 'synthetic.pdf',
            'original_file_name' => 'synthetic.pdf', 'stored_file_name' => 'synthetic.pdf', 'extension' => 'pdf', 'mime_type' => 'application/pdf',
            'sha256' => hash('sha256', (string) Str::uuid()), 'access_level' => 'company', 'ai_status' => 'ready']);
        CommunicationMessageFile::create(['communication_message_id' => $message->id, 'intelligent_document_id' => $doc->id,
            'disk' => 'local', 'path' => 'synthetic.pdf', 'original_name' => 'synthetic.pdf', 'extension' => 'pdf', 'kind' => 'document', 'processing_status' => 'stored']);

        return $doc;
    }

    private function actions(IntelligentDocument $doc, array $items): void
    {
        (new \ReflectionMethod(DocumentIntelligenceService::class, 'replaceActionItems'))->invoke(app(DocumentIntelligenceService::class), $doc, $items);
    }

    public function test_photo_only_public_room_document_actions_enter_followup_once_and_keep_identity_on_reanalysis(): void
    {
        [, , $message] = $this->fixture();
        $doc = $this->document($message);
        $data = ['title' => '리프트 회수 확인', 'action_type' => 'deadline', 'due_on' => now()->addDays(3)->toDateString(), 'recommended_action' => '회수 예약 확인'];
        $this->actions($doc, [$data]);
        $original = $doc->actionItems()->sole();
        app(WorkFollowupIntake::class)->runDue();
        $task = WorkFollowup::sole();
        $this->assertSame('document_action', $task->source_type);
        $this->assertSame((string) $original->id, $task->source_id);
        $original->update(['assigned_user_id' => $message->sender_user_id]);
        $this->actions($doc, [array_merge($data, ['due_on' => now()->addDays(4)->toDateString()])]);
        $this->assertSame($original->id, $doc->actionItems()->sole()->id);
        $this->assertSame($message->sender_user_id, $doc->actionItems()->sole()->assigned_user_id);
        app(WorkFollowupIntake::class)->runDue();
        $this->assertDatabaseCount('work_followups', 1);
        $this->actions($doc, []);
        $this->assertSame('open', $original->fresh()->status);
        $this->assertStringContainsString('담당자', $original->fresh()->recommended_action);
        app(WorkFollowupService::class)->syncSource($task->fresh());
        $this->assertStringContainsString('재분석', $task->fresh()->next_action);
        $this->assertNotContains($task->fresh()->status, ['completed', 'cancelled']);
        $this->assertNotNull($task->fresh());
    }

    public function test_private_old_disabled_and_wrong_site_documents_do_not_enter_followup(): void
    {
        [, $room, $message] = $this->fixture();
        $doc = $this->document($message);
        $this->actions($doc, [['title' => 'Synthetic action', 'action_type' => 'response']]);
        $service = app(WorkFollowupIntake::class);
        $doc->update(['access_level' => 'private']);
        $service->runDue();
        $this->assertDatabaseCount('work_followups', 0);
        $doc->update(['access_level' => 'company']);
        $message->update(['sent_at' => now()->subDay()]);
        $service->runDue();
        $this->assertDatabaseCount('work_followups', 0);
        $message->update(['sent_at' => now()]);
        $room->update(['payload' => array_merge($room->payload, ['work_followup_enabled' => false])]);
        $service->runDue();
        $this->assertDatabaseCount('work_followups', 0);
        $room->update(['payload' => array_merge($room->payload, ['work_followup_enabled' => true]), 'type' => 'group']);
        $service->runDue();
        $this->assertDatabaseCount('work_followups', 0);
        $room->update(['type' => 'topic']);
        $doc->update(['site_id' => null]);
        $service->runDue();
        $this->assertDatabaseCount('work_followups', 0);
        $doc->update(['site_id' => $room->site_id, 'ai_payload' => ['scope_review_reason' => 'Uncertain site']]);
        $service->runDue();
        $this->assertDatabaseCount('work_followups', 0);
    }

    public function test_heic_original_is_preserved_with_explicit_conversion_required_status(): void
    {
        [$actor, $room, $message] = $this->fixture();
        $file = app(ChatAttachmentService::class)->attach($message, UploadedFile::fake()->createWithContent('photo.heic', 'synthetic-heic-bytes'), $actor);
        (new ProcessChatAttachmentJob($file->id))->handle(app(DocumentIntake::class));
        $this->assertSame('unsupported', $file->fresh()->processing_status);
        $this->assertSame('synthetic-heic-bytes', Storage::disk($file->disk)->get($file->path));
        $this->assertNull($file->fresh()->intelligent_document_id);
        $states = app(ChatReceiptStatus::class)->forMessages(collect([$message->fresh()->load('files')]), $room, $actor);
        $this->assertStringContainsString('JPEG', $states[$file->id]['label']);
    }

    public function test_one_hundred_review_required_documents_do_not_starve_later_ready_actions(): void
    {
        [, , $message] = $this->fixture();
        $readyId = null;
        for ($i = 0; $i < 101; $i++) {
            $doc = $this->document($message);
            $doc->update(['ai_status' => $i < 100 ? 'review_required' : 'ready']);
            $action = $doc->actionItems()->create(['company_id' => $doc->company_id, 'site_id' => $doc->site_id,
                'title' => 'Synthetic action '.$i, 'action_type' => 'response', 'severity' => 'normal', 'status' => 'open']);
            if ($i === 100) {
                $readyId = $action->id;
            }
        }
        app(WorkFollowupIntake::class)->runDue();
        app(WorkFollowupIntake::class)->runDue();
        $this->assertDatabaseCount('work_followups', 1);
        $this->assertSame((string) $readyId, WorkFollowup::sole()->source_id);
    }

    public function test_document_cursor_passes_inactive_senders_and_revisits_them_after_access_restoration(): void
    {
        [$inactive, $room, $message] = $this->fixture();
        $active = User::factory()->create(['access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active']);
        $validMessage = $message->replicate();
        $validMessage->sender_user_id = $active->id;
        $validMessage->save();
        for ($i = 0; $i < 101; $i++) {
            $doc = $this->document($i < 100 ? $message : $validMessage);
            $doc->actionItems()->create(['company_id' => $doc->company_id, 'site_id' => $doc->site_id,
                'title' => 'Synthetic action '.$i, 'action_type' => 'response', 'severity' => 'normal', 'status' => 'open']);
        }
        $inactive->update(['account_status' => 'inactive']);
        $service = app(WorkFollowupIntake::class);
        $service->runDue();
        $this->assertDatabaseCount('work_followups', 0);
        $this->assertGreaterThan(0, $room->fresh()->payload['work_followup_document_cursor']);
        $service->runDue();
        $this->assertDatabaseCount('work_followups', 1);
        $this->assertSame($active->id, WorkFollowup::sole()->owner_id);
        $inactive->update(['account_status' => 'active']);
        $service->runDue();
        $this->assertDatabaseCount('work_followups', 101);
    }

    public function test_message_cursor_passes_inactive_senders_without_ever_analyzing_them(): void
    {
        [$inactive, $room, $message] = $this->fixture();
        $active = User::factory()->create(['access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active']);
        for ($i = 0; $i < 26; $i++) {
            $copy = $message->replicate();
            $copy->body = 'Synthetic pending task';
            $copy->sender_user_id = $i < 25 ? $inactive->id : $active->id;
            $copy->save();
        }
        $inactive->update(['account_status' => 'inactive']);
        $service = app(WorkFollowupIntake::class);
        $this->assertSame(0, $service->runDue()['queued']);
        $this->assertSame(1, $service->runDue()['queued']);
        $this->assertSame($active->id, AiJob::where('kind', 'work_followup')->sole()->user_id);
        $inactive->update(['account_status' => 'active']);
        $this->assertSame(25, $service->runDue()['queued']);
    }
}
