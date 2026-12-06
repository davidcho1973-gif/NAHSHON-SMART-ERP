<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReceiptInbox extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['cursor'];

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'is_sample' => 'boolean', 'include_children' => 'boolean', 'started_at' => 'datetime', 'last_scanned_at' => 'datetime', 'lease_until' => 'datetime'];
    }

    public function destination()
    {
        return $this->belongsTo(ChatDriveDestination::class, 'chat_drive_destination_id');
    }

    public function room()
    {
        return $this->belongsTo(CommunicationRoom::class, 'communication_room_id');
    }

    public function site()
    {
        return $this->belongsTo(Site::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items()
    {
        return $this->hasMany(ReceiptInboxItem::class);
    }
}
