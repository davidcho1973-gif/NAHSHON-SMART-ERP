<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_followups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('site_id')->constrained()->restrictOnDelete();
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source_type', 40);
            $table->string('source_id', 150);
            $table->string('title', 200);
            $table->string('workflow_kind', 40)->default('general');
            $table->string('status', 32)->default('waiting');
            $table->string('stage', 80)->default('awaiting_response');
            $table->text('next_action');
            $table->timestampTz('next_check_at')->nullable();
            $table->timestampTz('due_at')->nullable();
            $table->timestampTz('last_checked_at')->nullable();
            $table->timestampTz('last_progress_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->unsignedInteger('reminder_count')->default(0);
            $table->unsignedInteger('escalation_level')->default(0);
            $table->string('source_fingerprint', 64)->nullable();
            $table->boolean('is_sample')->default(false);
            $table->timestampsTz();
            $table->unique(['site_id', 'source_type', 'source_id', 'is_sample'], 'work_followup_source_unique');
            $table->index(['is_sample', 'status', 'next_check_at'], 'work_followup_due_index');
        });
        Schema::create('work_followup_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('work_followup_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_key', 150);
            $table->string('kind', 40);
            $table->text('message');
            $table->string('evidence_ref', 500)->nullable();
            $table->jsonb('data')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['work_followup_id', 'event_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_followup_events');
        Schema::dropIfExists('work_followups');
    }
};
