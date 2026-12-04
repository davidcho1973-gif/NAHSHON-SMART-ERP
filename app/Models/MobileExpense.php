<?php

namespace App\Models;

use App\Services\Finance\ClaimEvidenceService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class MobileExpense extends Model
{
    use HasFactory;

    protected $fillable = [
        'company_id',
        'vendor_id',
        'site_id',
        'project_id',
        'wbs_code',
        'source_ref',
        'employee_id',
        'expense_pre_approval_id',
        'payment_type',
        'category',
        'accounting_account',
        'class',
        'description',
        'amount',
        'expense_date',
        'receipt_path',
        'receipt_mime_type',
        'receipt_original_name',
        'receipt_file',
        'ocr_data',
        'status',
        'reviewed_at',
        'reviewed_by_user_id',
        'rejection_reason',
        'paid_at',
        'paid_by_user_id',
        'payment_reference',
        'payroll_run_id',
    ];

    protected $hidden = [
        'receipt_file',
    ];

    protected static function booted(): void
    {
        static::saved(function (MobileExpense $expense): void {
            if ($expense->wasChanged(['status', 'reviewed_by_user_id', 'reviewed_at', 'paid_by_user_id', 'paid_at', 'amount', 'accounting_account'])) {
                CommunicationMessage::where('payload->expense_id', $expense->id)->update(['updated_at' => now()]);
            }
            if ($expense->wasChanged(['status', 'reviewed_by_user_id', 'reviewed_at', 'paid_by_user_id', 'paid_at', 'amount', 'accounting_account']) && preg_match('/^document:(\d+)$/', (string) $expense->source_ref, $match)) {
                $parents = CommunicationMessageFile::where('intelligent_document_id', $match[1])->pluck('communication_message_id');
                CommunicationMessage::where(fn ($q) => $q->whereIn('id', $parents)->orWhereIn('parent_id', $parents))
                    ->update(['updated_at' => now()]);
            }
        });
        static::deleting(function (MobileExpense $expense): void {
            if (ClaimEvidenceService::sourceIsProtected('expense', $expense->id)) {
                throw ValidationException::withMessages(['expense' => '기성 증빙으로 연결된 영수증은 삭제할 수 없습니다. 먼저 연결을 검토하세요.']);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'expense_date' => 'date',
            'ocr_data' => 'array',
            'reviewed_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    /** Metadata only; the receipt endpoint deliberately loads the single original. */
    public function scopeWithoutReceiptContent($query)
    {
        $columns = array_diff($this->getFillable(), ['receipt_file', 'ocr_data']);

        // 시각도 메타데이터다 — 빠져 있으면 "마지막 갱신" 같은 표시가 조용히 비어 버린다.
        return $query->select(array_map(fn ($c) => 'mobile_expenses.'.$c, array_merge(['id'], $columns, ['created_at', 'updated_at'])))
            ->selectRaw('(receipt_file IS NOT NULL AND octet_length(receipt_file) > 0) AS has_receipt');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function preApproval(): BelongsTo
    {
        return $this->belongsTo(ExpensePreApproval::class, 'expense_pre_approval_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    public function paidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by_user_id');
    }
}
