<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/** One explicitly enabled DM and its immutable private original destination. */
class SlackIntakeFeed extends Model
{
    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $fillable = [
        'owner_user_id', 'team_id', 'slack_user_id', 'peer_user_id', 'channel_id',
        'microsoft_file_connection_id', 'provider_user_id', 'drive_id', 'folder_id', 'folder_name',
        'start_ts', 'enabled', 'discovered_through', 'last_polled_at', 'last_error',
    ];

    protected $hidden = ['owner_user_id', 'team_id', 'slack_user_id', 'peer_user_id', 'channel_id',
        'microsoft_file_connection_id', 'provider_user_id', 'drive_id', 'folder_id'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'last_polled_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $feed): void {
            if ($feed->isDirty(['owner_user_id', 'team_id', 'slack_user_id', 'peer_user_id', 'channel_id',
                'microsoft_file_connection_id', 'provider_user_id', 'drive_id', 'folder_id', 'folder_name', 'start_ts'])) {
                throw new RuntimeException('Slack 자동 보관의 출처·시작 시각·보관 위치는 변경할 수 없습니다.');
            }
        });
    }
}
