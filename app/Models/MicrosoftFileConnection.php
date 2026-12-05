<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/** File credentials never participate in mailbox synchronization. */
class MicrosoftFileConnection extends Model
{
    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $fillable = [
        'user_id', 'provider_user_id', 'drive_id', 'email', 'display_name', 'client_id',
        'access_token', 'refresh_token', 'token_expires_at', 'status', 'granted_scopes',
        'selected_folder_id', 'selected_folder_name', 'selected_folder_web_url',
    ];

    protected $hidden = ['access_token', 'refresh_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $connection): void {
            // Replacing these values would silently reroute an already pinned archive.
            if ($connection->isDirty(['user_id', 'provider_user_id', 'drive_id'])) {
                throw new RuntimeException('연결된 OneDrive 계정과 드라이브는 변경할 수 없습니다. 새 연결을 만들어 주세요.');
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
