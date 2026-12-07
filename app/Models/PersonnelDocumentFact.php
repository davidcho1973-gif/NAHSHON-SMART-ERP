<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 여권·비자·I-94·항공권 한 장에서 AI 가 읽은 한 사람의 인사 사실.
 *
 * 직원이 아직 등록되지 않았으면 waiting 으로 기다린다. 등록되는 순간(또는 매시간
 * 점검이 돌 때) 이름 열쇠로 그 사람을 찾아 빈칸을 채운다.
 */
class PersonnelDocumentFact extends Model
{
    public const WAITING = 'waiting';

    public const MATCHED = 'matched';

    /** 같은 이름이 둘 이상 — 사람이 골라야 한다. 아무에게도 넣지 않는다. */
    public const AMBIGUOUS = 'ambiguous';

    protected $fillable = [
        'company_id', 'intelligent_document_id', 'employee_id', 'document_kind', 'person_name',
        'name_keys', 'facts', 'confidence', 'match_status', 'applied_at',
    ];

    protected function casts(): array
    {
        return [
            'name_keys' => 'array',
            'facts' => 'array',
            'confidence' => 'float',
            'applied_at' => 'datetime',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(IntelligentDocument::class, 'intelligent_document_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
