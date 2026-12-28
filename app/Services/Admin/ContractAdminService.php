<?php

namespace App\Services\Admin;

use App\Models\Company;
use App\Models\Employee;
use App\Models\ProcurementItem;
use App\Models\Project;
use App\Models\ProjectContract;
use App\Models\ProjectContractDocument;
use App\Models\Site;
use App\Models\User;
use App\Services\Finance\ContractClaimProfile;
use App\Support\JobAccess;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * 원청 계약 · 서류 — Filament ProjectContractResource 를 SPA 로 옮긴 것.
 *
 * 계약은 "지금 유효한가" 와 "다음에 뭘 해야 하나" 가 전부다. 종료일이 지났는데 상태가
 * 여전히 유효로 남아 있거나, 갱신 통보 기한이 코앞인데 아무도 모르는 상황이 실제 손해로
 * 이어진다. 그래서 목록이 만료·갱신 임박·다음 조치를 먼저 보여준다.
 *
 * 서류는 버전이 생명이다. 같은 문서번호 또는 명시한 대체 대상의 새 판만 이전 것을 "대체됨" 으로 내리고
 * 최신본만 현재로 둔다 — 어느 것이 최신인지 모르는 서류철이 가장 위험하다.
 */
class ContractAdminService
{
    public const VIEW_ROLES = ['super_admin', 'admin', 'site_manager', 'payroll'];

    public const MANAGE_ROLES = ['super_admin', 'admin', 'site_manager'];

    public const DELETE_ROLES = ['super_admin', 'admin'];

    /** 계약 서류는 원청 도면·금액이 담기므로 용량을 넉넉히 두되 무제한은 아니다. */
    public const MAX_KB = 32768;

    /**
     * NOT NULL 인데 DB 기본값이 있는 칸. 비었을 때 null 을 쓰면 제약 위반이 나므로
     * 키 자체를 빼서 DB 기본값이 들어가게 한다.
     *
     * @var array<int, string>
     */
    private const DB_DEFAULTED = [
        'direction', 'contract_type', 'pricing_model', 'status', 'risk_level',
        'renewal_notice_days', 'approved_change_amount', 'currency',
    ];

    public function canView(?User $actor = null): bool
    {
        $actor ??= auth()->user();
        if (JobAccess::managed($actor) && $actor->access_role !== 'super_admin') {
            return JobAccess::can($actor, 'contracts', 'view');
        }

        return $actor !== null
            && $actor->account_status === 'active'
            && in_array($actor->access_role, self::VIEW_ROLES, true);
    }

    public function canManage(?User $actor = null): bool
    {
        $actor ??= auth()->user();
        if (JobAccess::managed($actor) && $actor->access_role !== 'super_admin') {
            return JobAccess::can($actor, 'contracts', 'edit');
        }

        return $actor !== null
            && $actor->account_status === 'active'
            && in_array($actor->access_role, self::MANAGE_ROLES, true);
    }

    /**
     * 이 계약을 볼 수 있는가 — 역할과 담당 범위를 모두 본다.
     *
     * 서류 내려받기는 SPA 를 거치지 않고 파일 라우트로 바로 들어오므로, 목록에
     * 걸어 둔 범위 제한을 여기서 한 번 더 확인해야 한다. 링크만 알면 남의 현장
     * 계약서를 받아 갈 수 있으면 안 된다.
     */
    public function canAccessContract(int $contractId): bool
    {
        if (! $this->canView()) {
            return false;
        }

        $query = ProjectContract::query()->whereKey($contractId);
        $this->applyScope($query);

        return $query->exists();
    }

    private function disk(): string
    {
        return (string) config('document-intelligence.disk', 'local');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function list(array $filters = []): array
    {
        if (! $this->canView()) {
            return ['success' => false, 'error' => '계약 조회 권한이 없습니다.'];
        }

        $query = ProjectContract::query()
            ->with(['company:id,name', 'counterparty:id,name', 'site:id,code', 'project:id,name'])
            ->withCount('documents')
            ->orderByDesc('updated_at');
        $this->applyScope($query);

        $status = trim((string) ($filters['status'] ?? ''));
        if (array_key_exists($status, ProjectContract::STATUS_OPTIONS)) {
            $query->where('status', $status);
        }
        if ($siteId = $this->intOrNull($filters['siteId'] ?? null)) {
            $query->where('site_id', $siteId);
        }
        $direction = trim((string) ($filters['direction'] ?? ''));
        if (array_key_exists($direction, ProjectContract::DIRECTION_OPTIONS)) {
            $query->where('direction', $direction);
        }

        $today = Carbon::now()->toDateString();

        $contractsPage = $query->get();

        // 계약 대비 발주 누계 — 발주(procurement_items.contract_id)에서 한 번에 집계한다.
        // 이 숫자가 없으면 계약에 발주를 걸어도 "이 계약으로 얼마나 샀나" 를 아무도 모른다.
        $poTotals = ProcurementItem::query()
            ->whereIn('contract_id', $contractsPage->pluck('id'))
            ->selectRaw('contract_id, SUM(COALESCE(amount, 0)) as total, COUNT(*) as cnt')
            ->groupBy('contract_id')->get()->keyBy('contract_id');

        $rows = $contractsPage->map(function (ProjectContract $c) use ($today, $poTotals): array {
            // 종료일·갱신 통보 기한·다음 조치일 중 지났거나 임박한 것을 모아 올린다.
            $alerts = [];
            $ends = $c->ends_on?->toDateString();
            if ($ends) {
                if ($ends < $today) {
                    $alerts[] = ['label' => '계약 종료', 'date' => $ends, 'state' => 'expired'];
                } elseif ($ends <= Carbon::now()->addDays(60)->toDateString()) {
                    $alerts[] = ['label' => '종료 임박', 'date' => $ends, 'state' => 'soon'];
                }
            }
            // 갱신 통보는 "종료일 - 통보일수" 가 지나면 이미 늦은 것이다.
            if ($ends && $c->renewal_notice_days) {
                $deadline = Carbon::parse($ends)->subDays((int) $c->renewal_notice_days)->toDateString();
                if ($deadline <= $today && $ends >= $today) {
                    $alerts[] = ['label' => '갱신 통보 기한', 'date' => $deadline, 'state' => 'expired'];
                }
            }
            $next = $c->next_action_on?->toDateString();
            if ($next && $next <= Carbon::now()->addDays(14)->toDateString()) {
                $alerts[] = ['label' => '다음 조치', 'date' => $next, 'state' => $next < $today ? 'expired' : 'soon'];
            }

            $pricingModel = (string) ($c->pricing_model ?: 'lump_sum');

            return [
                'id' => $c->id,
                'title' => $c->title,
                'contractNumber' => $c->contract_number,
                'internalReference' => $c->internal_reference,
                'direction' => $c->direction,
                'directionLabel' => ProjectContract::DIRECTION_OPTIONS[$c->direction] ?? (string) $c->direction,
                'contractType' => $c->contract_type,
                'contractTypeLabel' => ProjectContract::TYPE_OPTIONS[$c->contract_type] ?? (string) $c->contract_type,
                'pricingModel' => $pricingModel,
                'pricingModelLabel' => ProjectContract::PRICING_MODEL_OPTIONS[$pricingModel] ?? $pricingModel,
                'counterpartyRole' => $c->counterparty_role,
                'counterparty' => $c->counterparty?->name,
                'counterpartyId' => $c->counterparty_company_id,
                'companyId' => $c->company_id,
                'company' => $c->company?->name,
                'siteId' => $c->site_id,
                'site' => $c->site?->code,
                'projectId' => $c->project_id,
                'project' => $c->project?->name,
                'managerEmployeeId' => $c->manager_employee_id,
                'collectionOwnerUserId' => $c->collection_owner_user_id,
                'status' => $c->status,
                'statusLabel' => ProjectContract::STATUS_OPTIONS[$c->status] ?? (string) $c->status,
                'riskLevel' => $c->risk_level,
                'riskLabel' => ProjectContract::RISK_OPTIONS[$c->risk_level] ?? null,
                'currentAmount' => $c->current_amount !== null ? (float) $c->current_amount : null,
                'originalAmount' => $c->original_amount !== null ? (float) $c->original_amount : null,
                'approvedChangeAmount' => $c->approved_change_amount !== null ? (float) $c->approved_change_amount : null,
                'nteCapAmount' => $c->nte_cap_amount !== null ? (float) $c->nte_cap_amount : null,
                'currency' => $c->currency ?: 'USD',
                'retainagePercent' => $c->retainage_percent !== null ? (float) $c->retainage_percent : null,
                'markupPercent' => $c->markup_percent !== null ? (float) $c->markup_percent : null,
                'paymentTerms' => $c->payment_terms,
                'claimProfile' => ContractClaimProfile::read($c),
                'executedOn' => $c->executed_on?->toDateString(),
                'effectiveOn' => $c->effective_on?->toDateString(),
                'startsOn' => $c->starts_on?->toDateString(),
                'endsOn' => $ends,
                'noticeToProceedOn' => $c->notice_to_proceed_on?->toDateString(),
                'renewalNoticeDays' => $c->renewal_notice_days,
                'nextActionOn' => $next,
                'nextActionNotes' => $c->next_action_notes,
                'scopeOfWork' => $c->scope_of_work,
                'notes' => $c->notes,
                'contactName' => $c->counterparty_contact_name,
                'contactEmail' => $c->counterparty_contact_email,
                'contactPhone' => $c->counterparty_contact_phone,
                'insuranceRequired' => (bool) $c->insurance_required,
                'bondRequired' => (bool) $c->bond_required,
                'prevailingWageRequired' => (bool) $c->prevailing_wage_required,
                'certifiedPayrollRequired' => (bool) $c->certified_payroll_required,
                'documentCount' => $c->documents_count,
                'poTotal' => (float) ($poTotals[$c->id]->total ?? 0),
                'poCount' => (int) ($poTotals[$c->id]->cnt ?? 0),
                'alerts' => $alerts,
            ];
        })->values()->all();

        return ['success' => true, 'rows' => $rows, 'canManage' => $this->canManage()];
    }

    /**
     * @return array<string, mixed>
     */
    public function options(): array
    {
        if (! $this->canView()) {
            return ['success' => false, 'error' => '계약 조회 권한이 없습니다.'];
        }

        $pairs = fn (array $map): array => array_map(
            fn ($k, $v): array => ['value' => (string) $k, 'label' => $v],
            array_keys($map),
            array_values($map),
        );

        return [
            'success' => true,
            'directions' => $pairs(ProjectContract::DIRECTION_OPTIONS),
            'counterpartyRoles' => $pairs(ProjectContract::COUNTERPARTY_ROLE_OPTIONS),
            'contractTypes' => $pairs(ProjectContract::TYPE_OPTIONS),
            'pricingModels' => $pairs(ProjectContract::PRICING_MODEL_OPTIONS),
            'statuses' => $pairs(ProjectContract::STATUS_OPTIONS),
            'risks' => $pairs(ProjectContract::RISK_OPTIONS),
            'documentTypes' => $pairs(ProjectContractDocument::TYPE_OPTIONS),
            'documentStatuses' => $pairs(ProjectContractDocument::STATUS_OPTIONS),
            'companies' => Company::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Company $c): array => ['value' => (string) $c->id, 'label' => $c->name])->all(),
            'sites' => Site::query()->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn (Site $s): array => ['value' => (string) $s->id, 'label' => $s->code.' — '.$s->name])->all(),
            'projects' => Project::query()->orderByDesc('id')->get(['id', 'name', 'project_code'])
                ->map(fn (Project $p): array => ['value' => (string) $p->id, 'label' => ($p->project_code ? $p->project_code.' — ' : '').$p->name])->all(),
            'managers' => Employee::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Employee $e): array => ['value' => (string) $e->id, 'label' => $e->name])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function save(array $input): array
    {
        if (! $this->canManage()) {
            return ['success' => false, 'error' => '계약 수정 권한이 없습니다.'];
        }

        $id = (int) ($input['id'] ?? 0);
        $row = $id > 0 ? ProjectContract::find($id) : null;
        if ($id > 0 && ! $row) {
            return ['success' => false, 'error' => '계약을 찾을 수 없습니다.'];
        }

        if ($row && ! $this->canAccessContract($row->id)) {
            return ['success' => false, 'error' => '접근 가능한 계약을 찾을 수 없습니다.'];
        }

        $title = trim((string) ($input['title'] ?? ''));
        $direction = (string) ($input['direction'] ?? '');
        $status = (string) ($input['status'] ?? $row?->status ?? 'draft');
        if (JobAccess::managed(auth()->user()) && ! JobAccess::can(auth()->user(), 'contracts', 'approve')
            && (! in_array($status, ['draft', 'under_review'], true) || (float) ($input['approvedChangeAmount'] ?? $row?->approved_change_amount ?? 0) !== (float) ($row?->approved_change_amount ?? 0))) {
            return ['success' => false, 'error' => '계약 상태·승인 금액 변경에는 승인 권한이 필요합니다.'];
        }
        $type = (string) ($input['contractType'] ?? '');
        $pricingModel = trim((string) ($input['pricingModel'] ?? ''));

        $errors = [];
        if ($row && array_key_exists('internalReference', $input) && trim((string) $input['internalReference']) === '') {
            $errors['internalReference'] = '기존 계약의 내부 관리번호는 비울 수 없습니다.';
        }
        if ($title === '') {
            $errors['title'] = '계약명을 입력하세요.';
        }
        if (! array_key_exists($direction, ProjectContract::DIRECTION_OPTIONS)) {
            $errors['direction'] = '계약 방향을 선택하세요.';
        }
        if (! array_key_exists($status, ProjectContract::STATUS_OPTIONS)) {
            $errors['status'] = '상태를 선택하세요.';
        }
        if ($type !== '' && ! array_key_exists($type, ProjectContract::TYPE_OPTIONS)) {
            $errors['contractType'] = '계약 종류를 선택하세요.';
        }
        if ($pricingModel !== '' && ! array_key_exists($pricingModel, ProjectContract::PRICING_MODEL_OPTIONS)) {
            $errors['pricingModel'] = '계약 정산 유형을 선택하세요.';
        }

        $companyId = $this->intOrNull($input['companyId'] ?? null);
        if (! $companyId) {
            $errors['companyId'] = '자사(계약 주체)를 선택하세요.';
        }
        $counterpartyId = $this->intOrNull(array_key_exists('counterpartyId', $input) ? $input['counterpartyId'] : $row?->counterparty_company_id);
        if ($counterpartyId && $counterpartyId === $companyId) {
            $errors['counterpartyId'] = '자기 회사와는 계약할 수 없습니다.';
        }

        $dates = [];
        foreach (['executedOn', 'effectiveOn', 'startsOn', 'endsOn', 'noticeToProceedOn', 'nextActionOn'] as $k) {
            $v = trim((string) ($input[$k] ?? ''));
            if ($v === '') {
                $dates[$k] = null;

                continue;
            }
            try {
                $dates[$k] = Carbon::parse($v)->toDateString();
            } catch (\Throwable) {
                $errors[$k] = '날짜 형식이 올바르지 않습니다.';
            }
        }

        // 끝나는 날이 시작보다 앞서면 기간 계산과 만료 경고가 전부 어긋난다.
        $startsOn = array_key_exists('startsOn', $input) ? ($dates['startsOn'] ?? null) : $row?->starts_on?->toDateString();
        $endsOn = array_key_exists('endsOn', $input) ? ($dates['endsOn'] ?? null) : $row?->ends_on?->toDateString();
        if ($startsOn && $endsOn && $endsOn < $startsOn) {
            $errors['endsOn'] = '종료일이 시작일보다 앞설 수 없습니다.';
        }

        $nums = [];
        foreach (['originalAmount' => '계약 금액', 'approvedChangeAmount' => '승인된 변경 금액',
            'currentAmount' => '현재 금액', 'nteCapAmount' => '상한액(NTE/GMP)',
            'retainagePercent' => '유보율', 'markupPercent' => '가산율(O&P)'] as $k => $label) {
            $v = trim((string) ($input[$k] ?? ''));
            if ($v === '') {
                $nums[$k] = null;

                continue;
            }
            if (! is_numeric($v)) {
                $errors[$k] = $label.'은(는) 숫자만 입력하세요.';

                continue;
            }
            $nums[$k] = (float) $v;
        }
        if (($nums['retainagePercent'] ?? null) !== null && ($nums['retainagePercent'] < 0 || $nums['retainagePercent'] > 100)) {
            $errors['retainagePercent'] = '유보율은 0~100 사이여야 합니다.';
        }
        if (($nums['nteCapAmount'] ?? null) !== null && $nums['nteCapAmount'] < 0) {
            $errors['nteCapAmount'] = '상한액(NTE/GMP)은 0 이상이어야 합니다.';
        }
        if (($nums['markupPercent'] ?? null) !== null && ($nums['markupPercent'] < 0 || $nums['markupPercent'] > 200)) {
            $errors['markupPercent'] = '가산율(O&P)은 0~200 사이여야 합니다.';
        }

        if ($errors !== []) {
            return ['success' => false, 'errors' => $errors];
        }

        // 현재 금액을 안 적으면 계약 금액 + 승인된 변경 금액으로 채운다.
        // 손으로 더하다 틀리는 일이 잦은 자리다.
        $current = $nums['currentAmount'];
        if ($current === null && $nums['originalAmount'] !== null) {
            $current = $nums['originalAmount'] + (float) ($nums['approvedChangeAmount'] ?? 0);
        }

        $data = [
            'company_id' => $companyId,
            'counterparty_company_id' => $counterpartyId,
            'site_id' => $this->intOrNull($input['siteId'] ?? null),
            'project_id' => $this->intOrNull($input['projectId'] ?? null),
            'manager_employee_id' => $this->intOrNull($input['managerEmployeeId'] ?? null),
            'collection_owner_user_id' => $this->intOrNull($input['collectionOwnerUserId'] ?? null),
            'internal_reference' => trim((string) ($input['internalReference'] ?? '')) ?: null,
            'contract_number' => trim((string) ($input['contractNumber'] ?? '')) ?: null,
            'title' => mb_substr($title, 0, 255),
            'direction' => $direction,
            'counterparty_role' => (string) ($input['counterpartyRole'] ?? '') ?: null,
            'contract_type' => $type ?: null,
            'pricing_model' => $pricingModel ?: null,
            'status' => $status,
            'risk_level' => (string) ($input['riskLevel'] ?? '') ?: null,
            'executed_on' => $dates['executedOn'],
            'effective_on' => $dates['effectiveOn'],
            'starts_on' => $dates['startsOn'],
            'ends_on' => $dates['endsOn'],
            'notice_to_proceed_on' => $dates['noticeToProceedOn'],
            'renewal_notice_days' => $this->intOrNull($input['renewalNoticeDays'] ?? null),
            'next_action_on' => $dates['nextActionOn'],
            'next_action_notes' => trim((string) ($input['nextActionNotes'] ?? '')) ?: null,
            'original_amount' => $nums['originalAmount'],
            'approved_change_amount' => $nums['approvedChangeAmount'],
            'current_amount' => $current,
            'nte_cap_amount' => $nums['nteCapAmount'],
            'currency' => trim((string) ($input['currency'] ?? '')) ?: 'USD',
            'retainage_percent' => $nums['retainagePercent'],
            'markup_percent' => $nums['markupPercent'],
            'payment_terms' => trim((string) ($input['paymentTerms'] ?? '')) ?: null,
            'insurance_required' => (bool) ($input['insuranceRequired'] ?? false),
            'bond_required' => (bool) ($input['bondRequired'] ?? false),
            'prevailing_wage_required' => (bool) ($input['prevailingWageRequired'] ?? false),
            'certified_payroll_required' => (bool) ($input['certifiedPayrollRequired'] ?? false),
            'counterparty_contact_name' => trim((string) ($input['contactName'] ?? '')) ?: null,
            'counterparty_contact_email' => trim((string) ($input['contactEmail'] ?? '')) ?: null,
            'counterparty_contact_phone' => trim((string) ($input['contactPhone'] ?? '')) ?: null,
            'scope_of_work' => trim((string) ($input['scopeOfWork'] ?? '')) ?: null,
            'notes' => trim((string) ($input['notes'] ?? '')) ?: null,
        ];

        // NOT NULL 이면서 DB 기본값이 있는 칸들 — null 을 넣으면 기본값이 적용되는 게 아니라
        // 제약 위반이 난다. 값이 없으면 키를 빼서 DB 가 자기 기본값을 쓰게 둔다.
        foreach (self::DB_DEFAULTED as $col) {
            if (($data[$col] ?? null) === null) {
                unset($data[$col]);
            }
        }

        // 생성 기본값을 부분 수정에도 적용하면 관리번호는 null, 기존 현장·금액·날짜는
        // 빈 값이 된다. 수정은 명시한 필드만 저장하고 나머지는 잠긴 현재 행에 보존한다.
        if ($row) {
            foreach (array_keys($data) as $column) {
                $key = match ($column) {
                    'counterparty_company_id' => 'counterpartyId',
                    'counterparty_contact_name' => 'contactName',
                    'counterparty_contact_email' => 'contactEmail',
                    'counterparty_contact_phone' => 'contactPhone',
                    default => Str::camel($column),
                };
                if (! array_key_exists($key, $input)) {
                    unset($data[$column]);
                }
            }
        }
        $recalculateCurrent = $nums['currentAmount'] === null
            && (array_key_exists('currentAmount', $input) || array_key_exists('originalAmount', $input) || array_key_exists('approvedChangeAmount', $input));

        return DB::transaction(function () use ($row, $data, $input, $recalculateCurrent): array {
            if ($row) {
                $row = ProjectContract::whereKey($row->id)->lockForUpdate()->firstOrFail();
                if ($recalculateCurrent) {
                    $original = array_key_exists('original_amount', $data) ? $data['original_amount'] : $row->original_amount;
                    $change = $data['approved_change_amount'] ?? $row->approved_change_amount;
                    $data['current_amount'] = $original !== null ? (float) $original + (float) $change : null;
                }
            }
            if (array_key_exists('claimProfile', $input)) {
                if (! is_array($input['claimProfile'])) {
                    return ['success' => false, 'errors' => ['claimProfile' => '청구 조건 형식을 확인하세요.']];
                }
                if (filter_var($input['claimProfile']['confirm'] ?? false, FILTER_VALIDATE_BOOL)
                    && JobAccess::managed(auth()->user()) && ! JobAccess::can(auth()->user(), 'contracts', 'approve')) {
                    return ['success' => false, 'error' => '청구 조건 확인에는 계약 승인 권한이 필요합니다.'];
                }
                $payload = $row?->payload ?? [];
                $previous = (array) ($payload['claim_profile'] ?? []);
                try {
                    $profile = ContractClaimProfile::update($input['claimProfile'], $previous, (int) auth()->id());
                } catch (InvalidArgumentException $e) {
                    return ['success' => false, 'errors' => ['claimProfile' => $e->getMessage()]];
                }
                if ($previous && $profile !== $previous) {
                    $payload['claim_profile_history'][(string) $previous['version']] = $previous;
                }
                $payload['claim_profile'] = $profile;
                $data['payload'] = $payload;
            }
            if ($row) {
                $row->update($data);
            } else {
                $row = ProjectContract::create($data);
            }

            return ['success' => true, 'id' => $row->id, 'claimProfile' => ContractClaimProfile::read($row)];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(int $id): array
    {
        if (JobAccess::managed(auth()->user()) && ! JobAccess::can(auth()->user(), 'contracts', 'delete')) {
            return ['success' => false, 'error' => '삭제 권한이 없습니다.'];
        }
        $actor = auth()->user();
        if (! $actor || $actor->account_status !== 'active' || ! in_array($actor->access_role, self::DELETE_ROLES, true)) {
            return ['success' => false, 'error' => '계약 삭제 권한이 없습니다.'];
        }

        $row = ProjectContract::find($id);
        if (! $row) {
            return ['success' => false, 'error' => '계약을 찾을 수 없습니다.'];
        }

        // 서류가 붙어 있으면 지우지 않는다. 서명본과 보험증서가 함께 사라진다.
        $docs = $row->documents()->count();
        if ($docs > 0) {
            return ['success' => false, 'error' => "붙어 있는 서류가 {$docs}건 있습니다. 서류를 먼저 정리하거나 상태를 \"해지\" 로 두세요."];
        }

        // 기성 회차·수금이 붙어 있어도 지우지 않는다 — GC 제출·수취의 재무 1차 기록이라
        // 계약과 함께 사라지면 분쟁·감사 증빙이 소실된다 (DB restrictOnDelete 와 이중 방어).
        $billings = $row->payApplications()->count() + $row->billingReceipts()->count();
        if ($billings > 0) {
            return ['success' => false, 'error' => "기성 청구·수금 기록이 {$billings}건 있습니다. 원장이 남은 계약은 삭제할 수 없습니다. 상태를 \"해지\" 로 두세요."];
        }

        $row->delete();

        return ['success' => true];
    }

    // ── 서류 ────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function documents(int $contractId): array
    {
        if (! $this->canView()) {
            return ['success' => false, 'error' => '계약 조회 권한이 없습니다.'];
        }

        $contract = ProjectContract::find($contractId);
        if (! $contract) {
            return ['success' => false, 'error' => '계약을 찾을 수 없습니다.'];
        }

        $today = Carbon::now()->toDateString();

        $rows = ProjectContractDocument::query()
            ->where('project_contract_id', $contractId)
            ->with(['uploadedBy:id,name'])
            ->orderByDesc('is_current')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (ProjectContractDocument $d): array => [
                'id' => $d->id,
                'title' => $d->title,
                'documentType' => $d->document_type,
                'documentTypeLabel' => ProjectContractDocument::TYPE_OPTIONS[$d->document_type] ?? (string) $d->document_type,
                'documentNumber' => $d->document_number,
                'version' => $d->version,
                'status' => $d->status,
                'statusLabel' => ProjectContractDocument::STATUS_OPTIONS[$d->status] ?? (string) $d->status,
                'isCurrent' => (bool) $d->is_current,
                'isRequired' => (bool) $d->is_required,
                'isConfidential' => (bool) $d->is_confidential,
                'issuedOn' => $d->issued_on?->toDateString(),
                'effectiveOn' => $d->effective_on?->toDateString(),
                'expiresOn' => $d->expires_on?->toDateString(),
                'expired' => $d->expires_on && $d->expires_on->toDateString() < $today,
                'fileName' => $d->original_file_name,
                'fileSize' => $d->file_size,
                'uploadedBy' => $d->uploadedBy?->name,
                'uploadedAt' => $d->created_at?->toDateTimeString(),
                'downloadUrl' => route('project-contract-document.download', ['document' => $d->id]),
                'notes' => $d->notes,
            ])->values()->all();

        return ['success' => true, 'rows' => $rows, 'canManage' => $this->canManage(), 'contractTitle' => $contract->title];
    }

    /**
     * 서류 업로드. 명시한 기존 문서의 새 판만 "대체됨" 으로 내리고
     * 새 것을 현재로 세운다 — 어느 것이 최신인지 모르는 서류철이 가장 위험하다.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function uploadDocument(int $contractId, ?UploadedFile $file, array $input): array
    {
        if (! $this->canManage()) {
            return ['success' => false, 'error' => '서류 등록 권한이 없습니다.'];
        }

        $contract = ProjectContract::find($contractId);
        if (! $contract) {
            return ['success' => false, 'error' => '계약을 찾을 수 없습니다.'];
        }
        if (! $file) {
            return ['success' => false, 'errors' => ['file' => '파일을 올리세요.']];
        }
        if ($file->getSize() > self::MAX_KB * 1024) {
            return ['success' => false, 'errors' => ['file' => '파일이 너무 큽니다. '.round(self::MAX_KB / 1024).'MB 이하로 올려 주세요.']];
        }

        $docType = (string) ($input['documentType'] ?? 'other');
        if (! array_key_exists($docType, ProjectContractDocument::TYPE_OPTIONS)) {
            return ['success' => false, 'errors' => ['documentType' => '서류 종류를 선택하세요.']];
        }
        $status = (string) ($input['status'] ?? 'draft');
        if (! array_key_exists($status, ProjectContractDocument::STATUS_OPTIONS)) {
            $status = 'draft';
        }

        if (! $this->canAccessContract($contractId)) {
            return ['success' => false, 'error' => '접근 가능한 계약을 찾을 수 없습니다.'];
        }
        $number = trim((string) ($input['documentNumber'] ?? '')) ?: null;
        $replacementId = $this->intOrNull($input['replacementDocumentId'] ?? null);

        return DB::transaction(function () use ($contractId, $file, $input, $docType, $status, $number, $replacementId): array {
            ProjectContract::whereKey($contractId)->lockForUpdate()->firstOrFail();
            $previous = null;
            if ($replacementId) {
                $previous = ProjectContractDocument::whereKey($replacementId)->where('project_contract_id', $contractId)
                    ->where('document_type', $docType)->where('is_current', true)->first();
                if (! $previous) {
                    return ['success' => false, 'errors' => ['replacementDocumentId' => '같은 계약·종류의 현재 문서를 선택하세요.']];
                }
                if ($number && $previous->document_number && $number !== $previous->document_number) {
                    return ['success' => false, 'errors' => ['documentNumber' => '대체할 문서의 번호와 다릅니다. 별도 문서는 대체 대상을 비우세요.']];
                }
                $number ??= $previous->document_number;
            } elseif ($number) {
                $matches = ProjectContractDocument::where('project_contract_id', $contractId)->where('document_type', $docType)
                    ->where('document_number', $number)->where('is_current', true)->limit(2)->get();
                if ($matches->count() > 1) {
                    return ['success' => false, 'errors' => ['replacementDocumentId' => '같은 번호의 문서가 여럿입니다. 대체할 현재 문서를 직접 선택하세요.']];
                }
                $previous = $matches->first();
            }
            $disk = $this->disk();
            $path = $file->store('contract-documents/'.$contractId, $disk);
            $doc = ProjectContractDocument::create([
                'project_contract_id' => $contractId,
                'replaces_document_id' => $previous?->id,
                'payload' => ['replaced_status' => $previous?->status],
                'uploaded_by' => auth()->id(),
                'document_type' => $docType,
                'title' => trim((string) ($input['title'] ?? '')) ?: $file->getClientOriginalName(),
                'document_number' => $number,
                'version' => $previous ? ((int) $previous->version + 1) : 1,
                'status' => $status,
                'is_required' => (bool) ($input['isRequired'] ?? false),
                'is_current' => true,
                'is_confidential' => (bool) ($input['isConfidential'] ?? false),
                'issued_on' => $this->date($input['issuedOn'] ?? null),
                'effective_on' => $this->date($input['effectiveOn'] ?? null),
                'expires_on' => $this->date($input['expiresOn'] ?? null),
                'disk' => $disk,
                'file_path' => $path,
                'original_file_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getClientMimeType() ?: 'application/octet-stream',
                'file_size' => $file->getSize(),
                'notes' => trim((string) ($input['notes'] ?? '')) ?: null,
            ]);
            if ($previous) {
                $previous->update(['is_current' => false, 'status' => 'superseded']);
            }

            return ['success' => true, 'id' => $doc->id, 'version' => $doc->version, 'replaced' => (bool) $previous];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteDocument(int $id): array
    {
        $actor = auth()->user();
        if (! $actor || $actor->account_status !== 'active' || ! in_array($actor->access_role, self::DELETE_ROLES, true)) {
            return ['success' => false, 'error' => '서류 삭제 권한이 없습니다.'];
        }

        $doc = ProjectContractDocument::find($id);
        if (! $doc) {
            return ['success' => false, 'error' => '서류를 찾을 수 없습니다.'];
        }

        if (! $this->canAccessContract($doc->project_contract_id)) {
            return ['success' => false, 'error' => '접근 가능한 계약을 찾을 수 없습니다.'];
        }
        // Restore the predecessor's recorded state, never invent an approval.
        if ($doc->is_current && $doc->replaces_document_id) {
            ProjectContractDocument::where('id', $doc->replaces_document_id)
                ->update(['is_current' => true, 'status' => data_get($doc->payload, 'replaced_status') ?: 'under_review']);
        }

        try {
            Storage::disk($doc->disk ?: $this->disk())->delete($doc->file_path);
        } catch (\Throwable $e) {
            report($e);   // 파일이 이미 없어도 레코드는 지운다
        }

        $doc->delete();

        return ['success' => true];
    }

    private function date(mixed $v): ?string
    {
        $v = trim((string) ($v ?? ''));
        if ($v === '') {
            return null;
        }
        try {
            return Carbon::parse($v)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function applyScope($query): void
    {
        $user = auth()->user();
        if (! $user) {
            $query->whereRaw('1 = 0');

            return;
        }
        if (in_array($user->access_role, ['super_admin', 'admin', 'payroll'], true) || $user->access_scope === 'all_sites') {
            return;
        }
        if ($user->access_scope === 'site' && $user->allowed_site_id) {
            $query->where('site_id', $user->allowed_site_id);

            return;
        }
        if ($user->access_scope === 'company' && $user->allowed_company_id) {
            $query->where('company_id', $user->allowed_company_id);

            return;
        }
        $query->whereRaw('1 = 0');
    }

    private function intOrNull(mixed $v): ?int
    {
        $v = is_string($v) ? trim($v) : $v;

        return ($v === null || $v === '' || $v === '0') ? null : (int) $v;
    }
}
