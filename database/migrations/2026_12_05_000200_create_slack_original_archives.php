<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('slack_original_archives', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('owner_user_id')->constrained('users')->restrictOnDelete();
            $table->string('team_id', 80);
            $table->string('slack_user_id', 80);
            $table->string('peer_user_id', 80);
            $table->string('channel_id', 80);
            $table->string('anchor_ts', 40);
            $table->foreignId('microsoft_file_connection_id')->constrained()->restrictOnDelete();
            $table->string('provider_user_id');
            $table->string('drive_id');
            $table->string('folder_id');
            $table->string('folder_name')->nullable();
            $table->string('status', 30)->default('collecting')->index();
            $table->text('error')->nullable();
            $table->timestampTz('last_archived_at')->nullable();
            $table->timestamps();
            $table->unique(['owner_user_id', 'team_id', 'channel_id', 'anchor_ts'], 'slack_original_source_unique');
        });

        Schema::create('slack_original_archive_items', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('slack_original_archive_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20);
            $table->string('external_id', 80);
            $table->char('sha256', 64);
            $table->text('original_name');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('file_size');
            $table->string('disk', 80);
            $table->text('file_path');
            $table->string('stored_file_name');
            $table->json('source_metadata');
            $table->string('status', 30)->default('local')->index();
            $table->string('remote_item_id')->nullable();
            $table->text('web_url')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->unique(['slack_original_archive_id', 'kind', 'external_id', 'sha256'], 'slack_original_item_version_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('slack_original_archive_items');
        Schema::dropIfExists('slack_original_archives');
    }
};
