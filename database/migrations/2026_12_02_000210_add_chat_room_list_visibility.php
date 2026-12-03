<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('communication_room_members', function (Blueprint $table): void {
            // A watermark, not a foreign key: deleting a message must not reset this preference.
            $table->unsignedBigInteger('hidden_through_message_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('communication_room_members', function (Blueprint $table): void {
            $table->dropColumn('hidden_through_message_id');
        });
    }
};
