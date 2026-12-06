<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReceiptInboxItem extends Model
{
    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return ['metadata' => 'array', 'analysis_preview' => 'array', 'lease_until' => 'datetime', 'remote_deleted_at' => 'datetime'];
    }

    public function inbox()
    {
        return $this->belongsTo(ReceiptInbox::class, 'receipt_inbox_id');
    }

    public function document()
    {
        return $this->belongsTo(IntelligentDocument::class, 'intelligent_document_id');
    }

    public function file()
    {
        return $this->belongsTo(CommunicationMessageFile::class, 'communication_message_file_id');
    }
}
