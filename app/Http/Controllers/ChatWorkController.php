<?php

namespace App\Http\Controllers;

use App\Jobs\AnalyzeIntelligentDocumentJob;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationRoom;
use App\Models\IntelligentDocument;
use App\Models\MobileExpense;
use App\Models\User;
use App\Services\Communication\ChatAttachmentService;
use App\Services\Communication\CommunicationService;
use App\Services\Finance\DocumentExpenseConnector;
use App\Support\AccessPolicy;
use Illuminate\Http\Request;

/** Read the canonical document/action records; never create a second work ledger. */
class ChatWorkController extends Controller
{
    public function index(Request $request, CommunicationRoom $room, CommunicationService $communication)
    {
        abort_unless($communication->canAccessRoom($request->user(), $room), 403);
        $data = $request->validate(['before' => ['nullable', 'integer', 'min:1']]);
        $files = CommunicationMessageFile::query()
            ->whereHas('message', fn ($q) => $q->where('communication_room_id', $room->id)->whereNull('removed_at')->where('status', 'active'))
            ->with(['message.senderUser', 'document.actionItems.assignedUser'])
            ->when($data['before'] ?? null, fn ($q, $id) => $q->where('id', '<', $id))
            ->orderByDesc('id')->limit(31)->get();
        $visible = IntelligentDocument::query()->visibleTo($request->user())
            ->whereIn('id', $files->pluck('intelligent_document_id')->filter())->pluck('id')->all();
        $expenses = MobileExpense::query()->whereIn('source_ref', $files->pluck('intelligent_document_id')->filter()->map(fn ($id) => 'document:'.$id))
            ->get(['id', 'source_ref', 'status'])->keyBy('source_ref');
        $items = $files->take(30)->map(function ($file) use ($room, $visible, $request, $expenses) {
            $doc = $file->document;
            // Room membership does not grant access to a deduplicated private mailbox document.
            $shared = ChatAttachmentService::shouldFileToHub($room) && $doc
                && $doc->access_level !== 'private' && ! $doc->owner_user_id
                && (int) $doc->company_id === (int) $room->company_id
                && (int) $doc->site_id === (int) $room->site_id;
            $canRead = $shared && (in_array($doc->id, $visible, true) || $this->ownsChatReceipt($doc, $file, $request->user()));
            $state = $shared ? $doc->ai_status : ($file->processing_status ?: 'stored');
            $archivePending = $file->chat_drive_destination_id && ($file->cloud_archive['status'] ?? null) !== 'verified';
            if ($archivePending) {
                $state = 'archive_'.($file->cloud_archive['status'] ?? 'queued');
            }
            $states = ['archive_queued' => 'OneDrive 보관 대기', 'archive_saving' => 'OneDrive 저장 중',
                'archive_failed' => 'OneDrive 저장 재시도 필요', 'archive_paused' => 'OneDrive 보관 중지', 'queued' => '분석 대기', 'analyzing' => 'AI 분석 중', 'ready' => '분석 완료',
                'review_required' => '내용 확인 필요', 'failed' => '처리 실패', 'stored' => '원본 저장', 'uploaded' => '원본 저장'];

            return [
                'id' => $file->id, 'name' => $file->original_name, 'size' => $file->humanSize(),
                'sender' => $file->message->senderUser?->name ?: '직원',
                'created_at' => $file->created_at?->toIso8601String(),
                'state' => $state, 'state_label' => $states[$state] ?? '상태 확인 필요',
                'archive_state' => $file->cloud_archive['status'] ?? ($file->chat_drive_destination_id ? 'queued' : null),
                'source_url' => route('communication.show', ['room' => $room, 'focus' => $file->message->id], false),
                'file_url' => route('communication.file', ['room' => $room, 'file' => $file], false),
                'preview_url' => $canRead && in_array($doc->id, $visible, true) ? route('document-intelligence.preview', $doc, false) : null,
                'summary' => $canRead ? $doc->summary : null,
                'type' => $canRead ? (IntelligentDocument::TYPE_OPTIONS[$doc->document_type] ?? '문서') : null,
                'revision' => $canRead ? $doc->revision : null,
                'can_read_analysis' => $canRead,
                'expense_status' => $canRead ? $expenses->get('document:'.$doc->id)?->status : null,
                'expense_review_url' => $canRead && AccessPolicy::canManageMoney($request->user()) && $expenses->has('document:'.$doc->id)
                    ? route('mobile-expense.edit', $expenses->get('document:'.$doc->id)->id, false) : null,
                'receipt' => $canRead && $doc->document_type === 'receipt'
                    && in_array($doc->ai_status, ['ready', 'review_required'], true)
                    && (int) $file->message->sender_user_id === (int) $request->user()->id
                    && $request->user()->employee?->employment_status === 'active'
                    && ! $expenses->has('document:'.$doc->id) ? [
                        'url' => route('communication.work.receipt', ['room' => $room, 'file' => $file], false),
                        'amount' => $doc->ai_payload['money']['amount'] ?? null,
                        'date' => $doc->ai_payload['money']['paid_on'] ?? $doc->document_date?->toDateString(),
                        'currency' => $doc->ai_payload['money']['currency'] ?? null,
                    ] : null,
                'analysis_retry_url' => $canRead && $doc->ai_status === 'failed'
                    ? route('communication.work.retry', ['room' => $room, 'file' => $file], false) : null,
                'file_retry_url' => (($file->processing_status === 'failed' && ! $file->intelligent_document_id)
                    || ($file->cloud_archive['status'] ?? null) === 'failed')
                    && ((int) $file->message->sender_user_id === (int) $request->user()->id || AccessPolicy::canManageSystem($request->user()))
                    ? route('communication.file.retry', ['room' => $room, 'file' => $file], false) : null,
                'actions' => $canRead ? $doc->actionItems->map(fn ($action) => [
                    'title' => $action->title, 'status' => $action->status,
                    'assignee' => $action->assignedUser?->name, 'due_at' => $action->due_at?->toDateString(),
                    'evidence' => $action->source_excerpt,
                ])->values()->all() : [],
            ];
        })->values();

        return response()->json(['items' => $items, 'next_before' => $files->count() > 30 ? $items->last()['id'] : null,
            'shared_intake' => ChatAttachmentService::shouldFileToHub($room)])->header('Cache-Control', 'no-store, private');
    }

    public function retry(Request $request, CommunicationRoom $room, CommunicationMessageFile $file, CommunicationService $communication)
    {
        abort_unless($communication->canAccessRoom($request->user(), $room), 403);
        abort_unless($file->message && ! $file->message->isRemoved()
            && (int) $file->message->communication_room_id === (int) $room->id, 404);
        abort_unless(ChatAttachmentService::shouldFileToHub($room), 403);
        $doc = $this->readableDocument($file, $request->user());
        abort_unless($doc->access_level !== 'private' && ! $doc->owner_user_id
            && (int) $doc->company_id === (int) $room->company_id && (int) $doc->site_id === (int) $room->site_id, 403);
        abort_unless(! $request->user()->isReadOnly(), 403);
        abort_unless($doc->ai_status === 'failed' && AnalyzeIntelligentDocumentJob::requestReanalysis($doc->id), 409, '이미 처리 중이거나 재시도할 수 없는 상태입니다.');

        return response()->json(['success' => true]);
    }

    public function receipt(Request $request, CommunicationRoom $room, CommunicationMessageFile $file, CommunicationService $communication, DocumentExpenseConnector $expenses)
    {
        abort_unless($communication->canAccessRoom($request->user(), $room) && ! $request->user()->isReadOnly(), 403);
        abort_unless(ChatAttachmentService::shouldFileToHub($room) && $file->message && ! $file->message->isRemoved()
            && (int) $file->message->communication_room_id === (int) $room->id
            && (int) $file->message->sender_user_id === (int) $request->user()->id, 403);
        $doc = $this->readableDocument($file, $request->user());
        abort_unless($doc->access_level !== 'private' && ! $doc->owner_user_id
            && (int) $doc->company_id === (int) $room->company_id && (int) $doc->site_id === (int) $room->site_id, 403);
        $data = $request->validate(['payment_type' => ['required', 'in:personal,corporate'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999.99', 'decimal:0,2'],
            'expense_date' => ['required', 'date_format:Y-m-d'], 'currency' => ['required', 'in:USD']]);
        $expense = $expenses->registerChatReceipt($doc, $request->user(), $data);

        return response()->json(['success' => true, 'expense_id' => $expense->id, 'status' => $expense->status]);
    }

    private function readableDocument(CommunicationMessageFile $file, User $user): IntelligentDocument
    {
        $doc = IntelligentDocument::findOrFail($file->intelligent_document_id);
        abort_unless(IntelligentDocument::query()->visibleTo($user)->whereKey($doc->id)->exists()
            || $this->ownsChatReceipt($doc, $file, $user), 404);

        return $doc;
    }

    /** Own shared receipt only; this does not grant access to the company document hub. */
    private function ownsChatReceipt(IntelligentDocument $doc, CommunicationMessageFile $file, User $user): bool
    {
        return $doc->source === 'chat' && $doc->document_type === 'receipt'
            && (int) $doc->uploaded_by === (int) $user->id
            && (int) $file->message->sender_user_id === (int) $user->id
            && $user->employee?->employment_status === 'active'
            && (int) $user->employee->company_id === (int) $doc->company_id;
    }
}
