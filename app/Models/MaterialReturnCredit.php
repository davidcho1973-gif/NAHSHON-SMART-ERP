<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MaterialReturnCredit extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'amount' => 'decimal:2', 'cancelled_at' => 'datetime'];
    }
}
