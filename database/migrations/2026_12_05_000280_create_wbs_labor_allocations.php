<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cost attribution of the existing timesheet/payroll, not another wage/payment ledger.
        Schema::create('wbs_labor_allocations', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('payroll_timesheet_id')->constrained()->restrictOnDelete();
            $t->foreignId('company_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('site_id')->constrained()->restrictOnDelete();
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('revision');
            $t->string('status', 20)->default('draft');
            $t->foreignId('payslip_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('source_hash', 64)->nullable();
            $t->jsonb('source_snapshot')->nullable();
            $t->text('basis');
            $t->string('cost_basis', 30)->default('explicit_amount');
            $t->foreignId('created_by_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
            $t->unique(['payroll_timesheet_id', 'revision']);
        });
        Schema::create('wbs_labor_allocation_lines', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('wbs_labor_allocation_id')->constrained()->restrictOnDelete();
            $t->foreignId('wbs_item_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('regular_minutes');
            $t->unsignedInteger('overtime_minutes');
            $t->decimal('amount', 14, 2)->nullable();
            $t->unique(['wbs_labor_allocation_id', 'wbs_item_id'], 'wbs_labor_line_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wbs_labor_allocation_lines');
        Schema::dropIfExists('wbs_labor_allocations');
    }
};
