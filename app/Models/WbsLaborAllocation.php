<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WbsLaborAllocation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['source_snapshot' => 'array', 'approved_at' => 'datetime'];
    }

    public function timesheet(): BelongsTo
    {
        return $this->belongsTo(PayrollTimesheet::class, 'payroll_timesheet_id');
    }

    public function payslip(): BelongsTo
    {
        return $this->belongsTo(Payslip::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(WbsLaborAllocationLine::class);
    }
}
