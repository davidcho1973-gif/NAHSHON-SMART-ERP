<?php

namespace App\Services\Ops;

use App\Models\CommunicationMessage;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationRoom;
use App\Models\Site;
use App\Services\Push\ChatPushNotifier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 현장 상황실 자동 판독 — 방에 글·사진이 올라오면 AI 가 읽고 즉시 반영 대상(인원·지시)은
 * 바로 기록하고, 확인이 필요한 공정·조달·제출물은 반영 제안을 만든 뒤 답글을 단다.
 */
class OpsRoomAutoReader
{
    public function __construct(
        private readonly OpsIntakeService $intake,
        private readonly TradeReportService $tradeReports,
    ) {}

    /** AI 가 스스로 단 답글을 다시 판독하지 않도록 표시하는 값. */
    public const BOT_MARKER = 'ops_ai_reply';

    public function handle(CommunicationMessage $message): void
    {
        if (! $this->shouldRead($message)) {
            return;
        }

        try {
            $room = $message->room;
            $site = $room?->site_id ? Site::find($room->site_id) : null;
            $photoFiles = $this->imageFiles($message);

            $result = $this->intake->ingest(
                (string) $message->body,
                $site,
                $message->sender_user_id,
                [],
                'room',
                $message->id,
                $photoFiles->all(),
            );

            if (! ($result['success'] ?? false)) {
                return; // AI 실패는 조용히 넘긴다 — 대화 자체를 방해하면 안 된다.
            }

            $this->reply($message, $result);
        } catch (Throwable $e) {
            Log::warning('상황실 자동 판독 실패: '.$e->getMessage(), ['message_id' => $message->id]);
        }
    }

    private function shouldRead(CommunicationMessage $message): bool
    {
        // AI 답글은 다시 읽지 않는다(무한 루프 방지).
        if (is_array($message->payload) && ($message->payload['bot'] ?? null) === self::BOT_MARKER) {
            return false;
        }
        if ($message->kind === CommunicationMessage::KIND_SYSTEM) {
            return false;
        }

        $room = $message->room;
        if ($room === null || $room->type !== CommunicationRoom::TYPE_SITE_OPS) {
            return false;
        }

        return filled($message->body) || $this->imageFiles($message)->isNotEmpty();
    }

    /** @return Collection<int, CommunicationMessageFile> */
    private function imageFiles(CommunicationMessage $message): Collection
    {
        $files = $message->relationLoaded('files') ? $message->files : $message->files()->get();

        return $files->filter(fn (CommunicationMessageFile $f): bool => $f->kind === CommunicationMessageFile::KIND_IMAGE)->values();
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function reply(CommunicationMessage $message, array $result): void
    {
        $items = collect($result['items'] ?? [])->where('category', '!=', 'noise');
        // 같은 글이 이번 주 작업판을 움직였으면 그것도 말해 준다 — 「급탕 배관 → 완료」.
        // 반장은 작업판 화면을 안 열어도 자기 말이 어디에 어떻게 적혔는지 안다.
        $board = collect($result['weekBoard']['lines'] ?? []);
        $photoOnly = (bool) ($result['photoOnly'] ?? false);
        $imageCount = (int) ($result['imageCount'] ?? 0);

        if ($items->isEmpty() && $board->isEmpty()) {
            if ($photoOnly && $imageCount > 0) {
                CommunicationMessage::query()->create([
                    'communication_room_id' => $message->communication_room_id,
                    'parent_id' => $message->id,
                    'sender_user_id' => null,
                    'sender_employee_id' => null,
                    'kind' => CommunicationMessage::KIND_SYSTEM,
                    'title' => '🤖 상황실 AI',
                    'body' => "사진 {$imageCount}장을 오늘 현장 기록에 첨부했습니다. 작업 내용을 한 줄로 남겨 주시면 공정표·보고서에 자동 반영됩니다.",
                    'status' => 'active',
                    'priority' => 'normal',
                    'payload' => ['bot' => self::BOT_MARKER, 'intake_ids' => [], 'batch_id' => $result['batchId'] ?? null],
                ]);
            }

            return; // 잡담뿐이면 답글로 방을 어지럽히지 않는다.
        }

        // 어긋남이 있으면 그것부터 말한다 — 확정된 것과 다르게 흘러가는 중이라면
        // 요약 다섯 줄보다 그 한 줄이 훨씬 급하다.
        $conflicts = $items->filter(fn (array $i): bool => is_array($i['conflict'] ?? null) && ($i['conflict']['with'] ?? '') !== '');
        $head = $conflicts->take(3)->map(function (array $i): string {
            $c = $i['conflict'];
            $note = ($c['note'] ?? '') !== '' ? "\n   ".$c['note'] : '';

            return sprintf(
                '⚠️ %s 은(는) 기록상 %s 인데 %s 로 말씀하셨습니다. 바뀐 것이 맞나요?%s',
                $c['with'], $c['expected'], $c['heard'], $note,
            );
        })->implode("\n");

        $lines = $items->take(5)->map(function (array $i): string {
            $mark = is_array($i['conflict'] ?? null) && ($i['conflict']['with'] ?? '') !== ''
                ? '⚠️'
                : ($i['status'] === 'applied'
                    ? '✅'
                    : ($i['status'] === 'needs_input' ? '❓' : '•'));
            $target = $i['targetName'] ? ' ['.$i['targetName'].']' : '';
            $suffix = $i['status'] === 'applied' && filled($i['resultNote'] ?? null)
                ? ' ('.$i['resultNote'].')'
                : '';

            return $mark.' '.($i['summary'] ?: '(내용 없음)').$target.$suffix;
        })->implode("\n");

        if ($head !== '') {
            $lines = $head."\n\n".$lines;
        }

        if ($board->isNotEmpty()) {
            $boardLines = $board->take(5)->map(fn (array $l): string => '📋 작업판: '.$l['trade'].' · '.$l['task'].' → '.$l['statusLabel'])->implode("\n");
            $lines = trim($lines."\n".$boardLines, "\n");
        }

        if ($imageCount > 0) {
            $lines = trim($lines."\n📷 첨부 사진 {$imageCount}장 연결됨", "\n");
        }

        $needs = $items->where('status', 'needs_input')->count();
        $pending = $items->where('status', 'pending')->count();
        $applied = $items->where('status', 'applied')->count();

        $foot = $conflicts->isNotEmpty()
            ? "\n\n확정된 내용과 달라서 자동 반영하지 않았습니다. 답을 주시면 그대로 기록합니다."
            : ($needs > 0
                ? "\n\n❓ {$needs}건은 확인이 필요합니다. 현장 상황실 화면에서 확인해 주세요."
                : ($pending > 0
                    ? "\n\n확인 후 [공정표에 반영]을 누르면 적용됩니다."
                    : ($applied > 0 ? "\n\n✅ 인원·지시 {$applied}건을 ERP에 자동 기록했습니다." : '')));

        $sender = $message->senderUser;
        if ($sender && ($tradeReport = $this->tradeReports->forUser($sender)) && ! $tradeReport->isSubmitted()) {
            $foot .= "\n오늘 작업이 끝나면 현장 상황실의 [오늘 보고 제출]로 마감해 주세요.";
        }

        $count = $items->count() + $board->count();
        $reply = CommunicationMessage::query()->create([
            'communication_room_id' => $message->communication_room_id,
            'parent_id' => $message->id,
            'sender_user_id' => null,
            'sender_employee_id' => null,
            'kind' => CommunicationMessage::KIND_SYSTEM,
            'title' => '🤖 상황실 AI',
            'body' => mb_substr("읽었습니다 — {$count}건 인식했습니다.\n{$lines}{$foot}", 0, 2000),
            'status' => 'active',
            'priority' => 'normal',
            'payload' => ['bot' => self::BOT_MARKER, 'intake_ids' => $items->pluck('id')->all()],
        ]);

        // ⚠️(확정 내용과 충돌)·❓(확인 필요)는 사람이 답해야 다음으로 간다 — 폰이
        // 울려야 한다. 다른 AI 답글들은 전부 ChatPushNotifier 를 지나는데 이 경로만
        // 빠져 있어서, 정작 가장 급한 알림이 조용했다.
        try {
            app(ChatPushNotifier::class)->notify($reply);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
