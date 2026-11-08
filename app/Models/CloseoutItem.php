<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 공종 안의 남은 일 하나(구역·항목). 진척률은 여기에만 있다.
 */
class CloseoutItem extends Model
{
    protected $fillable = [
        'closeout_trade_id', 'site_id', 'name', 'location', 'weight', 'progress',
        'blocker', 'sort_order', 'updated_by', 'progress_updated_at',
    ];

    protected function casts(): array
    {
        return [
            'weight' => 'decimal:2',
            'progress' => 'integer',
            'sort_order' => 'integer',
            'progress_updated_at' => 'datetime',
        ];
    }

    public function trade(): BelongsTo
    {
        return $this->belongsTo(CloseoutTrade::class, 'closeout_trade_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(CloseoutProgressLog::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
