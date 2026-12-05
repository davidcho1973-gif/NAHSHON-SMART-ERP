<?php

namespace App\Models;

use App\Services\Finance\ClaimEvidenceService;
use App\Support\JobAccess;
use App\Support\OperationalAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IntelligentDocument extends Model
{
    use HasFactory;

    public function isChatIntake(): bool
    {
        return $this->source === 'chat' || ($this->exists && CommunicationMessageFile::where('intelligent_document_id', $this->id)->exists());
    }

    // PostgreSQL analyzed_at/received_at/reviewed_at are timestamptz, unlike created_at.
    // Include the offset so a Phoenix application and UTC database preserve the same instant.
    protected $dateFormat = 'Y-m-d H:i:sP';

    public const CATEGORY_OPTIONS = [
        'contract' => '계약·상업 (Contract)',
        'correspondence' => '공문·서신 (Correspondence)',
        'rfi_submittal' => 'RFI·Submittal',
        'drawing_spec' => '도면·시방서 (Drawing/Spec)',
        'schedule' => '공정·일정 (Schedule)',
        'quality' => '품질·검사 (Quality)',
        'safety' => '안전·환경 (Safety/EHS)',
        'finance' => '기성·원가·세금 (Finance)',
        'procurement' => '구매·자재 (Procurement)',
        'hr' => '인사·교육·자격 (HR)',
        'closeout' => '준공·인수 (Closeout)',
        'legal' => '법무·클레임 (Legal/Claim)',
        'general' => '일반 문서 (General)',
    ];

    public const TYPE_OPTIONS = [
        'contract' => '계약서',
        'change_order' => 'Change Order',
        'amendment' => '변경계약',
        'notice' => 'Notice / 통지',
        'official_letter' => '공문',
        'email_correspondence' => '이메일·서신',
        'rfi' => 'RFI',
        'submittal' => 'Submittal',
        'transmittal' => 'Transmittal',
        'drawing' => '도면',
        'specification' => '시방서',
        'schedule' => '공정표',
        'daily_report' => '일보',
        'meeting_minutes' => '회의록',
        'inspection' => '검사·검측',
        'ncr' => 'NCR / 부적합보고',
        'safety_plan' => '안전계획',
        'incident_report' => '사고·Near Miss 보고',
        'pay_application' => '기성청구',
        'invoice' => 'Invoice',
        'lien_waiver' => 'Lien Waiver',
        'purchase_order' => 'PO / 발주서',
        'delivery_ticket' => '납품서',
        'certificate' => '인증서·자격증',
        'warranty' => '보증서',
        'closeout_package' => '준공서류',
        'receipt' => '영수증',
        'payroll_record' => '급여 지급 내역',
        'other' => '기타',
    ];

    protected $fillable = [
        'uuid', 'company_id', 'site_id', 'project_id', 'project_contract_id', 'supersedes_document_id',
        'uploaded_by', 'owner_user_id', 'reviewed_by', 'source', 'external_id', 'email_thread_id', 'disk', 'file_path', 'original_file_name',
        'stored_file_name', 'mime_type', 'extension', 'file_size', 'sha256', 'title', 'category',
        'document_type', 'discipline', 'direction', 'document_number', 'revision', 'sender', 'recipients',
        'status', 'confidentiality', 'access_level', 'virtual_path', 'folder_structure', 'tags', 'keywords', 'summary',
        'key_facts', 'extracted_text', 'search_text', 'document_date', 'effective_on', 'expires_on',
        'response_due_on', 'received_at', 'ai_status', 'ai_engine', 'ai_model', 'ai_confidence',
        'ai_payload', 'ai_error', 'analyzed_at', 'reviewed_at', 'mail_archive', 'mail_work_item_id', 'mail_shared_at', 'personal_archive',
    ];

    // A personal storage identity and destination are never part of general document serialization.
    protected $hidden = ['personal_archive'];

    protected static function booted(): void
    {
        static::updating(function (IntelligentDocument $document): void {
            if ($document->getRawOriginal('source') === 'evidence_batch' && $document->isDirty('source')) {
                throw ValidationException::withMessages(['source' => '기성 증빙 접수 원본의 등록 경로는 변경할 수 없습니다.']);
            }
        });
        static::deleting(function (IntelligentDocument $document): void {
            $document->assertEvidenceDeletable();
            if ($preview = $document->evidencePreview()) {
                try {
                    Storage::disk($preview['disk'])->delete($preview['path']);
                } catch (\Throwable $e) {
                    // An optional viewing copy must not leave a row pointing to a
                    // deleted original merely because derivative cleanup failed.
                    report($e);
                }
            }
            if (filled($document->file_path)) {
                Storage::disk($document->disk ?: config('document-intelligence.disk'))->delete($document->file_path);
            }
        });
    }

    /** Check database references before deleting any files or dependent records. */
    public function assertEvidenceDeletable(): void
    {
        if (app(ClaimEvidenceService::class)->sourceIsProtected('document', $this->id)) {
            throw ValidationException::withMessages(['document' => '기성 근거로 연결된 원본 문서는 삭제할 수 없습니다.']);
        }
        if (Schema::hasTable('document_evidence_batch_items')
            && DocumentEvidenceBatchItem::query()->where('document_id', $this->id)->exists()) {
            throw ValidationException::withMessages(['document' => '기성 자료 접수 내역에 포함된 원본 문서는 삭제할 수 없습니다.']);
        }
    }

    /** Server-created derivative only; never follow arbitrary paths from AI metadata. */
    public function evidencePreview(): ?array
    {
        $preview = $this->ai_payload['image_derivative'] ?? null;
        if ($this->source !== 'evidence_batch' || ! str_starts_with((string) $this->mime_type, 'image/')
            || ! is_array($preview) || ! Str::isUuid((string) $this->uuid)
            || ! preg_match('/^[a-f0-9]{64}$/D', (string) $this->sha256)
            || ! preg_match('/^[a-f0-9]{64}$/D', (string) ($preview['derivative_sha256'] ?? ''))
            || ($preview['original_sha256'] ?? null) !== $this->sha256
            || ($preview['disk'] ?? null) !== $this->disk || ($preview['mime'] ?? null) !== 'image/jpeg') {
            return null;
        }
        $path = 'document-intelligence/derivatives/'.$this->uuid.'/'.$preview['derivative_sha256'].'.jpg';
        if (($preview['path'] ?? null) !== $path) {
            return null;
        }

        return ['disk' => $this->disk, 'path' => $path, 'sha256' => $preview['derivative_sha256']];
    }

    public function evidenceReviewVersion(): string
    {
        // PostgreSQL may present the same timestamptz instant in different session
        // timezones. Its representation must not invalidate an unchanged review.
        return hash('sha256', json_encode([$this->sha256, $this->analyzed_at?->getTimestamp(),
            $this->ai_payload['evidence'] ?? null], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    protected function casts(): array
    {
        return [
            'recipients' => 'array',
            'folder_structure' => 'array',
            'tags' => 'array',
            'keywords' => 'array',
            'key_facts' => 'array',
            'ai_payload' => 'array',
            'mail_archive' => 'array',
            'personal_archive' => 'array',
            'mail_shared_at' => 'datetime',
            'file_size' => 'integer',
            'ai_confidence' => 'decimal:2',
            'document_date' => 'date',
            'effective_on' => 'date',
            'expires_on' => 'date',
            'response_due_on' => 'date',
            'received_at' => 'datetime',
            'analyzed_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(ProjectContract::class, 'project_contract_id');
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function emailThread(): BelongsTo
    {
        return $this->belongsTo(EmailThread::class);
    }

    public function actionItems(): HasMany
    {
        return $this->hasMany(DocumentActionItem::class);
    }

    public function isClaimEvidence(): bool
    {
        return in_array($this->source, ['evidence_batch', 'claim_evidence'], true);
    }

    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        // Ownership/membership cannot bypass a revoked site assignment. Null-site
        // legacy records remain in their existing company/private scope, untouched.
        $query->where(fn (Builder $q) => $q->whereNull('site_id')
            ->orWhereIn('site_id', OperationalAccess::siteIds($user)));

        if (! in_array($user->access_role, [
            'super_admin', 'admin', 'hr_manager', 'site_manager', 'safety_manager', 'payroll',
        ], true)) {
            return $query->whereRaw('1 = 0');
        }

        // Personal mailbox originals remain owner-only even for system administrators.
        // Sharing is an explicit state transition, never a side effect of an admin role.
        $query->where(function (Builder $access) use ($user): void {
            $access->whereNull('access_level')
                ->orWhere('access_level', '!=', 'private')
                ->orWhere('owner_user_id', $user->id);
        });

        if (JobAccess::managed($user) && $user->access_role !== 'super_admin') {
            return JobAccess::can($user, 'documents')
                ? $query->where('company_id', $user->allowed_company_id ?: 0)
                : $query->whereRaw('1 = 0');
        }

        if (in_array($user->access_role, ['super_admin', 'admin'], true) || $user->access_scope === 'all_sites') {
            return $query;
        }

        return match ($user->access_scope) {
            'company' => $user->allowed_company_id
                ? $query->where(function (Builder $company) use ($user): void {
                    $company->where('company_id', $user->allowed_company_id)
                        ->orWhere(fn (Builder $private): Builder => $private
                            ->where('access_level', 'private')->where('owner_user_id', $user->id));
                })
                : $query->whereRaw('1 = 0'),
            'site' => $user->allowed_site_id
                ? $query->where(function (Builder $site) use ($user): void {
                    $companyId = Site::query()->whereKey($user->allowed_site_id)->value('company_id');
                    $site->where('site_id', $user->allowed_site_id)
                        ->when($companyId, fn (Builder $global): Builder => $global->orWhere(function (Builder $company) use ($companyId): void {
                            $company->whereNull('site_id')->where('company_id', $companyId);
                        }))
                        ->orWhere(fn (Builder $private): Builder => $private
                            ->where('access_level', 'private')->where('owner_user_id', $user->id));
                })
                : $query->whereRaw('1 = 0'),
            'self' => $query->where('uploaded_by', $user->id),
            default => $query->whereRaw('1 = 0'),
        };
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $query;
        }

        $like = '%'.$term.'%';

        return $query->where(function (Builder $nested) use ($term, $like): void {
            $nested
                ->whereRaw("to_tsvector('simple', coalesce(search_text, '')) @@ plainto_tsquery('simple', ?)", [$term])
                ->orWhere('title', 'ilike', $like)
                ->orWhere('original_file_name', 'ilike', $like)
                ->orWhere('document_number', 'ilike', $like)
                ->orWhere('summary', 'ilike', $like)
                ->orWhereRaw("coalesce(keywords, '[]'::json)::text ILIKE ?", [$like])
                ->orWhereRaw("coalesce(tags, '[]'::json)::text ILIKE ?", [$like]);
        });
    }

    public function displayTitle(): string
    {
        return $this->title ?: $this->original_file_name;
    }
}
