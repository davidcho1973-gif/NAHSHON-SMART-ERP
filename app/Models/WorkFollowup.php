<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkFollowup extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_sample' => 'boolean', 'due_at' => 'immutable_datetime', 'next_check_at' => 'immutable_datetime', 'last_checked_at' => 'immutable_datetime', 'last_progress_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime'];
    }

    public function events(): HasMany
    {
        return $this->hasMany(WorkFollowupEvent::class)->orderBy('id');
    }
}
