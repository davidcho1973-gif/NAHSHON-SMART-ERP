<?php

namespace App\Observers;

use App\Models\CommunicationMessageFile;
use App\Models\IntelligentDocument;
use App\Services\Communication\ChatDriveArchive;

class ChatDocumentArchiveObserver
{
    public function updated(IntelligentDocument $document): void
    {
        if (! $document->wasChanged('ai_status') || ! in_array($document->ai_status, ['ready', 'review_required', 'failed'], true)) {
            return;
        }
        CommunicationMessageFile::where('intelligent_document_id', $document->id)->each(function ($file) use ($document): void {
            $file->setRelation('document', $document);
            ChatDriveArchive::queueWhenReady($file);
        });
    }
}
