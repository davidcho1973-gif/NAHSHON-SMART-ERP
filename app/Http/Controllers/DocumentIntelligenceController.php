<?php

namespace App\Http\Controllers;

use App\Jobs\AnalyzeIntelligentDocumentJob;
use App\Models\Company;
use App\Models\DocumentActionItem;
use App\Models\IntelligentDocument;
use App\Models\Project;
use App\Models\ProjectContract;
use App\Models\Site;
use App\Models\UnifiedAlert;
use App\Models\User;
use App\Services\Admin\BillingAdminService;
use App\Services\Documents\DocumentIntake;
use App\Services\Documents\DocumentIntelligenceService;
use App\Services\Documents\DocumentScope;
use App\Services\Documents\DocumentSiteAssigner;
use App\Services\Documents\DocumentTextExtractor;
use App\Services\Documents\StuckAnalysisReaper;
use App\Services\Takeoff\AiJobQueue;
use App\Support\CurrentCompany;
use App\Support\DefaultScope;
use App\Support\DocumentPreview;
use App\Support\JobAccess;
use App\Support\OfficePreview;
use App\Support\Org;
use App\Support\UploadLimits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentIntelligenceController extends Controller
{
    private const VIEW_ROLES = ['super_admin', 'admin', 'hr_manager', 'site_manager', 'safety_manager', 'payroll'];

    private const MANAGE_ROLES = ['super_admin', 'admin', 'hr_manager', 'site_manager', 'safety_manager'];

    public function index(Request $request)
    {
        $this->authorizeView($request->user());

        // 문은 하나다 — 주소로 직접 오면(알림 링크·즐겨찾기) ERP 본체 안의 문서함으로
        // 보낸다. 예전에는 독립 화면이 따로 떠서 왼쪽 메뉴가 두 벌이 됐다. embed=1
        // (ERP 안 iframe)일 때만 이 페이지를 그대로 그린다. 문서함을 볼 수 있는
        // 역할은 전부 ERP 가 홈이므로 돌려보내서 잃는 사람이 없다.
        if (! $request->boolean('embed')) {
            $selectedSite = $request->integer('site_id') ? Site::query()->findOrFail($request->integer('site_id')) : null;
            if ($selectedSite) {
                \App\Support\OperationalAccess::assertSite($selectedSite->id, $request->user());
            }
            $params = array_filter([
                'view' => 'document-hub',
                'document' => $request->query('document'),
                'site' => $selectedSite?->code,
            ]);

            return redirect('/?'.http_build_query($params));
        }

        // 드롭존 기본 소속 — ERP 상단에서 고른 현장(site_id 파라미터)이 최우선이고,
        // 없으면 소속 규칙(현장 사람은 자기 현장, 수퍼관리자·고위관리자·회계는 Global).
        $defaultSiteId = $request->integer('site_id') ?: DefaultScope::siteId($request->user());
        $defaultCompanyId = $defaultSiteId
            ? (int) Site::query()->whereKey($defaultSiteId)->value('company_id')
            : (CurrentCompany::id() ?: DefaultScope::companyId($request->user()));
        $defaultProjectId = DefaultScope::projectId($request->user(), $defaultSiteId);

        return view('document-intelligence.index', [
            'companies' => $this->companyOptions($request->user()),
            'sites' => $this->siteOptions($request->user()),
            'projects' => $this->projectOptions($request->user()),
            'canManage' => $this->canManage($request->user()),
            'canEvidenceManage' => $this->canManage($request->user()) && app(BillingAdminService::class)->canManage($request->user()),
            'maxUploadMb' => round(self::maxUploadBytes() / 1048576),
            // 화면이 보내기 전에 스스로 걸러야 한다 — 22MB 를 다 올린 뒤에 «너무 큽니다»
            // 라고 듣는 것은 회선이 느린 현장에서 몇 분을 버리는 일이다.
            'maxUploadBytes' => self::maxUploadBytes(),
            'defaultCompanyId' => $defaultCompanyId,
            'defaultSiteId' => $defaultSiteId,
            'defaultProjectId' => $defaultProjectId,
        ]);
    }

    public function documents(Request $request): JsonResponse
    {
        $this->authorizeView($request->user());

        // 화면이 고른 현장. ERP 안에 얹혀 있는 화면이라 상단 전환기의 현장을 그대로
        // 따라야 한다 — 예전에는 이 값을 아예 받지 않아, 애리조나를 띄워 놓고도 조지아
        // 문서가 목록과 통계에 그대로 떴다.
        // 'none' 은 현장이 비어 있는 문서만 — 일괄 정리 화면이 쓰는 값이다.
        $rawSite = trim((string) $request->query('site_id', ''));
        $unassignedOnly = $rawSite === 'none';
        $siteFilter = $unassignedOnly ? null : ($request->integer('site_id') ?: null);
        $onSite = fn (Builder $b) => $b
            ->when($unassignedOnly, fn (Builder $q) => $q->whereNull('site_id'))
            ->when($siteFilter, fn (Builder $q) => $q->where('site_id', $siteFilter));

        $query = IntelligentDocument::query()
            ->visibleTo($request->user())
            ->with(['company:id,name,code', 'site:id,name,code', 'project:id,name,project_code'])
            ->withCount([
                'actionItems as open_actions_count' => fn (Builder $actionQuery) => $actionQuery->whereIn('status', ['open', 'in_progress']),
            ])
            ->search($request->string('q')->toString())
            ->tap($onSite)
            ->when($request->filled('category'), fn (Builder $builder) => $builder->where('category', $request->string('category')))
            ->when($request->filled('project_id'), fn (Builder $builder) => $builder->where('project_id', $request->integer('project_id')))
            ->when($request->filled('ai_status'), fn (Builder $builder) => $builder->where('ai_status', $request->string('ai_status')))
            ->orderByDesc('received_at')
            ->orderByDesc('id');

        $documents = $query->paginate(min(100, max(10, $request->integer('per_page', 30))));
        // 위쪽 숫자 카드도 같은 스코프를 본다 — 목록은 걸러졌는데 합계만 전체면
        // "80건인데 3건만 보인다" 가 되어 사람이 화면을 믿지 않게 된다.
        $scope = IntelligentDocument::query()->visibleTo($request->user())->tap($onSite);

        return response()->json([
            'success' => true,
            'documents' => collect($documents->items())->map(fn (IntelligentDocument $document): array => $this->documentRow($document))->all(),
            'pagination' => [
                'current_page' => $documents->currentPage(),
                'last_page' => $documents->lastPage(),
                'total' => $documents->total(),
            ],
            'stats' => [
                'total' => (clone $scope)->count(),
                'analyzing' => (clone $scope)->whereIn('ai_status', ['queued', 'analyzing'])->count(),
                'review_required' => (clone $scope)->where('ai_status', 'review_required')->count(),
                'open_actions' => DocumentActionItem::query()
                    ->whereIn('intelligent_document_id', (clone $scope)->select('id'))
                    ->whereIn('status', ['open', 'in_progress'])
                    ->count(),
                'critical_actions' => DocumentActionItem::query()
                    ->whereIn('intelligent_document_id', (clone $scope)->select('id'))
                    ->whereIn('status', ['open', 'in_progress'])
                    ->whereIn('severity', ['critical', 'high'])
                    ->count(),
                // 현장이 비어 있는 문서는 어느 현장 화면에도 뜨지 않는다. 그래서 이
                // 숫자만은 고른 현장과 무관하게 전체를 센다 — 안 그러면 정리해야 할
                // 문서가 있다는 사실 자체가 화면에서 사라진다.
                'unassigned' => IntelligentDocument::query()
                    ->visibleTo($request->user())
                    ->whereNull('site_id')
                    ->count(),
            ],
        ]);
    }

    /** 현장이 비어 있는 문서 목록 + 제안 — 일괄 정리 화면이 연다. */
    public function unassigned(Request $request, DocumentSiteAssigner $assigner): JsonResponse
    {
        $this->authorizeManage($request->user());

        return response()->json([
            'success' => true,
            'sites' => collect($this->siteOptions($request->user()))
                ->map(fn (string $label, int $id): array => ['id' => $id, 'label' => $label])
                ->values()->all(),
            ...$assigner->pending($request->user(), $request->integer('limit', 200)),
        ]);
    }

    /**
     * 고른 문서에 현장을 한 번에 붙인다.
     *
     * site_id 를 주면 그 현장으로, 안 주면 문서마다의 제안대로. 이미 현장이 있는
     * 문서는 서비스가 걸러 낸다 — 일괄 작업이 멀쩡한 귀속을 덮으면 안 된다.
     */
    public function assignSite(Request $request, DocumentSiteAssigner $assigner): JsonResponse
    {
        $this->authorizeManage($request->user());
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
            'site_id' => ['nullable', 'integer', 'exists:sites,id'],
        ]);

        $r = $assigner->assign($request->user(), $data['ids'], $data['site_id'] ?? null);

        $parts = [];
        if ($r['unmatched'] > 0) {
            $parts[] = "현장을 찾지 못한 {$r['unmatched']}건은 그대로 두었습니다";
        }
        if ($r['skipped'] > 0) {
            $parts[] = "손대지 않은 문서 {$r['skipped']}건";
        }

        return response()->json([
            'success' => true,
            'message' => $r['assigned'] === 0
                ? '현장을 붙인 문서가 없습니다.'.($parts ? ' '.implode(' · ', $parts).'.' : '')
                : "문서 {$r['assigned']}건에 현장을 붙였습니다.".($parts ? ' '.implode(' · ', $parts).'.' : ''),
        ] + $r);
    }

    public function show(Request $request, IntelligentDocument $document): JsonResponse
    {
        $document = $this->scopedDocument($request->user(), $document->id)
            ->with(['company:id,name,code', 'site:id,name,code', 'project:id,name,project_code', 'actionItems'])
            ->firstOrFail();

        $payload = (array) $document->ai_payload;
        if (! $this->duplicateDocumentId($document)) {
            unset($payload['duplicate_document_id'], $payload['duplicate_target_scope']);
        }

        return response()->json([
            'success' => true,
            'document' => [
                ...$this->documentRow($document),
                'summary' => $document->summary,
                'keyFacts' => $document->key_facts ?: [],
                'keywords' => $document->keywords ?: [],
                'tags' => $document->tags ?: [],
                'extractedText' => $document->extracted_text,
                'aiError' => str_contains((string) $document->ai_error, 'SQLSTATE[')
                    ? '분석 결과를 저장하지 못했습니다. 기존 동일 문서 및 프로젝트 소속을 확인해 주세요.'
                    : $document->ai_error,
                'aiPayload' => $payload,
                'evidenceReviewVersion' => $document->source === 'evidence_batch' ? $document->evidenceReviewVersion() : null,
                'downloadUrl' => route('document-intelligence.download', $document),
                'previewUrl' => route('document-intelligence.preview', $document),
                'actions' => $document->actionItems->map(fn (DocumentActionItem $item): array => [
                    'id' => $item->id,
                    'type' => $item->action_type,
                    'module' => $item->related_module,
                    'severity' => $item->severity,
                    'status' => $item->status,
                    'title' => $item->title,
                    'details' => $item->details,
                    'recommendedAction' => $item->recommended_action,
                    'sourceExcerpt' => $item->source_excerpt,
                    'dueAt' => $item->due_at?->toIso8601String(),
                    'confidence' => $item->confidence,
                ])->all(),
            ],
        ]);
    }

    /**
     * 파일 하나가 실제로 통과할 수 있는 최대 크기(바이트).
     *
     * 셋 중 가장 작은 것이 진짜 한도다 — 애플리케이션 설정, PHP 의 파일 한도,
     * 그리고 요청 본문 한도. 앞의 것만 화면에 적으면 지키지 못할 약속이 된다.
     */
    public static function maxUploadBytes(): int
    {
        $limits = array_filter([
            (int) config('document-intelligence.max_upload_kb', 51200) * 1024,
            UploadLimits::uploadMaxBytes(),
            UploadLimits::postMaxBytes(),
        ], fn (int $bytes) => $bytes > 0);

        return $limits === [] ? 0 : (int) min($limits);
    }

    public function upload(Request $request): JsonResponse
    {
        $this->authorizeManage($request->user());

        // 본문이 post_max_size 를 넘긴 경우는 여기까지 오지 않는다 — Laravel 의
        // ValidatePostSize 가 먼저 413 을 던지고, bootstrap/app.php 가 그것을 사람 말로 옮긴다.
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:50'],
            'files.*' => ['required', 'file', 'max:'.config('document-intelligence.max_upload_kb', 51200)],
            'purpose' => ['nullable', 'in:claim_evidence,drawing'],
            'project_contract_id' => ['nullable', 'integer', 'exists:project_contracts,id'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'site_id' => ['nullable', 'integer', 'exists:sites,id'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
        ]);
        if ($request->input('purpose') === 'drawing') {
            $request->validate(['files.*' => ['mimes:pdf']]);
        }

        [$companyId, $siteId, $projectId] = $this->validatedScope(
            $request->user(),
            $request->has('company_id') ? ($request->integer('company_id') ?: null) : CurrentCompany::id(),
            $request->integer('site_id') ?: null,
            $request->integer('project_id') ?: null,
        );
        $contractId = $request->integer('project_contract_id') ?: null;
        if ($contractId) {
            abort_unless($request->input('purpose') === 'claim_evidence' && app(BillingAdminService::class)->canAccessContract($contractId), 403);
            $contract = ProjectContract::findOrFail($contractId);
            abort_unless((int) $contract->company_id === (int) $companyId && (int) $contract->site_id === (int) $siteId
                && (int) $contract->project_id === (int) $projectId, 422, '증빙의 계약과 현장·프로젝트가 일치하지 않습니다.');
        }

        // 접수 규칙(형식·중복·유실 복원·저장·분석 큐)은 DocumentIntake 한 곳에 있다 —
        // 채팅방에 올린 파일도 같은 창구로 들어오기 때문이다. 여기서는 결과를
        // 화면이 이해하는 세 갈래(접수/중복/실패)로 나누기만 한다.
        $intake = app(DocumentIntake::class);
        $created = [];
        $duplicates = [];
        $failed = [];

        foreach ($request->file('files', []) as $file) {
            $originalName = $file->getClientOriginalName();
            // 한 파일이 막혀도 나머지는 올라가야 한다 — 배치 전체를 죽이지 않는다.
            $result = $intake->ingest(
                $file,
                ['company_id' => $companyId, 'site_id' => $siteId, 'project_id' => $projectId],
                ['uploaded_by' => $request->user()->id, 'source' => $request->input('purpose') ?: 'dropzone', 'project_contract_id' => $contractId],
            );

            match ($result['status']) {
                'created', 'restored' => $created[] = $this->documentRow($result['document']),
                'duplicate' => $duplicates[] = [
                    'file' => $originalName,
                    'documentId' => $result['document']?->id,
                    'drawing' => $request->input('purpose') === 'drawing' && $result['document']
                        ? ['id' => $result['document']->id, 'title' => $result['document']->displayTitle(),
                            'pdfUrl' => route('document-intelligence.preview', ['document' => $result['document']->id])]
                        : null,
                    'requeued' => $result['requeued'],
                    'reason' => $result['reason'],
                ],
                default => $failed[] = ['file' => $originalName, 'reason' => $result['reason']],
            };
        }

        return response()->json([
            'success' => true,
            'message' => count($created).'개 문서를 접수했고 AI 분석을 시작했습니다.',
            'documents' => $created,
            'duplicates' => $duplicates,
            'failed' => $failed,
        ], 202);
    }

    /** 디스크를 열 수 없으면 "파일 없음"으로 본다 — 판정 하나 때문에 업로드가 죽으면 안 된다. */
    private function fileStillThere(string $diskName, string $path): bool
    {
        try {
            return $path !== '' && Storage::disk($diskName)->exists($path);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * "AI 분석 중"에 갇힌 문서를 한 번에 되살린다.
     *
     * 스케줄러가 10분마다 같은 일을 하지만, 스케줄러가 꺼진 환경도 있고 사용자는
     * 지금 당장 풀고 싶다. 규칙은 한 곳(StuckAnalysisReaper)에 두고 둘이 공유한다.
     */
    public function reanalyzeStuck(Request $request, StuckAnalysisReaper $reaper): JsonResponse
    {
        $this->authorizeManage($request->user());

        $r = $reaper->reap((int) $request->integer('minutes', 10));

        return response()->json([
            'success' => true,
            'message' => $r['total'] === 0
                ? '멈춘 문서가 없습니다.'
                : "멈춘 문서 {$r['total']}건 — 재시도 {$r['requeued']}건, 실패 표시 {$r['failed']}건.",
        ] + $r);
    }

    /**
     * 한글이 없는 옛 분석 결과를 한 번에 다시 분석한다.
     *
     * 왜 필요한가: 분석 결과는 한 번 만들어지면 굳는다. 요약·핵심사실·후속조치를 «영문 뒤에 한국어»로
     * 내도록 규칙을 바꿔도, 그 전에 분석된 문서는 영문만 있는 옛 모습 그대로 남는다. 화면에서 어떤 줄은
     * 한글이 있고 어떤 줄은 없으면 읽는 사람은 «왜 이건 없지»부터 묻는다.
     * 문서 하나씩 누르는 재분석 단추는 수십 건에 쓸 수 없어서, 목록에서 한 번에 보낸다.
     *
     * 조심할 것: 분석은 건당 비용이 드는 바깥 호출이다. 그래서 한 번에 보내는 수를 막아 두고(최대 40),
     * 남은 건수를 돌려줘 사람이 나눠 누르게 한다.
     */
    public function reanalyzeUntranslated(Request $request): JsonResponse
    {
        $this->authorizeManage($request->user());
        $limit = min(40, max(1, (int) $request->integer('limit', 20)));

        $this->authorizeView($request->user());
        $q = IntelligentDocument::query()->visibleTo($request->user())
            ->whereIn('ai_status', ['ready', 'review_required'])
            ->whereNull('ai_payload->duplicate_document_id')
            // 요약에 한글이 한 글자도 없으면 옛 규칙으로 만들어진 결과다.
            // '!~' 는 PostgreSQL 의 «정규식 불일치» — docs:reanalyze 명령과 같은 판정을 쓴다.
            ->where(fn ($w) => $w->whereNull('summary')->orWhere('summary', '!~', '[가-힣]'));

        $total = (clone $q)->count();
        $ids = (clone $q)->orderBy('id')->limit($limit)->pluck('id');

        $ids = $ids->filter(fn (int $id): bool => AnalyzeIntelligentDocumentJob::requestReanalysis($id));

        $left = max(0, $total - $ids->count());

        return response()->json([
            'success' => true,
            'queued' => $ids->count(),
            'remaining' => $left,
            'message' => $ids->isEmpty()
                ? '한글이 빠진 문서가 없습니다.'
                : "문서 {$ids->count()}건을 다시 분석합니다 — 요약·핵심사실·후속조치에 한국어가 붙습니다."
                    .($left > 0 ? " 남은 {$left}건은 한 번 더 눌러 주십시오." : ''),
        ], 202);
    }

    public function reanalyze(Request $request, IntelligentDocument $document): JsonResponse
    {
        $this->authorizeManage($request->user());
        $document = $this->scopedDocument($request->user(), $document->id)->firstOrFail();
        if (in_array($document->ai_status, ['queued', 'analyzing'], true)) {
            return response()->json(['success' => true, 'message' => '이미 분석을 기다리거나 처리 중인 문서입니다.'], 202);
        }
        if ($this->duplicateDocumentId($document)) {
            return response()->json(['success' => true, 'message' => '이미 등록된 동일 파일입니다. 기존 문서에서 결과를 확인하세요.'], 202);
        }
        if (! AnalyzeIntelligentDocumentJob::requestReanalysis($document->id)) {
            return response()->json(['success' => true, 'message' => '이미 처리 중이거나 기존 동일 문서가 있는 요청입니다. 문서 상태를 확인해 주세요.'], 202);
        }

        return response()->json(['success' => true, 'message' => 'AI 재분석을 시작했습니다.'], 202);
    }

    /**
     * 도면에서 물량을 뽑아 BOQ 대장에 바로 넣는다.
     *
     * 승인 대기줄은 없다 — 확신이 서는 줄은 그냥 들어가고 애매한 줄만 표시된다.
     * 그래서 결과 문구가 "몇 줄 넣었고 그중 몇 줄을 봐야 하는지" 를 말한다.
     */
    public function takeoff(Request $request, IntelligentDocument $document): JsonResponse
    {
        $this->authorizeManage($request->user());
        $document = $this->scopedDocument($request->user(), $document->id)->firstOrFail();

        // 판독은 수십 초에서 몇 분이 걸린다 — 요청 안에서 붙잡고 있으면 게이트웨이가
        // 먼저 끊어 504 가 된다. 접수만 하고 번호표를 준다.
        return response()->json(AiJobQueue::push(
            'takeoff', 'document', $document->id,
            '도면 물량 뽑기 — '.($document->document_number ?: $document->title ?: $document->original_file_name),
            ['discipline' => $request->string('discipline')->toString() ?: null],
        ), 202);
    }

    /**
     * 오래 걸리는 AI 작업의 진행 상태 — 화면이 번호표로 물어본다.
     *
     * 도면 판독은 몇 분이 걸릴 수 있어 요청 안에서 기다릴 수 없다(게이트웨이가 끊어
     * 504 가 된다). 접수 때 받은 번호표로 여기에 물으면 끝났는지, 결과가 무엇인지 준다.
     */
    public function aiJob(Request $request, int $job): JsonResponse
    {
        $this->authorizeManage($request->user());

        return response()->json(AiJobQueue::status($job));
    }

    /** 시방서에서 제출물 요구를 전수로 뽑아 제출물 대장에 바로 넣는다. */
    public function extractSubmittals(Request $request, IntelligentDocument $document): JsonResponse
    {
        $this->authorizeManage($request->user());
        $document = $this->scopedDocument($request->user(), $document->id)->firstOrFail();

        return response()->json(AiJobQueue::push(
            'spec_submittals', 'document', $document->id,
            '시방 제출물 뽑기 — '.($document->title ?: $document->original_file_name),
        ), 202);
    }

    /**
     * 문서 정보 수정 — 사람이 AI 분류를 바로잡는 창구.
     *
     * AI 작업 번호표 리팩터링 때 실수로 지워졌던 메서드다 — 라우트는 남아 있는데
     * 메서드가 없어 수정 저장이 전부 500 으로 죽었다. 그대로 복원한다.
     */
    public function review(Request $request, IntelligentDocument $document): JsonResponse
    {
        $this->authorizeManage($request->user());
        $document = $this->scopedDocument($request->user(), $document->id)->firstOrFail();
        abort_if($document->ai_status === 'analyzing', 409, '분석이 진행 중입니다. 완료 후 문서 정보를 수정해 주세요.');
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', 'in:'.implode(',', array_keys(IntelligentDocument::CATEGORY_OPTIONS))],
            'document_type' => ['required', 'string', 'in:'.implode(',', array_keys(IntelligentDocument::TYPE_OPTIONS))],
            'discipline' => ['nullable', 'string', 'max:80'],
            'document_number' => ['nullable', 'string', 'max:120'],
            'revision' => ['nullable', 'string', 'max:40'],
            'document_date' => ['nullable', 'date'],
            'response_due_on' => ['nullable', 'date'],
            'expires_on' => ['nullable', 'date'],
            // AI 가 프로젝트를 잘못 잡으면 문서가 엉뚱한 서랍에 들어간 채 굳었다 —
            // 여기서 고칠 수 있어야 «GLOBAL / GENERAL» 로 남은 문서를 현장 문서로 되돌린다.
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'site_id' => ['nullable', 'integer', 'exists:sites,id'],
            // 폴더는 규칙대로 다시 만드는 것이 기본이고, 규칙으로 안 되는 자리만 직접 적는다.
            'virtual_path' => ['nullable', 'string', 'max:400'],
            'evidence_reviewed' => ['sometimes', 'boolean'],
            'evidence_review_note' => ['nullable', 'string', 'max:2000'],
            'evidence_review_version' => ['nullable', 'string', 'size:64'],
        ]);

        // 회사는 여기서 «고르는» 값이 아니라 PROJECT·현장을 따라오는 값이다 — 이 화면에는
        // 회사 칸 자체가 없다. 그래서 회사로 null 을 넘긴다.
        //
        // 겪은 일: 예전에는 문서의 <b>지금</b> 회사를 넘겼다. 그러면 «회사와 현장이 일치하는가»
        // 검사가 «옛 회사 vs 새 PROJECT 의 현장» 을 비교해, 다른 회사의 PROJECT 로 옮기는
        // 정상적인 재분류를 422 로 막았다. 바로 다음 줄이 어차피 PROJECT 의 회사를 채택하는데도
        // 그랬다. 게다가 안내문이 «회사와 현장이 일치하지 않습니다» 라, 회사 칸도 현장 칸도
        // 건드린 적 없는 사람은 무엇을 고쳐야 할지 알 수 없었다 — 그냥 «저장이 안 된다» 로 보였다.
        //
        // 그 검사가 필요한 곳은 업로드다. 거기서는 사람이 회사를 직접 고르므로 «고른 회사와
        // 고른 현장이 어긋났다» 가 참말이다. 같은 함수가 서로 다른 질문에 답하고 있었다.
        // 권한 검사는 이 값과 무관하게 아래에서 그대로 걸린다(자기 현장·자기 회사 밖의
        // PROJECT 는 여전히 막힌다).
        [$companyId, $siteId, $projectId] = $this->validatedScope(
            $request->user(),
            null,
            $request->integer('site_id') ?: null,
            $request->integer('project_id') ?: null,
        );

        $manualPath = trim((string) ($data['virtual_path'] ?? ''));
        $evidenceReviewed = $request->boolean('evidence_reviewed');
        $evidenceNote = trim((string) ($data['evidence_review_note'] ?? ''));
        $evidenceVersion = (string) ($data['evidence_review_version'] ?? '');
        unset($data['virtual_path'], $data['project_id'], $data['site_id'], $data['evidence_reviewed'], $data['evidence_review_note'], $data['evidence_review_version']);

        $document = DB::transaction(function () use ($request, $document, $data, $companyId, $siteId, $projectId, $evidenceReviewed, $evidenceNote, $evidenceVersion): IntelligentDocument {
            $document = $this->scopedDocument($request->user(), $document->id)->lockForUpdate()->firstOrFail();
            abort_if($document->ai_status === 'analyzing', 409, '분석이 진행 중입니다. 완료 후 문서 정보를 수정해 주세요.');
            $attributes = [...$data, 'ai_status' => 'ready', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()];
            if ($document->source === 'evidence_batch') {
                $attributes['ai_status'] = $document->ai_status;
                if ($evidenceReviewed) {
                    abort_if(! $document->analyzed_at || in_array($document->ai_status, ['uploaded', 'queued', 'analyzing', 'failed'], true), 409,
                        '분석이 완료된 후 원본을 확인하고 검토를 완료해 주세요.');
                    abort_unless(hash_equals($document->evidenceReviewVersion(), $evidenceVersion), 409,
                        '분석 내용이 바뀌었거나 검토 화면이 오래되었습니다. 새로 열어 확인해 주세요.');
                    abort_unless($this->fileStillThere((string) $document->disk, (string) $document->file_path), 409, '원본 파일을 확인할 수 없어 검토를 완료할 수 없습니다.');
                    $payload = (array) $document->ai_payload;
                    $reason = (string) ($payload['source_review_reason'] ?? '');
                    if ($reason !== '' && $evidenceNote === '') {
                        throw ValidationException::withMessages(['evidence_review_note' => '원본에서 확인한 내용과 사용할 값을 적어 주세요.']);
                    }
                    $history = is_array($payload['evidence_review']['history'] ?? null) ? $payload['evidence_review']['history'] : [];
                    $event = ['reviewed_by' => $request->user()->id, 'reviewed_at' => now()->toIso8601String(),
                        'source_sha256' => $document->sha256, 'analysis_at' => $document->analyzed_at->toIso8601String(),
                        'review_version' => $evidenceVersion, 'reason' => $reason, 'note' => $evidenceNote];
                    $last = $history === [] ? null : $history[array_key_last($history)];
                    if (! is_array($last) || $reason !== '' || array_diff_assoc(
                        array_intersect_key($event, array_flip(['reviewed_by', 'source_sha256', 'analysis_at', 'note'])), $last
                    ) !== []) {
                        $history[] = $event;
                    }
                    $payload['evidence_review'] = ['history' => $history];
                    unset($payload['source_review_reason']);
                    $attributes['ai_payload'] = $payload;
                    $attributes['ai_status'] = 'ready';
                } elseif (! empty($document->ai_payload['source_review_reason'])) {
                    $attributes['ai_status'] = 'review_required';
                }
            }

            return app(DocumentScope::class)->saveResolved($document, [
                // 아무것도 안 고른 저장(제목만 고치는 경우)에는 지금 회사를 그대로 둔다.
                // 회사는 PROJECT·현장에서 따라오는데, 둘 다 안 골랐으면 따라올 곳이 없어
                // null 이 되고, 그대로 쓰면 문서가 회사를 잃는다. saveResolved 는 받은 범위를
                // 그대로 쓰므로(중복 판정도 이 범위를 본다) 그 대비를 여기서 해야 한다.
                'company_id' => $companyId ?: $document->company_id,
                'site_id' => $siteId,
                'project_id' => $projectId,
            ], $attributes);
        });

        if ($document->ai_payload['duplicate_document_id'] ?? null) {
            return response()->json(['success' => true, 'document' => $this->documentRow($document)]);
        }

        // 프로젝트·분류가 바뀌면 폴더도 따라가야 한다. 직접 적은 경로가 있으면 그것을 쓴다.
        $parts = $manualPath !== ''
            ? array_values(array_filter(array_map('trim', preg_split('#\s*/\s*#', $manualPath) ?: [])))
            : app(DocumentIntelligenceService::class)->rebuildFolder($document);

        $document->forceFill([
            'folder_structure' => $parts,
            'virtual_path' => implode(' / ', $parts),
        ])->save();

        return response()->json(['success' => true, 'document' => $this->documentRow($document->fresh())]);
    }

    /**
     * 문서 삭제 — 레코드와 원본 파일을 함께 지운다.
     *
     * 잘못 올린 문서, 중복 스캔, 폐기된 개정본은 목록에 남아 있으면 그 자체가 오정보다.
     * 원본 파일을 남기면 저장소만 먹으므로 같이 지운다 — 다만 파일 삭제가 실패해도
     * (이미 없거나 저장소 오류) 레코드 삭제는 진행한다. 화면에서 지웠는데 그대로
     * 남아 있는 것이 더 나쁘다.
     */
    public function destroy(Request $request, IntelligentDocument $document): JsonResponse
    {
        $this->authorizeManage($request->user());

        return DB::transaction(function () use ($request, $document): JsonResponse {
            $document = $this->scopedDocument($request->user(), $document->id)->lockForUpdate()->firstOrFail();

            $name = $document->original_file_name;
            // Check before deleting files, actions or alerts. The model repeats the
            // guard for non-HTTP callers and owns both original and derivative cleanup.
            $document->assertEvidenceDeletable();

            // 이 문서에서 나온 후속조치·알림도 함께 정리한다 — 원본이 없어진 조치는
            // 처리할 방법이 없는데 목록에만 남아 "미처리"로 계속 센다.
            UnifiedAlert::query()
                ->where('source_type', IntelligentDocument::class)
                ->where('source_id', (string) $document->id)
                ->delete();
            $actionIds = DocumentActionItem::query()
                ->where('intelligent_document_id', $document->id)
                ->pluck('id');
            if ($actionIds->isNotEmpty()) {
                UnifiedAlert::query()
                    ->where('source_type', DocumentActionItem::class)
                    ->whereIn('source_id', $actionIds->map(fn ($id) => (string) $id))
                    ->delete();
                DocumentActionItem::query()->whereIn('id', $actionIds)->delete();
            }

            $document->delete();

            return response()->json(['success' => true, 'message' => "'{$name}' 을(를) 삭제했습니다."]);
        });
    }

    public function updateAction(Request $request, DocumentActionItem $action): JsonResponse
    {
        $this->authorizeManage($request->user());
        $document = $this->scopedDocument($request->user(), $action->intelligent_document_id)->firstOrFail();
        abort_unless($document->id === $action->intelligent_document_id, 403);

        $status = $request->validate(['status' => ['required', 'in:open,in_progress,completed,ignored']])['status'];
        $action->update([
            'status' => $status,
            'completed_at' => $status === 'completed' ? now() : null,
        ]);
        UnifiedAlert::query()
            ->where('source_type', DocumentActionItem::class)
            ->where('source_id', (string) $action->id)
            ->update([
                'status' => match ($status) {
                    'completed' => 'completed',
                    'ignored' => 'ignored',
                    'in_progress' => 'in_progress',
                    default => 'unresolved',
                },
                'resolved_at' => in_array($status, ['completed', 'ignored'], true) ? now() : null,
            ]);

        return response()->json(['success' => true]);
    }

    public function download(Request $request, IntelligentDocument $document): StreamedResponse
    {
        $document = $this->scopedDocument($request->user(), $document->id)->firstOrFail();
        abort_unless(
            $this->fileStillThere((string) $document->disk, (string) $document->file_path),
            404,
            '원본 파일이 서버에 없습니다. 서버 배포로 저장소가 초기화된 문서입니다 — 같은 파일을 문서함에 다시 올리면 이 문서에 복원됩니다.'
        );
        $disk = Storage::disk($document->disk);

        return $disk->download($document->file_path, $document->original_file_name, [
            'Content-Type' => $document->mime_type ?: 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function preview(Request $request, IntelligentDocument $document): Response
    {
        $document = $this->scopedDocument($request->user(), $document->id)->firstOrFail();
        abort_unless(
            $this->fileStillThere((string) $document->disk, (string) $document->file_path),
            404,
            '원본 파일이 서버에 없습니다. 같은 파일을 문서함에 다시 올리면 이 문서에 복원됩니다.'
        );
        $disk = Storage::disk($document->disk);

        if ($preview = $document->evidencePreview()) {
            try {
                $stream = $disk->readStream($preview['path']);
                if (is_resource($stream)) {
                    $hash = hash_init('sha256');
                    try {
                        hash_update_stream($hash, $stream);
                    } finally {
                        fclose($stream);
                    }
                    if (hash_equals($preview['sha256'], hash_final($hash))) {
                        return $disk->response($preview['path'], pathinfo($document->original_file_name, PATHINFO_FILENAME).'-preview.jpg', [
                            'Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // 엑셀은 표로, 워드는 문서로 — 브라우저가 못 그리는 형식은 서버가 HTML 로
        // 바꿔 보여준다. 예전에는 여기서 415 로 밀어내서 화면이 추출 텍스트로 후퇴했다.
        // 여기서도 확장자 칸이 비었으면 파일 이름을 본다.
        $ext = (string) ($document->extension ?: pathinfo((string) $document->original_file_name, PATHINFO_EXTENSION));

        if (strtolower($ext) === 'eml' || strtolower(trim(explode(';', (string) $document->mime_type)[0])) === 'message/rfc822') {
            $error = null;
            try {
                $mail = app(DocumentTextExtractor::class)->readableEmail((string) $disk->get($document->file_path));
            } catch (\RuntimeException $e) {
                $mail = ['headers' => [], 'body' => '', 'has_attachments' => false];
                $error = '메일 본문을 표시하지 못했습니다. 원본 파일을 다운로드해 확인해 주세요.';
            }
            $attachments = collect();
            if ($document->source === 'email' && filled($document->external_id)) {
                // Match the exact source message, not every attachment in the conversation.
                $prefix = $document->external_id.':';
                $attachments = IntelligentDocument::query()->visibleTo($request->user())
                    ->where('source', 'email_attachment')->where('owner_user_id', $document->owner_user_id)
                    ->where('email_thread_id', $document->email_thread_id)
                    ->whereRaw('left(external_id, ?) = ?', [mb_strlen($prefix), $prefix])
                    ->orderBy('id')->get();
            }

            return response()->view('documents.email-preview', compact('document', 'mail', 'attachments', 'error'), 200, [
                'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'",
                'Referrer-Policy' => 'no-referrer',
            ]);
        }

        if (OfficePreview::supports($ext)) {
            $html = OfficePreview::html(
                (string) $disk->get($document->file_path),
                $ext,
                (string) ($document->title ?: $document->original_file_name),
            );
            if ($html !== null) {
                return response($html, 200, OfficePreview::safeHeaders());
            }
        }

        $previewTypes = DocumentPreview::MIME_TYPES;
        // 확장자 칸을 믿을 수 없다 — 일괄 임포트로 들어온 문서는 이 칸이 비어 있어
        // PDF 인데도 415 로 막혔다(703K 도면·시방 전부가 그랬다). 그래서 파일 이름과
        // MIME 까지 함께 본다. 셋 중 하나라도 알아보면 열어 준다.
        $extension = strtolower((string) $document->extension);
        if (! isset($previewTypes[$extension])) {
            $fromName = strtolower((string) pathinfo((string) $document->original_file_name, PATHINFO_EXTENSION));
            if (isset($previewTypes[$fromName])) {
                $extension = $fromName;
            } else {
                $byMime = array_search(
                    strtolower(trim(explode(';', (string) $document->mime_type)[0])),
                    array_map(fn (string $t): string => strtolower(trim(explode(';', $t)[0])), $previewTypes),
                    true,
                );
                if (is_string($byMime)) {
                    $extension = $byMime;
                }
            }
        }

        abort_unless(isset($previewTypes[$extension]), 415, '브라우저 미리보기를 지원하지 않는 형식입니다. 다운로드해서 확인해 주세요.');

        return $disk->response($document->file_path, $document->original_file_name, [
            'Content-Type' => $previewTypes[$extension],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function exportIndex(Request $request): StreamedResponse
    {
        $this->authorizeView($request->user());
        $documents = IntelligentDocument::query()
            ->visibleTo($request->user())
            ->with(['company', 'site', 'project'])
            ->orderBy('virtual_path')
            ->orderByDesc('document_date')
            ->get();

        return response()->streamDownload(function () use ($documents): void {
            $stream = fopen('php://output', 'wb');
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, ['ID', '회사', '현장', 'PROJECT', '가상 폴더', '분류', '문서유형', '문서번호', 'Revision', '문서일', '회신기한', '만료일', '제목', '파일명', 'AI 상태', '키워드', '요약']);
            foreach ($documents as $document) {
                fputcsv($stream, [
                    $document->uuid,
                    $document->company?->name,
                    $document->site?->code,
                    $document->project?->project_code,
                    $document->virtual_path,
                    $document->category,
                    $document->document_type,
                    $document->document_number,
                    $document->revision,
                    $document->document_date?->toDateString(),
                    $document->response_due_on?->toDateString(),
                    $document->expires_on?->toDateString(),
                    $document->displayTitle(),
                    $document->original_file_name,
                    $document->ai_status,
                    implode(', ', $document->keywords ?: []),
                    $document->summary,
                ]);
            }
            fclose($stream);
        }, Str::slug(Org::name()).'-document-index-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function scopedDocument(User $user, int $id): Builder
    {
        $this->authorizeView($user);

        return IntelligentDocument::query()->visibleTo($user)->whereKey($id);
    }

    /** @return array{0: int|null, 1: int|null, 2: int|null} */
    private function validatedScope(User $user, ?int $companyId, ?int $siteId, ?int $projectId): array
    {
        $scope = app(DocumentScope::class)->normalize([
            'company_id' => $companyId, 'site_id' => $siteId, 'project_id' => $projectId,
        ], $user);

        return [$scope['company_id'], $scope['site_id'], $scope['project_id']];
    }

    /** @return array<int, string> */
    private function companyOptions(User $user): array
    {
        if (in_array($user->access_role, ['super_admin', 'admin'], true) || $user->access_scope === 'all_sites') {
            return Company::query()->orderBy('name')->pluck('name', 'id')->all();
        }

        $companyId = $user->access_scope === 'company'
            ? $user->allowed_company_id
            : Site::query()->whereKey($user->allowed_site_id)->value('company_id');

        return $companyId ? Company::query()->whereKey($companyId)->pluck('name', 'id')->all() : [];
    }

    /** @return array<int, string> */
    private function siteOptions(User $user): array
    {
        $query = Site::query()->orderBy('code');
        if (JobAccess::managed($user) && $user->access_role !== 'super_admin') {
            $query->whereIn('id', JobAccess::siteIds($user));
        } elseif (! in_array($user->access_role, ['super_admin', 'admin'], true) && $user->access_scope !== 'all_sites') {
            match ($user->access_scope) {
                'company' => $query->where('company_id', $user->allowed_company_id),
                'site' => $query->whereKey($user->allowed_site_id),
                default => $query->whereRaw('1 = 0'),
            };
        }

        return $query->get()->mapWithKeys(fn (Site $site): array => [$site->id => $site->code.' - '.$site->name])->all();
    }

    /** @return array<int, string> */
    private function projectOptions(User $user): array
    {
        $query = Project::query()->orderBy('project_code');
        if (JobAccess::managed($user) && $user->access_role !== 'super_admin') {
            $query->whereIn('site_id', JobAccess::siteIds($user));
        } elseif (! in_array($user->access_role, ['super_admin', 'admin'], true) && $user->access_scope !== 'all_sites') {
            match ($user->access_scope) {
                'company' => $query->where('company_id', $user->allowed_company_id),
                'site' => $query->where('site_id', $user->allowed_site_id),
                default => $query->whereRaw('1 = 0'),
            };
        }

        return $query->get()->mapWithKeys(fn (Project $project): array => [$project->id => $project->project_code.' - '.$project->name])->all();
    }

    private function authorizeView(?User $user): void
    {
        abort_unless($user && $user->account_status === 'active' && in_array($user->access_role, self::VIEW_ROLES, true), 403);
    }

    private function authorizeManage(?User $user): void
    {
        $this->authorizeView($user);
        abort_unless($this->canManage($user), 403);
    }

    private function canManage(?User $user): bool
    {
        return $user && in_array($user->access_role, self::MANAGE_ROLES, true);
    }

    /** @return array<string, mixed> */
    private function documentRow(IntelligentDocument $document): array
    {
        return [
            'id' => $document->id,
            'uuid' => $document->uuid,
            'source' => $document->source,
            'title' => $document->displayTitle(),
            'fileName' => $document->original_file_name,
            'mimeType' => $document->mime_type,
            'extension' => strtolower((string) $document->extension),
            'fileSize' => $document->file_size,
            'pdfUrl' => route('document-intelligence.preview', ['document' => $document->id]),
            // 원본이 실제로 남아 있는지 — 배포로 로컬 디스크가 초기화되면 레코드만 남고
            // 파일은 사라진다. 그 상태를 화면에서 알 수 없으면 사용자는 다운로드를
            // 눌러 보고 나서야 404 를 만난다.
            'fileMissing' => ! $this->fileStillThere((string) $document->disk, (string) $document->file_path),
            'category' => $document->category,
            'categoryLabel' => IntelligentDocument::CATEGORY_OPTIONS[$document->category] ?? $document->category,
            'documentType' => $document->document_type,
            'documentTypeLabel' => IntelligentDocument::TYPE_OPTIONS[$document->document_type] ?? $document->document_type,
            'discipline' => $document->discipline,
            'documentNumber' => $document->document_number,
            'revision' => $document->revision,
            'direction' => $document->direction,
            'virtualPath' => $document->virtual_path,
            'company' => $document->company?->name,
            'site' => $document->site?->code,
            // 화면의 수정 폼이 현재 값을 미리 골라 두려면 이름이 아니라 id 가 필요하다.
            'siteId' => $document->site_id,
            'projectId' => $document->project_id,
            'project' => $document->project?->project_code,
            'projectName' => $document->project?->name,
            'documentDate' => $document->document_date?->toDateString(),
            'responseDueOn' => $document->response_due_on?->toDateString(),
            'expiresOn' => $document->expires_on?->toDateString(),
            'aiStatus' => $document->ai_status,
            'duplicateDocumentId' => $this->duplicateDocumentId($document),
            'aiConfidence' => $document->ai_confidence,
            'openActions' => (int) ($document->open_actions_count ?? $document->actionItems()->whereIn('status', ['open', 'in_progress'])->count()),
            'receivedAt' => $document->received_at?->toIso8601String(),
        ];
    }

    private function duplicateDocumentId(IntelligentDocument $document): ?int
    {
        $id = (int) ($document->ai_payload['duplicate_document_id'] ?? 0);

        return $id && IntelligentDocument::query()->visibleTo(request()->user())->whereKey($id)->exists()
            ? $id : null;
    }
}
