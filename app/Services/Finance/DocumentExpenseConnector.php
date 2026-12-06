<?php

namespace App\Services\Finance;

use App\Models\CommunicationMessageFile;
use App\Models\IntelligentDocument;
use App\Models\MobileExpense;
use App\Models\Scopes\JobDataScope;
use App\Models\User;
use App\Models\Vendor;
use App\Support\FinanceChartOfAccounts;
use App\Support\ReceiptFilePayload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * 문서함에 들어온 "돈이 나간 문서"를 재무(경비 원장)로 넘긴다.
 *
 * 영수증·공급사 인보이스·급여 지급 내역을 문서함에 올리면 AI 가 분류·편철까지는
 * 했지만 <b>거기서 끝났다.</b> 문서는 "정리완료" 인데 그 돈은 재무 어디에도 없어서,
 * 같은 내용을 재무 화면에 사람이 다시 입력해야 했다 — 두 번 일하거나, 안 하면
 * 지출이 장부에서 빠졌다.
 *
 * 원인은 문서 분석이 금액을 <b>구조화해서 뽑지 않았다</b>는 것이다. 금액이 key_facts
 * 문장 속에만 있으니 코드가 집어갈 수가 없었다. 그래서 분석 스키마에 money(방향·금액·
 * 수취인·용도·분류)를 추가하고, 분석이 끝나는 지점 한 곳에서 이 커넥터가 돈이 나간
 * 문서(flow=out)를 경비로 등록한다.
 *
 * 원칙(다른 커넥터와 동일):
 *  - 멱등: source_ref("document:{id}")가 같으면 다시 만들지 않는다. 재분석해도 한 건이다.
 *  - 자동 생성 건은 'pending' — 사람이 재무 화면에서 승인해야 장부에 확정된다.
 *    급여처럼 급여 모듈이 이미 원장에 넣는 항목과 겹칠 수 있는데, 둘 다 pending 으로
 *    나란히 보이므로 사람이 하나를 반려하면 된다. 자동으로 합치지 않는 이유는,
 *    어느 쪽이 맞는지 코드가 판단하면 틀렸을 때 지출이 소리 없이 사라지기 때문이다.
 *  - 이미 승인/지급된 건은 절대 덮어쓰지 않는다.
 */
class DocumentExpenseConnector
{
    /**
     * AI 의 분류 힌트 → 계정. 모르는 값은 검토 대기로 — 계정을 지어내지 않는다.
     *
     * 값은 반드시 계정과목 정본(FinanceChartOfAccounts::accounts)에 있는 문구여야 한다.
     * 예전엔 여기 적힌 문구 5개가 정본에 없거나(5601·5900) 다른 계정이었고(fuel→5502 는
     * 안전용품 계정), 그래서 같은 지출이 화면·집계에서 다른 칸으로 갈라졌다.
     */
    private const CATEGORY_MAP = [
        'payroll' => '5101 Gross Wages - Field',
        'materials' => '5201 Job Materials',
        'equipment' => '5401 Equipment Rental',
        'lodging' => '5503 Crew Lodging & Housing',
        'fuel' => '5402 Fuel - Equipment',
        'meals' => '5504 Jobsite Meals',
        'utilities' => '6302 Utilities (SRP/APS/Water)',
    ];

    /** 돈이 나간 문서가 아니면 아무것도 하지 않는다. */
    public function sync(IntelligentDocument $document): void
    {
        DB::transaction(fn () => $this->syncLocked($document));
    }

    private function syncLocked(IntelligentDocument $document): void
    {
        $money = (array) (($document->ai_payload ?? [])['money'] ?? []);
        $flow = strtolower(trim((string) ($money['flow'] ?? '')));
        $amount = is_numeric($money['amount'] ?? null) ? (float) $money['amount'] : 0.0;

        $sourceRef = "document:{$document->id}";
        $existing = MobileExpense::query()->where('source_ref', $sourceRef)->lockForUpdate()->first();

        // A chat photo does not establish who paid. Ask before creating a corporate
        // expense; the reviewed receipt entry below uses the same canonical ledger.
        $explicitReceiptIntake = $document->document_type === 'receipt' && CommunicationMessageFile::query()
            ->where('intelligent_document_id', $document->id)
            ->whereHas('message', fn ($q) => $q->where('payload->receipt_intake', true))->exists();
        if ($document->document_type === 'receipt' && $document->isChatIntake() && ! $existing && ! $explicitReceiptIntake) {
            return;
        }

        // Source identity is not write ownership: a person may register the same receipt
        // with explicitly reviewed values. Reanalysis owns only its own pending rows.
        if ($existing && ($existing->status !== 'pending' || ($existing->ocr_data['source'] ?? null) !== 'document-hub')) {
            return;
        }
        if ($flow !== 'out' || $amount <= 0) {
            $existing?->delete();

            return;
        }

        $payee = trim((string) ($money['payee'] ?? '')) ?: trim((string) $document->sender);
        $purpose = trim((string) ($money['purpose'] ?? ''));
        $account = $this->accountFor($document, $money, $payee);
        $paidOn = (string) ($money['paid_on'] ?? '');
        $currency = strtoupper(trim((string) ($money['currency'] ?? '')));
        $reviewReasons = array_values(array_filter((array) ($money['review_reasons'] ?? []), 'is_string'));
        if ($document->ai_status === 'review_required') {
            $reviewReasons[] = 'AI 판독 확신이 낮아 원본 확인 필요';
        }
        if ($account === FinanceChartOfAccounts::FALLBACK_ACCOUNT) {
            $reviewReasons[] = '계정과목 확인 필요';
        }
        if (! in_array($money['payment_type'] ?? null, ['corporate', 'personal'], true)) {
            $reviewReasons[] = '회사 결제인지 개인 결제인지 확인 필요';
        }
        if ($currency !== 'USD') {
            $reviewReasons[] = '통화·USD 환산 금액 확인 필요';
        }
        $parsedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $paidOn);
        if (! $parsedDate || $parsedDate->format('Y-m-d') !== $paidOn) {
            $reviewReasons[] = '지출 날짜 확인 필요';
        }
        $money['review_reasons'] = array_values(array_unique($reviewReasons));

        $attributes = [
            'company_id' => $document->company_id,
            'vendor_id' => Vendor::matchByName($payee),
            'site_id' => $document->site_id,
            'project_id' => $document->project_id,
            'payment_type' => ($money['payment_type'] ?? null) === 'personal' ? 'personal' : 'corporate',
            'category' => $account,
            'accounting_account' => $account,
            'description' => '[문서함] '.($document->title ?: $document->original_file_name)
                .($payee !== '' ? ' · '.$payee : '')
                .($purpose !== '' ? ' · '.$purpose : '')
                .($currency !== '' && $currency !== 'USD' ? " ({$currency})" : ''),
            'amount' => $amount,
            'expense_date' => $parsedDate && $parsedDate->format('Y-m-d') === $paidOn
                ? $paidOn
                : ($document->document_date?->toDateString() ?? now()->toDateString()),
            'ocr_data' => [
                'source' => 'document-hub',
                'document_id' => $document->id,
                'document_uuid' => $document->uuid,
                'document_type' => $document->document_type,
                'category_hint' => strtolower(trim((string) ($money['category_hint'] ?? ''))),
                // Retain extracted proof for the reviewer; classification is a draft, never approval.
                'receipt_analysis' => array_intersect_key($money, array_flip(['amount', 'currency', 'paid_on', 'payee', 'purpose', 'accounting_account', 'tax', 'subtotal', 'items', 'payment_type', 'review_reasons'])),
                'requires_review' => true,
            ],
        ];

        // 영수증 원본을 경비 줄에 사본으로 붙인다. 파일이 문서함에만 있으면 경비
        // 목록에 사진 버튼이 안 떠서, 승인하는 사람이 근거를 못 보고 승인하게 된다.
        $attributes += $this->receiptCopy($document);

        // 중복 의심 — 같은 영수증이 영수증앱·ERP 로 이미 들어왔을 수 있다. 문서함의
        // 멱등 키(document:{id})는 같은 문서의 재분석만 막지, 입구가 다르면 못 잡는다.
        // 내용(금액·날짜·거래처)으로 대조해 표시만 한다 — 판단은 승인하는 사람이 한다.
        $sentry = app(DuplicateExpenseSentry::class);
        $suspect = $sentry->findSuspect($amount, (string) $attributes['expense_date'], $attributes['vendor_id'] ?? null, $payee, $existing?->id);
        if ($suspect !== null) {
            $attributes['description'] .= $sentry->note($suspect);
        }

        if (! $existing) {
            app(ExpenseRegistrationService::class)->registerPending($attributes + ['source_ref' => $sourceRef]);

            return;
        }

        // Reclassification and site/project/vendor changes must propagate even
        // when the recognized amount and document title stay the same.
        unset($attributes['expense_date']);
        $existing->fill($attributes);
        if ($existing->isDirty()) {
            $existing->save();
        }
    }

    /**
     * 문서 원본을 경비의 영수증 칸(DB 보관)으로 복사한다.
     *
     * DB 에 넣는 이유는 기존 모바일 영수증과 같다 — 배포가 로컬 디스크를 초기화해도
     * 장부의 근거는 남아야 한다. 너무 큰 파일(10MB 초과)은 붙이지 않는다: 장부 근거로
     * 쓰기엔 과하고, 원본은 문서함에 그대로 있다.
     *
     * @return array<string, mixed>
     */
    public function registerChatReceipt(IntelligentDocument $document, User $actor, array $data): MobileExpense
    {
        return DB::transaction(function () use ($document, $actor, $data) {
            $expectedCompany = (int) $document->company_id;
            $expectedSite = (int) $document->site_id;
            $document = IntelligentDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $document->company_id === $expectedCompany && (int) $document->site_id === $expectedSite
                && ! $document->owner_user_id, 409, '자료의 소속이 변경되었습니다. 다시 확인하세요.');
            abort_unless($document->document_type === 'receipt' && in_array($document->ai_status, ['ready', 'review_required'], true), 409, '영수증 분석을 먼저 완료해 주세요.');
            abort_unless($actor->employee?->employment_status === 'active'
                && (int) $actor->employee->company_id === (int) $document->company_id, 403);
            abort_unless($document->access_level !== 'private' && $document->site_id, 422, '공사 현장이 확인된 공용 영수증만 이 경로로 접수합니다.');
            $source = 'document:'.$document->id;
            // Uniqueness belongs to the source, even if another employee's expense is
            // hidden by the caller's job scope. Reveal no amount or details on conflict.
            if ($existing = MobileExpense::withoutGlobalScope(JobDataScope::class)
                ->where('company_id', $document->company_id)->where('source_ref', $source)->first()) {
                abort_unless((int) $existing->employee_id === (int) $actor->employee_id, 409, '이미 등록된 영수증입니다. 기존 정산 기록을 확인하세요.');

                return $existing;
            }
            $copy = $this->receiptCopy($document);
            abort_unless(isset($copy['receipt_file']), 422, '영수증 원본을 확인할 수 없습니다. 10MB 이하 원본을 복원한 뒤 다시 접수하세요.');
            $bytes = ReceiptFilePayload::decode($copy['receipt_file']);
            abort_unless(is_string($bytes) && hash_equals((string) $document->sha256, hash('sha256', $bytes)), 422, '영수증 원본 검증에 실패했습니다. 원본을 복원해 주세요.');
            $money = (array) ($document->ai_payload['money'] ?? []);
            abort_unless(in_array(strtoupper(trim((string) ($money['currency'] ?? ''))), ['', 'USD'], true), 422, '외화 영수증은 환산금액을 정산 담당자에게 확인해 주세요.');
            $payee = trim((string) ($money['payee'] ?? $document->sender));
            $account = $this->accountFor($document, $money, $payee);
            $vendorId = Vendor::matchByName($payee);
            $sentry = app(DuplicateExpenseSentry::class);
            $suspect = $sentry->findSuspect((float) $data['amount'], $data['expense_date'], $vendorId, $payee);

            return app(ExpenseRegistrationService::class)->registerPending([
                'company_id' => $document->company_id, 'site_id' => $document->site_id, 'project_id' => $document->project_id,
                'employee_id' => $actor->employee_id, 'source_ref' => $source, 'payment_type' => $data['payment_type'],
                'vendor_id' => $vendorId, 'category' => $account, 'accounting_account' => $account,
                'amount' => $data['amount'], 'expense_date' => $data['expense_date'],
                'description' => '[채팅 영수증] '.($document->title ?: $document->original_file_name).' · '.$payee.($suspect !== null ? $sentry->note($suspect) : ''),
                'ocr_data' => ['source' => 'chat-reviewed', 'document_id' => $document->id,
                    'receipt_proof_sha256' => $document->sha256, 'confirmed_by' => $actor->id,
                    'confirmed_at' => now()->toIso8601String(), 'confirmed_currency' => 'USD',
                    'suggested_money' => $money, 'confirmed_amount' => $data['amount'], 'confirmed_payment_type' => $data['payment_type']],
                ...$copy,
            ]);
        });
    }

    // Automatic drafts and human-confirmed chat receipts use the same chart rules.
    private function accountFor(IntelligentDocument $document, array $money, string $payee): string
    {
        $selected = trim((string) ($money['accounting_account'] ?? ''));
        if ($selected !== '') {
            return in_array($selected, FinanceChartOfAccounts::accounts(), true)
                ? $selected : FinanceChartOfAccounts::FALLBACK_ACCOUNT;
        }

        $hint = strtolower(trim((string) ($money['category_hint'] ?? '')));
        $purpose = trim((string) ($money['purpose'] ?? ''));

        return self::CATEGORY_MAP[$hint] ?? FinanceChartOfAccounts::normalize($hint, $payee.' '.$purpose.' '.(string) $document->title);
    }

    private function receiptCopy(IntelligentDocument $document): array
    {
        try {
            if (blank($document->file_path) || (int) $document->file_size > 10 * 1024 * 1024) {
                return [];
            }

            $disk = Storage::disk($document->disk ?: (string) config('document-intelligence.disk', 'local'));
            if (! $disk->exists($document->file_path)) {
                return [];
            }

            return [
                'receipt_file' => ReceiptFilePayload::encode((string) $disk->get($document->file_path)),
                'receipt_mime_type' => $document->mime_type ?: 'application/octet-stream',
                'receipt_original_name' => $document->original_file_name ?: 'receipt',
            ];
        } catch (\Throwable) {
            return []; // 사본 실패가 경비 등록을 막으면 안 된다.
        }
    }
}
