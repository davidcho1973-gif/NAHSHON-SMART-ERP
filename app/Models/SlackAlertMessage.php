<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SlackAlertMessage extends Model
{
    protected $fillable = ['unified_alert_id', 'slack_channel_id', 'ts', 'rendered_hash'];

    public function alert(): BelongsTo
    {
        return $this->belongsTo(UnifiedAlert::class, 'unified_alert_id');
    }
}
