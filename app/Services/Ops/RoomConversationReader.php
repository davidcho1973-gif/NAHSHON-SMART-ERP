<?php

namespace App\Services\Ops;

use App\Models\CommunicationMessage;
use App\Models\CommunicationRoom;
use App\Models\Site;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 회사 대화방 전체를 읽어 업무로 보낸다 — 공정이면 공정, 자재면 조달, 돈이면 재무.
 *
 * 원인(2026-12-06 샘플 시연): AI 는 «현장 상황실» 유형 방 하나만 읽었다. 실제 업무 대화가
 * 오가는 공정운영방·자재구매 신청방·현장방·팀방의 글은 아무 모듈에도 닿지 않았다.
 * 오너 지시: «모든 대화방을 다 읽고, 공정이면 현장 운영에, 재무면 재무에 — 네가 파악해서 넣어라».
 *
 * 분류와 도착지는 새로 만들지 않는다. 상황실 판독기(OpsIntakeAnalyzer)가 이미 18갈래로
 * 나누고(공정·계획·자재·인력·지출·이슈·검사·지시·승인·결정·준비·제출물·청구·설치·인허가·
 * 인사·사무·잡담), OpsModuleRouter 가 인원은 즉시, 공정·자재는 확인 후, 돈은 항상 확인 후로
 * 보낸다. 이 클래스는 <b>읽는 방을 넓히는 일</b>만 한다 — 같은 길(analyzeNow)을 탄다.
 *
 * 읽는 방식
 *  · 글마다 AI 를 부르지 않고, 방마다 마지막으로 읽은 글 뒤의 대화를 묶어 한 번에 읽는다.
 *    "네", "ㅇㅋ" 같은 답은 앞 글 맥락이 있어야 뜻이 생기고, 비용도 묶는 편이 훨씬 적다.
 *  · 방에 답글을 달지 않는다(조용히 읽기). 결과는 현장 상황실 «올라온 것» 과 각 모듈에 쌓인다.
 *  · 막 올라온 글(2분 이내)은 다음 회차로 미룬다 — 대화가 이어지는 중이다.
 *  · 처음 켤 때 과거 대화는 읽지 않는다. 판독기는 "오늘" 을 기준으로 날짜를 해석하므로
 *    지난 대화를 오늘 일로 잘못 적는다.
 *  · 현장 상황실(site_ops)은 지금처럼 글마다 바로 읽고 답한다(OpsRoomAutoReader).
 *  · 1:1·AI 비서방은 기본으로 읽지 않는다(개인 대화). 설정으로만 켠다.
 *
 * 어느 현장에 반영하나 (오너 지시 2026-12-06: «글쓴이가 소속된 현장에만 반영»)
 *  1. 글쓴이의 소속 현장(직원 기록의 현장, 없으면 현장 단위 계정의 허용 현장).
 *  2. 소속 현장이 없는 사람(전 현장 관리자)이면 그 방의 현장.
 *  3. 둘 다 없으면 현장 미정으로 둔다. 본문에 나온 현장 이름으로 <b>추측하지 않는다</b> —
 *     B현장 사람이 A현장 이야기를 했다고 A현장 공정표가 움직이면 안 된다.
 */
class RoomConversationReader
{
    public const CURSOR = 'ops_read_cursor';

    /** 묶어서 조용히 읽는 방. 상황실은 글마다 따로 읽으므로 여기 없다. */
    public const BULK_TYPES = [
        CommunicationRoom::TYPE_SITE_CHAT,
        CommunicationRoom::TYPE_SITE_ANNOUNCEMENT,
        CommunicationRoom::TYPE_COMPANY,
        CommunicationRoom::TYPE_TEAM,
        CommunicationRoom::TYPE_TOPIC,
        CommunicationRoom::TYPE_GROUP,
    ];

    private const SETTLE_SECONDS = 120;

    private const MAX_MESSAGES = 150;

    private const MAX_CHARS = 12000;

    public function __construct(private readonly OpsIntakeService $intake) {}

    /** @return Collection<int, CommunicationRoom> */
    public function rooms(): Collection
    {
        $types = self::BULK_TYPES;
        if (config('ops.read_rooms.include_direct', false)) {
            $types[] = CommunicationRoom::TYPE_DIRECT;
        }

        return CommunicationRoom::query()->active()->whereIn('type', $types)->orderBy('id')->get();
    }

    /** @return array{rooms: int, batches: int, skipped: int, failed: int} */
    public function run(): array
    {
        $totals = ['rooms' => 0, 'batches' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ($this->rooms() as $room) {
            $r = $this->readRoom($room);
            $totals['rooms']++;
            $totals['batches'] += $r['batches'];
            $totals['skipped'] += $r['skipped'];
            $totals['failed'] += $r['failed'];
        }

        return $totals;
    }

    /** @return array{batches: int, skipped: int, failed: int, initialized?: bool} */
    public function readRoom(CommunicationRoom $room): array
    {
        $none = ['batches' => 0, 'skipped' => 0, 'failed' => 0];
        $payload = (array) $room->payload;

        if (! array_key_exists(self::CURSOR, $payload)) {
            // 처음 켜는 방: 지금부터 읽는다(과거 대화는 날짜를 오늘로 잘못 읽는다).
            $this->advance($room, (int) CommunicationMessage::query()->where('communication_room_id', $room->id)->max('id'));

            return $none + ['initialized' => true];
        }

        $messages = CommunicationMessage::query()
            ->where('communication_room_id', $room->id)
            ->where('id', '>', (int) $payload[self::CURSOR])
            ->where('created_at', '<=', now()->subSeconds(self::SETTLE_SECONDS))
            ->orderBy('id')
            ->limit(self::MAX_MESSAGES)
            ->with([
                'senderUser:id,name,employee_id,access_scope,allowed_site_id',
                'senderUser.employee:id,site_id',
                'senderEmployee:id,name,site_id',
                'files',
            ])
            ->get();
        if ($messages->isEmpty()) {
            return $none;
        }

        $readable = $messages->filter(fn (CommunicationMessage $m): bool => $this->worthReading($m));
        $result = $none;
        $result['skipped'] = $messages->count() - $readable->count();

        // 글쓴이 소속 현장 + 발언자별로 나눠 읽는다.
        // 예전에는 현장으로만 묶어 2명 이상이 같은 10분 창에 말하면 created_by_id=null 이 되어
        // 공종별 일일보고(DailyTradeReport)와 보고자(reportedBy)에서 통째로 탈락했다.
        $grouped = $readable->groupBy(fn (CommunicationMessage $m): string => $this->siteFor($m, $room).':'.((int) ($m->sender_user_id ?: 0)));
        foreach ($grouped as $group) {
            $siteId = $this->siteFor($group->first(), $room);
            $senderId = $group->first()->sender_user_id ? (int) $group->first()->sender_user_id : null;
            foreach ($this->chunks($group) as $chunk) {
                try {
                    $photoFiles = $chunk->flatMap(fn (CommunicationMessage $m) => $m->files->where('kind', \App\Models\CommunicationMessageFile::KIND_IMAGE))->values()->all();
                    $text = $chunk
                        ->filter(fn (CommunicationMessage $m): bool => trim((string) $m->body) !== '')
                        ->map(fn (CommunicationMessage $m): string => $this->line($m))
                        ->implode("\n");

                    $this->intake->analyzeNow(
                        $text,
                        $siteId ? Site::find($siteId) : null,
                        $senderId,
                        'room',
                        (int) $chunk->first()->id,
                        inferSite: false,
                        chatPhotoFiles: $photoFiles,
                    );
                    $result['batches']++;
                } catch (Throwable $e) {
                    // 한 묶음이 실패해도 방 읽기는 끝까지 간다. 같은 글을 다시 판독하면 항목이
                    // 두 번 생기므로(판독은 비멱등) 커서는 그대로 앞으로 간다 — 실패는 기록으로 남긴다.
                    report($e);
                    Log::warning('대화방 판독 실패(room '.$room->id.'): '.$e->getMessage());
                    $result['failed']++;
                }
            }
        }

        $this->advance($room, (int) $messages->last()->id);

        return $result;
    }

    /** 반영할 현장: 글쓴이 소속 → (소속 없는 관리자면) 방의 현장 → 없음(0). */
    private function siteFor(CommunicationMessage $m, CommunicationRoom $room): int
    {
        $employeeSite = $m->senderEmployee?->site_id ?: $m->senderUser?->employee?->site_id;
        if ($employeeSite) {
            return (int) $employeeSite;
        }
        $user = $m->senderUser;
        if ($user && $user->access_scope === 'site' && $user->allowed_site_id) {
            return (int) $user->allowed_site_id;
        }

        return (int) ($room->site_id ?: 0);
    }

    /** 사람이 쓴, 뜻이 있는 글(또는 첨부 사진)인가. AI 답글·시스템 글·짧은 맞장구는 읽지 않는다. */
    private function worthReading(CommunicationMessage $m): bool
    {
        if ($m->kind === CommunicationMessage::KIND_SYSTEM || ($m->payload['bot'] ?? null) !== null) {
            return false;
        }
        $hasImage = $m->relationLoaded('files')
            ? $m->files->contains(fn ($f): bool => $f->kind === \App\Models\CommunicationMessageFile::KIND_IMAGE)
            : false;
        if ($hasImage) {
            return true;
        }
        $body = trim((string) $m->body);
        if (mb_strlen($body) < 4) {
            return false;
        }

        return ! preg_match('/^(?:네+|넵+|예+|응+|ㅇㅇ|ㅇㅋ|ok(?:ay)?|확인(?:했습니다|요|함)?|알겠습니다|감사합니다|고맙습니다|수고(?:하셨습니다|하세요|많으셨습니다)|좋아요|좋습니다|굿|ㅋ+|ㅎ+|ㅠ+|[\p{So}\p{P}\s])+$/iu', $body);
    }

    private function line(CommunicationMessage $m): string
    {
        $who = $m->senderUser?->name ?: ($m->senderEmployee?->name ?: '이름 없음');

        return '['.$m->created_at?->format('H:i').'] '.$who.': '.preg_replace('/\s*\R\s*/u', ' / ', trim((string) $m->body));
    }

    /**
     * @param  Collection<int, CommunicationMessage>  $messages
     * @return list<Collection<int, CommunicationMessage>>
     */
    private function chunks(Collection $messages): array
    {
        $chunks = [];
        $current = collect();
        $length = 0;
        foreach ($messages as $m) {
            $size = mb_strlen($this->line($m)) + 1;
            if ($current->isNotEmpty() && $length + $size > self::MAX_CHARS) {
                $chunks[] = $current;
                $current = collect();
                $length = 0;
            }
            $current->push($m);
            $length += $size;
        }
        if ($current->isNotEmpty()) {
            $chunks[] = $current;
        }

        return $chunks;
    }

    private function advance(CommunicationRoom $room, int $messageId): void
    {
        $room->forceFill(['payload' => [...(array) $room->payload, self::CURSOR => $messageId]])->saveQuietly();
    }
}
