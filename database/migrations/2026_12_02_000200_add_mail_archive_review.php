<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mail_ai_model_policy', function (Blueprint $table): void {
            $table->string('purpose')->primary();
            $table->string('model')->nullable();
            $table->string('candidate')->nullable();
            $table->string('status');
            $table->timestampTz('checked_at');
            $table->timestampTz('verified_at')->nullable();
        });
        Schema::table('mailbox_connections', function (Blueprint $table): void {
            $table->text('granted_scopes')->nullable();
        });
        Schema::table('intelligent_documents', function (Blueprint $table): void {
            $table->json('mail_archive')->nullable();
            $table->foreignId('mail_work_item_id')->nullable()->constrained('wbs_items')->nullOnDelete();
            $table->timestamp('mail_shared_at')->nullable();
        });
        Schema::table('email_threads', function (Blueprint $table): void {
            $table->timestamp('reviewed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_ai_model_policy');
        Schema::table('email_threads', fn (Blueprint $table) => $table->dropColumn('reviewed_at'));
        Schema::table('intelligent_documents', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('mail_work_item_id');
            $table->dropColumn(['mail_archive', 'mail_shared_at']);
        });
        Schema::table('mailbox_connections', fn (Blueprint $table) => $table->dropColumn('granted_scopes'));
    }
};
