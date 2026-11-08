<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 마감 계획 안의 공종 하나와 그 책임자.
 *
 * 진척률 칸이 없는 것은 일부러다 — 공종 진척은 항목에서 매번 계산한다.
 */
class CloseoutTrade extends Model
{
    /** 마감 보드가 다루는 공종. 순서가 곧 화면 순서다. */
    public const TRADES = [
        'architecture' => '건축',
        'civil' => '토목',
        'electrical' => '전기',
        'plumbing' => '배관',
        'duct' => '덕트',
    ];

    protected $fillable = ['closeout_plan_id', 'site_id', 'trade', 'owner_user_id', 'owner_name', 'sort_order'];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(CloseoutPlan::class, 'closeout_plan_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CloseoutItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function label(): string
    {
        return self::TRADES[$this->trade] ?? $this->trade;
    }
}
