<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_request_lines', function (Blueprint $table) {
            $table->string('manufacturer', 160)->nullable();
            $table->string('model_number', 160)->nullable();
            $table->boolean('product_confirmed')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('purchase_request_lines', fn (Blueprint $table) => $table->dropColumn(['manufacturer', 'model_number', 'product_confirmed']));
    }
};
