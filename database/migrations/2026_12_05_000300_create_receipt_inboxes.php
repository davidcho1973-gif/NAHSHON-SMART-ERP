<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receipt_inboxes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('site_id')->constrained();
            $t->foreignId('communication_room_id')->constrained();
            $t->foreignId('chat_drive_destination_id')->constrained();
            $t->foreignId('created_by')->constrained('users');
            $t->string('folder_id');
            $t->string('folder_name');
            $t->text('web_url')->nullable();
            $t->boolean('enabled')->default(false);
            $t->boolean('is_sample')->default(false);
            $t->boolean('include_children')->default(false);
            $t->string('status')->default('paused');
            $t->text('cursor')->nullable();
            $t->text('last_error')->nullable();
            $t->timestampTz('started_at')->nullable();
            $t->timestampTz('last_scanned_at')->nullable();
            $t->timestampTz('lease_until')->nullable();
            $t->timestampsTz();
            $t->unique(['chat_drive_destination_id', 'folder_id']);
        });
        Schema::create('receipt_inbox_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('receipt_inbox_id')->constrained();
            $t->string('remote_item_id');
            $t->text('remote_version');
            $t->string('identity_hash', 64)->unique();
            $t->string('name');
            $t->json('metadata');
            $t->string('status')->default('queued');
            $t->text('error')->nullable();
            $t->string('sha256', 64)->nullable();
            $t->string('disk')->nullable();
            $t->text('path')->nullable();
            $t->foreignId('previous_item_id')->nullable()->constrained('receipt_inbox_items');
            $t->foreignId('communication_message_file_id')->nullable()->constrained();
            $t->foreignId('intelligent_document_id')->nullable()->constrained();
            $t->json('analysis_preview')->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->timestampTz('lease_until')->nullable();
            $t->timestampTz('remote_deleted_at')->nullable();
            $t->timestampsTz();
            $t->index(['receipt_inbox_id', 'status']);
            $t->index(['receipt_inbox_id', 'remote_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_inbox_items');
        Schema::dropIfExists('receipt_inboxes');
    }
};
