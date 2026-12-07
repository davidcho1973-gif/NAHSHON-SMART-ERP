<?php

namespace App\Services\Hr;

use App\Models\Company;
use App\Models\Employee;
use App\Models\IntelligentDocument;
use App\Models\PersonnelDocumentFact;
use App\Models\UnifiedAlert;
use App\Services\Alerts\UnifiedAlertService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * 서류에서 읽은 인사 사실로 직원 정보의 빈칸을 채운다.
 *
 * 원인: 여권·비자·항공권은 공무부 채팅방·OneDrive·메일로 이미 들어와 AI 가 읽고 있었는데,
 * 읽은 결과가 문서함에만 남고 직원 정보로 흐르지 않았다. 그래서 사람이 같은 값을
 * 직원 등록 화면에 다시 쳤다. 문서 분석이 끝나는 자리에서 바로 직원 정보로 잇는다.
 *
 * 넣는 규칙(오너 결정 2026-12-06):
 *  - 빈칸은 승인 없이 바로 채운다. 어느 문서에서 왔는지 payload.autofill 에 남긴다.
 *  - AI 가 전에 넣은 값은 더 새 문서가 오면 바꾼다(예: 항공권 변경).
 *  - 사람이 넣은 값과 다르면 덮지 않는다. 인사 알림(확인 목록)에 올린다.
 *  - 같은 이름이 둘 이상이면 아무에게도 넣지 않고 알림으로 묻는다.
 *
 * 여권번호·생년월일은 저장하지 않는다 — 출퇴근·급여·비자 관리에 쓰지 않는 값이고,
 * 남겨 두면 유출됐을 때 피해만 커진다. 원본 문서는 문서함에 그대로 있다.
 */
final class PersonnelAutofill
{
    /** 직원 칸 => [서류 사실 키, 한국어 이름, 날짜인가] */
    public const FIELDS = [
        'nationality' => ['nationality', '국적', false],
        'last_name' => ['surname', '영문 성', false],
        'first_name' => ['given_names', '영문 이름', false],
        'visa_type' => ['visa_type', '비자 종류', false],
        'visa_expires_on' => ['visa_expires_on', '비자 만료일', true],
        'arrived_on' => ['arrival_date', '입국일', true],
        'departure_planned_on' => ['departure_date', '출국 예정일', true],
        'arrival_flight' => ['arrival_flight', '입국 항공편', false],
        'departure_flight' => ['departure_flight', '출국 항공편', false],
    ];

    public const KINDS = ['passport', 'visa', 'i94', 'flight_itinerary', 'work_permit'];

    /** 이 이하 확신도의 판독은 넣지 않는다 — 틀린 비자 만료일은 빈칸보다 위험하다. */
    public const MIN_CONFIDENCE = 70;

    public function __construct(private readonly UnifiedAlertService $alerts) {}

    /** 분석이 끝난 문서 한 장에서 사람별 사실을 거둬 직원에게 잇는다. */
    public function harvest(IntelligentDocument $document): int
    {
        $people = data_get($document->ai_payload, 'people');
        if (! is_array($people)) {
            return 0;
        }

        $count = 0;
        foreach (array_slice($people, 0, 20) as $raw) {
            $person = $this->normalize(is_array($raw) ? $raw : []);
            if ($person === null) {
                continue;
            }
            $fact = PersonnelDocumentFact::query()->updateOrCreate(
                ['intelligent_document_id' => $document->id, 'person_name' => $person['name']],
                [
                    'company_id' => $document->company_id,
                    'document_kind' => $person['kind'],
                    'name_keys' => $person['keys'],
                    'facts' => $person['facts'],
                    'confidence' => $person['confidence'],
                ],
            );
            $count++;
            $this->match($fact);
        }

        return $count;
    }

    /** 이름 열쇠로 직원을 찾는다. 한 명이면 그 사람에게 넣는다. */
    public function match(PersonnelDocumentFact $fact): void
    {
        $candidates = $this->employeesFor($fact->company_id)
            ->filter(fn (Employee $e): bool => array_intersect($this->employeeKeys($e), (array) $fact->name_keys) !== []);

        if ($candidates->count() === 1) {
            $employee = $candidates->first();
            $fact->update(['employee_id' => $employee->id, 'match_status' => PersonnelDocumentFact::MATCHED]);
            $this->apply($employee);

            return;
        }

        if ($candidates->count() > 1) {
            $fact->update(['employee_id' => null, 'match_status' => PersonnelDocumentFact::AMBIGUOUS]);
            $this->emit("hr-autofill-ambiguous:{$fact->id}", $fact->company_id, null, [
                'severity' => 'warning',
                'title' => "서류의 이름이 여러 직원과 겹칩니다: {$fact->person_name}",
                'content' => "{$fact->person_name} 님의 ".$this->kindLabel($fact->document_kind).'을(를) 읽었지만 같은 이름의 직원이 '
                    .$candidates->count().'명입니다('.$candidates->pluck('name')->implode(', ').'). 어느 분의 서류인지 정해 주시면 빈칸을 채웁니다.',
                'action_url' => '/document-hub?document='.$fact->intelligent_document_id,
            ]);

            return;
        }

        $fact->update(['employee_id' => null, 'match_status' => PersonnelDocumentFact::WAITING]);
    }

    /**
     * 이 직원에게 연결된(또는 이름이 맞는 대기 중인) 서류 사실로 빈칸을 채운다.
     *
     * @return array<int, string> 채운 칸
     */
    public function apply(Employee $employee): array
    {
        // 이름 대조용으로 칸 몇 개만 읽어 온 모델이 올 수 있다 — 빈칸 판단은 전체 행으로 한다.
        $employee = Employee::query()->withoutGlobalScopes()->find($employee->id) ?? $employee;
        $this->adoptWaitingFacts($employee);

        $facts = PersonnelDocumentFact::query()->withoutGlobalScopes()
            ->with('document:id,original_file_name,document_date,analyzed_at')
            ->where('employee_id', $employee->id)
            ->where('confidence', '>=', self::MIN_CONFIDENCE)
            ->get()
            // 오래된 서류 → 새 서류 순서. 뒤의 값이 이긴다(새 항공권이 옛 항공권을 대신한다).
            ->sortBy(fn (PersonnelDocumentFact $f): string => substr((string) ($f->document?->document_date ?? '0000'), 0, 10)
                .'|'.$f->created_at?->toISOString().'|'.str_pad((string) $f->id, 10, '0', STR_PAD_LEFT));

        $proposed = [];
        foreach ($facts as $fact) {
            foreach (self::FIELDS as $column => [$key]) {
                $value = $fact->facts[$key] ?? null;
                if ($value !== null && $value !== '') {
                    $proposed[$column] = ['value' => $value, 'fact' => $fact];
                }
            }
        }

        $payload = is_array($employee->payload) ? $employee->payload : [];
        $marks = is_array($payload['autofill'] ?? null) ? $payload['autofill'] : [];
        $filled = [];
        foreach ($proposed as $column => ['value' => $value, 'fact' => $fact]) {
            $current = $this->current($employee, $column);
            if ($current === (string) $value) {
                // 사람이 서류 값으로 고쳤으면 그 칸의 «다릅니다» 알림도 닫는다.
                UnifiedAlert::query()->withoutGlobalScopes()
                    ->where('fingerprint', "hr-autofill-conflict:{$employee->id}:{$column}")
                    ->where('status', '!=', 'completed')
                    ->update(['status' => 'completed', 'resolved_at' => now()]);

                continue;
            }
            $aiOwned = isset($marks[$column]);
            if ($current !== '' && ! $aiOwned) {
                $this->conflict($employee, $column, $current, (string) $value, $fact);

                continue;
            }
            $employee->{$column} = $value;
            $marks[$column] = [
                'document_id' => $fact->intelligent_document_id,
                'file' => $fact->document?->original_file_name,
                'kind' => $fact->document_kind,
                'at' => now()->toISOString(),
            ];
            $filled[] = $column;
        }

        if ($filled !== []) {
            $payload['autofill'] = $marks;
            $employee->payload = $payload;
            $employee->save();
            PersonnelDocumentFact::query()->withoutGlobalScopes()->where('employee_id', $employee->id)
                ->whereNull('applied_at')->update(['applied_at' => now()]);
        }

        return $filled;
    }

    /**
     * 직원 등록 화면에서 이름을 친 순간 미리 채울 값.
     *
     * @return array{found: bool, values: array<string, string>, sources: array<int, array<string, mixed>>, ambiguous: bool}
     */
    public function lookup(string $name, ?int $companyId, ?string $first = null, ?string $last = null): array
    {
        $keys = $this->keysFromNames([$name, trim((string) $last.' '.(string) $first), trim((string) $first.' '.(string) $last)]);
        if ($keys === []) {
            return ['found' => false, 'values' => [], 'sources' => [], 'ambiguous' => false];
        }

        $facts = PersonnelDocumentFact::query()
            ->with('document:id,original_file_name,document_date')
            ->when($companyId, fn ($q) => $q->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id')))
            ->where('confidence', '>=', self::MIN_CONFIDENCE)
            ->latest('id')->limit(200)->get()
            ->filter(fn (PersonnelDocumentFact $f): bool => array_intersect($keys, (array) $f->name_keys) !== [])
            ->sortBy('id');

        $values = [];
        $sources = [];
        foreach ($facts as $fact) {
            foreach (self::FIELDS as $column => [$key]) {
                if (filled($fact->facts[$key] ?? null)) {
                    $values[$column] = (string) $fact->facts[$key];
                }
            }
            $sources[$fact->intelligent_document_id] = [
                'documentId' => $fact->intelligent_document_id,
                'file' => $fact->document?->original_file_name,
                'kind' => $this->kindLabel($fact->document_kind),
            ];
        }

        return [
            'found' => $values !== [],
            'values' => $values,
            'sources' => array_values($sources),
            // 서류 속 사람이 여럿으로 갈리면 화면이 단정하지 않게 알린다.
            'ambiguous' => $facts->pluck('person_name')->unique()->count() > 1,
        ];
    }

    /** 화면이 서류 값으로 미리 채운 칸 — 사람이 손대지 않았으면 AI 출처로 표시한다. */
    public function markPrefilled(Employee $employee, array $columns, array $sourceDocumentIds): void
    {
        $columns = array_values(array_intersect($columns, array_keys(self::FIELDS)));
        if ($columns === []) {
            return;
        }
        $payload = is_array($employee->payload) ? $employee->payload : [];
        $marks = is_array($payload['autofill'] ?? null) ? $payload['autofill'] : [];
        $doc = (int) ($sourceDocumentIds[0] ?? 0) ?: null;
        foreach ($columns as $column) {
            if ($this->current($employee, $column) !== '') {
                $marks[$column] = ['document_id' => $doc, 'kind' => 'prefill', 'at' => now()->toISOString()];
            }
        }
        $payload['autofill'] = $marks;
        $employee->payload = $payload;
        $employee->saveQuietly();
    }

    /** 사람이 값을 바꾼 칸은 이제 사람 값이다 — AI 가 다시 덮지 않도록 표시를 뗀다. */
    public function forgetChangedByHuman(Employee $employee, array $before): void
    {
        $payload = is_array($employee->payload) ? $employee->payload : [];
        $marks = is_array($payload['autofill'] ?? null) ? $payload['autofill'] : [];
        $changed = false;
        foreach (array_keys($marks) as $column) {
            if (array_key_exists($column, $before) && $before[$column] !== $this->current($employee, $column)) {
                unset($marks[$column]);
                $changed = true;
            }
        }
        if ($changed) {
            $payload['autofill'] = $marks;
            $employee->payload = $payload;
            $employee->saveQuietly();
        }
    }

    /** @return array<string, string> 지금 값(비교용 문자열) */
    public function snapshot(Employee $employee): array
    {
        $out = [];
        foreach (array_keys(self::FIELDS) as $column) {
            $out[$column] = $this->current($employee, $column);
        }

        return $out;
    }

    /**
     * 매시간 점검 — 한 번 보고 끝내지 않는다.
     *
     * 1) 분석은 끝났는데 아직 거두지 않은 서류를 거둔다.
     * 2) 기다리던 사실을 새로 등록된 직원에게 잇는다.
     * 3) 이 기능 전에 분석된 여권·비자·항공권처럼 보이는 문서를 다시 읽힌다(회당 제한).
     * 4) 그래도 비어 있는 사람을 회사별 알림 하나로 알린다. 다 채워지면 알림을 닫는다.
     *
     * @return array<string, int>
     */
    public function sweep(int $reanalyzeLimit = 10): array
    {
        $stats = ['harvested' => 0, 'filled' => 0, 'reanalysis' => 0, 'missing' => 0];

        IntelligentDocument::query()->withoutGlobalScopes()
            ->whereIn('ai_status', ['ready', 'review_required'])
            ->whereNotNull('ai_payload->people')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('personnel_document_facts')
                ->whereColumn('personnel_document_facts.intelligent_document_id', 'intelligent_documents.id'))
            ->orderBy('id')->limit(200)->get()
            ->each(function (IntelligentDocument $doc) use (&$stats): void {
                $stats['harvested'] += $this->harvest($doc);
            });

        PersonnelDocumentFact::query()->withoutGlobalScopes()
            ->whereIn('match_status', [PersonnelDocumentFact::WAITING, PersonnelDocumentFact::MATCHED])
            ->orderBy('id')->get()
            ->each(function (PersonnelDocumentFact $fact) use (&$stats): void {
                if ($fact->match_status === PersonnelDocumentFact::WAITING) {
                    $this->match($fact);
                } elseif ($fact->employee_id && ($employee = Employee::query()->withoutGlobalScopes()->find($fact->employee_id))) {
                    $stats['filled'] += count($this->apply($employee));
                }
            });

        $stats['reanalysis'] = $this->requestReanalysisOfOldPersonalDocuments($reanalyzeLimit);
        $stats['missing'] = $this->alertMissing();

        return $stats;
    }

    private function requestReanalysisOfOldPersonalDocuments(int $limit): int
    {
        if ($limit <= 0) {
            return 0;
        }
        $pattern = '(passport|visa|i-?94|itinerary|e-?ticket|boarding|여권|비자|사증|항공권|탑승권|입국|출국)';
        $docs = IntelligentDocument::query()->withoutGlobalScopes()
            ->whereIn('ai_status', ['ready', 'review_required'])
            ->whereNull('ai_payload->people')
            ->whereNull('ai_payload->personnel_reanalysis_requested_at')
            ->where(fn ($q) => $q->whereRaw('original_file_name ~* ?', [$pattern])
                ->orWhereRaw('coalesce(title, \'\') ~* ?', [$pattern])
                ->orWhere('category', 'hr'))
            ->orderByDesc('id')->limit($limit)->get();

        $n = 0;
        foreach ($docs as $doc) {
            $payload = (array) $doc->ai_payload;
            $payload['personnel_reanalysis_requested_at'] = now()->toISOString();
            $doc->forceFill(['ai_payload' => $payload])->saveQuietly();
            if (\App\Jobs\AnalyzeIntelligentDocumentJob::requestReanalysis($doc->id)) {
                $n++;
            }
        }

        return $n;
    }

    /** 외국 국적 재직자 중 비자·입국일이 비어 있는 사람 — 회사마다 알림 한 개. */
    private function alertMissing(): int
    {
        $total = 0;
        $companies = Company::query()->withoutGlobalScopes()->where('company_type', Company::TYPE_OWN)->get(['id', 'name']);
        foreach ($companies as $company) {
            $missing = Employee::query()->withoutGlobalScopes()
                ->where('company_id', $company->id)->where('employment_status', 'active')
                ->whereNotNull('nationality')
                ->whereRaw("lower(nationality) not in ('us', 'usa', 'united states', 'united states of america', '미국', 'american')")
                ->where(fn ($q) => $q->whereNull('visa_type')->orWhereNull('visa_expires_on')->orWhereNull('arrived_on'))
                ->orderBy('name')->get(['id', 'name', 'visa_type', 'visa_expires_on', 'arrived_on']);
            $fingerprint = "hr-autofill-missing:{$company->id}";
            if ($missing->isEmpty()) {
                UnifiedAlert::query()->withoutGlobalScopes()->where('fingerprint', $fingerprint)
                    ->where('status', '!=', 'completed')
                    ->update(['status' => 'completed', 'resolved_at' => now()]);

                continue;
            }
            $total += $missing->count();
            $names = $missing->take(15)->map(function (Employee $e): string {
                $gaps = array_keys(array_filter([
                    '비자 종류' => blank($e->visa_type), '비자 만료' => blank($e->visa_expires_on), '입국일' => blank($e->arrived_on),
                ]));

                return $e->name.'('.implode('·', $gaps).')';
            })->implode(', ');
            $this->emit($fingerprint, $company->id, null, [
                'severity' => 'normal',
                'title' => "비자·입국 정보 빈칸 {$missing->count()}명 — 근거 서류를 찾는 중",
                'content' => "{$names}".($missing->count() > 15 ? ' 외' : '')
                    .'. 매시간 채팅방·OneDrive·메일로 들어온 서류를 다시 확인합니다. 여권·비자·I-94·항공권을 공무부 채팅방이나 OneDrive 인사서류 폴더에 올리면 자동으로 채워집니다.',
                'action_url' => '/?view=employee-admin',
            ]);
        }

        return $total;
    }

    private function conflict(Employee $employee, string $column, string $current, string $value, PersonnelDocumentFact $fact): void
    {
        $label = self::FIELDS[$column][1];
        $this->emit("hr-autofill-conflict:{$employee->id}:{$column}", $employee->company_id, $employee, [
            'severity' => in_array($column, ['visa_expires_on', 'departure_planned_on'], true) ? 'high' : 'warning',
            'title' => "{$employee->name} — {$label}가 서류와 다릅니다",
            'content' => "입력된 값: {$current} / 서류(".($fact->document?->original_file_name ?: $this->kindLabel($fact->document_kind))."): {$value}. "
                .'사람이 넣은 값이라 덮지 않았습니다. 맞는 값으로 직원 정보를 고쳐 주세요.',
            'action_url' => '/document-hub?document='.$fact->intelligent_document_id,
        ]);
    }

    private function emit(string $fingerprint, ?int $companyId, ?Employee $employee, array $data): void
    {
        try {
            $this->alerts->emit($fingerprint, $data + [
                'company_id' => $companyId,
                'site_id' => $employee?->site_id,
                'employee_id' => $employee?->id,
                'source_module' => 'HR',
                'source_type' => Employee::class,
                'source_id' => $employee ? (string) $employee->id : null,
                'event_type' => 'personnel_autofill',
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function adoptWaitingFacts(Employee $employee): void
    {
        $keys = $this->employeeKeys($employee);
        if ($keys === []) {
            return;
        }
        PersonnelDocumentFact::query()->withoutGlobalScopes()
            ->where('match_status', PersonnelDocumentFact::WAITING)
            ->where(fn ($q) => $q->whereNull('company_id')->orWhere('company_id', $employee->company_id))
            ->get()
            ->filter(fn (PersonnelDocumentFact $f): bool => array_intersect($keys, (array) $f->name_keys) !== [])
            ->each(function (PersonnelDocumentFact $f) use ($employee): void {
                // 대기 사실이 이 사람 말고 다른 사람과도 맞으면 넣지 않는다.
                $others = $this->employeesFor($f->company_id)
                    ->filter(fn (Employee $e): bool => $e->id !== $employee->id
                        && array_intersect($this->employeeKeys($e), (array) $f->name_keys) !== []);
                $f->update($others->isEmpty()
                    ? ['employee_id' => $employee->id, 'match_status' => PersonnelDocumentFact::MATCHED]
                    : ['match_status' => PersonnelDocumentFact::AMBIGUOUS]);
            });
    }

    /** @return Collection<int, Employee> */
    private function employeesFor(?int $companyId): Collection
    {
        return Employee::query()->withoutGlobalScopes()
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->where('employment_status', '!=', 'terminated')
            ->get(['id', 'company_id', 'site_id', 'name', 'first_name', 'last_name', 'payload']);
    }

    private function current(Employee $employee, string $column): string
    {
        $v = $employee->{$column};

        return $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : trim((string) $v);
    }

    /** AI 응답을 믿지 않고 다시 고른다 — 모양이 틀리면 버린다. */
    private function normalize(array $raw): ?array
    {
        $kind = strtolower(trim((string) ($raw['document_kind'] ?? '')));
        if (! in_array($kind, self::KINDS, true)) {
            return null;
        }
        $text = fn (string $k, int $max = 120): string => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($raw[$k] ?? '')) ?? ''), 0, $max);
        $surname = $text('surname');
        $given = $text('given_names');
        $native = $text('native_name');
        $full = $text('full_name') ?: trim($surname.' '.$given);
        $name = $native !== '' ? $native : $full;
        if ($name === '') {
            return null;
        }
        $keys = $this->keysFromNames([$full, trim($surname.' '.$given), trim($given.' '.$surname), $native]);
        if ($surname !== '' && $given !== '') {
            $keys[] = 'S:'.$this->latin($surname).'|'.str_replace(' ', '', $this->latin($given));
        }
        $keys = array_values(array_unique(array_filter($keys)));
        if ($keys === []) {
            return null;
        }

        $date = function (string $k) use ($raw): ?string {
            $v = trim((string) ($raw[$k] ?? ''));
            if ($v === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                return null;
            }
            try {
                $d = Carbon::createFromFormat('Y-m-d', $v);

                return $d && $d->format('Y-m-d') === $v ? $v : null;
            } catch (\Throwable) {
                return null;
            }
        };

        $facts = array_filter([
            'nationality' => $text('nationality', 80) ?: null,
            'surname' => $surname !== '' ? mb_convert_case($surname, MB_CASE_TITLE) : null,
            'given_names' => $given !== '' ? mb_convert_case($given, MB_CASE_TITLE) : null,
            'native_name' => $native ?: null,
            'visa_type' => $text('visa_type', 60) ?: null,
            'visa_expires_on' => $date('visa_expires_on'),
            'arrival_date' => $date('arrival_date'),
            'departure_date' => $date('departure_date'),
            'arrival_flight' => $text('arrival_flight', 60) ?: null,
            'departure_flight' => $text('departure_flight', 60) ?: null,
        ], fn ($v) => $v !== null && $v !== '');
        if ($facts === []) {
            return null;
        }
        $confidence = is_numeric($raw['confidence'] ?? null) ? max(0, min(100, (float) $raw['confidence'])) : 0;

        return ['kind' => $kind, 'name' => mb_substr($name, 0, 250), 'keys' => $keys, 'facts' => $facts, 'confidence' => $confidence];
    }

    /** @return array<int, string> */
    private function employeeKeys(Employee $employee): array
    {
        $keys = $this->keysFromNames([
            (string) $employee->name,
            trim((string) $employee->last_name.' '.(string) $employee->first_name),
        ]);
        if (filled($employee->last_name) && filled($employee->first_name)) {
            $keys[] = 'S:'.$this->latin((string) $employee->last_name).'|'.str_replace(' ', '', $this->latin((string) $employee->first_name));
        }
        // «Kim Chul Soo» 처럼 띄어 쓴 이름 — 어느 낱말이 성인지 모르니 낱말마다 성으로 놓아 본다.
        $tokens = array_values(array_filter(explode(' ', $this->latin((string) $employee->name))));
        if (count($tokens) >= 2 && count($tokens) <= 4) {
            foreach ($tokens as $i => $surname) {
                $rest = $tokens;
                unset($rest[$i]);
                $keys[] = 'S:'.$surname.'|'.implode('', $rest);
            }
        }

        return array_values(array_unique(array_filter($keys)));
    }

    /**
     * 이름 열쇠 — 라틴 이름은 낱말을 정렬해 순서 차이(KIM CHULSOO / CHULSOO KIM)를 없애고,
     * 한글 이름은 띄어쓰기를 없앤다.
     *
     * @param  array<int, string|null>  $names
     * @return array<int, string>
     */
    private function keysFromNames(array $names): array
    {
        $keys = [];
        foreach ($names as $name) {
            $name = trim((string) $name);
            if ($name === '') {
                continue;
            }
            $hangul = preg_replace('/[^\x{AC00}-\x{D7A3}]/u', '', $name) ?? '';
            if (mb_strlen($hangul) >= 2) {
                $keys[] = 'K:'.$hangul;
            }
            $tokens = array_values(array_filter(explode(' ', $this->latin($name))));
            if (count($tokens) >= 2) {
                sort($tokens);
                $keys[] = 'L:'.implode(' ', $tokens);
            }
        }

        return array_values(array_unique($keys));
    }

    private function latin(string $value): string
    {
        $ascii = strtoupper(\Illuminate\Support\Str::ascii($value));

        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Z ]/', ' ', str_replace(['-', "'"], '', $ascii)) ?? '') ?? '');
    }

    private function kindLabel(?string $kind): string
    {
        return [
            'passport' => '여권', 'visa' => '비자', 'i94' => 'I-94', 'flight_itinerary' => '항공권', 'work_permit' => '취업허가',
        ][$kind] ?? '서류';
    }
}
