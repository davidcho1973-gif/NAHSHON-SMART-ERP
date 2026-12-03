<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommunicationRoomListPreference extends Model
{
    protected $fillable = ['communication_room_id', 'user_id', 'hidden_through_message_id'];
}
