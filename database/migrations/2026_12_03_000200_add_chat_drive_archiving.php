<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_drive_destinations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mailbox_connection_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users');
            $table->string('drive_id');
            $table->string('folder_id');
            $table->string('folder_name');
            $table->text('web_url')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
            $table->index(['company_id', 'enabled']);
        });
        Schema::table('communication_message_files', function (Blueprint $table): void {
            $table->foreignId('chat_drive_destination_id')->nullable()->constrained()->nullOnDelete();
            $table->string('processing_status')->nullable();
            $table->json('cloud_archive')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('communication_message_files', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('chat_drive_destination_id');
            $table->dropColumn(['processing_status', 'cloud_archive']);
        });
        Schema::dropIfExists('chat_drive_destinations');
    }
};
