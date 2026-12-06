<?php

namespace App\Http\Controllers;

use App\Jobs\SyncMailboxJob;
use App\Models\EmailThread;
use App\Models\IntegratedDocument;
use App\Models\MailboxConnection;
use App\Models\Project;
use App\Services\Documents\DocumentAsk;
use App\Services\Documents\DocumentScope;
use App\Services\Documents\IntelligentToIntegratedBridge;
use App\Services\Mail\MicrosoftMailboxClient;
use App\Support\AccessPolicy;
use App\Support\AiInformationAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class EmailAiInboxController extends Controller
{
    public function index(Request $request, MicrosoftMailboxClient $graph): View
    {
        $user = $request->user();
        $connections = MailboxConnection::query()->where('user_id', $user->id)->latest()->get();
        $term = mb_substr(trim((string) $request->query('q', '')), 0, 120);
        $threads = EmailThread::query()->where('owner_user_id', $user->id)
            ->when($term !== '', fn ($q) => $q->whereRaw('position(lower(?) in lower(subject)) > 0', [$term]))
            ->with(['messages.document', 'project'])->latest('last_message_at')->limit(50)->get();
        $own = EmailThread::query()->where('owner_user_id', $user->id);

        return view('email-ai.index', [
            'mailAiPolicy' => \Illuminate\Support\Facades\DB::table('mail_ai_model_policy')->where('purpose', 'mail')->first(),
            'configured' => $graph->configured(), 'connections' => $connections, 'threads' => $threads,
            'stats' => [
                'new' => (clone $own)->where('last_message_at', '>=', now()->startOfDay())->count(),
                'review' => (clone $own)->whereHas('documents', fn ($q) => $q->where('ai_status', 'review_required'))->count(),
                'response' => (clone $own)->where('needs_response', true)->count(),
                'failed' => (clone $own)->whereHas('documents', fn ($q) => $q->where('ai_status', 'failed'))->count(),
            ],
            'projects' => Project::query()
                ->when(! AccessPolicy::canManageSystem($user), function ($q) use ($user): void {
                    if ($user->allowed_site_id) $q->where('site_id', $user->allowed_site_id);
                    elseif ($user->allowed_company_id) $q->where('company_id', $user->allowed_company_id);
                    else $q->whereRaw('1=0');
                })->orderBy('name')->get(['id', 'project_code', 'name']),
            'recentQuestions' => app(DocumentAsk::class)->recent($user, 5),
        ]);
    }

    public function connect(Request $request, MicrosoftMailboxClient $graph): RedirectResponse
    {
        abort_unless($request->user()->account_status === 'active', 403);
        $shared = $request->boolean('shared_drive') ? $this->sharedDriveConnection($request, (int) $request->query('connection_id')) : null;
        $state = Str::random(64);
        $request->session()->put('microsoft_mail_oauth_state', hash('sha256', $state));
        $request->session()->put('microsoft_mail_archive', $request->boolean('archive'));
        $request->session()->put('microsoft_mail_shared_connection', $shared?->id);

        return redirect()->away($graph->authorizationUrl($state, $request->boolean('archive'), $shared !== null));
    }

    public function callback(Request $request, MicrosoftMailboxClient $graph): RedirectResponse
    {
        $expected = (string) $request->session()->pull('microsoft_mail_oauth_state');
        $provided = hash('sha256', (string) $request->query('state'));
        abort_unless($expected !== '' && hash_equals($expected, $provided), 419, '이메일 연결 요청이 만료되었습니다. 다시 시작해 주세요.');
        $archive = (bool) $request->session()->pull('microsoft_mail_archive', false);
        $sharedId = $request->session()->pull('microsoft_mail_shared_connection');
        $shared = $sharedId ? $this->sharedDriveConnection($request, (int) $sharedId) : null;
        if ($request->filled('error')) {
            if ($shared) {
                return redirect()->route('communication.drive')->with('drive_error', 'Microsoft 공용자료 연결이 취소되었습니다.');
            }
            return redirect('/?view=email-ai')->with('email_error', (string) $request->query('error_description', 'Microsoft 연결이 취소되었습니다.'));
        }
        $request->validate(['code' => ['required', 'string']]);
        $token = $graph->exchangeCode((string) $request->query('code'), $archive, $shared !== null);
        $profile = $graph->profile((string) $token['access_token']);
        $email = mb_strtolower(trim((string) ($profile['mail'] ?? $profile['userPrincipalName'] ?? '')));
        abort_if($email === '', 422, 'Microsoft 계정에서 이메일 주소를 확인하지 못했습니다.');
        $user = $request->user();
        $providerUserId = (string) ($profile['id'] ?? '');
        if ($shared) {
            abort_unless($providerUserId !== '' && $shared->provider_user_id === $providerUserId, 422, '선택한 연결 계정과 동일한 Microsoft 계정으로 로그인해 주세요.');
            abort_unless(in_array('Files.ReadWrite.All', explode(' ', (string) ($token['scope'] ?? '')), true), 422, 'Microsoft 공용자료 권한이 승인되지 않았습니다.');
            // Incremental consent must not reassign the company, replace mail preferences,
            // start a mailbox sync, or enable a destination before it is selected.
            $shared->forceFill([
                'access_token' => $token['access_token'], 'refresh_token' => $token['refresh_token'] ?? $shared->refresh_token,
                'token_expires_at' => now()->addSeconds(max(60, (int) ($token['expires_in'] ?? 3600))),
                'granted_scopes' => $token['scope'], 'status' => 'active', 'last_error' => null, 'last_error_at' => null,
            ])->save();

            return redirect()->route('communication.drive')->with('drive_notice', '공용자료 연결을 완료했습니다. 보관할 폴더를 선택해 주세요.');
        }
        if ($archive) {
            $current = MailboxConnection::where('user_id', $user->id)->where('provider', 'microsoft')->first();
            abort_unless($current && $current->provider_user_id === $providerUserId, 422, '이미 연결한 Outlook과 동일한 Microsoft 계정으로 OneDrive를 연결해 주세요.');
        }
        $alreadyConnected = MailboxConnection::query()
            ->where('provider', 'microsoft')
            ->where('provider_user_id', $providerUserId)
            ->where('user_id', '!=', $user->id)
            ->exists();
        if ($providerUserId !== '' && $alreadyConnected) {
            return redirect('/?view=email-ai')->with('email_error', '이 Outlook 계정은 다른 ERP 사용자에게 이미 연결되어 있습니다. 인사관리자에게 기존 연결 해제를 요청해 주세요.');
        }
        $companyId = $user->allowed_company_id ?: $user->employee?->company_id ?: $user->accessibleCompanies()->first()?->id;
        $connection = MailboxConnection::query()->updateOrCreate(
            ['user_id' => $user->id, 'provider' => 'microsoft'],
            [
                'company_id' => $companyId, 'provider_user_id' => $providerUserId ?: null, 'email' => $email,
                'access_token' => $token['access_token'], 'refresh_token' => $token['refresh_token'] ?? null,
                'token_expires_at' => now()->addSeconds(max(60, (int) ($token['expires_in'] ?? 3600))),
                'selected_folders' => ['inbox', 'sentitems'], 'status' => 'active',
                'last_error' => null, 'last_error_at' => null,
                'granted_scopes' => $token['scope'] ?? config('services.microsoft_mail.scopes'),
            ],
        );
        if (! $archive) SyncMailboxJob::dispatch($connection->id);

        return redirect('/email-ai')->with('email_notice', $archive ? 'OneDrive 연결을 완료했습니다. 원하는 자료만 선택해 저장하세요.' : 'Outlook 연결이 완료되었습니다.');
    }

    private function sharedDriveConnection(Request $request, int $id): MailboxConnection
    {
        $user = $request->user();
        abort_unless($user->account_status === 'active' && AccessPolicy::canManageSystem($user), 403);
        $connection = MailboxConnection::where('user_id', $user->id)->where('provider', 'microsoft')->findOrFail($id);
        abort_unless($connection->company_id && $user->canAccessCompany($connection->company_id)
            && AccessPolicy::canSeeCompany($user, $connection->company_id), 403);

        return $connection;
    }

    public function sync(Request $request, MailboxConnection $connection): JsonResponse
    {
        $this->own($request, $connection);
        abort_if($connection->status === 'disconnected', 409, '먼저 Outlook을 다시 연결해 주세요.');
        SyncMailboxJob::dispatch($connection->id);

        return response()->json(['success' => true, 'message' => '동기화를 서버 작업으로 시작했습니다. 화면을 닫아도 계속됩니다.']);
    }

    public function disconnect(Request $request, MailboxConnection $connection): JsonResponse
    {
        $this->own($request, $connection);
        $connection->forceFill(['status' => 'disconnected', 'access_token' => '', 'refresh_token' => null, 'sync_cursor' => null])->save();

        return response()->json(['success' => true, 'message' => '연결을 해제했습니다. 이미 편철한 문서는 보존됩니다.']);
    }

    public function show(Request $request, EmailThread $thread): JsonResponse
    {
        abort_unless(EmailThread::query()->visibleTo($request->user())->whereKey($thread->id)->exists(), 403);
        $thread->load(['messages.document', 'documents']);
        $visibleIds = $thread->documents()->visibleTo($request->user())->pluck('id');
        $thread->setRelation('documents', $thread->documents->whereIn('id', $visibleIds));
        $thread->setRelation('messages', $thread->messages->whereIn('intelligent_document_id', $visibleIds));

        return response()->json(['success' => true, 'thread' => [
            'id' => $thread->id, 'subject' => $thread->owner_user_id === $request->user()->id ? $thread->subject : '공유 승인 자료', 'summary' => $thread->owner_user_id === $request->user()->id
                ? $thread->summary_ko : $thread->documents->pluck('summary')->filter()->implode("\n\n"),
            'classification' => $thread->classification, 'visibility' => $thread->visibility,
            'projectId' => $thread->project_id, 'needsResponse' => $thread->needs_response,
            'responseDue' => $thread->response_due_on?->toDateString(), 'confidence' => $thread->ai_confidence,
            'owner' => $thread->owner_user_id === $request->user()->id,
            'messages' => $thread->messages->map(fn ($m) => [
                'id' => $m->id, 'sender' => $m->sender, 'recipients' => $m->recipients,
                'direction' => $m->direction, 'sentAt' => $m->sent_at?->toIso8601String(),
                'preview' => $m->body_preview, 'documentId' => $m->intelligent_document_id,
                'previewUrl' => $m->document ? route('document-intelligence.preview', $m->document, false) : null,
            ])->values(),
            'documents' => $thread->documents->map(fn ($d) => [
                'id' => $d->id, 'title' => $d->displayTitle(), 'status' => $d->ai_status,
                'type' => $d->document_type, 'summary' => $d->summary,
                'engine' => $d->ai_engine, 'model' => $d->ai_model, 'analyzedAt' => $d->analyzed_at?->toIso8601String(),
                'keyFacts' => $d->key_facts ?? [], 'proposedActions' => $d->ai_payload['action_items'] ?? [],
                'reviewReason' => trim(implode(' ', array_filter([$d->ai_payload['source_review_reason'] ?? null, $d->ai_payload['scope_review_reason'] ?? null]))),
                'category' => $d->category, 'projectId' => $d->project_id, 'workItemId' => $d->mail_work_item_id,
                'accessLevel' => $d->access_level, 'error' => $d->ai_status === 'failed' ? $d->ai_error : null,
                'autoSkipped' => $d->ai_status === 'uploaded' ? ($d->ai_payload['auto_analysis_skipped'] ?? null) : null,
                'archive' => $thread->owner_user_id === $request->user()->id ? $d->mail_archive : null,
                'previewUrl' => route('document-intelligence.preview', $d, false),
                'downloadUrl' => route('document-intelligence.download', $d, false),
                'previewKind' => \App\Support\DocumentPreview::kind($d),
            ])->values(),
        ]]);
    }

    public function share(Request $request, EmailThread $thread, DocumentScope $scopes, IntelligentToIntegratedBridge $bridge): JsonResponse
    {
        abort_unless($thread->owner_user_id === $request->user()->id, 403);
        $data = $request->validate([
            'visibility' => ['required', Rule::in(['private', 'project'])],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'document_ids' => ['sometimes', 'array', 'min:1'],
            'document_ids.*' => ['integer'],
        ]);
        if ($data['visibility'] === 'project' && empty($data['project_id'])) {
            return response()->json(['success' => false, 'error' => '공유할 프로젝트를 선택해 주세요.'], 422);
        }
        \Illuminate\Support\Facades\DB::transaction(function () use ($data, $thread, $scopes, $request, $bridge): void {
        $thread = EmailThread::whereKey($thread->id)->lockForUpdate()->firstOrFail();
        if ($data['visibility'] === 'private') {
            $thread->update(['visibility' => 'private', 'shared_by' => null, 'shared_at' => null]);
            $thread->documents()->lockForUpdate()->get()->each(function ($doc): void {
                $doc->update(['access_level' => 'private', 'mail_shared_at' => null]);
                if ($mirror = IntegratedDocument::query()->where('source_document_id', $doc->id)->first()) {
                    try { Storage::disk($mirror->disk)->delete($mirror->path); } catch (\Throwable) {}
                    $mirror->delete();
                }
            });
        } else {
            $scope = $scopes->normalize(['project_id' => (int) $data['project_id']], $request->user());
            $documents = $thread->documents()->when(isset($data['document_ids']), fn ($q) => $q->whereIn('id', $data['document_ids']))->lockForUpdate()->get();
            abort_if($documents->contains('ai_status', 'analyzing'), 409, '분석이 끝난 뒤 공유해 주세요.');
            abort_if($documents->contains(fn ($doc) => $doc->ai_status === 'queued' && ! empty($doc->ai_payload['mail_analysis_requested'])), 409, '요청한 분석이 끝난 뒤 결과를 확인하고 공유해 주세요.');
            if (isset($data['document_ids'])) abort_unless($documents->count() === count(array_unique($data['document_ids'])), 422);
            abort_unless($documents->every(fn ($doc) => ! $doc->mail_work_item_id || \App\Models\WbsItem::whereKey($doc->mail_work_item_id)->where('project_id', $scope['project_id'])->exists()), 422, '연결 업무와 공유 프로젝트가 다릅니다.');
            $thread->update([...$scope, 'visibility' => 'project', 'shared_by' => $request->user()->id, 'shared_at' => now()]);
            $documents->each(function ($doc) use ($scope, $bridge): void {
                $doc->update([...$scope, 'access_level' => 'project', 'mail_shared_at' => now()]);
                $mirror = $bridge->file($doc->fresh());
                if ($mirror && $doc->mail_work_item_id) {
                    $mirror->update(['wbs_code' => \App\Models\WbsItem::find($doc->mail_work_item_id)?->wbs_code, 'link_locked' => true]);
                }
            });
        }

        });
        return response()->json(['success' => true, 'message' => $data['visibility'] === 'private' ? '본인 전용으로 변경했습니다.' : '프로젝트 문서함에 공유했습니다.']);
    }

    public function ask(Request $request, DocumentAsk $ask): JsonResponse
    {
        $data = $request->validate(['question' => ['required', 'string', 'max:600']]);
        return response()->json($ask->ask($request->user(), $data['question']));
    }

    private function own(Request $request, MailboxConnection $connection): void
    {
        abort_unless($connection->user_id === $request->user()->id, 403);
    }
}
