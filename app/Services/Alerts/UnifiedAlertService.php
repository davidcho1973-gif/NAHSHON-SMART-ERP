<?php

namespace App\Services\Alerts;

use App\Models\DocumentActionItem;
use App\Models\Employee;
use App\Models\Equipment;
use App\Models\MemberDocument;
use App\Models\Project;
use App\Models\ProjectContract;
use App\Models\ProjectContractDocument;
use App\Models\SafetyWorkIssue;
use App\Models\Site;
use App\Models\UnifiedAlert;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class UnifiedAlertService
{
    /** 수집기가 이번 회차에 다시 확인한 지문 — 여기 없는 지문은 조건이 풀린 것이다. */
    private array $seen = [];

    /** 이번 회차에 원장을 끝까지 훑은 수집기의 지문 접두어. */
    private array $scanned = [];

    /** @param array<string, mixed> $data */
    public function emit(string $fingerprint, array $data): UnifiedAlert
    {
        $this->seen[$fingerprint] = true;
        $alert = UnifiedAlert::query()->firstOrNew(['fingerprint' => $fingerprint]);

        if (! $alert->exists) {
            $alert->alert_code = $this->nextAlertCode();
            $alert->status = (string) ($data['status'] ?? 'unresolved');
            $alert->occurred_at = $data['occurred_at'] ?? now();
        } elseif ($alert->status === 'completed' && ! empty(($alert->metadata ?? [])['auto_resolved'])) {
            // 조건이 풀려 자동으로 닫혔던 알림이 다시 감지됐다 — 사람이 닫은 게 아니므로 다시 연다.
            $meta = (array) $alert->metadata;
            unset($meta['auto_resolved'], $meta['auto_resolved_at']);
            $alert->metadata = $meta;
            $alert->status = 'unresolved';
            $alert->resolved_at = null;
        }

        $alert->fill([
            ...$data,
            'last_detected_at' => now(),
        ]);
        $alert->save();

        return $alert;
    }

    /** @return array<int, array<string, mixed>> */
    public function forUser(User $user, string $siteScope = 'ALL', string $filter = 'all'): array
    {
        if (! Schema::hasTable('unified_alerts')) {
            return [];
        }

        $this->refreshKnownModules();
        Cache::put(self::REFRESH_KEY, true, self::REFRESH_SECONDS);

        $query = UnifiedAlert::query()
            ->visibleTo($user)
            ->orderByRaw("CASE status WHEN 'unresolved' THEN 0 WHEN 'in_progress' THEN 1 ELSE 2 END")
            ->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END")
            ->orderByDesc('occurred_at');

        if ($siteScope !== '' && strtoupper($siteScope) !== 'ALL') {
            $siteIds = Site::query()->where('code', $siteScope)->pluck('id');
            $query->where(function (Builder $siteQuery) use ($siteIds): void {
                $siteQuery->whereNull('site_id')->orWhereIn('site_id', $siteIds);
            });
        }

        if ($filter !== '' && strtolower($filter) !== 'all') {
            $query->where('source_module', strtoupper($filter));
        }

        $sites = Site::query()->pluck('code', 'id');

        return $query->limit(500)->get()->map(fn (UnifiedAlert $alert): array => $this->toApi($alert, $sites->all()))->all();
    }

    /** @return array{success: bool, alert?: array<string, mixed>, error?: string} */
    public function updateStatus(User $user, string $identifier, string $status): array
    {
        $normalized = match ($status) {
            '완료', 'completed', 'done' => 'completed',
            '처리중', 'in_progress' => 'in_progress',
            '무시', 'ignored' => 'ignored',
            default => 'unresolved',
        };

        $alert = UnifiedAlert::query()
            ->visibleTo($user)
            ->where(function (Builder $query) use ($identifier): void {
                $query->where('alert_code', $identifier);
                if (ctype_digit($identifier)) {
                    $query->orWhereKey((int) $identifier);
                }
            })
            ->first();

        if (! $alert) {
            return ['success' => false, 'error' => '알림을 찾을 수 없거나 접근 권한이 없습니다.'];
        }

        $alert->update([
            'status' => $normalized,
            'resolved_at' => in_array($normalized, ['completed', 'ignored'], true) ? now() : null,
        ]);

        if ($alert->source_type === DocumentActionItem::class && ctype_digit((string) $alert->source_id)) {
            DocumentActionItem::query()->whereKey((int) $alert->source_id)->update([
                'status' => $normalized === 'completed' ? 'completed' : ($normalized === 'ignored' ? 'ignored' : $normalized),
                'completed_at' => $normalized === 'completed' ? now() : null,
            ]);
        }

        return ['success' => true, 'alert' => $this->toApi($alert->fresh(), [])];
    }

    private const REFRESH_KEY = 'unified-alerts:refreshed';

    private const REFRESH_SECONDS = 60;

    /**
     * 대시보드 "즉시조치·주의" 는 알림 센터와 같은 원장(unified_alerts)을 읽는다.
     *
     * 원인(2026-12-06 운영 점검): 대시보드는 자체 규칙으로 계산해 즉시조치 0건, 알림
     * 센터는 같은 순간 미처리 긴급 362건 — "긴급" 의 정의가 두 벌이었다. 이제 긴급의
     * 원본은 원장 하나이고, 대시보드는 그 미처리분을 현장·권한 범위로 잘라 보여 준다.
     *
     * @return array{critical: list<array<string, mixed>>, warning: list<array<string, mixed>>, counts: array{critical: int, warning: int}}
     */
    public function openTriage(?User $user, ?int $siteId = null, int $limit = 8): array
    {
        $empty = ['critical' => [], 'warning' => [], 'counts' => ['critical' => 0, 'warning' => 0]];
        if (! $user || ! Schema::hasTable('unified_alerts')) {
            return $empty;
        }

        // 알림 센터를 방금 열었다면 그 수집 결과를 그대로 쓴다(1분).
        if (Cache::add(self::REFRESH_KEY, true, self::REFRESH_SECONDS)) {
            $this->refreshKnownModules();
        }

        $base = fn () => UnifiedAlert::query()
            ->visibleTo($user)
            ->whereIn('status', ['unresolved', 'in_progress'])
            ->when($siteId, fn (Builder $q) => $q->where(fn (Builder $s) => $s->whereNull('site_id')->orWhere('site_id', $siteId)));

        $result = $empty;
        foreach (['critical', 'warning'] as $severity) {
            $result['counts'][$severity] = $base()->where('severity', $severity)->count();
            $result[$severity] = $base()->where('severity', $severity)
                ->orderByRaw('CASE WHEN due_at IS NULL THEN 1 ELSE 0 END')->orderBy('due_at')
                ->orderByDesc('occurred_at')->limit($limit)->get()
                ->map(fn (UnifiedAlert $a): array => [
                    'id' => $a->alert_code,
                    'module' => self::MODULE_LABELS[$a->source_module] ?? (string) $a->source_module,
                    'title' => (string) $a->title,
                    'detail' => Str::limit(trim(strtok((string) $a->content, "\n") ?: ''), 120),
                    'actionUrl' => $a->action_url,
                ])->all();
        }

        return $result;
    }

    private const MODULE_LABELS = [
        'SAFETY' => '안전', 'PROC' => '조달', 'DOC' => '서류', 'HR' => '인사', 'CONTRACT' => '계약',
        'FIN' => '재무', 'INV' => '장비', 'WBS' => '공정', 'OPS' => '운영', 'PAYROLL' => '급여', 'ATT' => '출퇴근',
    ];

    public function refreshKnownModules(): void
    {
        $this->seen = [];
        $this->scanned = [];

        $this->refreshDocumentActions();
        $this->refreshContracts();
        $this->refreshHrExpiries();
        $this->refreshEquipment();
        $this->refreshProjectNotices();
        $this->refreshSafetyIssues();
        // 재무·조달은 알림 6갈래 어디에도 한 줄을 안 넣던 발원지 0곳이었다(연계 점검).
        $this->refreshFinance();
        $this->refreshProcurement();
        // 대시보드가 혼자 계산하던 신호 — 이제 원장에 올라와 알림 센터에도 보인다.
        $this->refreshIntegratedDocuments();
        $this->refreshWorkPlan();

        $this->closeCleared();
    }

    /** 이 접두어의 지문은 이번 회차에 원천을 끝까지 훑었다(조건 해소 판정 대상). */
    private function scanned(string ...$prefixes): void
    {
        array_push($this->scanned, ...$prefixes);
    }

    /**
     * 원인(2026-12-06): 수집기는 알림을 만들기만 하고 닫지 않았다. 입고된 자재, 갱신된
     * 서류(만료일이 바뀌면 지문이 바뀐다), 조치완료된 안전 이슈의 알림이 영원히 "미처리
     * 긴급" 으로 남아 알림 센터에 쌓였다. 수집기가 원천을 다 훑었는데 다시 감지되지 않은
     * 미처리 알림은 조건이 풀린 것이므로 자동 완료한다. 수집기가 만들지 않은 알림
     * (발송 실패·퇴사자 자산 회수 등 사건 알림)은 손대지 않는다.
     */
    private function closeCleared(): void
    {
        if ($this->scanned === []) {
            return;
        }

        UnifiedAlert::query()
            ->whereIn('status', ['unresolved', 'in_progress'])
            ->where(function (Builder $q): void {
                foreach (array_unique($this->scanned) as $prefix) {
                    $q->orWhere('fingerprint', 'like', addcslashes($prefix, '%_\\').'%');
                }
            })
            ->lazyById(200)
            ->reject(fn (UnifiedAlert $a): bool => isset($this->seen[$a->fingerprint]))
            ->each(function (UnifiedAlert $a): void {
                $a->update([
                    'status' => 'completed',
                    'resolved_at' => now(),
                    'metadata' => [...(array) $a->metadata, 'auto_resolved' => true, 'auto_resolved_at' => now()->toIso8601String()],
                ]);
            });
    }

    /**
     * 재무 발원 — 기성 미수 초과·과청구·승인 대기 적체.
     * 화면을 열어야 보이는 숫자는 사건이 아니다. 여기 실려야 아침에 눈에 띈다.
     */
    private function refreshFinance(): void
    {
        if (Schema::hasTable('pay_applications')) {
            $this->scanned('billing-overdue:');
            \App\Models\PayApplication::query()
                ->whereIn('status', ['approved'])
                ->with(['receipts', 'contract:id,title,payment_terms'])
                ->get()
                ->each(function (\App\Models\PayApplication $app): void {
                    $expected = (float) ($app->approved_amount ?? $app->amount_due);
                    $outstanding = \App\Services\Finance\BillingCalculator::outstanding($expected, $app->receipts->all());
                    if ($outstanding <= 0) {
                        return;
                    }
                    $netDays = \App\Services\Finance\BillingCalculator::parseNetDays($app->contract?->payment_terms)
                        ?? \App\Services\Finance\BillingCalculator::DEFAULT_NET_DAYS;
                    $due = $app->due_on ?? $app->period_end?->copy()->addDays($netDays);
                    if ($due === null || $due->gte(today())) {
                        return;
                    }
                    $days = (int) $due->diffInDays(today());
                    $this->emit('billing-overdue:'.$app->id, [
                        'company_id' => $app->company_id,
                        'site_id' => $app->site_id,
                        'project_id' => $app->project_id,
                        'source_module' => 'FIN',
                        'source_type' => \App\Models\PayApplication::class,
                        'source_id' => (string) $app->id,
                        'event_type' => 'billing_overdue',
                        'severity' => $days >= 30 ? 'critical' : 'warning',
                        'title' => '기성 미수: '.($app->contract?->title ?: ('회차 #'.$app->application_no)),
                        'content' => sprintf('지급 기일이 %d일 지났는데 $%s 이 미수입니다. 수금을 확인하세요.', $days, number_format($outstanding, 2)),
                        'action_url' => '/admin/billing',
                        'due_at' => $due->endOfDay(),
                    ]);
                });
        }

        if (Schema::hasTable('mobile_expenses')) {
            $this->scanned('expense-approval-backlog');
            $stale = \App\Models\MobileExpense::query()
                ->where('status', 'pending')
                ->where('created_at', '<=', now()->subDays(7))
                ->selectRaw('count(*) as cnt, coalesce(sum(amount),0) as total')
                ->first();
            if ($stale && (int) $stale->cnt > 0) {
                $this->emit('expense-approval-backlog', [
                    'source_module' => 'FIN',
                    'source_type' => \App\Models\MobileExpense::class,
                    'source_id' => 'backlog',
                    'event_type' => 'expense_backlog',
                    'severity' => 'warning',
                    'title' => '경비 승인 대기 적체: '.$stale->cnt.'건',
                    'content' => sprintf('7일 넘게 승인 대기 중인 경비가 %d건, $%s 입니다. 승인 전에는 누적 지출·잔액에 안 잡힙니다.',
                        (int) $stale->cnt, number_format((float) $stale->total, 2)),
                    'action_url' => '/admin/finance',
                ]);
            }
        }
    }

    /**
     * 조달 발원 — ETA 가 지났는데 입고가 안 된 발주. 후속 공정(need-by)이 물려 있어
     * 하루 늦으면 준공이 같이 밀린다(CPM 엔진이 그 전파를 계산한다).
     */
    private function refreshProcurement(): void
    {
        if (! Schema::hasTable('procurement_items')) {
            return;
        }
        $this->scanned('procurement-late:', 'procurement-cpm:');

        \App\Models\ProcurementItem::query()
            ->where('status', '!=', '입고완료')
            ->whereNotNull('eta')
            ->where('eta', '<', today())
            ->get()
            ->each(function (\App\Models\ProcurementItem $po): void {
                $days = (int) $po->eta->diffInDays(today());
                $this->emit('procurement-late:'.$po->id.':'.$po->eta->toDateString(), [
                    'site_id' => $po->site_id,
                    'source_module' => 'PROC',
                    'source_type' => \App\Models\ProcurementItem::class,
                    'source_id' => (string) $po->id,
                    'event_type' => 'procurement_late',
                    'severity' => $days >= 7 ? 'critical' : 'warning',
                    'title' => '자재 입고 지연'.($po->po_no ? ': PO '.$po->po_no : ''),
                    'content' => sprintf('ETA(%s)가 %d일 지났는데 아직 %s 입니다. 벤더에 확인하세요.',
                        $po->eta->toDateString(), $days, (string) $po->status),
                    'action_url' => '/smart-company#wbs',
                    'due_at' => $po->eta->endOfDay(),
                ]);
            });

        // CPM 예측 지연 — ETA 는 아직 안 왔지만 후속 공정의 필요일(need-by)보다 늦다.
        // 예전엔 대시보드만 계산해서 알림 센터엔 없던 신호다. ETA 가 이미 지난 건은
        // 위의 입고 지연 알림이 맡는다(같은 PO 에 긴급 두 줄을 만들지 않는다).
        \App\Models\ProcurementItem::query()
            ->where('status', '!=', '입고완료')
            ->whereNotNull('eta')
            ->where('eta', '>=', today())
            ->whereNotNull('wbs_item_id')
            ->with('wbsItem')
            ->get()
            ->each(function (\App\Models\ProcurementItem $po): void {
                $wbs = $po->wbsItem;
                if (! $wbs?->planned_end) {
                    return;
                }
                $slack = (int) $po->eta->diffInDays($wbs->planned_end, false);
                $critical = (bool) $wbs->is_critical;
                $severity = $slack < 0 ? ($critical ? 'critical' : 'warning') : ($slack <= 7 && $critical ? 'warning' : null);
                if ($severity === null) {
                    return;
                }
                $this->emit('procurement-cpm:'.$po->id, [
                    'site_id' => $po->site_id,
                    'source_module' => 'PROC',
                    'source_type' => \App\Models\ProcurementItem::class,
                    'source_id' => (string) $po->id,
                    'event_type' => 'procurement_need_by_risk',
                    'severity' => $severity,
                    'title' => ($wbs->name ?: ($po->po_no ?: '조달 항목')).($slack < 0 ? ' · 납기 지연 예상' : ' · 납기 임박'),
                    'content' => $slack < 0
                        ? sprintf('%sETA(%s)가 공정 필요일(%s)보다 %d일 늦습니다.', $critical ? '임계경로 · ' : '', $po->eta->toDateString(), $wbs->planned_end->toDateString(), abs($slack))
                        : sprintf('임계경로 · 필요일까지 여유 %d일 · %s', $slack, (string) $po->vendor),
                    'action_url' => '/smart-company#wbs',
                    'due_at' => $wbs->planned_end->endOfDay(),
                ]);
            });
    }

    /** 문서함 서류(COI 등) 만료 — 대시보드만 보던 원장. 지난 것도 갱신 전까지 계속 알린다. */
    private function refreshIntegratedDocuments(): void
    {
        if (! Schema::hasTable('integrated_documents')) {
            return;
        }
        $this->scanned('integrated-doc-expiry:');

        \App\Models\IntegratedDocument::query()
            ->whereNotNull('expires_on')
            ->where('expires_on', '<=', today()->addDays(30))
            ->whereNull('duplicate_of_id')
            ->get()
            ->each(function (\App\Models\IntegratedDocument $document): void {
                $days = (int) today()->diffInDays($document->expires_on, false);
                $this->emit('integrated-doc-expiry:'.$document->id.':'.$document->expires_on->toDateString(), [
                    'company_id' => $document->company_id,
                    'site_id' => $document->site_id,
                    'source_module' => 'DOC',
                    'source_type' => \App\Models\IntegratedDocument::class,
                    'source_id' => (string) $document->id,
                    'event_type' => 'document_expiry',
                    'severity' => $days <= 7 ? 'critical' : 'warning',
                    'title' => '서류 만료: '.($document->title ?: '문서'),
                    'content' => $days < 0 ? '만료일이 지났습니다. 갱신본을 받으세요.' : "만료 D-{$days} · 갱신본을 요청하세요.",
                    'action_url' => '/?view=documents',
                    'due_at' => $document->expires_on->endOfDay(),
                ]);
            });
    }

    /**
     * 오늘 공정·안전 — 고위험 작업의 안전계획(PTW) 미발행, 임계경로 작업 지연,
     * TBM 서명 대기, 급여 승인 대기. 예전엔 대시보드가 화면을 열 때만 계산했다.
     */
    private function refreshWorkPlan(): void
    {
        $today = today()->toDateString();

        if (Schema::hasTable('wbs_items')) {
            $this->scanned('ops-ptw-missing:', 'ops-critical-overdue:');
            \App\Models\WbsItem::query()
                ->where('level', \App\Models\WbsItem::LEVEL_SUBTASK)
                ->where(fn (Builder $q) => $q->whereNull('status')->orWhere('status', '!=', \App\Models\WbsItem::STATUS_DONE))
                ->where(fn (Builder $q) => $q->where('ehs', 'high')->orWhere('is_critical', true))
                ->with(['safetyWorkItems' => fn ($q) => $q->where('work_date', $today)])
                ->get()
                ->reject(fn (\App\Models\WbsItem $i): bool => $i->looksLikeProcurement())
                ->each(function (\App\Models\WbsItem $i) use ($today): void {
                    $start = $i->planned_start?->toDateString();
                    $end = $i->planned_end?->toDateString();
                    $activeToday = ($start === null || $end === null)
                        ? $i->status === \App\Models\WbsItem::STATUS_IN_PROGRESS
                        : ($start <= $today && $today <= $end);

                    if ($i->ehs === 'high' && $activeToday && $i->safetyCardFor($today) === null) {
                        $this->emit("ops-ptw-missing:{$i->id}:{$today}", [
                            'site_id' => $i->site_id,
                            'source_module' => 'SAFETY',
                            'source_type' => \App\Models\WbsItem::class,
                            'source_id' => (string) $i->id,
                            'event_type' => 'ptw_missing',
                            'severity' => 'critical',
                            'title' => $i->name.' · 고위험 작업',
                            'content' => '오늘 작업인데 안전계획(PTW)이 발행되지 않았습니다. 발행 전 작업 금지.',
                            'action_url' => '/?view=safety-work',
                            'due_at' => today()->endOfDay(),
                        ]);
                    }

                    // 종료일이 지난 임계경로 작업. 예전 대시보드 규칙은 "오늘 진행 중" 목록
                    // 안에서만 찾아서 종료일이 지난 작업은 애초에 걸리지 않았다(항상 0건).
                    if ($i->is_critical && $end !== null && $end < $today) {
                        $this->emit("ops-critical-overdue:{$i->id}", [
                            'site_id' => $i->site_id,
                            'source_module' => 'WBS',
                            'source_type' => \App\Models\WbsItem::class,
                            'source_id' => (string) $i->id,
                            'event_type' => 'critical_path_overdue',
                            'severity' => 'critical',
                            'title' => $i->name.' · 임계경로 지연',
                            'content' => "계획 종료일({$end})이 지났는데 완료되지 않았습니다 · 준공 영향.",
                            'action_url' => '/smart-company#wbs',
                            'due_at' => $i->planned_end->endOfDay(),
                        ]);
                    }
                });
        }

        if (Schema::hasTable('safety_work_items')) {
            $this->scanned('ops-tbm-waiting:');
            \App\Models\SafetyWorkItem::query()->where('work_date', $today)->with('signatures')->get()
                ->reject(fn (\App\Models\SafetyWorkItem $c): bool => $c->isTbmCleared())
                ->groupBy('site_id')
                ->each(function ($cards, $siteId) use ($today): void {
                    $this->emit('ops-tbm-waiting:'.($siteId ?: 0).':'.$today, [
                        'site_id' => $siteId ?: null,
                        'source_module' => 'SAFETY',
                        'source_type' => \App\Models\SafetyWorkItem::class,
                        'source_id' => $today,
                        'event_type' => 'tbm_waiting',
                        'severity' => 'warning',
                        'title' => 'TBM 서명 대기 '.$cards->count().'건',
                        'content' => '작업 전 서명이 완료되어야 진행할 수 있습니다.',
                        'action_url' => '/?view=safety-work',
                        'due_at' => today()->endOfDay(),
                    ]);
                });
        }

        if (Schema::hasTable('payroll_runs')) {
            $this->scanned('payroll-approval-pending');
            $pending = \App\Models\PayrollRun::query()->whereNotIn('status', ['approved', 'paid', 'completed'])->count();
            if ($pending > 0) {
                $this->emit('payroll-approval-pending', [
                    'source_module' => 'PAYROLL',
                    'source_type' => \App\Models\PayrollRun::class,
                    'source_id' => 'pending',
                    'event_type' => 'payroll_pending',
                    'severity' => 'warning',
                    'title' => '급여 정산 승인 대기 '.$pending.'건',
                    'content' => '확정 후 지급할 수 있습니다.',
                    'action_url' => '/?view=payroll',
                ]);
            }
        }
    }

    private function refreshDocumentActions(): void
    {
        if (! Schema::hasTable('document_action_items')) {
            return;
        }
        $this->scanned('document-action:');

        DocumentActionItem::query()
            ->whereIn('status', ['open', 'in_progress'])
            ->where(function (Builder $query): void {
                $query->whereIn('severity', ['critical', 'high', 'warning'])
                    ->orWhere('due_at', '<=', now()->addDays(90));
            })
            ->with('document:id,uuid,title,original_file_name')
            ->get()
            ->each(function (DocumentActionItem $item): void {
                $this->emit('document-action:'.$item->id, [
                    'company_id' => $item->company_id,
                    'site_id' => $item->site_id,
                    'project_id' => $item->project_id,
                    'source_module' => 'DOC',
                    'source_type' => DocumentActionItem::class,
                    'source_id' => (string) $item->id,
                    'event_type' => $item->action_type,
                    'severity' => $this->normalizeSeverity($item->severity),
                    'title' => $item->title,
                    'content' => $item->details ?: $item->recommended_action,
                    'action_url' => '/document-hub?document='.$item->intelligent_document_id,
                    'due_at' => $item->due_at,
                    'metadata' => [
                        'document_id' => $item->intelligent_document_id,
                        'document_title' => $item->document?->displayTitle(),
                        'recommended_action' => $item->recommended_action,
                    ],
                ]);
            });
    }

    private function refreshContracts(): void
    {
        if (! Schema::hasTable('project_contracts')) {
            return;
        }
        $this->scanned('contract-end:', 'contract-doc-expiry:');

        ProjectContract::query()
            ->whereIn('status', ['draft', 'under_review', 'active', 'suspended'])
            ->whereNotNull('ends_on')
            ->where('ends_on', '<=', today()->addDays(60))
            ->get()
            ->each(function (ProjectContract $contract): void {
                $days = today()->diffInDays($contract->ends_on, false);
                $this->emit('contract-end:'.$contract->id.':'.$contract->ends_on->toDateString(), [
                    'company_id' => $contract->company_id,
                    'site_id' => $contract->site_id,
                    'project_id' => $contract->project_id,
                    'source_module' => 'CONTRACT',
                    'source_type' => ProjectContract::class,
                    'source_id' => (string) $contract->id,
                    'event_type' => 'contract_expiry',
                    'severity' => $days <= 7 ? 'critical' : 'warning',
                    'title' => '계약 종료일 확인: '.$contract->title,
                    'content' => $days < 0 ? '계약 종료일이 지났습니다.' : "계약 종료까지 {$days}일 남았습니다. 갱신·정산·준공 조건을 확인하세요.",
                    'action_url' => '/admin/project-contracts',
                    'due_at' => $contract->ends_on?->endOfDay(),
                ]);
            });

        ProjectContractDocument::query()
            ->where('is_current', true)
            ->whereNotNull('expires_on')
            ->where('expires_on', '<=', today()->addDays(30))
            ->with('contract')
            ->get()
            ->each(function (ProjectContractDocument $document): void {
                $contract = $document->contract;
                $days = today()->diffInDays($document->expires_on, false);
                $this->emit('contract-doc-expiry:'.$document->id.':'.$document->expires_on->toDateString(), [
                    'company_id' => $contract?->company_id,
                    'site_id' => $contract?->site_id,
                    'project_id' => $contract?->project_id,
                    'source_module' => 'CONTRACT',
                    'source_type' => ProjectContractDocument::class,
                    'source_id' => (string) $document->id,
                    'event_type' => 'document_expiry',
                    'severity' => $days <= 3 ? 'critical' : 'warning',
                    'title' => '계약 증빙 만료: '.$document->title,
                    'content' => $days < 0 ? '현재본의 만료일이 지났습니다.' : "{$days}일 내 만료됩니다. 갱신본을 요청하세요.",
                    'action_url' => $contract ? '/admin/project-contracts/'.$contract->id.'/documents' : '/admin/project-contracts',
                    'due_at' => $document->expires_on?->endOfDay(),
                ]);
            });
    }

    private function refreshHrExpiries(): void
    {
        // 만료일 원장이 셋(직원 칼럼 / 등록 서류함 / 등록 원본)이라 같은 비자에 날짜가
        // 다른 알림이 2~3번 가던 문제(연계 점검 ⑧) — 실서류(member_documents)가 있으면
        // 그쪽이 정본이다: 그 사람·그 종류의 직원 칼럼 알림은 내지 않는다.
        $documentBacked = Schema::hasTable('member_documents')
            ? MemberDocument::query()
                ->whereNotNull('expires_on')
                ->join('member_registrations', 'member_registrations.id', '=', 'member_documents.member_registration_id')
                ->whereNotNull('member_registrations.employee_id')
                ->get(['member_documents.document_type', 'member_registrations.employee_id'])
                ->groupBy('employee_id')
                ->map(fn ($docs) => $docs->pluck('document_type')->map(fn ($t) => strtolower((string) $t))->all())
            : collect();

        if (Schema::hasTable('employees')) {
            $this->scanned('employee-visa_expires_on:', 'employee-safety_training_expires_on:');
            Employee::query()->where('employment_status', 'active')->get()->each(function (Employee $employee) use ($documentBacked): void {
                foreach ([
                    'visa_expires_on' => ['비자 만료', 'visa_expiry', 'visa'],
                    'safety_training_expires_on' => ['안전교육 만료', 'safety_training_expiry', 'safety'],
                ] as $field => [$label, $event, $docKeyword]) {
                    $due = $employee->{$field};
                    if (! $due || $due->gt(today()->addDays(30))) {
                        continue;
                    }
                    // 실서류가 있으면 서류 쪽 알림 하나만 간다.
                    $types = (array) ($documentBacked[$employee->id] ?? []);
                    if (array_filter($types, fn (string $t): bool => str_contains($t, $docKeyword)) !== []) {
                        continue;
                    }
                    $days = today()->diffInDays($due, false);
                    $this->emit("employee-{$field}:{$employee->id}:{$due->toDateString()}", [
                        'company_id' => $employee->company_id,
                        'site_id' => $employee->site_id,
                        'employee_id' => $employee->id,
                        'source_module' => 'HR',
                        'source_type' => Employee::class,
                        'source_id' => (string) $employee->id,
                        'event_type' => $event,
                        'severity' => $days <= 7 ? 'critical' : 'warning',
                        'title' => "{$label}: {$employee->name}",
                        'content' => $days < 0 ? '만료일이 지났습니다.' : "{$days}일 내 만료됩니다.",
                        'action_url' => '/admin/employees',
                        'due_at' => $due->endOfDay(),
                    ]);
                }
            });
        }

        if (Schema::hasTable('member_documents')) {
            $this->scanned('member-doc-expiry:');
            MemberDocument::query()
                ->whereNotNull('expires_on')
                ->where('expires_on', '<=', today()->addDays(30))
                ->with('memberRegistration')
                ->get()
                ->each(function (MemberDocument $document): void {
                    $registration = $document->memberRegistration;
                    $days = today()->diffInDays($document->expires_on, false);
                    $this->emit('member-doc-expiry:'.$document->id.':'.$document->expires_on->toDateString(), [
                        'company_id' => $registration?->company_id,
                        'site_id' => $registration?->site_id,
                        'source_module' => 'HR',
                        'source_type' => MemberDocument::class,
                        'source_id' => (string) $document->id,
                        'event_type' => 'member_document_expiry',
                        'severity' => $days <= 7 ? 'critical' : 'warning',
                        'title' => '직원서류 만료: '.$document->title,
                        'content' => $days < 0 ? '만료일이 지났습니다.' : "{$days}일 내 만료됩니다.",
                        'action_url' => '/admin/member-documents',
                        'due_at' => $document->expires_on?->endOfDay(),
                    ]);
                });
        }
    }

    private function refreshEquipment(): void
    {
        if (! Schema::hasTable('equipments')) {
            return;
        }
        $this->scanned('equipment-inspection_due_on:', 'equipment-rent_end:');

        Equipment::query()->get()->each(function (Equipment $equipment): void {
            foreach ([
                'inspection_due_on' => ['장비 점검기한', 'equipment_inspection'],
                'rent_end' => ['장비 임대종료', 'equipment_rental_end'],
            ] as $field => [$label, $event]) {
                $due = $equipment->{$field};
                if (! $due || $due->gt(today()->addDays(30))) {
                    continue;
                }
                $days = today()->diffInDays($due, false);
                $this->emit("equipment-{$field}:{$equipment->id}:{$due->toDateString()}", [
                    'company_id' => $equipment->company_id,
                    'site_id' => $equipment->site_id,
                    'project_id' => $equipment->project_id,
                    'source_module' => 'INV',
                    'source_type' => Equipment::class,
                    'source_id' => (string) $equipment->id,
                    'event_type' => $event,
                    'severity' => $days <= 3 ? 'critical' : 'warning',
                    'title' => "{$label}: {$equipment->equipment_code}",
                    'content' => $days < 0 ? '기한이 지났습니다.' : "{$days}일 내 도래합니다.",
                    'action_url' => '/?view=equipment',
                    'due_at' => $due->endOfDay(),
                ]);
            }
        });
    }

    private function refreshProjectNotices(): void
    {
        if (! Schema::hasTable('projects')) {
            return;
        }
        $this->scanned('project-prelim-notice:');

        Project::query()
            ->whereNotNull('preliminary_notice_due_on')
            ->where('preliminary_notice_due_on', '<=', today()->addDays(30))
            ->get()
            ->each(function (Project $project): void {
                $days = today()->diffInDays($project->preliminary_notice_due_on, false);
                $this->emit('project-prelim-notice:'.$project->id.':'.$project->preliminary_notice_due_on->toDateString(), [
                    'company_id' => $project->company_id,
                    'site_id' => $project->site_id,
                    'project_id' => $project->id,
                    'source_module' => 'WBS',
                    'source_type' => Project::class,
                    'source_id' => (string) $project->id,
                    'event_type' => 'preliminary_notice_due',
                    'severity' => $days <= 3 ? 'critical' : 'warning',
                    'title' => 'Preliminary Notice 기한: '.$project->name,
                    'content' => $days < 0 ? '통지 기한이 지났습니다. 권리 보전 여부를 즉시 검토하세요.' : "제출기한까지 {$days}일 남았습니다.",
                    'action_url' => '/admin/projects',
                    'due_at' => $project->preliminary_notice_due_on?->endOfDay(),
                ]);
            });
    }

    private function refreshSafetyIssues(): void
    {
        if (! Schema::hasTable('safety_work_issues')) {
            return;
        }
        $this->scanned('safety-issue:');

        // 화면의 [조치완료] 는 '조치완료' 로 저장된다 — 예전 목록('완료','completed')만 보면
        // 조치가 끝난 이슈가 영원히 미조치 알림으로 남는다(대시보드 집계와 같은 집합).
        SafetyWorkIssue::query()
            ->whereNotIn('status', ['조치완료', '완료', 'completed', 'resolved', 'closed'])
            ->with('workItem')
            ->get()
            ->each(function (SafetyWorkIssue $issue): void {
                $work = $issue->workItem;
                $this->emit('safety-issue:'.$issue->id, [
                    'site_id' => $work?->site_id,
                    'source_module' => 'SAFETY',
                    'source_type' => SafetyWorkIssue::class,
                    'source_id' => (string) $issue->id,
                    'event_type' => 'safety_issue',
                    'severity' => in_array($issue->type, ['위험상황', '사고'], true) ? 'critical' : 'warning',
                    'title' => '안전 미조치: '.($work?->title ?: $issue->type),
                    'content' => $issue->body,
                    'assignee' => $issue->owner,
                    'action_url' => '/?view=safety-work',
                ]);
            });
    }

    /** @param array<int, string> $sites */
    private function toApi(UnifiedAlert $alert, array $sites): array
    {
        return [
            'id' => $alert->alert_code,
            'module' => $alert->source_module,
            'type' => $alert->event_type,
            'site' => $sites[$alert->site_id] ?? 'Global',
            'level' => $alert->severity,
            'severity' => match ($alert->severity) {
                'critical' => '긴급',
                'warning' => '주의',
                default => '일반',
            },
            'status' => match ($alert->status) {
                'in_progress' => '처리중',
                'completed' => '완료',
                'ignored' => '무시',
                default => '미처리',
            },
            'title' => $alert->title,
            'content' => $alert->content ?: '',
            'date' => $alert->occurred_at?->toDateString(),
            'ts' => $alert->occurred_at?->format('Y-m-d H:i:s'),
            'dueAt' => $alert->due_at?->toIso8601String(),
            'relatedId' => $alert->source_id,
            'actionUrl' => $alert->action_url,
            'assignee' => $alert->assignee,
            'metadata' => $alert->metadata ?: [],
        ];
    }

    private function normalizeSeverity(?string $severity): string
    {
        return in_array($severity, ['critical', 'high'], true)
            ? 'critical'
            : ($severity === 'warning' ? 'warning' : 'normal');
    }

    private function nextAlertCode(): string
    {
        do {
            $code = 'ALT-'.now()->format('ymd').'-'.Str::upper(Str::random(8));
        } while (UnifiedAlert::query()->where('alert_code', $code)->exists());

        return $code;
    }
}
