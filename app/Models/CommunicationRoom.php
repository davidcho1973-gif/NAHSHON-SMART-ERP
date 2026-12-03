<?php

namespace App\Models;

use App\Services\Communication\ChatAssistant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CommunicationRoom extends Model
{
    use HasFactory;

    public const TYPE_SITE_CHAT = 'site_chat';

    public const TYPE_SITE_ANNOUNCEMENT = 'site_announcement';

    /** 현장 상황실 — 오늘 한 일·내일 할 일·자재·영수증·이슈가 모여 AI 가 공정에 반영하는 방. */
    public const TYPE_SITE_OPS = 'site_ops';

    public const TYPE_DIRECT = 'direct';

    /** 개인 AI 대화는 서버만 만들며 생성한 계정만 읽는다. */
    public const TYPE_ASSISTANT = 'assistant';

    public const TYPE_COMPANY = 'company';

    public const TYPE_TEAM = 'team';

    /** 주제방 — 같은 회사 사람이면 누구나 "방 찾기" 에서 보고 스스로 들어온다(슬랙의 공개 채널). */
    public const TYPE_TOPIC = 'topic';

    /** 그룹방 — 초대받은 사람만. 관리자라도 명단에 없으면 못 본다(슬랙의 비공개 채널). */
    public const TYPE_GROUP = 'group';

    /**
     * 명단에 이름이 있어야 내 채팅 목록에 보이는 방.
     * 주제방은 들어가기 전까지 목록을 어지럽히지 않는다 — 그것이 "골라 들어가는 방" 이다.
     */
    public const LISTED_BY_MEMBERSHIP = [self::TYPE_DIRECT, self::TYPE_GROUP, self::TYPE_TOPIC, self::TYPE_ASSISTANT];

    /** 명단에 있어야만 들어갈 수 있는 방 — 관리자 권한이나 현장 범위로도 열리지 않는다. */
    public const MEMBERS_ONLY = [self::TYPE_DIRECT, self::TYPE_GROUP, self::TYPE_ASSISTANT];

    /** 사람이 스스로 들어오고 나가고 서로 초대하는 방. 현장 전원을 붓는 "구성원 동기화" 는 쓰지 않는다. */
    public const SELF_SERVE = [self::TYPE_TOPIC, self::TYPE_GROUP];

    public const TYPE_OPTIONS = [
        self::TYPE_SITE_CHAT => '현장 채팅방 (Site Chat)',
        self::TYPE_SITE_ANNOUNCEMENT => '공지 알림방 (Announcements)',
        self::TYPE_SITE_OPS => '현장 상황실 (Ops Room)',
        self::TYPE_COMPANY => '회사 채팅방 (Company)',
        self::TYPE_TEAM => '팀 채팅방 (Crew)',
        self::TYPE_TOPIC => '주제방 (Topic — 누구나 찾아 들어옴)',
        self::TYPE_GROUP => '그룹방 (Private — 초대한 사람만)',
        self::TYPE_DIRECT => '직원 1:1 메시지 (Direct)',
    ];

    public function isSelfServe(): bool
    {
        return in_array($this->type, self::SELF_SERVE, true);
    }

    public const WORK_PURPOSES = [
        'general' => '일반 대화',
        'purchasing' => '자재 · 구매',
        'operations' => '공정 · 작업보고',
        'site' => '현장 종합',
    ];

    /** Purpose controls navigation only; it never changes sharing or write permissions. */
    public function workPurpose(): string
    {
        if (in_array($this->type, [self::TYPE_DIRECT, self::TYPE_ASSISTANT], true)) {
            return 'private';
        }
        $saved = $this->payload['work_purpose'] ?? null;
        if (is_string($saved) && isset(self::WORK_PURPOSES[$saved])) {
            return $saved;
        }
        // Existing named rooms get a conservative menu until an owner chooses a purpose.
        if (preg_match('/자재|구매|purchase|material/iu', (string) $this->name)) {
            return 'purchasing';
        }
        if ($this->type === self::TYPE_SITE_OPS || preg_match('/공정|작업|시공|progress|operations/iu', (string) $this->name)) {
            return 'operations';
        }

        return in_array($this->type, [self::TYPE_SITE_CHAT, self::TYPE_TEAM], true) ? 'site' : 'general';
    }

    public function workFeatures(): array
    {
        // Group purchase requests are explicit, permission-checked submissions.
        // Do not confuse them with automatic filing of private attachments.
        if ($this->type === self::TYPE_GROUP) {
            return $this->workPurpose() === 'purchasing' ? ['purchase'] : [];
        }

        return match ($this->workPurpose()) {
            'purchasing' => ['purchase', 'receiving', 'docs'],
            'operations' => ['report', 'docs'],
            'site' => ['purchase', 'receiving', 'report', 'docs'],
            'private' => [],
            default => ['docs'],
        };
    }

    public const STATUS_OPTIONS = [
        'active' => 'Active',
        'archived' => 'Archived',
    ];

    /** 모든 글에 울린다. */
    public const NOTIFY_ALL = 'all';

    /** 나를 불렀을 때(@이름 · @모두 · 내 글에 단 답글)만 울린다. */
    public const NOTIFY_MENTIONS = 'mentions';

    /** 울리지 않는다. 긴급(🚨) 글만 예외. */
    public const NOTIFY_NONE = 'none';

    public const NOTIFY_LEVELS = [self::NOTIFY_ALL, self::NOTIFY_MENTIONS, self::NOTIFY_NONE];

    /**
     * 사람이 고르지 않았을 때의 기본값.
     *
     * 회사방만 "부를 때만" 이다 — 회사 전원이 모인 방이라 가장 시끄럽고, 거기 올라오는
     * 글 대부분은 나에게 할 일을 주지 않는다. 현장·팀·공지·1:1 은 지시가 오가는
     * 방이라 전부 받는 것이 기본이다.
     */
    public function defaultNotifyLevel(): string
    {
        return $this->type === self::TYPE_COMPANY ? self::NOTIFY_MENTIONS : self::NOTIFY_ALL;
    }

    protected $fillable = [
        'company_id',
        'site_id',
        'team_id',
        'type',
        'dm_key',
        'scope',
        'name',
        'description',
        'status',
        'is_read_only',
        'created_by_id',
        'last_message_at',
        'payload',
    ];

    protected function casts(): array
    {
        return [
            'is_read_only' => 'boolean',
            'last_message_at' => 'datetime',
            'payload' => 'array',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(CommunicationRoomMember::class);
    }

    public function listPreferences(): HasMany
    {
        return $this->hasMany(CommunicationRoomListPreference::class);
    }

    public function activeMembers(): HasMany
    {
        return $this->members()->where('status', 'active');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(CommunicationMessage::class)->orderBy('sent_at')->orderBy('id');
    }

    /** Employee list previews never surface legacy assistant cards. */
    public function latestConversationMessage(): HasOne
    {
        return $this->hasOne(CommunicationMessage::class)->ofMany(['sent_at' => 'max', 'id' => 'max'],
            fn ($query) => $query->whereRaw("COALESCE(payload->>'bot', '') != ?", [ChatAssistant::BOT_MARKER]));
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(CommunicationMessage::class)->latestOfMany('sent_at');
    }
}
