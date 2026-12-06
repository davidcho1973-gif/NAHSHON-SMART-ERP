<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Physical quantities only. Receipt lines remain the sole original incoming stock. */
class MaterialStockMovement extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'occurred_on' => 'date'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('수불 기록은 수정하지 않고 역거래로 정정하세요.'));
        static::deleting(fn () => throw new \LogicException('수불 기록은 삭제하지 않고 역거래로 정정하세요.'));
    }

    public function line()
    {
        return $this->belongsTo(MaterialReceiptLine::class, 'material_receipt_line_id');
    }
}
