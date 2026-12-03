<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('communication_room_list_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('communication_room_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Not a foreign key: deleting a message must not reset the visibility preference.
            $table->unsignedBigInteger('hidden_through_message_id');
            $table->timestamps();
            $table->unique(['communication_room_id', 'user_id'], 'chat_room_list_preference_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('communication_room_list_preferences');
    }
};
