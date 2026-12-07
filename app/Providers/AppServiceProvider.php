<?php

namespace App\Providers;

use App\Jobs\AnswerChatQuestionJob;
use App\Jobs\ReadOpsRoomMessageJob;
use App\Mail\Transport\GraphTransport;
use App\Models\ChatDriveDestination;
use App\Models\CommunicationMessage;
use App\Models\CommunicationRoom;
use App\Models\Employee;
use App\Models\IntegratedDocument;
use App\Models\IntelligentDocument;
use App\Models\MobileExpense;
use App\Models\ProcurementItem;
use App\Models\ProjectContractDocument;
use App\Models\Scopes\JobDataScope;
use App\Models\Site;
use App\Models\User;
use App\Observers\ChatDocumentArchiveObserver;
use App\Observers\EmployeeOffboardingObserver;
use App\Observers\EmployeePayrollProfileObserver;
use App\Observers\EmployeeTimesheetPolicyObserver;
use App\Observers\LinkedDocumentFilingObserver;
use App\Observers\MobileExpenseReceiptObserver;
use App\Observers\SiteChatWorkspaceObserver;
use App\Services\Communication\CommunicationService;
use App\Services\Documents\IntegratedToIntelligentBridge;
use App\Services\Documents\IntelligentToIntegratedBridge;
use App\Services\Ocr\ClaudeOcrEngine;
use App\Services\Ocr\GeminiOcrEngine;
use App\Services\Ocr\OcrEngine;
use App\Services\Ocr\OpenAiOcrEngine;
use App\Support\Logging\PreserveFailedLogRecords;
use App\Support\WorkerPhone;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Cloud injects its socket channel before providers register. Protect every
        // configured channel here so a transport failure cannot replace a business error.
        foreach ($this->app['config']->get('logging.channels', []) as $name => $channel) {
            $this->app['config']->set("logging.channels.{$name}.tap", array_unique([
                ...($channel['tap'] ?? []),
                PreserveFailedLogRecords::class,
            ]));
        }

        // 공통 OCR 엔진 선택: 기본은 Gemini. Claude 는 AI_OCR_ENGINE=claude 로 명시할 때만 사용
        // (ANTHROPIC 크레딧 부족/미설정 시 자동으로 Claude 로 가서 실패하던 문제 방지).
        $this->app->bind(OcrEngine::class, function ($app): OcrEngine {
            $engine = strtolower(trim((string) config('services.ai_ocr.engine', 'gemini')));

            return match ($engine) {
                'claude' => $app->make(ClaudeOcrEngine::class),
                'openai', 'gpt' => $app->make(OpenAiOcrEngine::class),
                default => $app->make(GeminiOcrEngine::class),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Site::observe(SiteChatWorkspaceObserver::class);
        ChatDriveDestination::observe(SiteChatWorkspaceObserver::class);
        IntelligentDocument::observe(ChatDocumentArchiveObserver::class);
        // One actor boundary protects lists, record lookups and direct file routes. Console jobs retain their trusted scope.
        $jobScope = new JobDataScope;
        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');
            if (is_subclass_of($class, Model::class) && $class !== User::class) {
                $class::addGlobalScope($jobScope);
                $class::saving(fn ($model) => JobDataScope::assertWritable($model));
            }
        }
        // A shared site Wi-Fi must not lock out all workers after ten registrations.
        RateLimiter::for('worker-entry', function (Request $request) {
            $phone = WorkerPhone::normalize((string) $request->input('phone', '')) ?? 'invalid';

            return [
                Limit::perMinute(10)->by('phone:'.hash('sha256', $phone)),
                Limit::perMinute(120)->by('ip:'.$request->ip()),
            ];
        });

        // 등록은 출퇴근과 다른 일이다 — 한 문을 같이 쓰면 한쪽에 맞춘 숫자가 다른 쪽을 연다.
        //
        // 현장 WiFi 는 주소 하나를 여럿이 나눠 쓰므로 출퇴근은 분당 120번이 맞다.
        // 그런데 같은 숫자를 등록에 적용하면 «분당 120명의 새 직원» 이 된다. 등록은
        // 벽에 붙은 QR 로 누구나 열 수 있는 문이고, 이제 등록 즉시 출퇴근까지 찍히므로
        // 그 문은 더 좁아야 한다. 하루 상한까지 둔다 — 한 현장에 하루 40명 넘게
        // 처음 오는 일은 드물고, 넘을 일이 있으면 인사담당자가 등록해 주면 된다.
        RateLimiter::for('worker-register', function (Request $request) {
            $phone = WorkerPhone::normalize((string) $request->input('phone', '')) ?? 'invalid';

            return [
                Limit::perMinute(3)->by('phone:'.hash('sha256', $phone)),
                Limit::perMinute(5)->by('ip:'.$request->ip()),
                Limit::perDay(40)->by('ip-day:'.$request->ip()),
            ];
        });

        // Microsoft 365 발송기 등록 — MAIL_MAILER=graph 로 쓴다.
        //
        // 라라벨에 없는 발송기라 여기서 붙인다. 설정이 비어 있어도 등록 자체는 해 둔다 —
        // 그래야 진단 화면이 "값이 비었다" 고 말할 수 있다. 등록을 조건부로 하면
        // 사용자에게는 그냥 "알 수 없는 메일러" 라는 라라벨 오류만 뜬다.
        Mail::extend('graph', function (array $config) {
            return new GraphTransport(
                (string) ($config['tenant_id'] ?? ''),
                (string) ($config['client_id'] ?? ''),
                (string) ($config['client_secret'] ?? ''),
                (string) ($config['sender'] ?? ''),
                (bool) ($config['save_to_sent_items'] ?? true),
            );
        });

        // Provision a payroll wage profile whenever a new employee is created.
        Employee::observe(EmployeePayrollProfileObserver::class);

        // 퇴사·비활성 전환 시 계정·배지·기기·채팅방·푸시를 한 번에 닫는다(열쇠 회수).
        Employee::observe(EmployeeOffboardingObserver::class);

        // 고용형태가 바뀌면 그 사람의 급여 시트를 다시 계산한다 — 파생된 표는
        // 출퇴근 기록만이 아니라 고용형태까지, 자기 입력 전부를 따라야 한다.
        Employee::observe(EmployeeTimesheetPolicyObserver::class);

        // 어느 길(관리 화면·현장 QR·지원서 활성화)로 등록되든, 이미 들어와 있던 여권·비자·
        // 항공권에서 빈칸을 채운다. 실패해도 등록은 살아야 하므로 삼킨다 — 매시간 점검이 다시 본다.
        Employee::created(function (Employee $employee): void {
            try {
                app(\App\Services\Hr\PersonnelAutofill::class)->apply($employee);
            } catch (\Throwable $e) {
                report($e);
            }
        });

        // 신규 직원 → 회사방·팀방 자동 가입. 함수는 있었는데 부르는 곳이 0곳이라
        // 새 직원은 아무 방에도 없이 시작했다(연계 점검 ⑮).
        Employee::created(function (Employee $employee): void {
            try {
                $comm = app(CommunicationService::class);
                if ($employee->company) {
                    $comm->ensureRoomMember($comm->ensureCompanyRoom($employee->company), $employee);
                }
                if ($employee->team) {
                    $comm->ensureRoomMember($comm->ensureTeamRoom($employee->team), $employee);
                }
            } catch (\Throwable $e) {
                report($e); // 방 가입 실패가 직원 등록을 막으면 안 된다.
            }
        });

        // 재무관리 영수증 등록 → 문서함 "자재·구매" 폴더 자동 편철.
        MobileExpense::observe(MobileExpenseReceiptObserver::class);

        // 조달(발주)·계약 첨부서류 → 문서통합관리 자동 편철.
        ProcurementItem::saved(fn (ProcurementItem $i) => app(LinkedDocumentFilingObserver::class)->procurementSaved($i));

        // 문서관리에 문서가 들어오면(직접 업로드·자동 편철 모두) AI 문서함에도 자동 인덱싱.
        // 같은 파일을 두 화면에 두 번 올리던 것을 없앤다 — 기한·위험 액션 큐가 자동으로 잡힌다.
        IntegratedDocument::created(function (IntegratedDocument $d): void {
            try {
                app(IntegratedToIntelligentBridge::class)->index($d);
            } catch (\Throwable $e) {
                report($e); // 인덱싱 실패가 원본 편철을 막으면 안 된다.
            }
        });

        // 반대 방향도 같다 — AI 문서함에 직접 올린 것은 문서관리에도 등록한다.
        //
        // 한쪽 방향만 있으면 쓰는 사람이 올릴 때마다 "어디에 올려야 하지" 를 판단해야
        // 하고, 틀리면 한쪽 화면에서 그 문서가 아예 안 보인다. 없는 것인지 다른 데
        // 있는 것인지 구별할 방법이 없다.
        IntelligentDocument::created(function (IntelligentDocument $d): void {
            try {
                app(IntelligentToIntegratedBridge::class)->file($d);
            } catch (\Throwable $e) {
                report($e); // 되돌리기 실패가 원본 등록을 막으면 안 된다.
            }
        });

        // AI 문서함의 분석이 끝나면 그 결과를 문서관리 쪽 줄에도 옮겨 적는다.
        // 안 옮기면 제목도 종류도 없는 줄이 남아, 결국 사람이 열어 보고 손으로 채운다.
        IntelligentDocument::updated(function (IntelligentDocument $d): void {
            // 분석이 끝난 상태는 둘이다 — 확신이 높으면 ready, 낮으면 review_required.
            // 둘 다 "읽기는 끝났다" 는 뜻이라 결과를 내려보낸다.
            if (! $d->wasChanged('ai_status')
                || ! in_array($d->ai_status, ['ready', 'review_required'], true)) {
                return;
            }
            try {
                app(IntelligentToIntegratedBridge::class)->syncAnalysis($d);
            } catch (\Throwable $e) {
                report($e);
            }
            // Only the email body represents the thread. Attachment analysis must not
            // overwrite the thread summary or classification with a single file's result.
            if ($d->email_thread_id && $d->source === 'email' && ! $d->emailThread?->reviewed_at
                && ($d->emailThread?->visibility === 'private' || $d->access_level !== 'private')) {
                $d->emailThread?->forceFill([
                    'summary_ko' => $d->summary ?: $d->emailThread?->summary_ko,
                    'classification' => $d->document_type ?: $d->emailThread?->classification,
                    'response_due_on' => $d->response_due_on ?: $d->emailThread?->response_due_on,
                    'needs_response' => $d->actionItems()->where('status', 'open')->exists(),
                    'ai_confidence' => $d->ai_confidence,
                ])->save();
            }
        });
        ProjectContractDocument::saved(fn (ProjectContractDocument $d) => app(LinkedDocumentFilingObserver::class)->contractDocumentSaved($d));

        // 방에 글이 올라오면 두 가지를 본다(둘 다 응답 후 처리 — 글쓰기를 붙잡지 않는다).
        //   1. 통합 물어보기의 질문인가 → 개인 AI 작업공간에서만 답한다.
        //   2. 현장 상황실 글인가   → 공정 반영 제안을 만든다.
        CommunicationMessage::created(function (CommunicationMessage $m): void {
            if (($m->payload['bot'] ?? null) !== null) {
                return; // AI 자신의 답글은 다시 읽지 않는다.
            }

            // Staff conversations never dispatch AI answers, even when legacy clients send @AI.
            if ($m->room?->type === CommunicationRoom::TYPE_ASSISTANT) {
                AnswerChatQuestionJob::dispatch($m->id)->afterResponse();
            }

            $room = $m->relationLoaded('room') ? $m->room : CommunicationRoom::find($m->communication_room_id);
            if ($room?->type !== CommunicationRoom::TYPE_SITE_OPS) {
                return;
            }
            // 트랜잭션 커밋 뒤 전용 DB 큐(ops-intake)로 넘긴다 — 같은 요청에서 저장되는
            // 첨부 사진(CommunicationMessageFile)을 놓치지 않고, PHP-FPM 종료에도 살아남는다.
            ReadOpsRoomMessageJob::dispatch($m->id)->afterCommit();
        });
    }
}
