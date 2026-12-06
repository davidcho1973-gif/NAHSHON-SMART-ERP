<?php

namespace Tests\Feature;

use App\Models\CommunicationMessage;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\OpsIntakeBatch;
use App\Models\OpsIntakeItem;
use App\Models\OpsLaborReport;
use App\Models\Site;
use App\Models\User;
use App\Services\Ops\RoomConversationReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 모든 대화방을 읽는다 — 상황실만이 아니라 공정운영방·자재방·현장방·팀방까지.
 *
 * 2026-12-06 샘플 시연: 공정운영방(주제방)에 올린 작업 보고를 AI 가 읽지 않았다.
 * 오너 지시: «모든 대화방을 다 읽고, 공정이면 현장 운영에, 재무면 재무에 넣어라».
 *
 * 지키는 것:
 *  1. 주제방 대화가 묶음 하나로 판독되고, 분류된 항목이 같은 길(인원 즉시 반영 등)을 탄다.
 *  2. 업체 없이 "배관 5명, 전기 3명" 이어도 두 공종 인원이 각각 남는다(서로 덮어쓰지 않음).
 *  3. 처음 켜는 방은 과거 대화를 읽지 않고, 한 번 읽은 대화는 다시 읽지 않는다.
 *  4. 막 올라온 글은 다음 회차로 미룬다.
 *  5. 맞장구·AI 답글만 있으면 AI 를 부르지 않는다.
 *  6. 1:1 대화는 기본으로 읽지 않는다.
 *  7. 방에 답글을 달지 않는다(조용히 읽기).
 *  8. 글쓴이가 소속된 현장에만 반영한다(오너 지시). 소속 없는 관리자는 방의 현장,
 *     그것도 없으면 현장 미정 — 본문 속 현장 이름으로 추측하지 않는다.
 */
class RoomConversationReaderTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $company = Company::create(['code' => 'NM', 'name' => 'NAHSHON', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $company->id, 'code' => 'CHI', 'name' => 'Chicago', 'status' => 'active']);
        $this->user = User::factory()->create(['name' => '김반장', 'access_role' => 'site_manager', 'account_status' => 'active']);
    }

    private function fakeAi(array $items): void
    {
        config(['services.gemini.api_key' => 'test-key', 'services.gemini.model' => 'gemini-3.5-flash']);
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode(['items' => $items])]]]]],
            ]),
        ]);
    }

    private function room(string $type = CommunicationRoom::TYPE_TOPIC, bool $started = true): CommunicationRoom
    {
        $room = CommunicationRoom::create(['company_id' => $this->site->company_id, 'site_id' => $this->site->id,
            'type' => $type, 'name' => '공정운영방', 'status' => 'active']);
        if ($started) {
            app(RoomConversationReader::class)->readRoom($room); // 처음 켜기 — 지금부터 읽는다
            $room->refresh();
        }

        return $room;
    }

    private function say(CommunicationRoom $room, string $body, int $minutesAgo = 5, array $payload = [], string $kind = 'message'): CommunicationMessage
    {
        $m = CommunicationMessage::create(['communication_room_id' => $room->id, 'company_id' => $room->company_id,
            'site_id' => $room->site_id, 'sender_user_id' => $this->user->id, 'kind' => $kind,
            'body' => $body, 'payload' => $payload ?: null]);
        $m->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->saveQuietly();

        return $m;
    }

    private function labor(string $trade, int $headcount): array
    {
        return ['raw_text' => "{$trade} {$headcount}명", 'speaker' => '김반장', 'category' => 'labor', 'confidence' => 90,
            'summary' => "{$trade} {$headcount}명 출역", 'target_type' => '', 'target_code' => '', 'target_name' => '',
            'occurred_on' => now()->toDateString(), 'proposed' => ['headcount' => $headcount, 'trade' => $trade], 'question' => ''];
    }

    public function test_topic_room_conversation_is_read_and_routed_like_the_ops_room(): void
    {
        $room = $this->room();
        $this->say($room, '오늘 배관 5명 2층 슬리브', 6);
        $this->say($room, '전기 3명 1층 케이블 트레이', 5);
        $this->say($room, '네', 4);
        $this->fakeAi([$this->labor('배관', 5), $this->labor('전기', 3),
            ['raw_text' => '행거 볼트 부족', 'speaker' => '김반장', 'category' => 'procurement', 'confidence' => 80,
                'summary' => '2층 행거 볼트 부족', 'target_type' => '', 'target_code' => '', 'target_name' => '',
                'occurred_on' => now()->toDateString(), 'proposed' => [], 'question' => '']]);

        $r = app(RoomConversationReader::class)->readRoom($room->refresh());

        $this->assertSame(1, $r['batches'], '방 하나의 새 대화는 묶음 하나로 읽습니다.');
        $batch = OpsIntakeBatch::query()->sole();
        $this->assertSame('room', $batch->source);
        $this->assertSame($this->site->id, $batch->site_id);
        $this->assertStringContainsString('김반장: 오늘 배관 5명', $batch->raw_text);
        $this->assertStringNotContainsString(': 네', $batch->raw_text, '맞장구는 판독에 넣지 않습니다.');
        $this->assertSame(3, OpsIntakeItem::query()->where('ops_intake_batch_id', $batch->id)->count());

        $labor = OpsLaborReport::query()->where('site_id', $this->site->id)->pluck('headcount', 'company_label')->all();
        $this->assertSame(['배관 (업체 미상)' => 5, '전기 (업체 미상)' => 3], $labor,
            '업체 없는 공종 인원은 서로 덮어쓰지 않고 각각 남아야 합니다.');

        $this->assertSame(3, CommunicationMessage::query()->where('communication_room_id', $room->id)->count(), '방에 답글을 달지 않습니다.');
    }

    public function test_history_is_not_read_and_nothing_is_read_twice(): void
    {
        $room = $this->room(started: false);
        $this->say($room, '지난주 배관 끝났습니다', 60 * 24 * 3);
        $this->fakeAi([$this->labor('배관', 5)]);

        $first = app(RoomConversationReader::class)->readRoom($room);
        $this->assertTrue($first['initialized'] ?? false);
        $this->assertSame(0, OpsIntakeBatch::query()->count(), '처음 켤 때 지난 대화를 오늘 일로 읽으면 안 됩니다.');

        $this->say($room, '오늘 배관 5명 투입', 5);
        app(RoomConversationReader::class)->readRoom($room->refresh());
        app(RoomConversationReader::class)->readRoom($room->refresh());

        $this->assertSame(1, OpsIntakeBatch::query()->count(), '한 번 읽은 대화는 다시 판독하지 않습니다.');
    }

    public function test_messages_still_being_written_wait_for_the_next_round(): void
    {
        $room = $this->room();
        $this->say($room, '배관 5명 지금 들어갑니다', 0);
        $this->fakeAi([$this->labor('배관', 5)]);

        $r = app(RoomConversationReader::class)->readRoom($room->refresh());

        $this->assertSame(0, $r['batches']);
        $this->assertSame(0, OpsIntakeBatch::query()->count());
    }

    public function test_acknowledgements_and_bot_replies_do_not_call_the_ai(): void
    {
        $room = $this->room();
        $this->say($room, 'ㅇㅋ 감사합니다', 5);
        $this->say($room, '👍', 5);
        $this->say($room, '읽었습니다 — 2건 인식했습니다.', 5, ['bot' => 'ops_ai_reply']);
        $this->say($room, '시스템 안내 문구입니다', 5, [], CommunicationMessage::KIND_SYSTEM);
        Http::fake();

        $r = app(RoomConversationReader::class)->readRoom($room->refresh());

        $this->assertSame(0, $r['batches']);
        $this->assertSame(4, $r['skipped']);
        Http::assertNothingSent();
        $this->assertSame(0, OpsIntakeBatch::query()->count());
    }

    public function test_direct_messages_are_not_read_by_default(): void
    {
        $this->room(CommunicationRoom::TYPE_DIRECT, started: false);
        $topic = $this->room(CommunicationRoom::TYPE_TOPIC, started: false);
        $ops = $this->room(CommunicationRoom::TYPE_SITE_OPS, started: false);

        $ids = app(RoomConversationReader::class)->rooms()->pluck('id')->all();

        $this->assertSame([$topic->id], $ids, '1:1 은 개인 대화라 읽지 않고, 상황실은 글마다 따로 읽습니다.');

        config(['ops.read_rooms.include_direct' => true]);
        $this->assertCount(2, app(RoomConversationReader::class)->rooms());
    }

    public function test_analysis_goes_only_to_the_authors_own_site(): void
    {
        $indiana = Site::create(['company_id' => $this->site->company_id, 'code' => 'IND', 'name' => 'Indiana', 'status' => 'active']);
        $worker = \App\Models\Employee::create(['company_id' => $this->site->company_id, 'site_id' => $indiana->id,
            'name' => '박반장', 'employment_status' => 'active']);
        $indianaUser = User::factory()->create(['name' => '박반장', 'employee_id' => $worker->id,
            'access_role' => 'site_manager', 'account_status' => 'active']);
        $ceo = User::factory()->create(['name' => '사장', 'access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active']);

        // 현장 없는 회사방: 인디애나 반장이 "Chicago" 를 말해도 인디애나로, 사장 글은 현장 미정으로.
        $company = CommunicationRoom::create(['company_id' => $this->site->company_id, 'type' => CommunicationRoom::TYPE_COMPANY,
            'name' => '회사방', 'status' => 'active']);
        app(RoomConversationReader::class)->readRoom($company);
        foreach ([[$indianaUser, 'Chicago 쪽 자재 보내고 우리 배관 4명 투입'], [$ceo, 'Chicago 현장 이번주 마감 확인 바랍니다']] as [$who, $text]) {
            $m = CommunicationMessage::create(['communication_room_id' => $company->id, 'sender_user_id' => $who->id, 'kind' => 'message', 'body' => $text]);
            $m->forceFill(['created_at' => now()->subMinutes(5)])->saveQuietly();
        }
        // 시카고 현장방에 인디애나 반장이 쓴 글도 인디애나로.
        $chicagoRoom = $this->room(CommunicationRoom::TYPE_SITE_CHAT);
        $m = CommunicationMessage::create(['communication_room_id' => $chicagoRoom->id, 'site_id' => $this->site->id,
            'sender_user_id' => $indianaUser->id, 'kind' => 'message', 'body' => '내일 인디애나 배관 6명 투입']);
        $m->forceFill(['created_at' => now()->subMinutes(5)])->saveQuietly();
        $this->fakeAi([$this->labor('배관', 4)]);

        app(RoomConversationReader::class)->readRoom($company->refresh());
        app(RoomConversationReader::class)->readRoom($chicagoRoom->refresh());

        $sites = OpsIntakeBatch::query()->orderBy('id')->get()->map(fn ($b) => [$b->site_id, mb_substr($b->raw_text, 8, 3)])->all();
        $this->assertSame([[$indiana->id, '박반장'], [null, '사장:'], [$indiana->id, '박반장']], $sites);
        $this->assertSame(0, OpsIntakeBatch::query()->where('site_id', $this->site->id)->count(),
            '시카고 이름이 나오거나 시카고 방에 썼어도, 글쓴이 소속이 아니면 시카고에 반영하지 않습니다.');
    }

    public function test_command_runs_all_rooms(): void
    {
        $room = $this->room();
        $this->say($room, '배관 5명 2층 슬리브', 5);
        $this->fakeAi([$this->labor('배관', 5)]);

        $this->artisan('ops:read-rooms')->assertExitCode(0);

        $this->assertSame(1, OpsIntakeBatch::query()->where('source', 'room')->count());
    }
}
