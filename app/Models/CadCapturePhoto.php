<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CadCapturePhoto extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return ['captured_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    public function point()
    {
        return $this->belongsTo(CadCapturePoint::class, 'cad_capture_point_id');
    }
}
