<?php

namespace Tests\Feature;

use App\Jobs\ProcessChatAttachmentJob;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationNotification;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Site;
use App\Models\User;
use App\Services\Communication\CommunicationService;
use App\Services\Documents\DocumentIntake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChatProductionSafetyTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Site $site;

    private User $owner;

    private CommunicationRoom $room;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['document-intelligence.disk' => 'local']);
        Storage::fake('local');
        $this->company = Company::create(['name' => 'Chat Safety', 'code' => 'CHAT-SAFE']);
        $this->site = Site::create(['company_id' => $this->company->id, 'name' => 'Site', 'code' => 'CHAT-SAFE', 'status' => 'active']);
        $this->owner = $this->person('Owner');
        $this->room = CommunicationRoom::create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'type' => CommunicationRoom::TYPE_GROUP, 'name' => 'Private room', 'status' => 'active',
        ]);
        app(CommunicationService::class)->addMember($this->room, $this->owner, 'owner');
    }

    private function person(string $name): User
    {
        $employee = Employee::create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'name' => $name, 'employment_status' => 'active',
        ]);

        return User::factory()->create([
            'employee_id' => $employee->id, 'access_role' => 'foreman',
            'access_scope' => 'self', 'account_status' => 'active',
        ]);
    }

    public function test_private_file_is_persisted_and_only_available_to_members(): void
    {
        $this->actingAsPersonalAppUser($this->owner)->postJson(route('communication.store', $this->room), [
            'files' => [UploadedFile::fake()->createWithContent('private.txt', 'private original bytes')],
        ])->assertOk();

        $file = CommunicationMessageFile::firstOrFail();
        $this->assertSame('private original bytes', Storage::disk($file->disk)->get($file->path));
        $this->assertDatabaseCount('intelligent_documents', 0);
        $this->get(route('communication.file', [$this->room, $file]))->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $outsider = $this->person('Outsider');
        $outsider->update(['access_role' => 'admin', 'access_scope' => 'all_sites']);
        $this->actingAsPersonalAppUser($outsider)->get(route('communication.file', [$this->room, $file]))->assertForbidden();
    }

    public function test_hub_failure_does_not_lose_the_original_attachment(): void
    {
        $this->room->update(['type' => CommunicationRoom::TYPE_SITE_CHAT]);
        $this->mock(DocumentIntake::class)->shouldReceive('ingest')->once()->andThrow(new \RuntimeException('Hub unavailable'));
        $this->actingAsPersonalAppUser($this->owner)->postJson(route('communication.store', $this->room), [
            'files' => [UploadedFile::fake()->createWithContent('evidence.txt', 'original evidence')],
        ])->assertOk();

        $file = CommunicationMessageFile::firstOrFail();
        // Intake now runs from durable storage after the successful send response.
        try {
            (new ProcessChatAttachmentJob($file->id))->handle(app(DocumentIntake::class));
            $this->fail('The worker should surface the hub failure for retry.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Hub unavailable', $e->getMessage());
        }
        $this->assertSame('original evidence', Storage::disk($file->disk)->get($file->path));
        $this->assertNull($file->intelligent_document_id);
    }

    public function test_storage_failure_rolls_back_message_and_notifications(): void
    {
        $this->person('Recipient');
        $before = CommunicationNotification::count();
        Storage::shouldReceive('disk')->with('local')->andReturn($disk = \Mockery::mock());
        $disk->shouldReceive('putFileAs')->once()->andReturn(false);

        $this->actingAsPersonalAppUser($this->owner)->postJson(route('communication.store', $this->room), [
            'body' => 'Must not look sent', 'files' => [UploadedFile::fake()->create('file.pdf', 1)],
        ])->assertUnprocessable()->assertJsonValidationErrors('files');

        $this->assertDatabaseCount('communication_messages', 0);
        $this->assertDatabaseCount('communication_message_files', 0);
        $this->assertSame($before, CommunicationNotification::count());
    }

    public function test_retry_uuid_does_not_duplicate_the_message_or_attachment(): void
    {
        $id = (string) Str::uuid();
        $this->actingAsPersonalAppUser($this->owner);
        $first = $this->postJson(route('communication.store', $this->room), [
            'client_message_id' => $id, 'body' => 'Sent once',
            'files' => [UploadedFile::fake()->createWithContent('file.txt', 'once')],
        ])->assertOk();
        $this->postJson(route('communication.store', $this->room), [
            'client_message_id' => $id, 'body' => 'Sent once',
            'files' => [UploadedFile::fake()->createWithContent('file.txt', 'once')],
        ])->assertOk()->assertJsonPath('id', $first->json('id'));

        $this->assertDatabaseCount('communication_messages', 1);
        $this->assertDatabaseCount('communication_message_files', 1);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_partial_attachment_failure_cleans_saved_bytes_and_rolls_back_all_rows(): void
    {
        $realDisk = Storage::disk('local');
        $disk = \Mockery::mock();
        $writes = 0;
        $disk->shouldReceive('putFileAs')->twice()->andReturnUsing(function (...$arguments) use ($realDisk, &$writes) {
            return ++$writes === 1 ? $realDisk->putFileAs(...$arguments) : false;
        });
        // size() verifies presence and length in one remote metadata request.
        $disk->shouldReceive('size')->once()->andReturnUsing(fn ($path) => $realDisk->size($path));
        $disk->shouldReceive('delete')->once()->andReturnUsing(fn ($path) => $realDisk->delete($path));
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);

        $this->actingAsPersonalAppUser($this->owner)->postJson(route('communication.store', $this->room), [
            'client_message_id' => (string) Str::uuid(),
            'files' => [
                UploadedFile::fake()->createWithContent('first.txt', 'first'),
                UploadedFile::fake()->createWithContent('second.txt', 'second'),
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('files');

        $this->assertDatabaseCount('communication_messages', 0);
        $this->assertDatabaseCount('communication_message_files', 0);
        $this->assertSame([], $realDisk->allFiles());
    }

    public function test_four_photos_share_one_message_and_retry_does_not_duplicate_the_album(): void
    {
        $clientId = (string) Str::uuid();
        $payload = fn () => [
            'client_message_id' => $clientId,
            'body' => 'Four site photos',
            'files' => array_map(fn ($number) => UploadedFile::fake()->image("site-{$number}.jpg", 120, 90), range(1, 4)),
        ];
        $first = $this->actingAsPersonalAppUser($this->owner)
            ->postJson(route('communication.store', $this->room), $payload())->assertOk();
        $messageId = $first->json('id');
        $this->postJson(route('communication.store', $this->room), $payload())
            ->assertOk()->assertJsonPath('id', $messageId);

        $this->assertDatabaseCount('communication_messages', 1);
        $this->assertDatabaseCount('communication_message_files', 4);
        $files = CommunicationMessageFile::all();
        $this->assertSame([$messageId], $files->pluck('communication_message_id')->unique()->values()->all());
        $this->assertCount(4, Storage::disk('local')->allFiles());
        foreach ($files as $file) {
            Storage::disk($file->disk)->assertExists($file->path);
            $this->assertTrue($file->isImage());
        }
    }

    public function test_owner_can_rename_remove_a_member_and_archive_without_erasing_history(): void
    {
        $memberUser = $this->person('Member');
        $member = app(CommunicationService::class)->addMember($this->room, $memberUser);
        $this->actingAsPersonalAppUser($this->owner)->patchJson(route('communication.about', $this->room), ['name' => 'Updated name'])
            ->assertOk()->assertJsonPath('name', 'Updated name');
        $this->getJson(route('communication.members', $this->room))->assertOk()
            ->assertJsonFragment(['id' => $member->id, 'canRemove' => true]);
        $this->deleteJson(route('communication.members.remove', [$this->room, $member]))->assertOk();
        $this->assertSame('left', $member->fresh()->status);
        $this->assertFalse(app(CommunicationService::class)->canAccessRoom($memberUser, $this->room));

        $message = app(CommunicationService::class)->postMessage($this->owner, $this->room, 'Keep this history');
        $this->deleteJson(route('communication.room.destroy', $this->room))->assertUnprocessable();
        $this->deleteJson(route('communication.room.destroy', $this->room), ['confirmation_name' => $this->room->name])->assertUnprocessable();
        $this->assertSame('active', $this->room->fresh()->status);
        $this->delete(route('communication.room.destroy', $this->room), ['confirmation_name' => 'Updated name'])->assertRedirect(route('communication.index'));
        $this->assertSame('archived', $this->room->fresh()->status);
        $this->assertNotNull($message->fresh());
    }

    public function test_nonmember_admin_cannot_rename_archive_or_remove_private_room_members(): void
    {
        $admin = $this->person('Admin outsider');
        $admin->update(['access_role' => 'admin', 'access_scope' => 'all_sites']);
        $member = $this->room->activeMembers()->firstOrFail();
        $this->actingAsPersonalAppUser($admin)->patchJson(route('communication.about', $this->room), ['name' => 'Intrusion'])->assertForbidden();
        $this->deleteJson(route('communication.members.remove', [$this->room, $member]))->assertForbidden();
        $this->deleteJson(route('communication.room.destroy', $this->room))->assertForbidden();
        $this->assertSame('active', $this->room->fresh()->status);
    }

    public function test_removed_message_attachment_cannot_be_fetched_by_its_old_link(): void
    {
        $this->actingAsPersonalAppUser($this->owner)->postJson(route('communication.store', $this->room), [
            'files' => [UploadedFile::fake()->createWithContent('file.txt', 'secret')],
        ])->assertOk();
        $file = CommunicationMessageFile::firstOrFail();
        $file->message->update(['removed_at' => now()]);
        $this->get(route('communication.file', [$this->room, $file]))->assertNotFound();
    }

    public function test_html_upload_is_forced_to_download_instead_of_executing_on_erp_origin(): void
    {
        $this->actingAsPersonalAppUser($this->owner)->postJson(route('communication.store', $this->room), [
            'files' => [UploadedFile::fake()->createWithContent('page.html', '<html><script>alert(1)</script></html>')],
        ])->assertOk();
        $file = CommunicationMessageFile::firstOrFail();
        $response = $this->get(route('communication.file', [$this->room, $file]))->assertOk();
        $this->assertStringStartsWith('attachment;', $response->headers->get('Content-Disposition'));
        $response->assertHeader('Content-Type', 'application/octet-stream');
        $response->assertHeader('Content-Security-Policy', "sandbox; default-src 'none'");
        $this->get(route('communication.file', [$this->room, $file, 'raw' => 1]))
            ->assertHeader('Content-Type', 'application/octet-stream');
    }

    public function test_pdf_opens_in_an_authenticated_viewer_and_preserves_original_download(): void
    {
        $bytes = file_get_contents(base_path('tests/Fixtures/receipt-continuation.pdf'));
        $this->actingAsPersonalAppUser($this->owner)->postJson(route('communication.store', $this->room), [
            'files' => [UploadedFile::fake()->createWithContent('영수증.pdf', $bytes)],
        ])->assertOk();
        $file = CommunicationMessageFile::firstOrFail();
        $this->assertSame('application/pdf', $file->mime_type);
        $this->get(route('communication.file', [$this->room, $file]))
            ->assertOk()->assertViewIs('communication.file-preview')
            ->assertViewHas('file', fn ($shown) => $shown->is($file))
            ->assertViewHas('contentUrl', route('communication.file', [$this->room, $file, 'raw' => 1]))
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertSee('영수증.pdf');

        $raw = $this->get(route('communication.file', [$this->room, $file, 'raw' => 1]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Security-Policy', "sandbox; default-src 'none'");
        $this->assertSame($bytes, $raw->streamedContent());

        $download = $this->get(route('communication.file', [$this->room, $file, 'download' => 1]))
            ->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        $this->assertStringStartsWith('attachment;', $download->headers->get('Content-Disposition'));
        $this->assertSame($bytes, $download->streamedContent());

        $outsider = $this->person('PDF outsider');
        foreach (['', '?raw=1', '?download=1'] as $query) {
            $this->actingAsPersonalAppUser($outsider)->get(route('communication.file', [$this->room, $file]).$query)->assertForbidden();
        }
        $this->actingAsPersonalAppUser($this->owner);
        $otherRoom = $this->room->replicate();
        $otherRoom->name = 'Another private room';
        $otherRoom->save();
        app(CommunicationService::class)->addMember($otherRoom, $this->owner, 'owner');
        foreach (['', '?raw=1', '?download=1'] as $query) {
            $this->get(route('communication.file', [$otherRoom, $file]).$query)->assertNotFound();
        }
        $file->message->update(['removed_at' => now()]);
        foreach (['', '?raw=1', '?download=1'] as $query) {
            $this->get(route('communication.file', [$this->room, $file]).$query)->assertNotFound();
        }
    }

    public function test_presence_does_not_write_on_every_foreground_poll(): void
    {
        $service = app(CommunicationService::class);
        $service->touchPresence($this->owner, $this->room);
        $member = $this->room->activeMembers()->firstOrFail();
        $seen = $member->last_seen_at->toIso8601String();
        $this->travel(8)->seconds();
        $service->touchPresence($this->owner, $this->room);
        $this->assertSame($seen, $member->fresh()->last_seen_at->toIso8601String());
        $this->travel(60)->seconds();
        $service->touchPresence($this->owner, $this->room);
        $this->assertNotSame($seen, $member->fresh()->last_seen_at->toIso8601String());
    }

    public function test_reinviting_or_rejoining_does_not_demote_the_room_owner(): void
    {
        $memberUser = $this->person('Member');
        $service = app(CommunicationService::class);
        $service->addMember($this->room, $memberUser);
        $this->assertTrue($service->invite($memberUser, $this->room, $this->owner->employee));
        $this->assertSame('owner', $this->room->activeMembers()->where('user_id', $this->owner->id)->value('role'));
        $this->assertDatabaseCount('communication_notifications', 0);

        $this->room->update(['type' => CommunicationRoom::TYPE_TOPIC]);
        $this->assertTrue($service->joinRoom($this->owner, $this->room));
        $this->assertSame('owner', $this->room->activeMembers()->where('user_id', $this->owner->id)->value('role'));
    }

    public function test_contacts_and_invites_require_an_active_personal_app_account(): void
    {
        $eligible = $this->person('Eligible foreman');
        $worker = $this->person('Worker');
        $worker->update(['access_role' => 'worker']);
        $suspended = $this->person('Suspended');
        $suspended->update(['account_status' => 'suspended']);
        $former = $this->person('Former');
        $former->employee->update(['employment_status' => 'terminated']);
        $noAccount = Employee::create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'name' => 'No login', 'employment_status' => 'active',
        ]);
        $service = app(CommunicationService::class);
        $this->assertSame([$eligible->employee_id], $service->directCandidatesForUser($this->owner)->pluck('id')->all());
        $this->assertSame([$eligible->employee_id], $service->inviteCandidates($this->owner, $this->room)->pluck('id')->all());
        $this->actingAsPersonalAppUser($this->owner);
        foreach ([$worker->employee_id, $suspended->employee_id, $former->employee_id, $noAccount->id] as $employeeId) {
            $this->postJson(route('communication.invite', $this->room), ['employee_id' => $employeeId])->assertForbidden();
        }
        $this->postJson(route('communication.direct.start'), ['employee_id' => $worker->employee_id])->assertForbidden();
        $this->assertSame(1, $this->room->activeMembers()->count());
    }

    public function test_phone_room_creation_cannot_create_an_unprotected_announcement_room(): void
    {
        $this->owner->update(['access_role' => 'site_manager']);
        $this->actingAsPersonalAppUser($this->owner)->postJson(route('communication.room.store'), [
            'name' => 'Not a normal chat room', 'type' => CommunicationRoom::TYPE_SITE_ANNOUNCEMENT,
            'site_id' => $this->site->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->assertDatabaseMissing('communication_rooms', ['name' => 'Not a normal chat room']);

        // Existing ERP-managed announcements keep the lead-only rule even if their
        // legacy is_read_only flag was incorrectly stored as false.
        $this->room->update(['type' => CommunicationRoom::TYPE_SITE_ANNOUNCEMENT, 'is_read_only' => false]);
        $memberUser = $this->person('Member');
        $service = app(CommunicationService::class);
        $service->addMember($this->room, $memberUser);
        $this->assertFalse($service->canPost($memberUser, $this->room));
        $this->assertTrue($service->canPost($this->owner, $this->room));
    }

    public function test_searching_beyond_the_initial_people_page_can_start_a_direct_conversation(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->person('A Person '.$i);
        }
        $target = $this->person('Z Search result');
        $service = app(CommunicationService::class);
        $this->assertFalse($service->directCandidatesForUser($this->owner)->contains('id', $target->employee_id));
        $this->assertTrue($service->directCandidatesForUser($this->owner, 'Search result')->contains('id', $target->employee_id));
        $this->actingAsPersonalAppUser($this->owner)->post(route('communication.direct.start'), ['employee_id' => $target->employee_id])
            ->assertRedirect();
        $this->assertDatabaseHas('communication_rooms', ['type' => CommunicationRoom::TYPE_DIRECT]);
    }
}
