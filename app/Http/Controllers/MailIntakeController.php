<?php

namespace App\Http\Controllers;

use App\Jobs\AnalyzeIntelligentDocumentJob;
use App\Models\IntelligentDocument;
use App\Models\MailboxConnection;
use App\Models\WbsItem;
use App\Services\Documents\DocumentScope;
use App\Services\Mail\MailboxSyncService;
use App\Services\Mail\MailOneDriveArchive;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MailIntakeController extends Controller
{
    public function pilot(Request $request, MailboxConnection $connection, MailboxSyncService $sync): JsonResponse
    {
        abort_unless($connection->user_id === $request->user()->id, 403);
        try {
            $count = Cache::lock('mail-pilot:'.$connection->id, 180)->block(1, fn () => $sync->pilot($connection));
            return response()->json(['success' => true, 'message' => "703K 제목 메일 {$count}건을 처리했습니다. 지원 첨부는 각 메일에서 확인하세요. 공유 승인은 변경하지 않았습니다."]);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => '703K 수집을 완료하지 못했습니다. 저장된 원문은 보존했습니다. Outlook 권한과 첨부 상태를 확인하고 다시 시도해 주세요.'], 422);
        }
    }

    public function workItems(Request $request, DocumentScope $scopes): JsonResponse
    {
        $data = $request->validate(['project_id' => ['required', 'integer', 'exists:projects,id']]);
        $scope = $scopes->normalize($data, $request->user());
        return response()->json(['items' => WbsItem::query()->where('project_id', $scope['project_id'])
            ->orderBy('wbs_code')->get(['id', 'name', 'wbs_code'])]);
    }

    public function review(Request $request, IntelligentDocument $document, DocumentScope $scopes): JsonResponse
    {
        $this->own($request, $document);
        $data = $request->validate([
            'summary' => ['nullable', 'string', 'max:10000'],
            'category' => ['required', Rule::in(array_keys(IntelligentDocument::CATEGORY_OPTIONS))],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'work_item_id' => ['nullable', 'integer', 'exists:wbs_items,id'],
        ]);
        // Editing public evidence would change what colleagues/AI see. Unshare first.
        abort_unless($document->access_level === 'private', 409, '공유를 해제한 뒤 수정하고 다시 승인해 주세요.');
        abort_if($document->ai_status === 'analyzing', 409, '분석이 끝난 뒤 수정해 주세요.');
        $scope = $scopes->normalize(['company_id' => $document->company_id, 'project_id' => $data['project_id'] ?? null], $request->user());
        if ($data['work_item_id'] ?? null) {
            abort_unless(WbsItem::whereKey($data['work_item_id'])->where('project_id', $scope['project_id'])->exists(), 422, '선택한 프로젝트의 업무만 연결할 수 있습니다.');
        }
        DB::transaction(function () use ($document, $scope, $data, $request, $scopes): void {
            \App\Models\EmailThread::whereKey($document->email_thread_id)->lockForUpdate()->firstOrFail();
            $document = IntelligentDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
            abort_unless($document->access_level === 'private', 409, '공유 상태가 바뀌었습니다. 새로고침해 주세요.');
            abort_if($document->ai_status === 'analyzing', 409, '분석이 끝난 뒤 수정해 주세요.');
            $scopes->saveResolved($document, $scope, ['summary' => $data['summary'] ?? null,
                'category' => $data['category'], 'mail_work_item_id' => $data['work_item_id'] ?? null,
                'search_text' => implode("\n", array_filter([$document->title, $document->original_file_name, $data['summary'] ?? '', $document->extracted_text])),
                'ai_status' => $document->ai_status === 'queued' ? 'review_required' : $document->ai_status,
                'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
            if ($document->source === 'email' && $document->emailThread->visibility === 'private') {
                $document->emailThread->update(['summary_ko' => $data['summary'] ?? null, 'reviewed_at' => now()]);
            }
        });
        return response()->json(['success' => true, 'message' => '요약·분류·연결 업무를 저장했습니다. 회사 공유 상태는 바꾸지 않았습니다.']);
    }

    public function archive(Request $request, IntelligentDocument $document, MailOneDriveArchive $archive): JsonResponse
    {
        $this->own($request, $document);
        try {
            $result = $archive->store($document);
            return response()->json(['success' => true, 'archive' => $result, 'message' => 'OneDrive 원본을 다시 내려받아 동일한 파일인지 검증했습니다.']);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => $e instanceof \RuntimeException
                && ! $e instanceof \Illuminate\Http\Client\RequestException ? $e->getMessage()
                : 'OneDrive 저장에 실패했습니다. 연결 권한과 원본 상태를 확인해 주세요.'], 422);
        }
    }

    public function analyze(Request $request, IntelligentDocument $document): JsonResponse
    {
        $this->own($request, $document);
        abort_unless($document->access_level === 'private', 409, '공유를 해제한 뒤 재분석해 주세요.');
        DB::transaction(function () use ($document): void {
            \App\Models\EmailThread::whereKey($document->email_thread_id)->lockForUpdate()->firstOrFail();
            $document = IntelligentDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
            abort_unless($document->access_level === 'private', 409, '공유 상태가 바뀌었습니다. 새로고침해 주세요.');
            abort_if($document->ai_status === 'analyzing', 409, '현재 분석 중입니다.');
            if ($document->ai_status === 'queued' && ! empty($document->ai_payload['mail_analysis_requested'])) return;
            $payload = (array) $document->ai_payload;
            $payload['mail_analysis_requested'] = now()->toIso8601String();
            $document->update(['ai_status' => 'queued', 'ai_error' => null, 'ai_payload' => $payload]);
            // Dedicated finite worker consumes only explicitly requested mail jobs; existing stopped queues stay untouched.
            AnalyzeIntelligentDocumentJob::dispatch($document->id)->onConnection('database')->onQueue('mail-intake')->afterCommit();
        });
        return response()->json(['success' => true, 'message' => '개인 분석을 접수했습니다. 약 1분 내 시작하며 결과는 자동 갱신됩니다.', 'status' => 'queued'], 202);
    }

    private function own(Request $request, IntelligentDocument $document): void
    {
        abort_unless($document->owner_user_id === $request->user()->id
            && in_array($document->source, ['email', 'email_attachment']) && $document->email_thread_id, 403);
    }
}
