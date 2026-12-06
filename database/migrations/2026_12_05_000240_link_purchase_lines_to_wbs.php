<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_request_lines', function (Blueprint $table): void {
            $table->foreignId('wbs_item_id')->nullable()->constrained('wbs_items')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_request_lines', fn (Blueprint $table) => $table->dropConstrainedForeignId('wbs_item_id'));
    }
};
