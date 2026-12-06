<?php

namespace App\Http\Controllers;

use App\Jobs\RunWorkFollowupDemo;
use App\Models\AiJob;
use App\Models\CommunicationRoom;
use App\Models\Site;
use App\Models\User;
use App\Services\Communication\CommunicationService;
use App\Services\Finance\PurchaseFinanceReconciliation;
use App\Services\WorkFollowup\WorkFollowupService;
use App\Services\WorkFollowup\WorkMaterialSummary;
use App\Support\AiInformationAccess;
use App\Support\PersonalAppAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WorkFollowupController extends Controller
{
    private function actor(Request $request): User
    {
        abort_unless(PersonalAppAccess::authenticated($request), 403, '개인 업무 계정으로 로그인해 주세요.');

        return $request->user();
    }

    private function site(User $actor, int $id): Site
    {
        $site = Site::findOrFail($id);
        abort_unless(AiInformationAccess::canUseSite($actor, $site), 403);

        return $site;
    }

    private function room(User $actor, int $id): CommunicationRoom
    {
        $room = CommunicationRoom::findOrFail($id);
        $this->site($actor, (int) $room->site_id);
        abort_unless(app(CommunicationService::class)->canAccessRoom($actor, $room), 403);

        return $room;
    }

    private function canManageRoom(User $actor, CommunicationRoom $room): bool
    {
        return in_array($actor->access_role, ['super_admin', 'admin'], true) || (int) $room->created_by_id === (int) $actor->id;
    }

    public function page(Request $request)
    {
        $actor = $this->actor($request);
        if ($request->integer('site_id')) {
            $this->site($actor, $request->integer('site_id'));
        }
        if ($request->integer('room_id')) {
            $this->room($actor, $request->integer('room_id'));
        }

        return response()->view('attendance-app.work-followups')->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request, WorkFollowupService $service)
    {
        $actor = $this->actor($request);
        $sites = Site::where('status', 'active')->get()->filter(fn ($s) => AiInformationAccess::canUseSite($actor, $s));
        $siteId = $request->integer('site_id') ?: $sites->first()?->id;
        if ($siteId) {
            $this->site($actor, $siteId);
        }
        $roomData = null;
        if ($request->integer('room_id')) {
            $room = $this->room($actor, $request->integer('room_id'));
            abort_unless((int) $siteId === (int) $room->site_id, 422);
            $roomData = ['id' => $room->id, 'name' => $room->name, 'enabled' => (bool) data_get($room->payload, 'work_followup_enabled', false),
                'started_at' => data_get($room->payload, 'work_followup_started_at'), 'can_manage' => $this->canManageRoom($actor, $room),
                'operational_checks' => $this->canManageRoom($actor, $room) ? data_get($room->payload, 'operational_followup_checks', []) : [],
                'failures' => AiJob::where('kind', 'work_followup')->where('params->room_id', $room->id)->where('status', 'failed')->count()];
        }

        return response()->json(['rows' => $siteId ? $service->listFor($actor, $siteId) : [],
            'materials' => $siteId ? app(WorkMaterialSummary::class)->forSite($actor, $siteId) : null,
            'site_id' => $siteId, 'sites' => $sites->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values(), 'room' => $roomData])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, WorkFollowupService $service)
    {
        $actor = $this->actor($request);
        $data = $request->validate(['site_id' => 'required|integer', 'source_type' => 'required|in:manual,purchase_request,equipment_rental',
            'source_id' => 'nullable|integer|min:1', 'title' => 'required|string|max:200', 'due_at' => 'nullable|date', 'assignee_id' => 'nullable|integer']);
        $this->site($actor, $data['site_id']);
        $data['source_id'] = $data['source_type'] === 'manual' ? (string) Str::uuid() : (string) ($data['source_id'] ?? '');

        return response()->json(['row' => $service->present($service->track($actor, $data))], 201);
    }

    public function observe(Request $request, int $id, WorkFollowupService $service)
    {
        $actor = $this->actor($request);
        $data = $request->validate(['key' => 'required|uuid', 'kind' => 'required|in:progress,completion_claim,due_changed,evidence,confirm_completion',
            'text' => 'required|string|max:2000', 'due_at' => 'nullable|date', 'evidence_ref' => 'nullable|string|max:500']);

        return response()->json(['row' => $service->present($service->observe($actor, $id, $data))]);
    }

    public function financePreview(Request $request, int $id, WorkFollowupService $service, PurchaseFinanceReconciliation $finance)
    {
        $actor = $this->actor($request);

        return response()->json($finance->preview($actor, $service->visible($actor, $id)))->header('Cache-Control', 'private, no-store');
    }

    public function financeLink(Request $request, int $id, WorkFollowupService $service, PurchaseFinanceReconciliation $finance)
    {
        $actor = $this->actor($request);
        $data = $request->validate(['receipt_id' => 'required|integer|min:1', 'expense_id' => 'required|integer|min:1',
            'preview_token' => 'required|string|regex:/^[a-f0-9]{64}$/D', 'note' => 'required|string|min:8|max:2000', 'currency_confirmed' => 'required|in:USD']);
        $work = $service->visible($actor, $id);
        $finance->link($actor, $work, $data['receipt_id'], $data['expense_id'], $data['preview_token'], $data['note'], $data['currency_confirmed']);
        $work = $service->track($actor, ['site_id' => $work->site_id, 'source_type' => 'purchase_request', 'source_id' => $work->source_id, 'title' => $work->title]);

        return response()->json(['success' => true, 'row' => $service->present($work), 'message' => '기존 승인 경비와 입고의 대조 근거를 연결했습니다. 경비 금액·귀속·승인 상태는 변경하지 않았습니다.']);
    }

    public function configureRoom(Request $request, int $id)
    {
        $actor = $this->actor($request);
        $data = $request->validate(['enabled' => 'required|boolean']);
        DB::transaction(function () use ($actor, $id, $data): void {
            $room = CommunicationRoom::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->room($actor, $id);
            abort_unless($this->canManageRoom($actor, $room), 403);
            abort_if(in_array($room->type, CommunicationRoom::MEMBERS_ONLY, true) || ! $room->site_id, 422, '현장이 지정된 공개 업무방에서 활성화하세요.');
            $payload = $room->payload ?? [];
            if ($data['enabled'] && ! ($payload['work_followup_enabled'] ?? false)) {
                $payload['work_followup_started_at'] = now()->toIso8601String();
            }
            $room->update(['payload' => array_merge($payload, ['work_followup_enabled' => $data['enabled'], 'work_followup_enabled_by' => $actor->id])]);
        });

        return response()->json(['success' => true]);
    }

    public function demo(Request $request)
    {
        $actor = $this->actor($request);
        $data = $request->validate(['site_id' => 'required|integer']);
        $site = $this->site($actor, $data['site_id']);
        $job = DB::transaction(function () use ($actor, $site) {
            User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $active = AiJob::where('user_id', $actor->id)->where('kind', 'work_followup_demo')->where('subject_id', $site->id)->whereIn('status', ['queued', 'running'])->first();
            if ($active) {
                return $active;
            }
            $job = AiJob::create(['user_id' => $actor->id, 'company_id' => $site->company_id, 'kind' => 'work_followup_demo', 'subject_type' => 'site',
                'subject_id' => $site->id, 'params' => ['site_id' => $site->id], 'label' => '업무 추적 샘플 실행', 'status' => 'queued']);
            RunWorkFollowupDemo::dispatch($job->id)->afterCommit();

            return $job;
        });

        return response()->json(['job_id' => $job->id], 202);
    }

    public function demoStatus(Request $request, int $id)
    {
        $actor = $this->actor($request);
        $job = AiJob::where('user_id', $actor->id)->where('kind', 'work_followup_demo')->findOrFail($id);
        $this->site($actor, (int) $job->params['site_id']);

        return response()->json($job->toStatusArray())->header('Cache-Control', 'private, no-store');
    }
}
