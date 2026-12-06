<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/** Source and destination receipt, never an analyzed or published ERP document. */
class SlackOriginalArchive extends Model
{
    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $fillable = [
        'uuid', 'owner_user_id', 'team_id', 'slack_user_id', 'peer_user_id', 'channel_id', 'anchor_ts',
        'microsoft_file_connection_id', 'provider_user_id', 'drive_id', 'folder_id', 'folder_name',
        'status', 'error', 'last_archived_at',
        'intake_feed_id', 'intake_request_id', 'intake_state', 'intake_requested_at', 'intake_checked_at', 'intake_error',
    ];

    protected $hidden = ['team_id', 'slack_user_id', 'peer_user_id', 'channel_id', 'anchor_ts',
        'provider_user_id', 'drive_id', 'folder_id', 'items', 'intake_feed_id', 'intake_request_id'];

    protected function casts(): array
    {
        return ['last_archived_at' => 'datetime', 'intake_feed_id' => 'integer',
            'intake_requested_at' => 'datetime', 'intake_checked_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $archive): void {
            if ($archive->isDirty(['uuid', 'owner_user_id', 'team_id', 'slack_user_id', 'peer_user_id', 'channel_id', 'anchor_ts',
                'microsoft_file_connection_id', 'provider_user_id', 'drive_id', 'folder_id', 'folder_name'])) {
                throw new RuntimeException('Slack 원본의 출처와 처음 지정한 보관 위치는 변경할 수 없습니다.');
            }
        });
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(MicrosoftFileConnection::class, 'microsoft_file_connection_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SlackOriginalArchiveItem::class);
    }
}
