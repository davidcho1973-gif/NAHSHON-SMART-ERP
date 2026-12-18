<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['cad_capture_points', 'cad_pipe_segments'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignId('cad_drawing_id')->constrained()->cascadeOnDelete();
                $table->foreignUuid('cad_location_id')->constrained()->restrictOnDelete();
                $table->foreignId('cad_drawing_revision_id')->constrained()->restrictOnDelete();
                $table->string('title', 120);
                $table->char('geometry_hash', 64);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestampTz('created_at');
                $table->unique('cad_location_id');
            });
        }
        Schema::create('cad_capture_photos', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('cad_drawing_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('cad_capture_point_id')->constrained()->restrictOnDelete();
            $table->foreignId('cad_drawing_revision_id')->constrained()->restrictOnDelete();
            $table->timestampTz('captured_at');
            $table->string('time_zone', 64);
            $table->string('original_name');
            $table->string('disk');
            $table->string('original_path');
            $table->string('image_path');
            $table->char('sha256', 64);
            $table->unsignedInteger('byte_size');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at');
            $table->unique(['cad_capture_point_id', 'sha256', 'captured_at'], 'cad_capture_photo_duplicate');
        });
        Schema::create('cad_pipe_observations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('cad_pipe_segment_id')->constrained()->restrictOnDelete();
            $table->foreignId('cad_drawing_revision_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('cad_capture_photo_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('status', 20);
            $table->decimal('yaw', 9, 5)->nullable();
            $table->decimal('pitch', 9, 5)->nullable();
            $table->date('observed_on');
            $table->text('note');
            $table->char('fingerprint', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at');
            $table->unique(['cad_pipe_segment_id', 'version'], 'cad_pipe_observation_version');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cad_pipe_observations');
        Schema::dropIfExists('cad_capture_photos');
        Schema::dropIfExists('cad_pipe_segments');
        Schema::dropIfExists('cad_capture_points');
    }
};
