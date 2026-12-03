<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatDriveDestination extends Model
{
    protected $fillable = ['company_id', 'mailbox_connection_id', 'created_by', 'drive_id', 'folder_id', 'folder_name', 'web_url', 'enabled'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(MailboxConnection::class, 'mailbox_connection_id');
    }
}
