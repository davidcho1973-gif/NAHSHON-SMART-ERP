<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('communication_messages', function (Blueprint $table): void {
            $table->uuid('client_message_id')->nullable();
            $table->unique(['communication_room_id', 'sender_user_id', 'client_message_id'], 'chat_message_retry_unique');
        });
    }

    public function down(): void
    {
        Schema::table('communication_messages', function (Blueprint $table): void {
            $table->dropUnique('chat_message_retry_unique');
            $table->dropColumn('client_message_id');
        });
    }
};
