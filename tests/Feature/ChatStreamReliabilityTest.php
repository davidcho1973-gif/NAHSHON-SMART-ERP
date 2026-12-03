<?php

namespace Tests\Feature;

use App\Models\CommunicationMessage;
use App\Models\CommunicationMessageRead;
use App\Models\CommunicationNotification;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Site;
use App\Models\User;
use App\Services\Communication\CommunicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ChatStreamReliabilityTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    private CommunicationRoom $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $company = Company::create(['code' => 'RELIABLE', 'name' => 'Stream fixture', 'status' => 'active']);
        $site = Site::create(['company_id' => $company->id, 'code' => 'STREAM', 'name' => 'Fixture site', 'status' => 'active']);
        $employee = Employee::create(['company_id' => $company->id, 'site_id' => $site->id,
            'first_name' => 'Stream', 'last_name' => 'Reader', 'employment_status' => 'active']);
        $this->viewer = User::factory()->create(['employee_id' => $employee->id,
            'access_role' => 'foreman', 'access_scope' => 'self', 'account_status' => 'active']);
        $this->room = CommunicationRoom::create(['company_id' => $company->id, 'site_id' => $site->id,
            'type' => CommunicationRoom::TYPE_SITE_CHAT, 'name' => 'Stream fixture', 'status' => 'active']);
        app(CommunicationService::class)->ensureRoomMember($this->room, $employee);
        $this->actingAsPersonalAppUser($this->viewer);
    }

    private function say(string $body = 'Fixture message', ?int $parent = null): CommunicationMessage
    {
        return CommunicationMessage::create(['communication_room_id' => $this->room->id,
            'kind' => CommunicationMessage::KIND_SYSTEM, 'body' => $body, 'parent_id' => $parent, 'status' => 'active']);
    }

    private function poll(array $previous = [], array $extra = []): array
    {
        return $this->getJson(route('communication.stream', array_merge([
            'room' => $this->room, 'after' => $previous['lastId'] ?? 0,
            'changed' => $previous['cursor'] ?? null,
        ], $extra)))->assertOk()->json();
    }

    public function test_bulk_changes_do_not_starve_new_messages_or_drop_later_changes(): void
    {
        $ids = [];
        for ($i = 0; $i < 230; $i++) {
            $ids[] = $this->say()->id;
        }
        $page = $this->poll();
        $this->travel(10)->seconds();
        CommunicationMessage::whereIn('id', $ids)->update(['body' => 'Edited together', 'edited_at' => now(), 'updated_at' => now()]);
        $new = $this->say('Fresh message');
        $this->travel(10)->seconds();
        $page = $this->poll($page);
        $this->assertContains($new->id, array_column($page['messages'], 'id'), 'Old edits must not block new messages.');
        $seen = array_column($page['messages'], 'id');
        for ($i = 0; $i < 3; $i++) {
            $this->travel(10)->seconds();
            $page = $this->poll($page);
            $this->assertLessThanOrEqual(200, count($page['messages']));
            $seen = array_merge($seen, array_column($page['messages'], 'id'));
        }
        $this->assertSame([], array_values(array_diff($ids, $seen)), 'Every changed row must eventually reach the client.');
    }

    public function test_a_full_new_message_page_does_not_mark_the_unfetched_tail_read(): void
    {
        $page = $this->poll(['lastId' => $this->say()->id]);
        for ($i = 0; $i < 130; $i++) {
            $last = $this->say();
        }
        $notification = CommunicationNotification::create(['user_id' => $this->viewer->id, 'employee_id' => $this->viewer->employee_id,
            'communication_room_id' => $this->room->id, 'communication_message_id' => $last->id,
            'type' => 'mention', 'title' => 'Unfetched message']);
        $page = $this->poll($page);
        $this->assertLessThan($last->id, $page['lastId']);
        $this->assertSame($page['lastId'], (int) $this->room->members()->first()->last_read_message_id);
        $this->assertSame(30, $page['unreadCount']);
        $this->assertNull($notification->fresh()->read_at);
        $this->assertDatabaseMissing('communication_message_reads', ['communication_message_id' => $last->id, 'user_id' => $this->viewer->id]);
        $page = $this->poll($page);
        $this->assertSame($last->id, $page['lastId']);
        $this->assertSame(0, $page['unreadCount']);
        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_opening_the_page_shell_does_not_read_messages_before_the_stream_arrives(): void
    {
        $message = $this->say();
        $this->get(route('communication.show', ['room' => $this->room, 'focus' => $message->id]))->assertOk();
        $this->assertNull($this->room->members()->first()->last_read_message_id);
        $this->assertDatabaseMissing('communication_message_reads', ['communication_message_id' => $message->id]);
    }

    public function test_opening_old_search_results_does_not_read_the_newest_messages(): void
    {
        $focus = $this->say();
        for ($i = 0; $i < 130; $i++) {
            $latest = $this->say();
        }
        $page = $this->poll([], ['focus' => $focus->id]);
        $this->assertLessThan($latest->id, $page['lastId']);
        $this->assertSame($page['lastId'], (int) $this->room->members()->first()->last_read_message_id);
        $this->assertSame(31, app(CommunicationService::class)->unreadCountsForUser($this->viewer)[$this->room->id]);
    }

    public function test_read_watermark_never_moves_back_when_an_older_window_arrives(): void
    {
        $old = $this->say();
        for ($i = 0; $i < 130; $i++) {
            $latest = $this->say();
        }
        $this->poll();
        $this->poll([], ['focus' => $old->id]);
        $this->assertSame($latest->id, (int) $this->room->members()->first()->last_read_message_id);
    }

    public function test_repeated_polling_preserves_the_original_read_receipt(): void
    {
        $message = $this->say();
        $first = $this->poll();
        $readAt = CommunicationMessageRead::where('communication_message_id', $message->id)->first()->read_at;
        $this->travel(10)->seconds();
        $message->update(['body' => 'Edited later', 'edited_at' => now()]);
        $this->poll($first);
        $this->assertTrue($readAt->equalTo(CommunicationMessageRead::where('communication_message_id', $message->id)->first()->read_at));
    }

    public function test_deleting_a_reply_refreshes_its_parent_count_on_other_screens(): void
    {
        $parent = $this->say('Question');
        $reply = $this->say('Answer', $parent->id);
        $this->travel(10)->seconds();
        $first = $this->poll();
        $this->travel(10)->seconds();
        app(CommunicationService::class)->removeMessage($this->viewer, $reply);
        $next = $this->poll($first);
        $parentRow = collect($next['messages'])->firstWhere('id', $parent->id);
        $this->assertNotNull($parentRow);
        $this->assertSame(0, $parentRow['replyCount']);
    }

    public function test_reading_an_unchanged_room_does_not_issue_one_receipt_query_per_message(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $this->say();
        }
        $chat = app(CommunicationService::class);
        $chat->markRoomRead($this->viewer, $this->room);
        DB::enableQueryLog();
        try {
            $chat->markRoomRead($this->viewer, $this->room);
            $queries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'communication_message_reads'));
            $this->assertLessThanOrEqual(2, $queries->count(), 'Receipt lookup must stay bounded as history grows.');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_changes_committed_while_building_a_response_remain_eligible_next_poll(): void
    {
        $message = $this->say('Before');
        $this->travel(10)->seconds();
        $this->partialMock(CommunicationService::class, function ($mock) use ($message): void {
            $mock->shouldReceive('presence')->once()->andReturnUsing(function () use ($message): array {
                $this->travel(5)->seconds();
                $message->update(['body' => 'During response', 'edited_at' => now()]);
                $this->travel(5)->seconds();

                return [];
            });
            $mock->shouldReceive('presence')->andReturn([]);
        });
        $first = $this->poll();
        $this->assertSame('Before', $first['messages'][0]['body']);
        $next = $this->poll($first);
        $this->assertSame('During response', collect($next['messages'])->firstWhere('id', $message->id)['body'] ?? null);
    }

    public function test_invalid_change_cursors_do_not_prevent_new_message_delivery(): void
    {
        $first = $this->say();
        $latest = $this->say();
        foreach (['invalid', 'v1:bad-base64', 'v1:'.base64_encode('{"since":[],"until":null}'), now()->addDay()->toIso8601String()] as $cursor) {
            $next = $this->poll(['lastId' => $first->id, 'cursor' => $cursor]);
            $this->assertContains($latest->id, array_column($next['messages'], 'id'));
        }
    }

    public function test_entering_an_empty_room_clears_its_invitation_after_the_stream_loads(): void
    {
        $invite = CommunicationNotification::create(['user_id' => $this->viewer->id, 'employee_id' => $this->viewer->employee_id,
            'communication_room_id' => $this->room->id, 'type' => 'invite', 'title' => 'Invitation']);
        $this->get(route('communication.show', ['room' => $this->room]))->assertOk();
        $this->assertNull($invite->fresh()->read_at);
        $this->assertSame([], $this->poll()['messages']);
        $this->assertNotNull($invite->fresh()->read_at);
        $this->assertNull($this->room->members()->first()->last_read_message_id);
    }

    public function test_marking_an_empty_room_read_is_a_valid_no_message_operation(): void
    {
        app(CommunicationService::class)->markRoomRead($this->viewer, $this->room);
        $this->assertNull($this->room->members()->first()->last_read_message_id);
        $this->assertDatabaseCount('communication_message_reads', 0);
    }
}
