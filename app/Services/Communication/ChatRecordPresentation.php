<?php

namespace App\Services\Communication;

use App\Models\CommunicationRoom;
use App\Models\Equipment;
use App\Models\IntelligentDocument;
use App\Models\MobileExpense;

/** Live record summaries, not stale copies of the status at analysis time. */
class ChatRecordPresentation
{
    public function forMessages($messages, CommunicationRoom $room): array
    {
        $messages = $messages->filter(fn ($m) => in_array($m->payload['bot'] ?? null, [ChatDocumentReplyConnector::BOT_MARKER, DecisionReplyConnector::BOT_MARKER], true) && ! $m->isRemoved() && ! $m->hasWithdrawnSource());
        if ($messages->isEmpty()) {
            return [];
        }
        $documents = IntelligentDocument::whereIn('id', $messages->pluck('payload.document_id')->filter())
            ->where('company_id', $room->company_id)->where('access_level', '!=', 'private')
            ->when($room->site_id, fn ($q) => $q->where('site_id', $room->site_id))
            ->get(['id', 'document_type', 'title', 'original_file_name', 'summary', 'ai_status', 'ai_payload', 'sender'])->keyBy('id');
        $refs = $documents->keys()->map(fn ($id) => 'document:'.$id);
        $expenses = MobileExpense::withoutReceiptContent()->with(['reviewedBy:id,name', 'paidBy:id,name'])
            ->where('company_id', $room->company_id)
            ->when($room->site_id, fn ($q) => $q->where('site_id', $room->site_id))
            ->where(fn ($q) => $q->whereIn('source_ref', $refs)->orWhereIn('id', $messages->pluck('payload.expense_id')->filter()))->get();
        $byRef = $expenses->keyBy('source_ref');
        $byId = $expenses->keyBy('id');
        $equipment = Equipment::whereIn('equipment_code', $documents->keys()->map(fn ($id) => 'DOC-'.$id))->get(['equipment_code', 'acquisition_type', 'equipment_type', 'rent_end'])->keyBy('equipment_code');
        $result = [];
        foreach ($messages as $message) {
            if ($message->isRemoved() || $message->hasWithdrawnSource()) {
                continue;
            }
            $bot = $message->payload['bot'] ?? null;
            $document = $documents->get($message->payload['document_id'] ?? null);
            $expense = $bot === DecisionReplyConnector::BOT_MARKER ? $byId->get($message->payload['expense_id'] ?? null)
                : ($document ? $byRef->get('document:'.$document->id) : null);
            $row = [];
            if ($bot === ChatDocumentReplyConnector::BOT_MARKER && $document) {
                $row['body'] = app(ChatDocumentReplyConnector::class)->body($document, $expense, true, $equipment->get('DOC-'.$document->id));
            }
            if ($expense) {
                $label = match ($expense->status) {
                    'pending', 'submitted' => 'ERP 초안 · 승인 대기', 'approved' => 'ERP 승인 완료',
                    'paid' => 'ERP 지급 완료', 'rejected' => 'ERP 반려', default => 'ERP 상태 확인 필요',
                };
                $who = $expense->status === 'paid' ? $expense->paidBy : $expense->reviewedBy;
                $when = $expense->status === 'paid' ? $expense->paid_at : $expense->reviewed_at;
                $row['recordStatus'] = __($label);
                $row['recordAudit'] = in_array($expense->status, ['approved', 'paid', 'rejected'], true)
                    ? ($who && $when ? __('담당자 처리').': '.$who->name.' · '.$when->toIso8601String() : __('처리자 또는 시각 미기록')) : null;
                if ($bot === DecisionReplyConnector::BOT_MARKER) {
                    $audit = $message->payload['decision_audit'] ?? null;
                    $row['body'] = __('처리 당시 기록')."\n".$message->body."\n".
                        (is_array($audit) ? ($audit['actor_name'] ?? __('처리자 미기록')).' · '.($audit['at'] ?? __('시각 미기록')).' · '.(($audit['method'] ?? null) === 'staff_review' ? __('담당자 처리') : __('처리 방식 미기록')) : __('당시 처리자·시각 미기록'));
                }
            }
            if ($row !== []) {
                $result[$message->id] = $row;
            }
        }

        return $result;
    }
}
