<?php

namespace Tests\Feature;

use App\Models\CommunicationMessage;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Site;
use App\Models\User;
use App\Services\Communication\CommunicationService;
use App\Services\Communication\MessageSearch;
use App\Services\Communication\RoomStreamService;
use App\Services\Push\ChatPushNotifier;
use App\Services\Push\WebPushSender;
use App\Support\AiInformationAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class ChatAssistantAudienceRetentionTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Site $site;

    private CommunicationRoom $room;

    private User $original;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->company = Company::create(['code' => 'RETAIN', 'name' => 'Retention fixture', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $this->company->id, 'code' => 'RETAIN-A', 'name' => 'Site A', 'status' => 'active']);
        $this->room = CommunicationRoom::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'name' => 'Retained room', 'type' => CommunicationRoom::TYPE_GROUP, 'status' => 'active']);
        $this->original = $this->person('Original reader');
    }

    private function person(string $name): User
    {
        $employee = Employee::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'name' => $name, 'employment_status' => 'active']);
        $user = User::factory()->create(['employee_id' => $employee->id, 'access_role' => 'site_manager',
            'access_scope' => 'site', 'allowed_company_id' => $this->company->id,
            'allowed_site_id' => $this->site->id, 'account_status' => 'active']);
        app(CommunicationService::class)->addMember($this->room, $user);
        $this->room->activeMembers()->where('user_id', $user->id)->update(['notify_level' => CommunicationRoom::NOTIFY_ALL]);

        return $user->fresh(['employee']);
    }

    private function message(array $extra = []): CommunicationMessage
    {
        return CommunicationMessage::create($extra + ['communication_room_id' => $this->room->id,
            'company_id' => $this->company->id, 'kind' => CommunicationMessage::KIND_MESSAGE,
            'sender_user_id' => $this->original->id, 'sender_employee_id' => $this->original->employee_id,
            'body' => 'Ordinary conversation', 'status' => 'active', 'sent_at' => now()->subMinute()]);
    }

    private function answer(array $extra = []): CommunicationMessage
    {
        return $this->message($extra + ['kind' => CommunicationMessage::KIND_SYSTEM,
            'sender_user_id' => null, 'sender_employee_id' => null, 'body' => '❓ Restricted technical finding',
            'sent_at' => now(), 'payload' => ['bot' => 'chat_ask', 'assistant_provider' => 'openai',
                'reader_access' => [(string) $this->original->id => AiInformationAccess::context($this->original)]]]);
    }

    public function test_original_reader_retains_access_but_role_change_hides_the_persisted_answer(): void
    {
        $answer = $this->answer();
        $this->actingAs($this->original);
        $this->assertTrue(CommunicationMessage::whereKey($answer->id)->exists());
        $this->assertTrue($answer->canReadAssistant($this->original));

        $this->original->update(['access_role' => 'foreman']);
        $changed = $this->original->fresh(['employee']);
        $this->actingAs($changed);
        $this->assertTrue(app(CommunicationService::class)->canAccessRoom($changed, $this->room));
        $this->assertFalse(CommunicationMessage::whereKey($answer->id)->exists());
        $this->assertFalse($answer->canReadAssistant($changed));
    }

    public function test_later_member_cannot_find_old_ai_content_in_stream_search_pins_or_latest_preview(): void
    {
        $human = $this->message();
        $answer = $this->answer(['is_pinned' => true]);
        $future = $this->person('Later member');
        $this->actingAs($future);
        $this->assertTrue(app(CommunicationService::class)->canAccessRoom($future, $this->room));
        $this->assertNull(CommunicationMessage::find($answer->id));
        $this->assertFalse($answer->canReadAssistant($future));
        $this->assertSame([], app(MessageSearch::class)->search($future, 'Restricted', $this->room));
        $this->assertSame([], app(CommunicationService::class)->pinsFor($this->room));
        $stream = app(RoomStreamService::class)->since($this->room, $future, 0);
        $this->assertContains($human->id, array_column($stream['messages'], 'id'));
        $this->assertNotContains($answer->id, array_column($stream['messages'], 'id'));
        $latest = $this->room->fresh()->latestMessage;
        $this->assertNotSame($answer->id, $latest?->id);
    }

    public function test_company_or_site_reassignment_invalidates_old_access_even_while_room_membership_remains(): void
    {
        $answer = $this->answer();
        $newSite = Site::create(['company_id' => $this->company->id, 'code' => 'RETAIN-B', 'name' => 'Site B', 'status' => 'active']);
        $this->original->update(['allowed_site_id' => $newSite->id]);
        $changed = $this->original->fresh(['employee']);
        $this->actingAs($changed);
        $this->assertFalse(app(CommunicationService::class)->canAccessRoom($changed, $this->room));
        $this->assertFalse(CommunicationMessage::whereKey($answer->id)->exists());
        $this->assertFalse($answer->canReadAssistant($changed));
    }

    public function test_background_queries_preserve_records_but_push_checks_each_current_recipient(): void
    {
        $answer = $this->answer();
        $future = $this->person('Later recipient');
        $this->assertFalse(auth()->check());
        $this->assertNotNull(CommunicationMessage::find($answer->id));
        $sender = Mockery::mock(WebPushSender::class);
        $sender->shouldReceive('available')->andReturn(true);
        $sender->shouldReceive('sendToUsers')->once()
            ->withArgs(fn (array $users, array $payload): bool => $users === [(int) $this->original->id]
                && ! in_array($future->id, $users, true) && str_contains($payload['body'], 'Restricted'))
            ->andReturn(1);
        $this->assertSame(1, (new ChatPushNotifier($sender))->notify($answer));

        $this->original->update(['access_role' => 'foreman']);
        $this->assertSame(0, (new ChatPushNotifier($sender))->notify($answer));
    }

    public function test_malformed_envelopes_fail_closed_without_hiding_human_or_legacy_messages(): void
    {
        $human = $this->message(['payload' => ['reader_access' => null]]);
        $legacy = $this->answer(['payload' => ['bot' => 'chat_ask', 'assistant_provider' => 'openai']]);
        $bad = [];
        foreach ([null, [], 'invalid', array_fill(0, (int) $this->original->id + 1, AiInformationAccess::context($this->original))] as $access) {
            $bad[] = $this->answer(['payload' => ['bot' => 'chat_ask', 'reader_access' => $access]]);
        }
        $this->actingAs($this->original);
        $this->assertTrue(CommunicationMessage::whereKey($human->id)->exists());
        $this->assertTrue(CommunicationMessage::whereKey($legacy->id)->exists());
        foreach ($bad as $answer) {
            $this->assertFalse(CommunicationMessage::whereKey($answer->id)->exists());
            $this->assertFalse($answer->canReadAssistant($this->original));
        }
    }

    public function test_inactive_employment_cannot_read_a_matching_stored_hash(): void
    {
        $answer = $this->answer();
        $this->original->employee->update(['employment_status' => 'inactive']);
        $inactive = $this->original->fresh(['employee']);
        $this->actingAs($inactive);
        $this->assertFalse(CommunicationMessage::whereKey($answer->id)->exists());
        $this->assertFalse($answer->canReadAssistant($inactive));
    }
}
