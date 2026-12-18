<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CadCapturePoint extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public function location()
    {
        return $this->belongsTo(CadLocation::class, 'cad_location_id');
    }

    public function revision()
    {
        return $this->belongsTo(CadDrawingRevision::class, 'cad_drawing_revision_id');
    }
}
