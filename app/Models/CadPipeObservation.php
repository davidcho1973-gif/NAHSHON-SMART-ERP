<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CadPipeObservation extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected static function booted(): void
    {
        static::updating(fn () => throw ValidationException::withMessages(['observation' => '설치 확인 이력은 새 정정 기록으로 변경하세요.']));
        static::deleting(fn () => throw ValidationException::withMessages(['observation' => '설치 확인 이력은 삭제할 수 없습니다.']));
    }

    protected function casts(): array
    {
        return ['observed_on' => 'immutable_date', 'created_at' => 'immutable_datetime'];
    }

    public function revision()
    {
        return $this->belongsTo(CadDrawingRevision::class, 'cad_drawing_revision_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
