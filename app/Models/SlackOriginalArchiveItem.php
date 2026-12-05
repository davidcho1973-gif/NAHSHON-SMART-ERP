<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/** Every byte version retains its own immutable original and verification receipt. */
class SlackOriginalArchiveItem extends Model
{
    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $fillable = [
        'uuid', 'slack_original_archive_id', 'kind', 'external_id', 'sha256', 'original_name', 'mime_type',
        'file_size', 'disk', 'file_path', 'stored_file_name', 'source_metadata', 'status',
        'remote_item_id', 'web_url', 'verified_at', 'error',
    ];

    protected $hidden = ['external_id', 'disk', 'file_path', 'source_metadata', 'remote_item_id', 'web_url'];

    protected function casts(): array
    {
        return ['source_metadata' => 'array', 'file_size' => 'integer', 'verified_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $item): void {
            if ($item->isDirty(['uuid', 'slack_original_archive_id', 'kind', 'external_id', 'sha256', 'original_name',
                'mime_type', 'file_size', 'disk', 'file_path', 'stored_file_name', 'source_metadata'])) {
                throw new RuntimeException('접수된 Slack 원본의 바이트와 출처는 변경할 수 없습니다.');
            }
        });
    }

    public function archive(): BelongsTo
    {
        return $this->belongsTo(SlackOriginalArchive::class, 'slack_original_archive_id');
    }
}
