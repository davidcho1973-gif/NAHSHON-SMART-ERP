<?php

namespace App\Services\Communication;

use App\Models\CommunicationRoom;
use App\Models\IntelligentDocument;
use App\Models\MobileExpense;
use App\Models\User;
use App\Support\AccessPolicy;

/** Small delivery receipts, derived from canonical records rather than extra chat messages. */
class ChatReceiptStatus
{
    public function forMessages($messages, CommunicationRoom $room, User $viewer): array
    {
        $files = $messages->reject(fn ($message) => $message->isRemoved())->flatMap->files;
        if ($files->isEmpty()) {
            return [];
        }
        $documents = IntelligentDocument::whereIn('id', $files->pluck('intelligent_document_id')->filter())
            ->get(['id', 'company_id', 'document_type', 'ai_status', 'access_level'])->keyBy('id');
        $refs = $files->pluck('intelligent_document_id')->filter()->unique()->map(fn ($id) => 'document:'.$id);
        $expenses = MobileExpense::query()->where('company_id', $room->company_id)
            ->whereIn('source_ref', $refs)->get(['id', 'source_ref', 'status'])->keyBy('source_ref');
        $messagesById = $messages->keyBy('id');
        $states = [];
        foreach ($files as $file) {
            $document = $documents->get($file->intelligent_document_id);
            $explicit = $messagesById->get($file->communication_message_id)?->payload['receipt_intake'] ?? false;
            if (! $explicit && ! in_array($document?->document_type, ['receipt', 'invoice'], true)) {
                continue;
            }
            $expense = $document && (int) $document->company_id === (int) $room->company_id && $document->access_level !== 'private'
                ? $expenses->get('document:'.$document->id) : null;
            $archivePending = $file->chat_drive_destination_id && ($file->cloud_archive['status'] ?? null) !== 'verified';
            $status = match (true) {
                $file->processing_status === 'unsupported' => __('원본 보관됨 · AI 미지원 형식: JPEG·PNG·PDF로 다시 올려 주세요.'),
                $archivePending => match ($file->cloud_archive['status'] ?? 'queued') {
                    'failed' => __('OneDrive 저장 재시도 필요'),
                    'paused' => __('OneDrive 보관 중지'),
                    'saving' => __('OneDrive 저장 중'),
                    default => __('OneDrive 보관 대기'),
                },
                $expense !== null => match ($expense->status) {
                    'pending', 'submitted' => __('ERP 초안 등록 · 담당자 확인 대기'),
                    'approved' => __('ERP 승인 완료'), 'paid' => __('ERP 지급 완료'),
                    'rejected' => __('ERP 반려 · 담당자 확인 필요'), default => __('ERP 등록됨'),
                },
                $file->processing_status === 'failed', $document?->ai_status === 'failed' => __('영수증 분석 실패 · 담당자 확인 필요'),
                ! $document && $file->processing_status === 'stored' => __('영수증 확인 필요 · 자동 등록 보류'),
                ! $document, in_array($document?->ai_status, ['queued', 'analyzing', 'uploaded'], true) => __('영수증 AI 분석 중'),
                default => __('영수증 확인 필요 · 자동 등록 보류'),
            };
            $states[$file->id] = ['label' => $status, 'reviewUrl' => $expense && AccessPolicy::canManageMoney($viewer)
                ? route('mobile-expense.edit', ['expense' => $expense->id], false) : null];
        }

        return $states;
    }
}
