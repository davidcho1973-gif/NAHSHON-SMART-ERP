<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 물량/BOQ 한 행 — 공정별 견적 라인아이템.
 *
 * qty_basis 가 '미확정'(LS)인 행은 도면 실측 후 수량을 채우는 대상이고,
 * flagged 는 단가 산정 편차가 커서 검토가 필요한 행이다.
 * amount 는 저장 시 qty × unit_price 로 자동 재계산된다.
 */
class BoqItem extends Model
{
    public const QTY_BASIS_OPTIONS = [
        '문서확정' => '문서확정',
        '도면판독' => '도면판독',
        '개산추정' => '개산추정',
        '미확정' => '미확정',
    ];

    protected $fillable = [
        'company_id', 'site_id', 'project_id',
        'seq', 'discipline_code', 'discipline', 'name_kr', 'name_en', 'spec',
        'unit', 'qty', 'qty_basis', 'unit_price', 'amount', 'source', 'note', 'flagged',
        'wbs_activity_id',
        // 원청 계약 줄 — 여러 BOQ 줄이 한 계약 줄에 매달린다(현장 손익표의 기준 줄)
        'contract_boq_line_id',
        // 도면 판독으로 들어온 줄이 달고 오는 것들
        'confidence', 'needs_review', 'review_reason', 'source_document_id', 'extracted_by',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'amount' => 'decimal:2',
            'flagged' => 'boolean',
            'needs_review' => 'boolean',
            'confidence' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (BoqItem $item): void {
            $item->amount = round((float) $item->qty * (float) $item->unit_price, 2);
        });
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** 이 견적 줄이 속한 원청 계약 줄 — 입고·설치·청구가 쌓이는 곳. */
    public function contractLine(): BelongsTo
    {
        return $this->belongsTo(ContractBoqLine::class, 'contract_boq_line_id');
    }

    /** 이 물량을 뽑아 온 원본 도면 — 대장에서 근거를 바로 열 수 있게. */
    public function sourceDocument(): BelongsTo
    {
        return $this->belongsTo(IntelligentDocument::class, 'source_document_id');
    }
}
