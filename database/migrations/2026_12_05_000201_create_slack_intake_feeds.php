<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('slack_intake_feeds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_user_id')->constrained('users')->restrictOnDelete();
            $table->string('team_id', 80);
            $table->string('slack_user_id', 80);
            $table->string('peer_user_id', 80);
            $table->string('channel_id', 80);
            $table->foreignId('microsoft_file_connection_id')->constrained()->restrictOnDelete();
            $table->string('provider_user_id');
            $table->string('drive_id');
            $table->string('folder_id');
            $table->string('folder_name')->nullable();
            $table->char('start_ts', 17);
            $table->boolean('enabled')->default(false);
            $table->char('discovered_through', 17);
            $table->timestampTz('last_polled_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->unique(['owner_user_id', 'team_id', 'channel_id'], 'slack_intake_feed_source_unique');
        });
        Schema::table('slack_original_archives', function (Blueprint $table): void {
            $table->foreignId('intake_feed_id')->nullable()->constrained('slack_intake_feeds')->restrictOnDelete();
            $table->uuid('intake_request_id')->nullable();
            $table->string('intake_state', 20)->nullable();
            $table->timestampTz('intake_requested_at')->nullable();
            $table->timestampTz('intake_checked_at')->nullable();
            $table->text('intake_error')->nullable();
            $table->index(['intake_feed_id', 'intake_state', 'intake_checked_at'], 'slack_archive_intake_state_index');
        });
    }

    public function down(): void
    {
        Schema::table('slack_original_archives', function (Blueprint $table): void {
            $table->dropIndex('slack_archive_intake_state_index');
            $table->dropConstrainedForeignId('intake_feed_id');
            $table->dropColumn(['intake_request_id', 'intake_state', 'intake_requested_at', 'intake_checked_at', 'intake_error']);
        });
        Schema::dropIfExists('slack_intake_feeds');
    }
};
