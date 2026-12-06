<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('material_stock_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('material_receipt_line_id')->constrained()->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('from_site_id')->nullable()->constrained('sites')->restrictOnDelete();
            $table->foreignId('to_site_id')->nullable()->constrained('sites')->restrictOnDelete();
            $table->string('kind', 20);
            $table->decimal('quantity', 14, 3);
            $table->foreignId('wbs_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('reversal_of_id')->nullable()->unique()->constrained('material_stock_movements')->restrictOnDelete();
            $table->foreignId('created_by_id')->constrained('users')->restrictOnDelete();
            $table->date('occurred_on');
            $table->text('note');
            $table->string('request_key', 100)->unique();
            $table->string('request_hash', 64);
            $table->timestamps();
            $table->index(['from_site_id', 'kind']);
            $table->index(['to_site_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('material_stock_movements');
    }
};
