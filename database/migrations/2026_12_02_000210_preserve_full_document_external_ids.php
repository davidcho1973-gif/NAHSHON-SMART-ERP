<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // A real Graph message ID plus attachment ID exceeds varchar(255).
        // Keep the full opaque identity; a hash index supports equality without B-tree key-size limits.
        Schema::table('intelligent_documents', function (Blueprint $table): void {
            $table->dropIndex(['external_id']);
            $table->text('external_id')->nullable()->change();
        });
        DB::statement('CREATE INDEX intelligent_documents_external_id_index ON intelligent_documents USING hash (external_id)');
    }

    public function down(): void
    {
        if (DB::table('intelligent_documents')->whereRaw('length(external_id) > 255')->exists()) {
            throw new RuntimeException('Cannot narrow external IDs without losing stored source identity. Preserve the migration while long IDs exist.');
        }
        Schema::table('intelligent_documents', function (Blueprint $table): void {
            $table->dropIndex(['external_id']);
            $table->string('external_id')->nullable()->change();
            $table->index('external_id');
        });
    }
};
