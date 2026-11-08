<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 마감 계획 — 현장 하나, 마감일 하나, 공종 여럿.
 */
class CloseoutPlan extends Model
{
    protected $fillable = ['company_id', 'site_id', 'title', 'deadline', 'created_by'];

    protected function casts(): array
    {
        return ['deadline' => 'date'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function trades(): HasMany
    {
        return $this->hasMany(CloseoutTrade::class)->orderBy('sort_order')->orderBy('id');
    }
}
