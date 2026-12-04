<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Slack is a delivery channel for unified_alerts, not a second alert store.
 * Routes decide which channel hears which alerts; messages remember the Slack ts
 * so a status change edits the original post instead of posting again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('slack_user_id', 32)->nullable()->unique();
        });

        Schema::create('slack_channel_routes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->cascadeOnDelete();
            // unified_alerts.source_module (PROC, DOC, HR …); null = every module.
            $table->string('source_module', 32)->nullable();
            $table->string('min_severity', 16)->default('warning');
            $table->string('slack_channel_id', 32);
            $table->string('channel_name')->nullable();
            $table->timestamps();
            $table->unique(['slack_channel_id', 'site_id', 'source_module'], 'slack_routes_unique');
        });

        Schema::create('slack_alert_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('unified_alert_id')->constrained()->cascadeOnDelete();
            $table->string('slack_channel_id', 32);
            $table->string('ts', 32);
            $table->string('rendered_hash', 64);
            $table->timestamps();
            $table->unique(['unified_alert_id', 'slack_channel_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('slack_alert_messages');
        Schema::dropIfExists('slack_channel_routes');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['slack_user_id']);
            $table->dropColumn('slack_user_id');
        });
    }
};
