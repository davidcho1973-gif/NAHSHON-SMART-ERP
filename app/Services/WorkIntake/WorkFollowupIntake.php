<?php

namespace App\Services\WorkIntake;

use App\Jobs\AnalyzeWorkFollowupSource;
use App\Models\AiJob;
use App\Models\CommunicationMessage;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationRoom;
use App\Models\DocumentActionItem;
use App\Models\PurchaseRequest;
use App\Models\Site;
use App\Models\User;
use App\Models\WorkFollowup;
use App\Services\Communication\CommunicationService;
use App\Services\WorkFollowup\WorkFollowupService;
use App\Support\AiInformationAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Durable, opt-in intake. A missing response is not a completed workflow. */
class WorkFollowupIntake
{
    public function __construct(private readonly WorkEvidenceExtractor $extractor, private readonly WorkFollowupService $followup) {}

    public function runDue(): array
    {
        $result = ['rooms' => 0, 'queued' => 0];
        if (! config('work_followup.enabled', false)) {
            return $result;
        }
        CommunicationRoom::where('status', 'active')->whereNotNull('site_id')
            ->whereNotIn('type', CommunicationRoom::MEMBERS_ONLY)
            ->where('payload->work_followup_enabled', true)->orderBy('id')->chunkById(50, function ($rooms) use (&$result): void {
                foreach ($rooms as $room) {
                    $result['rooms']++;
                    $this->importRoomDocumentActions($room);
                    $result['queued'] += DB::transaction(function () use ($room): int {
                        $room = CommunicationRoom::whereKey($room->id)->lockForUpdate()->first();
                        if (! $this->enabledRoom($room)) {
                            return 0;
                        }
                        $queued = 0;
                        $messages = CommunicationMessage::where('communication_room_id', $room->id)
                            ->where('id', '>', max(0, (int) ($room->payload['work_followup_message_cursor'] ?? 0)))
                            ->where('kind', CommunicationMessage::KIND_MESSAGE)->whereNull('removed_at')
                            ->where('sent_at', '>=', CarbonImmutable::parse($room->payload['work_followup_started_at'])->setTimezone(config('app.timezone')))
                            ->whereNotNull('sender_user_id')->whereNotNull('body')->where('body', '!=', '')
                            ->whereNotExists(function ($q): void {
                                $q->selectRaw('1')->from('ai_task_jobs')->where('kind', 'work_followup')
                                    ->where('subject_type', 'chat_message')->whereColumn('subject_id', 'communication_messages.id');
                            })->orderBy('id')->limit(25)->get();
                        foreach ($messages as $message) {
                            $actor = User::find($message->sender_user_id);
                            if (! $actor || ! app(CommunicationService::class)->canAccessRoom($actor, $room)) {
                                continue;
                            }
                            $job = AiJob::create(['user_id' => $actor->id, 'company_id' => $room->company_id,
                                'kind' => 'work_followup', 'subject_type' => 'chat_message', 'subject_id' => $message->id,
                                'status' => 'queued', 'label' => '업무 후속 추적 분석',
                                'params' => ['room_id' => $room->id, 'site_id' => $room->site_id, 'fingerprint' => $this->fingerprint($message)]]);
                            AnalyzeWorkFollowupSource::dispatch($job->id)->afterCommit();
                            $queued++;
                        }
                        $room->update(['payload' => array_merge($room->payload, [
                            'work_followup_message_cursor' => $messages->count() === 25 ? $messages->last()->id : 0,
                        ])]);

                        return $queued;
                    });
                }
            });

        return $result;
    }

    public function process(AiJob $job): array
    {
        abort_unless(config('work_followup.enabled', false) && $job->kind === 'work_followup' && $job->subject_type === 'chat_message', 403);
        $message = CommunicationMessage::findOrFail($job->subject_id);
        $room = CommunicationRoom::findOrFail($message->communication_room_id);
        $actor = User::findOrFail($job->user_id);
        $site = Site::findOrFail($room->site_id);
        $this->authorizeSource($job, $message, $room, $actor, $site);
        $analysis = $this->extractor->extract($message->body, $message->sent_at?->setTimezone($site->timezone ?: 'UTC')->format('Y-m-d') ?? now()->format('Y-m-d'), $site->timezone ?: 'UTC');
        // Recheck after the provider call: a deletion, edit or permission withdrawal invalidates the result.
        $message->refresh();
        $room->refresh();
        $actor->refresh();
        $this->authorizeSource($job, $message, $room, $actor, $site);
        if (! $analysis['actionable']) {
            return ['actionable' => false, 'engine' => $analysis['engine']];
        }
        $target = $this->replyTarget($message, $room, $actor);
        $isReply = $target !== null;
        $action = $analysis['next_action'];
        if ($analysis['questions']) {
            $action .= ' 확인 필요: '.implode(' ', $analysis['questions']);
        }
        $target ??= $this->followup->track($actor, ['source_type' => 'chat', 'source_id' => (string) $message->id,
            'site_id' => $site->id, 'title' => $analysis['title'], 'next_action' => mb_substr($action, 0, 1000),
            'due_at' => $analysis['due_at'], 'assignee_id' => null, 'workflow_kind' => $analysis['kind']]);
        $kind = $analysis['progress'] === 'completion_claim' ? 'completion_claim' : 'progress';
        // An explicit date on a reply changes the follow-up deadline, never an ERP contract or order.
        if ($isReply && $analysis['due_at']) {
            $this->followup->observe($actor, $target->id, ['key' => 'chat-message-'.$message->id.'-due',
                'kind' => 'due_changed', 'text' => $analysis['evidence_quote'], 'due_at' => $analysis['due_at'],
                'evidence_ref' => 'chat-message:'.$message->id]);
        }
        if ($isReply || $kind === 'completion_claim') {
            $this->followup->observe($actor, $target->id, ['key' => 'chat-message-'.$message->id,
                'kind' => $kind, 'text' => mb_substr($analysis['evidence_quote'].' / '.$action, 0, 2000),
                'recommended_action' => $kind === 'progress' ? mb_substr($action, 0, 2000) : null,
                'evidence_ref' => 'chat-message:'.$message->id]);
        }

        return ['actionable' => true, 'followup_id' => $target->id, 'engine' => $analysis['engine'], 'model' => $analysis['model']];
    }

    public function importDocumentAction(User $actor, int $id): WorkFollowup
    {
        $action = DocumentActionItem::findOrFail($id);
        $site = Site::findOrFail($action->site_id);
        abort_unless(AiInformationAccess::documents($actor, $site)->whereKey($action->intelligent_document_id)->exists(), 403);

        return $this->followup->track($actor, ['source_type' => 'document_action', 'source_id' => (string) $action->id,
            'site_id' => $site->id, 'title' => $action->title,
            'next_action' => $action->recommended_action ?: '담당자와 기한을 확인하고 다음 행동을 정하세요.',
            'due_at' => $action->due_at?->toIso8601String(), 'assignee_id' => $action->assigned_user_id]);
    }

    /** Only new attachments in an explicitly enabled public room may become shared obligations. */
    private function importRoomDocumentActions(CommunicationRoom $room): void
    {
        DB::transaction(function () use ($room): void {
            $room = CommunicationRoom::whereKey($room->id)->lockForUpdate()->first();
            if ($room) {
                $this->importRoomDocumentWindow($room);
            }
        });
    }

    private function importRoomDocumentWindow(CommunicationRoom $room): void
    {
        if (! $this->enabledRoom($room)) {
            return;
        }
        $actions = DocumentActionItem::where('site_id', $room->site_id)->where('company_id', $room->company_id)
            ->where('id', '>', max(0, (int) ($room->payload['work_followup_document_cursor'] ?? 0)))
            ->where(fn ($q) => $q->whereNull('payload->superseded_by_analysis')->orWhere('payload->superseded_by_analysis', false))
            ->whereNotIn('status', ['ignored', 'completed'])->whereHas('document', fn ($q) => $q
            ->where('access_level', '!=', 'private')->where('ai_status', 'ready')
            ->whereNull('ai_payload->duplicate_document_id')->whereNull('ai_payload->scope_review_reason')->whereNull('ai_payload->source_review_reason')
            ->where('site_id', $room->site_id)->where('company_id', $room->company_id))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('work_followups')->where('source_type', 'document_action')
                ->whereRaw('source_id = CAST(document_action_items.id AS VARCHAR)'))
            ->whereIn('intelligent_document_id', CommunicationMessageFile::select('intelligent_document_id')->whereHas('message', fn ($q) => $q
                ->where('communication_room_id', $room->id)->whereNull('removed_at')
                ->where('sent_at', '>=', CarbonImmutable::parse($room->payload['work_followup_started_at'])->setTimezone(config('app.timezone')))))
            ->orderBy('id')->limit(100)->get();
        foreach ($actions as $action) {
            $file = CommunicationMessageFile::where('intelligent_document_id', $action->intelligent_document_id)
                ->whereHas('message', fn ($q) => $q->where('communication_room_id', $room->id)->whereNull('removed_at')
                    ->where('sent_at', '>=', CarbonImmutable::parse($room->payload['work_followup_started_at'])->setTimezone(config('app.timezone'))))
                ->with('message')->orderBy('id')->first();
            $actor = $file?->message?->sender_user_id ? User::find($file->message->sender_user_id) : null;
            if (! $actor || ! app(CommunicationService::class)->canAccessRoom($actor, $room)) {
                continue;
            }
            try {
                $this->importDocumentAction($actor, $action->id);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        // Advance past inaccessible/failed sources too. Wrap so restored grants and
        // repaired sources are revisited without an unbounded scan or permanent omission.
        $room->update(['payload' => array_merge($room->payload, [
            'work_followup_document_cursor' => $actions->count() === 100 ? $actions->last()->id : 0,
        ])]);
    }

    private function replyTarget(CommunicationMessage $message, CommunicationRoom $room, User $actor): ?WorkFollowup
    {
        if (! $message->parent_id) {
            return null;
        }
        $parent = CommunicationMessage::whereKey($message->parent_id)->where('communication_room_id', $room->id)->whereNull('removed_at')->first();
        if (! $parent) {
            return null;
        }
        if ($parent->related_type === PurchaseRequest::class && $parent->related_id) {
            $request = PurchaseRequest::whereKey($parent->related_id)->where('communication_room_id', $room->id)->first();
            if ($request) {
                return $this->followup->track($actor, ['source_type' => 'purchase_request', 'source_id' => (string) $request->id,
                    'site_id' => $room->site_id, 'title' => '구매 요청 PR-'.str_pad((string) $request->id, 6, '0', STR_PAD_LEFT)]);
            }
        }

        $target = WorkFollowup::where('source_type', 'chat')->where('source_id', (string) $parent->id)->where('site_id', $room->site_id)->first();
        if (! $target) {
            $parentJob = AiJob::where('kind', 'work_followup')->where('subject_type', 'chat_message')->where('subject_id', $parent->id)->where('status', 'done')->first();
            if ($parentJob && ! empty($parentJob->result['followup_id'])) {
                $target = WorkFollowup::whereKey($parentJob->result['followup_id'])->where('site_id', $room->site_id)->first();
            }
        }
        if (! $target && AiJob::where('kind', 'work_followup')->where('subject_type', 'chat_message')->where('subject_id', $parent->id)->whereIn('status', ['queued', 'running', 'failed'])->exists()) {
            throw new RuntimeException('상위 메시지 분석이 완료되지 않아 별도 업무를 만들지 않았습니다. 상위 분석 확인 후 다시 시도하세요.');
        }

        return $target;
    }

    private function authorizeSource(AiJob $job, CommunicationMessage $message, CommunicationRoom $room, User $actor, Site $site): void
    {
        abort_unless($this->enabledRoom($room) && ! $message->removed_at && $message->kind === CommunicationMessage::KIND_MESSAGE
            && $message->sent_at && $message->sent_at->gte(CarbonImmutable::parse($room->payload['work_followup_started_at']))
            && (int) $message->sender_user_id === (int) $actor->id && (int) $job->company_id === (int) $room->company_id
            && (int) $room->company_id === (int) $site->company_id && (int) $room->id === (int) ($job->params['room_id'] ?? 0)
            && (int) $site->id === (int) ($job->params['site_id'] ?? 0)
            && app(CommunicationService::class)->canAccessRoom($actor, $room) && AiInformationAccess::canUseSite($actor, $site), 403);
        if (! hash_equals((string) ($job->params['fingerprint'] ?? ''), $this->fingerprint($message))) {
            throw new RuntimeException('원문이 수정되어 분석 결과를 반영하지 않았습니다.');
        }
    }

    private function enabledRoom(?CommunicationRoom $room): bool
    {
        if (! $room || $room->status !== 'active' || ! $room->site_id || in_array($room->type, CommunicationRoom::MEMBERS_ONLY, true)
            || ($room->payload['work_followup_enabled'] ?? false) !== true || empty($room->payload['work_followup_started_at'])) {
            return false;
        }
        try {
            CarbonImmutable::parse($room->payload['work_followup_started_at']);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function fingerprint(CommunicationMessage $message): string
    {
        return hash('sha256', json_encode([$message->body, $message->parent_id, $message->sender_user_id, $message->removed_at?->toIso8601String()]));
    }
}
