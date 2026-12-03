<?php

namespace App\Support;

use App\Models\IntelligentDocument;

final class DocumentPreview
{
    public const MIME_TYPES = [
        'pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png', 'webp' => 'image/webp', 'tif' => 'image/tiff', 'tiff' => 'image/tiff',
        'txt' => 'text/plain; charset=UTF-8', 'csv' => 'text/csv; charset=UTF-8',
    ];

    public static function kind(IntelligentDocument $document): ?string
    {
        if ($document->evidencePreview()) return 'image';
        $extension = strtolower((string) ($document->extension ?: pathinfo((string) $document->original_file_name, PATHINFO_EXTENSION)));
        if (OfficePreview::supports($extension)) return 'office';
        if ($extension === 'eml' || strtolower((string) $document->mime_type) === 'message/rfc822') return 'email';
        if (! isset(self::MIME_TYPES[$extension])) {
            $extension = strtolower(pathinfo((string) $document->original_file_name, PATHINFO_EXTENSION));
        }
        if (! isset(self::MIME_TYPES[$extension])) {
            $extension = array_search(strtolower(trim(explode(';', (string) $document->mime_type)[0])),
                array_map(fn ($type) => explode(';', $type)[0], self::MIME_TYPES), true);
        }
        if ($extension === false || ! isset(self::MIME_TYPES[$extension])) return null;
        if ($extension === 'pdf') return 'pdf';
        // TIFF needs a converted preview; browsers do not consistently display the original.
        if (in_array($extension, ['tif', 'tiff'], true)) return null;
        return str_starts_with(self::MIME_TYPES[$extension], 'image/') ? 'image' : 'text';
    }
}
