<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WorkFollowupEvent extends Model
{
    protected $dateFormat = 'Y-m-d H:i:sP';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['data' => 'array', 'created_at' => 'immutable_datetime'];
    }
}
