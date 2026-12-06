<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('material_return_credits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('material_stock_movement_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_expense_id')->constrained('mobile_expenses')->restrictOnDelete();
            $table->foreignId('expense_id')->unique()->constrained('mobile_expenses')->restrictOnDelete();
            $table->foreignId('reversal_expense_id')->nullable()->unique()->constrained('mobile_expenses')->restrictOnDelete();
            $table->string('supplier_reference', 160);
            $table->string('supplier_key', 64)->unique();
            $table->string('currency', 3);
            $table->decimal('quantity', 14, 3);
            $table->decimal('amount', 14, 2);
            $table->foreignId('project_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('wbs_code')->nullable();
            $table->string('accounting_account')->nullable();
            $table->string('source_fingerprint', 64);
            $table->text('note');
            $table->string('evidence_disk');
            $table->string('evidence_path');
            $table->string('evidence_name');
            $table->string('evidence_hash', 64);
            $table->foreignId('created_by_id')->constrained('users')->restrictOnDelete();
            $table->string('request_key', 100)->unique();
            $table->string('request_hash', 64);
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('cancel_reason')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('material_return_credits');
    }
};
