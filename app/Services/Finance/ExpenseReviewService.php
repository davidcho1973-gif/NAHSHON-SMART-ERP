<?php

namespace App\Services\Finance;

use App\Models\MobileExpense;
use App\Models\Scopes\JobDataScope;
use App\Models\Site;
use App\Models\User;
use App\Services\Communication\DecisionReplyConnector;
use App\Services\Inventory\MaterialReturnFinanceService;
use App\Support\AccessPolicy;
use App\Support\AiInformationAccess;
use App\Support\JobAccess;
use Illuminate\Support\Facades\DB;

/**
 * 경비 승인 규칙의 정본 — 누가, 어떤 상태로 바꿀 수 있는가.
 *
 * 문서함에서 자동으로 넘어온 비용은 '승인대기' 로 앉는데, 승인하려면 목록을 떠나
 * 다른 화면으로 가야 했다. 재무 목록에서 바로 처리하게 하면서 같은 규칙을
 * 두 군데(영수증 목록의 원클릭, SPA 재무 목록)에 복사하지 않도록 여기로 모은다 —
 * 규칙이 두 벌이면 언젠가 한쪽만 고쳐져 서로 다른 승인이 된다.
 */
class ExpenseReviewService
{
    /** 경비 전체를 승인·반려·지급 처리할 수 있는 역할 — 규칙은 AccessPolicy 한 곳에. */
    public const MANAGER_ROLES = AccessPolicy::MONEY_ROLES;

    public const DECISIONS = ['approved', 'rejected', 'paid'];

    public const DECISION_LABELS = ['approved' => '승인', 'rejected' => '반려', 'paid' => '지급완료'];

    public function canReview(?User $user): bool
    {
        return $user?->account_status === 'active' && AccessPolicy::canManageMoney($user);
    }

    /**
     * 한 건을 즉시 승인/반려/지급완료 처리한다. 권한·결정값 검증까지 여기서 한다.
     *
     * @return array{success: bool, message: string, status?: string}
     */
    public function review(MobileExpense $expense, string $decision, ?User $reviewer): array
    {
        return DB::transaction(fn () => $this->reviewLocked($expense, $decision, $reviewer));
    }

    private function reviewLocked(MobileExpense $expense, string $decision, ?User $reviewer): array
    {
        // Serialize against pending mapping changes on the same canonical expense row.
        $current = MobileExpense::withoutGlobalScope(JobDataScope::class)->lockForUpdate()->find($expense->id);
        $reviewer = $reviewer?->fresh();
        if (JobAccess::managed($reviewer) && $reviewer->access_role !== 'super_admin'
            && ! JobAccess::can($reviewer, 'finance', $decision === 'paid' ? 'pay' : 'approve')) {
            return ['success' => false, 'message' => '승인 또는 지급 실행 권한이 없습니다.'];
        }
        if (! $this->canReview($reviewer)) {
            return ['success' => false, 'message' => '경비를 승인·반려할 권한이 없습니다.'];
        }

        if (! in_array($decision, self::DECISIONS, true)) {
            return ['success' => false, 'message' => '알 수 없는 처리 유형입니다.'];
        }

        // The reviewer argument is authoritative even in jobs/services without HTTP auth.
        // Reload persisted scope: a caller-supplied or stale model cannot substitute its site.
        if (! $current || ! $this->withinScope($current, $reviewer)) {
            return ['success' => false, 'message' => '담당 범위 밖의 경비입니다.'];
        }
        $expense = $current;

        app(MaterialReturnFinanceService::class)->assertReviewable($expense, $decision);

        if ($expense->status === $decision) {
            return ['success' => true, 'message' => '이미 처리한 결정입니다.', 'status' => $decision];
        }

        if (JobAccess::managed($reviewer) && $reviewer->access_role !== 'super_admin') {
            if (($decision === 'paid' && $expense->status !== 'approved') || ($decision !== 'paid' && ! in_array($expense->status, ['pending', 'submitted'], true))) {
                return ['success' => false, 'message' => '현재 상태에서는 처리할 수 없습니다. 승인 후 지급하세요.'];
            }
            if ($decision !== 'paid' && $reviewer->employee_id && (int) $expense->employee_id === (int) $reviewer->employee_id) {
                return ['success' => false, 'message' => '본인 경비는 다른 승인자가 확인해야 합니다.'];
            }
        }
        $expense->update([
            'status' => $decision,
            // Payment has its own audit stamps; it must not replace the approval evidence.
            'reviewed_by_user_id' => $decision === 'paid' ? $expense->reviewed_by_user_id : $reviewer->id,
            'reviewed_at' => $decision === 'paid' ? $expense->reviewed_at : now(),
            'paid_by_user_id' => $decision === 'paid' ? $reviewer->id : $expense->paid_by_user_id,
            'paid_at' => $decision === 'paid' ? now() : $expense->paid_at,
        ]);

        // 결정이 방으로 돌아간다 — 방에서 태어난 경비면 그 자리에 결과 답글.
        app(DecisionReplyConnector::class)->expenseDecided($expense->fresh());

        return [
            'success' => true,
            'message' => '영수증을 '.self::DECISION_LABELS[$decision].' 처리했습니다.',
            'status' => $decision,
        ];
    }

    private function withinScope(MobileExpense $expense, User $reviewer): bool
    {
        if (! AccessPolicy::canSeeCompany($reviewer, $expense->company_id)) {
            return false;
        }
        if (JobAccess::managed($reviewer) && $reviewer->access_role !== 'super_admin'
            && ! MobileExpense::withoutGlobalScope(JobDataScope::class)
                ->withGlobalScope('expense_reviewer', new JobDataScope($reviewer))->whereKey($expense->id)->exists()) {
            return false;
        }
        if ($expense->site_id) {
            $site = Site::withoutGlobalScopes()->find($expense->site_id);

            return $site && (! $expense->company_id || (int) $expense->company_id === (int) $site->company_id)
                && AiInformationAccess::canUseSite($reviewer, $site);
        }
        if ($reviewer->access_role === 'super_admin') {
            return true;
        }
        if ($reviewer->access_scope === 'company') {
            return $expense->company_id && (int) $expense->company_id === (int) ($reviewer->allowed_company_id ?: $reviewer->employee?->company_id);
        }

        return $reviewer->access_scope === 'all_sites';
    }
}
