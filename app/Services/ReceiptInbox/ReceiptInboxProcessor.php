<?php

namespace App\Services\ReceiptInbox;

use App\Jobs\AnalyzeIntelligentDocumentJob;
use App\Models\CommunicationMessage;
use App\Models\CommunicationMessageFile;
use App\Models\IntelligentDocument;
use App\Models\MobileExpense;
use App\Models\ReceiptInboxItem;
use App\Services\Alerts\UnifiedAlertService;
use App\Services\Documents\DocumentIntake;
use App\Services\Documents\DocumentIntelligenceAnalyzer;
use App\Services\Documents\DocumentIntelligenceService;
use App\Services\ReceiptInbox\ReceiptInboxException as RuntimeException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ReceiptInboxProcessor
{
    public function __construct(private ReceiptInboxAccess $access, private ReceiptInboxGraph $graph) {}

    public function process(int $id): void
    {
        $item = DB::transaction(function () use ($id) {
            $item = ReceiptInboxItem::lockForUpdate()->findOrFail($id);
            if (! in_array($item->status, ['queued', 'stored', 'analyzing', 'failed'], true) || $item->lease_until?->isFuture() || $item->attempts >= 3) {
                return null;
            }
            $item->update(['lease_until' => now()->addMinutes(13), 'attempts' => $item->attempts + 1]);

            return $item;
        });
        if (! $item) {
            return;
        }
        $previousAuth = Auth::user();
        try {
            $this->recordTiming($item, 'processing_started_at');
            $inbox = $item->inbox;
            if (! $inbox->enabled) {
                throw new RuntimeException('접수가 일시 중지되었습니다. 다시 활성화한 뒤 항목을 재시도하세요.');
            }
            $this->access->authorize($inbox);
            Auth::setUser($inbox->creator);
            if (! $item->path) {
                $remote = $this->graph->item($inbox, $item->remote_item_id);
                if (($remote['eTag'] ?? null) !== $item->remote_version) {
                    $item->update(['status' => 'superseded', 'error' => '처리 전 버전이 변경되었습니다. 다음 폴더 검사에서 새 버전을 접수합니다.']);

                    return;
                }
                if (! $this->graph->inside($inbox, $remote, $inbox->folder_id, $inbox->include_children)) {
                    throw new RuntimeException('원본이 지정한 접수 폴더 밖으로 이동했습니다.');
                }
                $bytes = $this->graph->bytes($inbox, $remote);
                $sha = hash('sha256', $bytes);
                $disk = (string) config('document-intelligence.disk', 'local');
                if ($disk === 'public' || config("filesystems.disks.$disk.visibility") === 'public'
                 || (app()->environment('production') && config("filesystems.disks.$disk.driver") === 'local')) {
                    throw new RuntimeException('접수 원본을 보존할 비공개 영구 저장소를 설정해 주세요.');
                }
                $path = 'receipt-inbox/'.$inbox->id.'/'.$item->id.'/'.$sha;
                if (! Storage::disk($disk)->put($path, $bytes, ['visibility' => 'private'])
                 || ! hash_equals($sha, hash('sha256', Storage::disk($disk)->get($path)))) {
                    throw new RuntimeException('영수증 원본 보존 검증에 실패했습니다.');
                }
                $item->update(['disk' => $disk, 'path' => $path, 'sha256' => $sha, 'status' => 'stored', 'error' => null]);
                $this->recordTiming($item, 'original_stored_at');
            }
            $bytes = Storage::disk($item->disk)->get($item->path);
            if (! hash_equals($item->sha256, hash('sha256', $bytes))) {
                throw new RuntimeException('보존된 원본 해시가 다릅니다. 분석을 중단했습니다.');
            }
            $this->access->authorize($inbox->fresh());
            // Content duplicates are already linked to one canonical receipt. Do not analyze/charge/create twice.
            $duplicate = ReceiptInboxItem::whereHas('inbox', fn ($q) => $q->where('company_id', $inbox->company_id)->where('site_id', $inbox->site_id)->where('is_sample', $inbox->is_sample))
                ->where('sha256', $item->sha256)->where('id', '<', $item->id)->whereIn('status', ['ready', 'review_required', 'duplicate'])->first();
            if ($duplicate) {
                $item->update(['status' => 'duplicate', 'intelligent_document_id' => $duplicate->intelligent_document_id, 'error' => '같은 원본이 이미 접수되었습니다. 기존 기록을 확인해 주세요.']);

                return;
            }
            $extension = strtolower(pathinfo($item->name, PATHINFO_EXTENSION));
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream';
            if ($inbox->is_sample || $item->previous_item_id) {
                $document = new IntelligentDocument(['source' => 'chat', 'company_id' => $inbox->company_id, 'site_id' => $inbox->site_id,
                    'original_file_name' => $item->name, 'extension' => $extension, 'mime_type' => $mime, 'file_size' => strlen($bytes)]);
                $this->recordTiming($item, 'analysis_started_at');
                $analysis = app(DocumentIntelligenceAnalyzer::class)->analyze($document, $bytes);
                $this->recordTiming($item, 'analysis_completed_at');
                $this->access->authorize($inbox->fresh());
                if (! $inbox->fresh()->enabled) {
                    throw new RuntimeException('분석 중 접수가 중지되었습니다.');
                }
                $item->update(['status' => 'review_required', 'analysis_preview' => array_intersect_key($analysis, array_flip(['data', 'engine', 'model'])),
                    'error' => $inbox->is_sample ? '샘플 분석 결과입니다. 실제 재무 원장에는 등록하지 않았습니다.' : '기존 원본의 수정본입니다. 중복 지출을 막기 위해 기존 재무 기록과 대조 후 담당자가 반영해야 합니다.']);
                $this->recordTiming($item, 'preview_ready_at');

                return;
            }
            if (! $item->communication_message_file_id) {
                DB::transaction(function () use ($item, $inbox, $extension, $mime, $bytes) {
                    $message = CommunicationMessage::create(['communication_room_id' => $inbox->communication_room_id, 'company_id' => $inbox->company_id, 'site_id' => $inbox->site_id,
                        // The room stream selects active messages; "sent" is not a publication status.
                        'sender_user_id' => $inbox->created_by, 'kind' => 'message', 'body' => 'OneDrive 영수증 접수: '.$item->name, 'status' => 'active', 'sent_at' => now(),
                        'payload' => ['receipt_intake' => true, 'receipt_inbox_item_id' => $item->id, 'receipt_inbox_id' => $inbox->id, 'source' => 'onedrive_receipt_inbox']]);
                    $file = CommunicationMessageFile::create(['communication_message_id' => $message->id, 'disk' => $item->disk, 'path' => $item->path, 'original_name' => $item->name,
                        'mime_type' => $mime, 'extension' => $extension, 'file_size' => strlen($bytes), 'kind' => str_starts_with($mime, 'image/') ? 'image' : 'document', 'processing_status' => 'analyzing',
                        'cloud_archive' => ['status' => 'verified', 'origin' => 'receipt_inbox', 'sha256' => $item->sha256, 'drive_id' => $inbox->destination->drive_id,
                            'item_id' => $item->remote_item_id, 'version' => $item->remote_version, 'web_url' => $item->metadata['webUrl'] ?? null, 'verified_at' => now()->toIso8601String()]]);
                    $item->update(['communication_message_file_id' => $file->id]);
                });
            }
            if ($item->file->message->isRemoved()) {
                throw new RuntimeException('원본 대화 메시지가 삭제되었습니다. 담당자가 원본 접근 범위를 확인해야 합니다.');
            }
            if (! $item->intelligent_document_id) {
                $temp = tmpfile();
                if (! $temp) {
                    throw new RuntimeException('원본 임시 파일을 열 수 없습니다.');
                }
                try {
                    fwrite($temp, $bytes);
                    $result = app(DocumentIntake::class)->ingest(new UploadedFile(stream_get_meta_data($temp)['uri'], $item->name, $mime, null, true),
                        ['company_id' => $inbox->company_id, 'site_id' => $inbox->site_id], ['uploaded_by' => $inbox->created_by, 'source' => 'chat', 'defer_analysis' => true]);
                } finally {
                    fclose($temp);
                }
                $document = $result['document'] ?? null;
                if (! $document) {
                    throw new RuntimeException('문서함 접수에 실패했습니다. 원본은 보존했습니다.');
                }
                DB::transaction(function () use ($item, $document) {
                    $item->file->update(['intelligent_document_id' => $document->id]);
                    $item->update(['intelligent_document_id' => $document->id]);
                });
                $this->recordTiming($item, 'document_registered_at');
                if (($result['status'] ?? null) === 'duplicate') {
                    // Reusing a historical queued document is not authorization to resume the paused inbox backlog.
                    $item->update(['status' => 'duplicate', 'error' => '기존 문서에 연결했습니다. 기존 분석 대기열은 재개하지 않았습니다. 담당자가 기존 처리 상태를 확인하세요.']);
                    $item->file->update(['processing_status' => 'stored']);

                    return;
                }
            }
            $document = $item->document()->firstOrFail();
            // A source version is the identity. Retry only this linked document, never the unrelated paused document queue.
            if ($document->ai_status === 'failed') {
                $document->update(['ai_status' => 'queued', 'ai_error' => null]);
            }
            if ($document->ai_status === 'analyzing') {
                $ownToken = $item->metadata['_analysis_run_token'] ?? null;
                if (! $ownToken || ($document->ai_payload['analysis_run_token'] ?? null) !== $ownToken) {
                    throw new RuntimeException('이 원본의 다른 분석이 실행 중입니다. 완료 후 재시도하세요.');
                }
                // Only a previously expired item lease reaches here; never reset somebody else's analysis run.
                DB::transaction(function () use ($document, $ownToken) {
                    $locked = IntelligentDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
                    if ($locked->ai_status === 'analyzing' && ($locked->ai_payload['analysis_run_token'] ?? null) === $ownToken) {
                        $locked->update(['ai_status' => 'queued']);
                    }
                });
                $document->refresh();
            }
            if ($document->ai_status === 'queued') {
                $item->update(['status' => 'analyzing']);
                $analysisJob = new AnalyzeIntelligentDocumentJob($document->id);
                $item->update(['metadata' => array_merge($item->metadata, ['_analysis_run_token' => $analysisJob->analysisToken])]);
                $this->recordTiming($item, 'analysis_started_at');
                $analysisJob->handle(app(DocumentIntelligenceService::class), app(UnifiedAlertService::class));
                $this->recordTiming($item, 'analysis_completed_at');
            }
            $document->refresh();
            if (! in_array($document->ai_status, ['ready', 'review_required'], true)) {
                throw new RuntimeException('AI 분석에 실패했습니다. 원본을 보존했으며 전용 접수 작업에서 재시도할 수 있습니다.');
            }
            $this->access->authorize($inbox->fresh());
            // The existing service may intentionally withhold a draft for an uncertain source/scope; do not bypass that decision.
            $expense = MobileExpense::where('source_ref', 'document:'.$document->id)->first();
            if ($expense) {
                $this->recordTiming($item, 'finance_draft_created_at', $expense->created_at->toISOString());
            }
            $item->update(['status' => $expense ? 'ready' : 'review_required', 'error' => $expense ? null : '재무 초안이 생성되지 않았습니다. 문서 종류·금액·현장 및 AI 검토 사유를 확인해 주세요.']);
            $item->file->update(['processing_status' => 'stored']);
        } catch (\Throwable $e) {
            $item->update(['status' => 'failed', 'error' => app(ReceiptInboxService::class)->safeError($e)]);
            $item->file?->update(['processing_status' => 'failed']);
            throw $e;
        } finally {
            $this->recordTiming($item, 'processing_finished_at');
            $item->update(['lease_until' => null]);
            $previousAuth ? Auth::setUser($previousAuth) : Auth::forgetUser();
        }
    }

    private function recordTiming(ReceiptInboxItem $item, string $phase, ?string $at = null): void
    {
        // Per-attempt evidence distinguishes queue wait from AI/canonical processing. The item
        // lease owns this metadata; retain Graph identity, analysis token and previous attempts.
        $metadata = $item->metadata ?? [];
        $metadata['processing_timings'][(string) $item->attempts][$phase] = $at ?? now()->toISOString();
        $item->update(['metadata' => $metadata]);
    }
}
