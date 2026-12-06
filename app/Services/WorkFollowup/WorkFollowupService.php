<?php

namespace App\Services\WorkFollowup;

use App\Models\CommunicationMessage;
use App\Models\CommunicationNotification;
use App\Models\CommunicationRoom;
use App\Models\DocumentActionItem;
use App\Models\EquipmentRental;
use App\Models\PayrollTimesheet;
use App\Models\Site;
use App\Models\User;
use App\Models\WorkFollowup;
use App\Services\Communication\CommunicationService;
use App\Services\Finance\PurchaseFinanceReconciliation;
use App\Services\Procurement\PurchaseRequestService;
use App\Support\AiInformationAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Follow-up state owns the next action, never a second purchase/rental ledger. */
final class WorkFollowupService
{
    private const TERMINAL = ['completed', 'cancelled'];

    public function visible(User $actor, int $id): WorkFollowup
    {
        $row = WorkFollowup::findOrFail($id);
        $this->authorize($actor, $row);

        return $row;
    }

    public function listFor(User $actor, int $siteId, bool $includeSamples = false): array
    {
        $this->site($actor, $siteId);

        return WorkFollowup::where('site_id', $siteId)->when(! $includeSamples, fn ($q) => $q->where('is_sample', false))
            ->orderByRaw("CASE WHEN status IN ('completed','cancelled') THEN 1 ELSE 0 END")
            ->orderBy('next_check_at')->limit(300)->get()->filter(function ($row) use ($actor): bool {
                try {
                    $this->authorize($actor, $row);

                    return true;
                } catch (HttpException|ModelNotFoundException $e) {
                    if ($e instanceof HttpException && ! in_array($e->getStatusCode(), [403, 404], true)) {
                        throw $e;
                    }

                    return false;
                }
            })->map(fn ($row) => $this->present($row))->values()->all();
    }

    public function track(User $actor, array $input): WorkFollowup
    {
        $data = Validator::make($input, [
            'site_id' => 'required|integer', 'source_type' => ['required', Rule::in(['manual', 'chat', 'document_action', 'purchase_request', 'equipment_rental', ...OperationalFollowupSources::TYPES])],
            'source_id' => 'required|string|max:150', 'title' => 'required|string|max:200', 'next_action' => 'nullable|string|max:2000',
            'workflow_kind' => ['nullable', Rule::in(['general', 'purchase', 'rental'])], 'due_at' => 'nullable|date',
            'assignee_id' => 'nullable|integer', 'is_sample' => 'sometimes|boolean',
        ])->validate();
        $site = $this->site($actor, (int) $data['site_id']);
        $sample = (bool) ($data['is_sample'] ?? false);
        abort_if($sample && $data['source_type'] !== 'manual', 422, '샘플은 실제 업무 원장에 연결할 수 없습니다.');
        $candidate = new WorkFollowup($data + ['owner_id' => $actor->id, 'company_id' => $site->company_id]);
        $this->authorize($actor, $candidate);
        if (! empty($data['assignee_id'])) {
            $this->authorize(User::findOrFail($data['assignee_id']), $candidate, true);
        }

        return DB::transaction(function () use ($actor, $site, $data, $sample): WorkFollowup {
            Site::whereKey($site->id)->lockForUpdate()->first();
            $existing = WorkFollowup::where('site_id', $site->id)->where('source_type', $data['source_type'])->where('source_id', $data['source_id'])->where('is_sample', $sample)->lockForUpdate()->first();
            if ($existing) {
                $this->authorize($actor, $existing);

                return $this->syncLocked($existing, $actor, CarbonImmutable::now());
            }
            $kind = $data['workflow_kind'] ?? match ($data['source_type']) {
                'purchase_request' => 'purchase', 'equipment_rental' => 'rental', default => 'general'
            };
            $row = WorkFollowup::create([
                'site_id' => $site->id, 'company_id' => $site->company_id, 'owner_id' => $actor->id,
                'assignee_id' => $data['assignee_id'] ?? null, 'source_type' => $data['source_type'], 'source_id' => $data['source_id'],
                'title' => $data['title'], 'workflow_kind' => $kind, 'is_sample' => $sample,
                'status' => 'waiting', 'stage' => 'awaiting_response', 'next_action' => $data['next_action'] ?? ($kind === 'rental' ? '반납 기한과 현장 작업 종료·회수 계획을 확인하세요.' : '담당자의 접수와 처리 예정 시각을 확인하세요.'),
                'due_at' => empty($data['due_at']) ? null : $this->dueDate($data['due_at'], $site), 'next_check_at' => CarbonImmutable::now()->addHours(4), 'last_progress_at' => now(),
            ]);
            $this->boundNextCheck($row, CarbonImmutable::now());
            $row->save();
            $this->event($row, 'created', 'created', '업무 추적을 시작했습니다. 답변이 없어도 다음 확인을 계속합니다.', $actor->id);

            return $this->syncLocked($row, $actor, CarbonImmutable::now());
        });
    }

    public function observe(User $actor, int $id, array $input): WorkFollowup
    {
        $data = Validator::make($input, [
            'key' => 'required|string|max:150', 'kind' => ['required', Rule::in(['progress', 'completion_claim', 'evidence', 'due_changed', 'confirm_completion'])],
            'text' => 'required|string|max:4000', 'evidence_ref' => 'nullable|string|max:500', 'due_at' => 'nullable|date',
            'recommended_action' => 'nullable|string|max:2000',
        ])->validate();

        return DB::transaction(function () use ($actor, $id, $data): WorkFollowup {
            $row = WorkFollowup::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->authorize($actor, $row);
            $eventKey = 'observation:'.hash('sha256', $data['key']);
            if ($row->events()->where('event_key', $eventKey)->exists()) {
                return $row;
            }
            abort_if(in_array($row->status, self::TERMINAL, true), 422, '종료된 업무는 새 추적으로 시작하세요.');
            if (! empty($data['evidence_ref'])) {
                $this->checkEvidence($actor, $row, $data['evidence_ref']);
            }
            $kind = $data['kind'];
            $at = CarbonImmutable::now();
            if ($kind === 'confirm_completion') {
                abort_unless((int) $row->owner_id === $actor->id || (int) $row->assignee_id === $actor->id, 403, '담당자만 완료 증거를 확인할 수 있습니다.');
                abort_unless(filled($data['evidence_ref'] ?? null), 422, '완료를 확인한 증거를 기록하세요.');
                abort_if(in_array($row->source_type, ['purchase_request', 'document_action', ...OperationalFollowupSources::TYPES], true), 422, '연결된 ERP 업무의 입고·완료 기록을 먼저 확정하세요.');
                if ($row->source_type === 'equipment_rental') {
                    $rental = $this->source($actor, $row);
                    abort_unless($rental->returned_at && $rental->status === 'returned', 422, '장비 반환 기록과 실제 회수·임대 종료 증거를 먼저 확인하세요.');
                }
                $this->finish($row, 'completed', '증거와 담당자 확인으로 업무를 종료했습니다.', $at);
            } elseif (in_array($kind, ['completion_claim', 'evidence'], true)) {
                $row->fill(['status' => 'verification', 'stage' => 'verify_completion', 'next_action' => '완료 보고의 증거와 실제 결과를 담당자가 확인하세요. 확인 전에는 종료하지 않습니다.', 'next_check_at' => $at->addHours(4)]);
            } elseif ($kind === 'due_changed') {
                abort_unless(! empty($data['due_at']), 422, '새 기한을 입력하세요.');
                $row->fill(['due_at' => $this->dueDate($data['due_at'], Site::findOrFail($row->site_id)), 'next_check_at' => $at->addHours(4)]);
                if ($row->status !== 'verification') {
                    $row->fill(['status' => 'waiting', 'stage' => 'replanned', 'next_action' => '변경된 기한에 맞춰 담당자와 다음 행동을 확인하세요.']);
                }
            } else {
                $row->next_check_at = $at->addHours(4);
                if ($row->status !== 'verification') {
                    $row->fill(['status' => 'waiting', 'stage' => 'in_progress', 'next_action' => filled($data['recommended_action'] ?? null) ? $data['recommended_action'] : '진행 보고 후 남은 조치와 완료 증거를 다시 확인하세요.']);
                }
            }
            $row->last_progress_at = $at;
            $row->reminder_count = 0;
            $row->escalation_level = 0;
            $this->boundNextCheck($row, $at);
            $row->save();
            $this->event($row, $eventKey, $kind, $data['text'], $actor->id, $data['evidence_ref'] ?? null);

            return $row->fresh();
        });
    }

    /** Explicit sample clock never visits production records. Scheduler calls runDue() with real time only. */
    public function tick(WorkFollowup $row, ?CarbonImmutable $at = null, bool $notify = true): WorkFollowup
    {
        abort_if($at !== null && ! $row->is_sample && ! app()->environment('testing'), 422, '모의 시간은 샘플 업무에서만 사용할 수 있습니다.');
        $at ??= CarbonImmutable::now();

        return DB::transaction(function () use ($row, $at, $notify): WorkFollowup {
            $row = WorkFollowup::whereKey($row->id)->lockForUpdate()->firstOrFail();
            if (in_array($row->status, self::TERMINAL, true)) {
                return $row;
            }
            $owner = User::find($row->owner_id);
            try {
                abort_unless($owner, 403);
                $this->authorize($owner, $row);
            } catch (HttpException|ModelNotFoundException $e) {
                if ($e instanceof HttpException && ! in_array($e->getStatusCode(), [403, 404], true)) {
                    throw $e;
                }
                $row->fill(['status' => 'blocked', 'stage' => 'access_changed', 'next_action' => '원본 접근 권한 또는 원본 삭제 상태를 확인하세요.', 'next_check_at' => $at->addDay(), 'last_checked_at' => $at])->save();
                $this->event($row, 'blocked:'.$at->toDateString(), 'blocked', '원본을 다시 확인할 수 없어 자동 처리를 보류했습니다.');

                return $row;
            }
            $row = $this->syncLocked($row, $owner, $at);
            if (in_array($row->status, self::TERMINAL, true) || ($row->next_check_at && $row->next_check_at->gt($at))) {
                return $row;
            }
            $key = 'check:'.($row->next_check_at?->toIso8601String() ?? $at->toIso8601String());
            if ($row->events()->where('event_key', $key)->exists()) {
                return $row;
            }
            $overdue = $row->due_at && $row->due_at->lte($at);
            $stale = $row->last_progress_at && $row->last_progress_at->addDay()->lte($at);
            $escalate = $overdue || $stale || $row->reminder_count >= 1;
            $row->reminder_count++;
            $row->last_checked_at = $at;
            $row->next_check_at = $at->addDay();
            if ($row->due_at?->gt($at)) {
                $this->boundNextCheck($row, $at);
            }
            if ($row->status !== 'verification') {
                $row->status = $escalate ? 'attention' : 'waiting';
                if ($row->workflow_kind === 'rental' && $row->due_at && $row->due_at->lte($at->addDays(3))) {
                    $row->stage = $overdue ? 'return_overdue' : 'return_preparation';
                    $row->next_action = $overdue ? '반납 기한이 지났습니다. 회수 여부·임대 종료 증거를 확인하고 책임자에게 전달하세요.' : '반납 기한이 다가옵니다. 작업 종료·연장 필요·회수 예약을 확인하세요.';
                } elseif ($escalate) {
                    $row->stage = 'escalated';
                    $row->next_action = '응답 또는 완료 증거가 없습니다. 책임자가 지연 원인과 대체 계획을 확인하세요.';
                } else {
                    $row->next_action = '담당자에게 접수·진행 상황과 다음 처리 시각을 다시 확인하세요.';
                }
            }
            if ($escalate) {
                $row->escalation_level = min(2, $row->escalation_level + 1);
            }
            $row->save();
            $this->event($row, $key, $escalate ? 'escalation' : 'reminder', $row->next_action, null, null, ['next_check_at' => $row->next_check_at->toIso8601String()]);
            if ($notify && ! $row->is_sample) {
                $this->notify($row, $owner, $escalate);
            }

            return $row;
        });
    }

    public function runDue(): array
    {
        $ids = WorkFollowup::where('is_sample', false)->whereNotIn('status', self::TERMINAL)->where('next_check_at', '<=', now()->toIso8601String())->orderBy('next_check_at')->limit(100)->pluck('id');
        $out = ['checked' => 0, 'failed' => 0];
        foreach ($ids as $id) {
            try {
                $this->tick(WorkFollowup::findOrFail($id));
                $out['checked']++;
            } catch (\Throwable $e) {
                report($e);
                $out['failed']++;
            }
        }

        return $out;
    }

    public function syncSource(WorkFollowup $row): WorkFollowup
    {
        return DB::transaction(function () use ($row): WorkFollowup {
            $row = WorkFollowup::whereKey($row->id)->lockForUpdate()->firstOrFail();
            $actor = User::findOrFail($row->owner_id);
            $this->authorize($actor, $row);

            return $this->syncLocked($row, $actor, CarbonImmutable::now());
        });
    }

    private function syncLocked(WorkFollowup $row, User $actor, CarbonImmutable $at): WorkFollowup
    {
        if (! in_array($row->source_type, ['purchase_request', 'equipment_rental', 'document_action', ...OperationalFollowupSources::TYPES], true)) {
            return $row;
        }
        $source = $this->source($actor, $row);
        if ($row->source_type === 'purchase_request') {
            $state = app(PurchaseRequestService::class)->serialize($source, $actor);
            $status = $state['status'];
            $due = $source->need_by ? $this->dueDate($source->need_by->toDateString(), Site::findOrFail($row->site_id)) : null;
            $stage = match ($status) {
                'submitted' => 'awaiting_response', 'reviewing' => 'awaiting_order', 'ordered','supplier_confirmed' => 'awaiting_delivery', 'partial','partially_ordered' => 'remaining_items', default => $status
            };
            $action = match ($stage) {
                'awaiting_response' => '구매 담당자의 접수와 처리 예정 시각을 확인하세요.', 'awaiting_order' => '정확한 제품과 수량 확정·주문 진행을 확인하세요.', 'awaiting_delivery' => '배송 예정일과 실제 입고 수량·규격을 확인하세요.', 'remaining_items' => '미주문·미입고 잔량의 처리 일정을 확인하세요.', default => '구매 담당자와 미해결 사유 및 다음 행동을 확인하세요.'
            };
            $closure = app(PurchaseClosureEvidence::class)->inspect($source);
            $done = $status === 'received' && $closure['complete'];
            if ($status === 'received' && ! $done) {
                $stage = $closure['stage'];
                $action = $closure['action'];
            }
            $cancelled = $status === 'cancelled';
            $fingerprint = hash('sha256', json_encode([$status, $source->version, $source->eta, $source->need_by, $closure['fingerprint']]));
        } elseif ($row->source_type === 'equipment_rental') {
            $due = $source->equipment?->rent_end ? $this->dueDate($source->equipment->rent_end->toDateString(), Site::findOrFail($row->site_id)) : null;
            // Assignment return is not proof that the vendor stopped billing the rental.
            $done = false;
            $cancelled = false;
            $returned = $source->returned_at !== null && $source->status === 'returned';
            $stage = $returned ? 'rental_return_verification' : 'return_tracking';
            $action = $returned ? '장비 반환 기록이 있습니다. 업체 회수·임대 종료 증거를 담당자가 확인하세요.' : ($due ? '장비 사용 종료·반납 준비와 회수 예약을 확인하세요.' : '계약상 반납 기한을 확인하고 추적 기한을 기록하세요.');
            $fingerprint = hash('sha256', json_encode([$source->status, $source->returned_at, $due]));
        } elseif (in_array($row->source_type, OperationalFollowupSources::TYPES, true)) {
            $due = empty($source->due_at) ? null : $this->dueDate($source->due_at, Site::findOrFail($row->site_id));
            $done = $source->complete;
            $cancelled = $source->cancelled;
            $stage = $source->stage;
            $action = $source->next_action;
            $fingerprint = $source->fingerprint;
        } else {
            $due = $source->due_at;
            $done = $source->status === 'completed' && $source->completed_at !== null;
            $cancelled = $source->status === 'ignored';
            $stage = 'document_action';
            $action = $source->recommended_action ?: '문서에 명시된 후속 조치와 완료 증거를 확인하세요.';
            $fingerprint = hash('sha256', json_encode([$source->status, $source->completed_at, $due, $action, $source->payload['superseded_by_analysis'] ?? false]));
        }
        if ($fingerprint === $row->source_fingerprint) {
            return $row;
        }
        $row->source_fingerprint = $fingerprint;
        if ($done || $cancelled) {
            $this->finish($row, $done ? 'completed' : 'cancelled', $done ? '연결된 ERP 원장의 완료 증거를 확인했습니다.' : '연결된 ERP 원장의 취소를 확인했습니다.', $at);
        } else {
            $row->fill(['completed_at' => null, 'status' => in_array($stage, ['rental_return_verification', 'allocation_required', 'finance_reconciliation', 'finance_review'], true) ? 'verification' : 'waiting', 'stage' => $stage, 'next_action' => $action, 'last_progress_at' => $at, 'next_check_at' => $at->addHours(4), 'reminder_count' => 0, 'escalation_level' => 0]);
            $row->due_at = $due;
            $this->boundNextCheck($row, $at);
            $row->save();
        }
        $this->event($row, 'source:'.$fingerprint, 'source_sync', $done ? 'ERP 완료 기록과 대조했습니다.' : 'ERP 원장의 현재 상태에 따라 다음 행동을 갱신했습니다.', null, $row->source_type.':'.$row->source_id);

        return $row;
    }

    private function finish(WorkFollowup $row, string $status, string $message, CarbonImmutable $at): void
    {
        $row->fill(['status' => $status, 'stage' => $status, 'next_action' => $message, 'completed_at' => $at, 'next_check_at' => null])->save();
    }

    private function site(User $actor, int $id): Site
    {
        $site = Site::findOrFail($id);
        abort_unless(AiInformationAccess::canUseSite($actor, $site), 403, '이 현장의 업무를 볼 권한이 없습니다.');

        return $site;
    }

    private function authorize(User $actor, WorkFollowup $row, bool $assigning = false): void
    {
        $site = $this->site($actor, (int) $row->site_id);
        abort_unless((int) $row->company_id === (int) $site->company_id, 403);
        if ($row->source_type === 'manual') {
            abort_unless($assigning || (int) $row->owner_id === $actor->id || (int) $row->assignee_id === $actor->id, 403);
        } else {
            $this->source($actor, $row);
        }
    }

    private function source(User $actor, WorkFollowup $row): mixed
    {
        abort_unless(ctype_digit((string) $row->source_id), 422, '원본 식별자가 필요합니다.');
        if (in_array($row->source_type, OperationalFollowupSources::TYPES, true)) {
            $state = app(OperationalFollowupSources::class)->snapshot($actor, $row->source_type, (int) $row->source_id);
            abort_unless((int) $state['site_id'] === (int) $row->site_id && (int) $state['company_id'] === (int) $row->company_id, 403);

            return (object) $state;
        }
        $source = match ($row->source_type) {
            'purchase_request' => app(PurchaseRequestService::class)->visible((int) $row->source_id, $actor),
            'equipment_rental' => EquipmentRental::visibleTo($actor)->with('equipment')->findOrFail($row->source_id),
            'document_action' => DocumentActionItem::findOrFail($row->source_id),
            'chat' => CommunicationMessage::with('room')->findOrFail($row->source_id),
            default => abort(422),
        };
        if ($row->source_type === 'chat') {
            abort_unless(! $source->isRemoved() && $source->room && app(CommunicationService::class)->canAccessRoom($actor, $source->room), 403);
            abort_unless((int) $source->room->site_id === (int) $row->site_id, 403);
        } else {
            abort_unless((int) $source->site_id === (int) $row->site_id, 403);
        }
        if ($row->source_type === 'document_action') {
            abort_unless(AiInformationAccess::documents($actor, Site::findOrFail($row->site_id))->whereKey($source->intelligent_document_id)->exists(), 403);
        }

        return $source;
    }

    private function checkEvidence(User $actor, WorkFollowup $row, string $ref): void
    {
        if (preg_match('/^chat-message:(\d+)$/', $ref, $m)) {
            $evidence = new WorkFollowup(['source_type' => 'chat', 'source_id' => $m[1], 'site_id' => $row->site_id]);
            $message = $this->source($actor, $evidence);
            if (in_array($row->source_type, ['chat', 'purchase_request'], true)) {
                $source = $this->source($actor, $row);
                abort_unless($source->communication_room_id && (int) $source->communication_room_id === (int) $message->communication_room_id, 422, '같은 원본 대화방의 증거만 연결할 수 있습니다.');
            } elseif ($row->source_type !== 'manual') {
                abort_if(in_array($message->room->type, CommunicationRoom::MEMBERS_ONLY, true), 422, '공유 업무에 비공개 대화의 증거를 연결할 수 없습니다.');
            }

            return;
        }
        if (str_starts_with($ref, 'human-confirmation:') && strlen(trim(substr($ref, 19))) > 3) {
            return;
        }
        abort(422, '접근 가능한 원문 메시지 또는 담당자의 확인 근거를 지정하세요.');
    }

    private function event(WorkFollowup $row, string $key, string $kind, string $message, ?int $actorId = null, ?string $evidence = null, array $data = []): void
    {
        $row->events()->firstOrCreate(['event_key' => mb_substr($key, 0, 150)], ['actor_id' => $actorId, 'kind' => $kind, 'message' => $message, 'evidence_ref' => $evidence, 'data' => $data]);
    }

    private function notify(WorkFollowup $row, User $owner, bool $escalated): void
    {
        $users = collect([$owner]);
        if ($row->assignee_id && ($assignee = User::find($row->assignee_id))) {
            $users->push($assignee);
        }
        if ($row->source_type === 'purchase_request') {
            if ($requester = $this->source($owner, $row)->requester) {
                $users->push($requester);
            }
            $users = $users->merge(User::where('account_status', 'active')->where('purchase_buy_enabled', true)->get());
        }
        if ($escalated) {
            $users = $users->merge(User::where('account_status', 'active')->whereIn('access_role', ['super_admin', 'admin'])->get());
        }
        foreach ($users->unique('id') as $user) {
            try {
                $this->authorize($user, $row);
            } catch (HttpException|ModelNotFoundException $e) {
                if ($e instanceof HttpException && ! in_array($e->getStatusCode(), [403, 404], true)) {
                    throw $e;
                }

                continue;
            }
            CommunicationNotification::create(['user_id' => $user->id, 'type' => 'work_followup', 'title' => $escalated ? '업무 추적 · 책임자 확인 필요' : '업무 추적 · 진행 확인', 'body' => mb_substr($row->title.' — '.$row->next_action, 0, 1000), 'action_url' => '/attendance-app/work-followups?site_id='.$row->site_id.'&work='.$row->id]);
        }
    }

    public function present(WorkFollowup $row): array
    {
        $labels = ['waiting' => '진행 확인', 'attention' => '책임자 확인 필요', 'verification' => '완료 증거 확인', 'completed' => '완료', 'cancelled' => '취소', 'blocked' => '접근 확인 필요'];

        return $row->only(['id', 'site_id', 'company_id', 'owner_id', 'assignee_id', 'title', 'source_type', 'source_id', 'workflow_kind', 'status', 'stage', 'next_action', 'is_sample', 'reminder_count', 'escalation_level']) + [
            'can_reconcile_finance' => $row->source_type === 'purchase_request' && ! $row->is_sample && app(PurchaseFinanceReconciliation::class)->canReconcile(auth()->user()),
            'owner_name' => User::find($row->owner_id)?->name,
            'assignee_name' => $row->assignee_id ? User::find($row->assignee_id)?->name : null,
            'status_label' => $labels[$row->status] ?? $row->status, 'due_at' => $row->due_at?->toIso8601String(), 'next_check_at' => $row->next_check_at?->toIso8601String(), 'last_checked_at' => $row->last_checked_at?->toIso8601String(), 'completed_at' => $row->completed_at?->toIso8601String(),
            'source_url' => match ($row->source_type) {
                'purchase_request' => '/attendance-app/purchase-requests?request='.$row->source_id, 'equipment_rental' => '/?view=equipment', 'chat' => '/attendance-app/messages/'.CommunicationMessage::find($row->source_id)?->communication_room_id.'?message='.$row->source_id,
                'material_return' => '/attendance-app/material-stock?site_id='.$row->site_id.'&movement_id='.$row->source_id,
                'labor_allocation' => '/attendance-app/labor-allocations?site_id='.$row->site_id.'&date='.(PayrollTimesheet::find($row->source_id)?->work_date?->toDateString() ?? ''),
                'receipt_inbox_health' => '/attendance-app/messages/receipt-inboxes',
                'receipt_inbox' => '/attendance-app/messages/receipt-inboxes?site_id='.$row->site_id.'&item='.$row->source_id,
                default => null
            },
            'events' => $row->events()->reorder('id', 'desc')->limit(30)->get()->map(fn ($e) => ['id' => $e->id, 'kind' => $e->kind, 'message' => $e->message, 'evidence_ref' => $e->evidence_ref, 'created_at' => $e->created_at?->toIso8601String()])->all(),
        ];
    }

    private function boundNextCheck(WorkFollowup $row, CarbonImmutable $at): void
    {
        if ($row->next_check_at && $row->due_at && $row->due_at->lt($row->next_check_at)) {
            $row->next_check_at = $row->due_at->lte($at) ? $at : $row->due_at;
        }
    }

    private function dueDate(string $value, Site $site): CarbonImmutable
    {
        $date = CarbonImmutable::parse($value, $site->timezone ?: config('app.timezone'));

        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $date->endOfDay() : $date;

        // Keep the instant and its offset; WorkFollowup persists offset-aware timestamps.
        return $date;
    }
}
