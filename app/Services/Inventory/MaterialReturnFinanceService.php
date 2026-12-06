<?php

namespace App\Services\Inventory;

use App\Models\MaterialReceipt;
use App\Models\MaterialReturnCredit;
use App\Models\MaterialStockMovement;
use App\Models\MobileExpense;
use App\Models\Project;
use App\Models\Scopes\JobDataScope;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Finance\ExpenseReviewService;
use App\Services\Finance\PurchaseFinanceReconciliation;
use App\Support\AccessPolicy;
use App\Support\JobAccess;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/** Supplier credits append a signed correction to the existing ledger, never rewrite purchases. */
final class MaterialReturnFinanceService
{
    public function followupCandidates(User $actor, int $siteId, int $afterId, int $limit = 50): array
    {
        app(MaterialStockService::class)->site($actor, $siteId);

        return MaterialStockMovement::where('from_site_id', $siteId)->where('kind', 'return')->where('id', '>', $afterId)
            ->orderBy('id')->limit(max(1, min(100, $limit)))->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function followupState(User $actor, int $movementId): array
    {
        $movement = app(MaterialStockService::class)->visibleMovement($actor, $movementId);
        app(MaterialStockService::class)->site($actor, (int) $movement->from_site_id);
        abort_unless($movement->kind === 'return', 422);
        $status = $this->status($movement, false);
        $physicallyReversed = MaterialStockMovement::where('reversal_of_id', $movement->id)->exists();
        $credits = MaterialReturnCredit::withoutGlobalScope(JobDataScope::class)->where('material_stock_movement_id', $movement->id)->get();
        $cancelled = $physicallyReversed && $credits->every(fn ($credit) => $this->cancelled($credit));
        $expenses = MobileExpense::withoutGlobalScope(JobDataScope::class)->whereIn('id', $credits->pluck('expense_id')->merge($credits->pluck('reversal_expense_id'))->merge($credits->pluck('source_expense_id'))->filter())->orderBy('id')
            ->get(['id', 'status', 'amount', 'project_id', 'wbs_code', 'accounting_account', 'reviewed_by_user_id', 'reviewed_at', 'paid_at']);

        return ['company_id' => $movement->company_id, 'site_id' => $movement->from_site_id, 'owner_id' => $movement->created_by_id,
            'title' => '자재 반품 #'.$movement->id.' · '.$movement->line->name, 'stage' => $cancelled ? 'cancelled' : ($physicallyReversed ? 'credit_review_required' : $status['stage']),
            'next_action' => $cancelled ? '역거래와 재무 정정 완료' : $status['action'], 'complete' => ! $physicallyReversed && $status['stage'] === 'completed', 'cancelled' => $cancelled,
            'fingerprint' => hash('sha256', json_encode([$movement->toArray(), $cancelled, $status, $credits->toArray(), $expenses->toArray()])),
            'source_url' => '/attendance-app/material-stock?site_id='.$movement->from_site_id.'&movement_id='.$movement->id, 'due_at' => null];
    }

    public function assertReviewable(MobileExpense $expense, string $decision): void
    {
        if (! str_starts_with((string) $expense->source_ref, 'material-return-credit')) {
            return;
        }
        $credit = MaterialReturnCredit::where('expense_id', $expense->id)->orWhere('reversal_expense_id', $expense->id)->first();
        abort_unless($credit, 422, '반품 정정 근거를 찾을 수 없습니다.');
        if ($decision === 'rejected') {
            abort_if($credit->expense_id === $expense->id && $credit->reversal_expense_id, 422, '상쇄가 연결된 원 credit은 보존합니다. 상쇄 경비의 정정 절차를 이용하세요.');

            return;
        }
        abort_unless(Storage::disk($credit->evidence_disk)->exists($credit->evidence_path)
            && hash_equals($credit->evidence_hash, hash('sha256', Storage::disk($credit->evidence_disk)->get($credit->evidence_path))), 422, '공급사 증빙 원본이 없거나 변경되었습니다. 승인 전에 확인하세요.');
        abort_unless((int) $expense->project_id === (int) $credit->project_id && $expense->wbs_code === $credit->wbs_code
            && $expense->accounting_account === $credit->accounting_account, 422, '반품 차감의 원공정·계정 귀속이 변경되었습니다. 증빙과 정정 절차를 확인하세요.');
        if ($credit->expense_id === $expense->id) {
            abort_if($credit->cancelled_at, 422, '취소된 credit은 다시 승인할 수 없습니다. 새 공급사 증빙으로 등록하세요.');
            abort_if(MaterialStockMovement::where('reversal_of_id', $credit->material_stock_movement_id)->exists(), 422, '물리 반품이 취소되었습니다.');
            abort_unless(abs((float) $expense->amount + (float) $credit->amount) < 0.005, 422, '공급사 credit 증빙과 차감 금액이 다릅니다.');
            $source = MobileExpense::find($credit->source_expense_id);
            $movement = MaterialStockMovement::with('line.receipt')->find($credit->material_stock_movement_id);
            abort_unless($source && in_array($source->status, ['approved', 'paid'], true) && $source->reviewed_by_user_id && $source->reviewed_at
                && (int) $source->site_id === (int) $expense->site_id && (int) $source->company_id === (int) $expense->company_id
                && (int) $source->vendor_id === (int) $expense->vendor_id && (int) $source->project_id === (int) $expense->project_id, 422, '원경비 승인과 비용 귀속을 다시 확인하세요.');
            abort_unless($movement && hash_equals($credit->source_fingerprint, $this->sourceFingerprint($movement, $source)), 422, '원경비 금액·계정·공정 또는 반품 품목 배분이 변경되었습니다. 기존 차감을 상쇄하고 재대조하세요.');
        } else {
            $original = MobileExpense::find($credit->expense_id);
            abort_unless($original && in_array($original->status, ['approved', 'paid'], true) && abs((float) $expense->amount - (float) $credit->amount) < 0.005, 422, '상쇄 대상 승인 credit과 금액을 확인하세요.');
        }
    }

    public function canViewMoney(User $actor): bool
    {
        return $actor->account_status === 'active' && AccessPolicy::canManageMoney($actor)
            && (! JobAccess::managed($actor) || $actor->access_role === 'super_admin' || JobAccess::can($actor, 'finance'));
    }

    public function canManage(User $actor): bool
    {
        return $this->canViewMoney($actor) && ! $actor->isReadOnly()
            && (! JobAccess::managed($actor) || $actor->access_role === 'super_admin' || JobAccess::can($actor, 'finance', 'edit'));
    }

    public function canReview(User $actor): bool
    {
        return $this->canViewMoney($actor) && app(ExpenseReviewService::class)->canReview($actor)
            && (! JobAccess::managed($actor) || $actor->access_role === 'super_admin' || JobAccess::can($actor, 'finance', 'approve'));
    }

    public function movement(User $actor, int $id, bool $write = false): MaterialStockMovement
    {
        abort_unless($write ? $this->canManage($actor) : $this->canViewMoney($actor), 403, '자재와 재무 권한이 필요합니다.');
        $movement = app(MaterialStockService::class)->visibleMovement($actor, $id);
        app(MaterialStockService::class)->site($actor, $movement->from_site_id);
        app(MaterialStockService::class)->site($actor, $movement->line->receipt->site_id);
        abort_unless($movement->kind === 'return', 422, '공급사 반품 기록을 선택하세요.');

        return $movement;
    }

    private function source(MaterialStockMovement $movement): MobileExpense
    {
        $receipt = $movement->line->receipt;
        $expense = MobileExpense::where('source_ref', 'material-receipt:'.$receipt->id)->where('site_id', $receipt->site_id)->where('company_id', $receipt->company_id)->first();
        $expense ??= app(PurchaseFinanceReconciliation::class)->linkedEvidence($receipt)['expense'] ?? null;
        abort_unless($expense && in_array($expense->status, ['approved', 'paid'], true) && $expense->reviewed_by_user_id && $expense->reviewed_at, 422, '원입고의 승인 경비를 먼저 확인·연결하세요.');

        return $expense;
    }

    private function sourceFingerprint(MaterialStockMovement $movement, MobileExpense $source): string
    {
        $allocations = $source->wbs_code ? [] : DB::table('purchase_receipt_allocations as a')
            ->join('purchase_request_lines as p', 'p.id', '=', 'a.purchase_request_line_id')
            ->leftJoin('wbs_items as w', 'w.id', '=', 'p.wbs_item_id')->where('a.material_receipt_line_id', $movement->material_receipt_line_id)
            ->orderBy('a.id')->get(['a.id', 'a.quantity', 'a.purchase_request_line_id', 'p.wbs_item_id', 'w.wbs_code', 'w.project_code', 'w.site_id'])->toArray();

        return hash('sha256', json_encode([$source->only(['id', 'company_id', 'site_id', 'vendor_id', 'project_id', 'wbs_code', 'accounting_account', 'amount']),
            data_get($movement->line->receipt->analysis, 'currency'), $allocations]));
    }

    public function create(User $actor, int $id, array $input, UploadedFile $file): MaterialReturnCredit
    {
        $movement = $this->movement($actor, $id, true);
        $data = Validator::make($input + ['evidence' => $file], [
            'supplier_reference' => 'required|string|min:2|max:160', 'currency' => 'required|in:USD',
            'quantity' => 'required|numeric|min:0.001|max:999999999.999|decimal:0,3',
            'amount' => 'required|numeric|min:0.01|max:999999999.99|decimal:0,2',
            'note' => 'required|string|min:8|max:2000', 'request_key' => 'required|uuid',
            'replaces_credit_id' => 'nullable|integer|min:1',
            'evidence' => 'required|file|mimes:pdf,jpg,jpeg,png,webp|max:10240',
        ])->validate();
        unset($data['evidence']);
        $hash = hash('sha256', json_encode(collect($data)->except('request_key')->sortKeys()->all()).hash_file('sha256', $file->getRealPath()));
        $disk = (string) config('document-intelligence.disk', 'local');
        abort_if($disk === 'public' || (! app()->environment(['local', 'testing', 'staging']) && config('filesystems.disks.'.$disk.'.driver') === 'local'), 503, '영구 비공개 증빙 저장소 설정이 필요합니다.');

        $writtenPath = null;
        try {
            return DB::transaction(function () use ($actor, $movement, $data, $file, $hash, $disk, &$writtenPath): MaterialReturnCredit {
                $receipt = MaterialReceipt::whereKey($movement->line->material_receipt_id)->lockForUpdate()->firstOrFail();
                User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $key = $actor->id.':'.strtolower($data['request_key']);
                $existing = MaterialReturnCredit::where('request_key', $key)->first();
                if ($existing) {
                    abort_unless($existing->material_stock_movement_id === $movement->id && hash_equals($existing->request_hash, $hash), 409, '같은 제출 번호의 내용이 달라졌습니다.');

                    return $existing;
                }
                abort_if(MaterialStockMovement::where('reversal_of_id', $movement->id)->exists(), 422, '취소된 물리 반품에는 차감을 등록할 수 없습니다.');
                $source = $this->source($movement);
                $source = MobileExpense::whereKey($source->id)->lockForUpdate()->firstOrFail();
                abort_unless(in_array($source->status, ['approved', 'paid'], true), 409, '원경비 승인 상태가 바뀌었습니다.');
                abort_unless($receipt->vendor_id && (int) $receipt->vendor_id === (int) $source->vendor_id, 422, '공급업체 정본 연결을 먼저 확인하세요.');
                abort_unless(in_array(strtoupper((string) data_get($receipt->analysis, 'currency', '')), ['', 'USD'], true), 422, '외화 입고는 환산 근거가 없어 차감할 수 없습니다.');
                $active = MaterialReturnCredit::where('material_stock_movement_id', $movement->id)->get()->filter(fn ($c) => ! $this->cancelled($c));
                abort_if(round((float) $active->sum('quantity') + (float) $data['quantity'], 3) > (float) $movement->quantity, 422, '차감 증빙 수량이 물리 반품 수량을 초과합니다.');
                $reference = mb_strtoupper(trim($data['supplier_reference']));
                $supplierKey = hash('sha256', $receipt->company_id.':'.$receipt->vendor_id.':'.$reference);
                // A vendor-level lock prevents concurrent reuse of a credit across different receipt lots.
                Vendor::whereKey($receipt->vendor_id)->lockForUpdate()->firstOrFail();
                if (! empty($data['replaces_credit_id'])) {
                    $replaced = MaterialReturnCredit::whereKey($data['replaces_credit_id'])->firstOrFail();
                    abort_unless($replaced->material_stock_movement_id === $movement->id && $replaced->supplier_reference === $reference && $this->cancelled($replaced), 422, '동일 반품의 취소·상쇄가 끝난 credit만 명시적으로 재대조할 수 있습니다.');
                    $sameReference = MaterialReturnCredit::where('material_stock_movement_id', $movement->id)->where('supplier_reference', $reference)->get();
                    abort_if($sameReference->contains(fn ($c) => ! $this->cancelled($c)), 409, '같은 공급사 증빙의 유효한 차감이 남아 있습니다.');
                    $supplierKey = hash('sha256', $supplierKey.':replacement:'.$replaced->id);
                }
                abort_if(MaterialReturnCredit::where('supplier_key', $supplierKey)->exists(), 409, '이미 등록된 공급사 credit 번호입니다. 기존 기록을 확인하세요.');
                $attributes = $source->only(['company_id', 'site_id', 'vendor_id', 'project_id', 'wbs_code', 'payment_type', 'category', 'accounting_account']);
                if (! $source->wbs_code) {
                    $targets = DB::table('purchase_receipt_allocations as a')->join('purchase_request_lines as p', 'p.id', '=', 'a.purchase_request_line_id')
                        ->join('wbs_items as w', 'w.id', '=', 'p.wbs_item_id')->where('a.material_receipt_line_id', $movement->material_receipt_line_id)
                        ->get(['a.quantity', 'w.wbs_code', 'w.project_code', 'w.site_id']);
                    $project = Project::find($source->project_id);
                    abort_unless($targets->isNotEmpty() && $targets->pluck('wbs_code')->unique()->count() === 1
                        && $targets->every(fn ($t) => $t->project_code === $project?->project_code && (int) $t->site_id === (int) $source->site_id)
                        && abs((float) $targets->sum('quantity') - (float) $movement->line->quantity) < 0.0005, 422, '반품 품목의 원경비 공정 배분을 먼저 확인하세요. 여러 공정 금액은 추정하지 않습니다.');
                    $attributes['wbs_code'] = $targets->first()->wbs_code;
                }
                $path = $writtenPath = $file->store('material-return-credits', ['disk' => $disk, 'visibility' => 'private']);
                abort_unless($path && Storage::disk($disk)->exists($path)
                    && hash_equals(hash_file('sha256', $file->getRealPath()), hash('sha256', Storage::disk($disk)->get($path))), 503, '증빙 파일을 저장·검증하지 못했습니다.');
                $credit = MaterialReturnCredit::make(['material_stock_movement_id' => $movement->id, 'source_expense_id' => $source->id,
                    'supplier_reference' => $reference, 'supplier_key' => $supplierKey, 'currency' => 'USD', 'quantity' => $data['quantity'], 'amount' => $data['amount'],
                    'note' => $data['note'], 'evidence_disk' => $disk, 'evidence_path' => $path, 'evidence_name' => $file->getClientOriginalName(), 'evidence_hash' => hash_file('sha256', $file->getRealPath()),
                    'project_id' => $attributes['project_id'], 'wbs_code' => $attributes['wbs_code'], 'accounting_account' => $attributes['accounting_account'],
                    'source_fingerprint' => $this->sourceFingerprint($movement, $source),
                    'created_by_id' => $actor->id, 'request_key' => $key, 'request_hash' => $hash]);
                $expense = MobileExpense::create($attributes + ['source_ref' => 'material-return-credit:'.$supplierKey, 'amount' => -(float) $data['amount'],
                    'expense_date' => now()->toDateString(), 'status' => 'pending', 'description' => '공급사 반품 credit '.$reference.' · 원경비 #'.$source->id,
                    // The dedicated credit record owns its original. Re-filing it as a new
                    // receipt would send the same credit into the document/expense intake again.
                    'ocr_data' => ['material_return' => ['movement_id' => $movement->id, 'source_expense_id' => $source->id, 'currency' => 'USD', 'quantity' => (float) $data['quantity'],
                        'supplier_reference' => $reference, 'replaces_credit_id' => $data['replaces_credit_id'] ?? null, 'confirmed_by_id' => $actor->id, 'note' => $data['note'], 'evidence_sha256' => $credit->evidence_hash]]]);
                $credit->expense_id = $expense->id;
                $credit->save();

                return $credit;
            });
        } catch (\Throwable $e) {
            if ($writtenPath) {
                Storage::disk($disk)->delete($writtenPath);
            }
            throw $e;
        }
    }

    public function cancel(User $actor, int $creditId, string $reason): MaterialReturnCredit
    {
        abort_unless(mb_strlen(trim($reason)) >= 8 && mb_strlen($reason) <= 2000, 422, '정정 사유를 8자 이상 적어주세요.');
        $credit = MaterialReturnCredit::findOrFail($creditId);
        $movement = $this->movement($actor, $credit->material_stock_movement_id, true);

        return DB::transaction(function () use ($actor, $credit, $movement, $reason): MaterialReturnCredit {
            MaterialReceipt::whereKey($movement->line->material_receipt_id)->lockForUpdate()->firstOrFail();
            $credit = MaterialReturnCredit::whereKey($credit->id)->lockForUpdate()->firstOrFail();
            $previousOffset = $credit->reversal_expense_id ? MobileExpense::whereKey($credit->reversal_expense_id)->lockForUpdate()->first() : null;
            if (($credit->cancelled_at || $credit->reversal_expense_id) && $previousOffset?->status !== 'rejected') {
                return $credit;
            }
            $expense = MobileExpense::whereKey($credit->expense_id)->lockForUpdate()->firstOrFail();
            if (in_array($expense->status, ['approved', 'paid'], true)) {
                $reverse = MobileExpense::create($expense->only(['company_id', 'site_id', 'vendor_id', 'project_id', 'wbs_code', 'payment_type', 'category', 'accounting_account'])
                    + ['source_ref' => 'material-return-credit-reversal:'.$credit->id.($previousOffset ? ':after-'.$previousOffset->id : ''), 'amount' => (float) $credit->amount, 'status' => 'pending', 'expense_date' => now()->toDateString(),
                        'description' => '반품 credit 정정 상쇄 · #'.$expense->id.' · '.$reason,
                        'ocr_data' => ['material_return_reversal' => ['credit_id' => $credit->id, 'source_expense_id' => $expense->id, 'previous_rejected_offset_id' => $previousOffset?->id, 'reason' => $reason, 'requested_by_id' => $actor->id]]]);
                $credit->reversal_expense_id = $reverse->id;
            } else {
                $review = app(ExpenseReviewService::class)->review($expense, 'rejected', $actor);
                abort_unless($review['success'], 403, $review['message']);
            }
            $credit->cancelled_at = now();
            $credit->cancelled_by_id = $actor->id;
            $credit->cancel_reason = $reason;
            $credit->save();

            return $credit;
        });
    }

    private function cancelled(MaterialReturnCredit $credit): bool
    {
        if (! $credit->cancelled_at) {
            return false;
        }
        $expense = MobileExpense::withoutGlobalScope(JobDataScope::class)->find($credit->expense_id);
        if (! $credit->reversal_expense_id) {
            return $expense?->status === 'rejected';
        }
        $reverse = MobileExpense::withoutGlobalScope(JobDataScope::class)->find($credit->reversal_expense_id);

        return $expense && in_array($expense->status, ['approved', 'paid'], true)
            && $reverse && in_array($reverse->status, ['approved', 'paid'], true) && $reverse->reviewed_by_user_id && $reverse->reviewed_at
            && (int) $reverse->project_id === (int) $credit->project_id && $reverse->wbs_code === $credit->wbs_code && $reverse->accounting_account === $credit->accounting_account
            && abs((float) $reverse->amount - (float) $credit->amount) < 0.005 && abs((float) $expense->amount + (float) $credit->amount) < 0.005;
    }

    public function assertReversible(MaterialStockMovement $movement): void
    {
        foreach (MaterialReturnCredit::withoutGlobalScope(JobDataScope::class)->where('material_stock_movement_id', $movement->id)->get() as $credit) {
            abort_unless($this->cancelled($credit), 422, '먼저 반품 credit 정정에서 차감 취소·상쇄 승인을 완료하세요. 승인된 원경비는 보존됩니다.');
        }
    }

    public function status(MaterialStockMovement $movement, bool $money): array
    {
        $credits = MaterialReturnCredit::withoutGlobalScope(JobDataScope::class)->where('material_stock_movement_id', $movement->id)->get();
        $active = $credits->filter(fn ($credit) => ! $this->cancelled($credit));
        $completed = $active->isNotEmpty() && abs((float) $active->sum('quantity') - (float) $movement->quantity) < 0.0005
            && $active->every(function ($credit) use ($movement): bool {
                $expense = MobileExpense::withoutGlobalScope(JobDataScope::class)->find($credit->expense_id);
                $source = MobileExpense::withoutGlobalScope(JobDataScope::class)->find($credit->source_expense_id);

                return ! $credit->cancelled_at && $expense && in_array($expense->status, ['approved', 'paid'], true)
                    && $expense->reviewed_by_user_id && $expense->reviewed_at && abs((float) $expense->amount + (float) $credit->amount) < 0.005
                    && $source && in_array($source->status, ['approved', 'paid'], true) && $source->reviewed_by_user_id && $source->reviewed_at
                    && hash_equals($credit->source_fingerprint, $this->sourceFingerprint($movement, $source))
                    && (int) $expense->project_id === (int) $credit->project_id && $expense->wbs_code === $credit->wbs_code && $expense->accounting_account === $credit->accounting_account
                    && (int) $source->site_id === (int) $expense->site_id && (int) $source->company_id === (int) $expense->company_id
                    && (int) $source->vendor_id === (int) $expense->vendor_id && (int) $source->project_id === (int) $expense->project_id;
            });
        $row = ['stage' => $completed ? 'completed' : ($active->isEmpty() ? 'credit_evidence_required' : 'credit_review_required'),
            'action' => $completed ? '공급사 credit 승인 확인 완료 (현금 환급 수령과 별도)' : '공급사 credit 증빙·수량과 차감 경비 승인을 확인하세요.'];
        if ($money) {
            $row['credits'] = $credits->map(fn ($credit) => ['id' => $credit->id, 'supplier_reference' => $credit->supplier_reference, 'quantity' => (float) $credit->quantity,
                'amount' => (float) $credit->amount, 'currency' => $credit->currency, 'expense_id' => $credit->expense_id, 'status' => MobileExpense::find($credit->expense_id)?->status,
                'source_expense_id' => $credit->source_expense_id, 'reversal_expense_id' => $credit->reversal_expense_id,
                'reversal_status' => $credit->reversal_expense_id ? MobileExpense::find($credit->reversal_expense_id)?->status : null,
                'cancelled' => $this->cancelled($credit), 'cancel_requested' => (bool) $credit->cancelled_at])->all();
        }

        return $row;
    }
}
