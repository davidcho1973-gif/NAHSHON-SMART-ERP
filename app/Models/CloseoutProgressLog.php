<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 진척 보고 한 줄 — 누가, 언제, 몇 % 에서 몇 % 로, 왜.
 */
class CloseoutProgressLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['closeout_item_id', 'site_id', 'from_progress', 'to_progress', 'note', 'user_id', 'created_at'];

    protected function casts(): array
    {
        return [
            'from_progress' => 'integer',
            'to_progress' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CloseoutItem::class, 'closeout_item_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
