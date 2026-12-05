<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('microsoft_file_connections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider_user_id')->unique();
            $table->string('drive_id')->unique();
            $table->string('client_id');
            $table->string('email')->nullable();
            $table->string('display_name')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestampTz('token_expires_at')->nullable();
            $table->string('status', 30)->default('active');
            $table->text('granted_scopes')->nullable();
            $table->string('selected_folder_id')->nullable();
            $table->string('selected_folder_name')->nullable();
            $table->text('selected_folder_web_url')->nullable();
            $table->timestamps();
            $table->index('user_id');
        });

        Schema::table('intelligent_documents', function (Blueprint $table): void {
            $table->json('personal_archive')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('intelligent_documents', function (Blueprint $table): void {
            $table->dropColumn('personal_archive');
        });
        Schema::dropIfExists('microsoft_file_connections');
    }
};
