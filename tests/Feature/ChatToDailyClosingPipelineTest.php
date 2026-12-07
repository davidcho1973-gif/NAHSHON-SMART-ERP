<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\OpsPhotoController;
use App\Models\CommunicationMessage;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\DailyClosingReport;
use App\Models\DailyTradeReport;
use App\Models\Employee;
use App\Models\OpsActionItem;
use App\Models\OpsIntakeBatch;
use App\Models\OpsIntakeItem;
use App\Models\OpsLaborReport;
use App\Models\Project;
use App\Models\Site;
use App\Models\Submittal;
use App\Models\User;
use App\Models\WbsItem;
use App\Models\WbsPhoto;
use App\Services\Communication\CommunicationService;
use App\Services\Ops\DailyClosingService;
use App\Services\Ops\DailyReportComposer;
use App\Services\Ops\OpsIntakeService;
use App\Services\Ops\OpsRoomAutoReader;
use App\Services\Ops\RoomConversationReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 대화방(site_ops / site_chat) → 상황실 판독 → 모듈 반영(인원·지시·사진·공종보고) → 일일 마감 보고서
 * 종단간 연동에서 실측으로 발견된 7건의 단절을 근본 수정하고 회귀를 잠근다.
 */
class ChatToDailyClosingPipelineTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Site $site;

    private User $pipeUser;

    private Employee $pipeEmp;

    private User $elecUser;

    private Employee $elecEmp;

    private User $officeUser;

    private Employee $officeEmp;

    private string $tinyPng;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tinyPng = (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='
        );

        $this->company = Company::create(['code' => 'NH-E2E', 'name' => '나손엠이피', 'status' => 'active']);
        $this->site = Site::create([
            'company_id' => $this->company->id,
            'code' => 'HFF-E2E',
            'name' => 'HFF-02 테스트 현장',
            'timezone' => 'America/New_York',
            'status' => 'active',
        ]);
        Project::firstOrCreate(
            ['project_code' => 'HFF-E2E'],
            ['name' => 'HFF-02 MEP', 'construction_type' => 'MEP', 'site_id' => $this->site->id, 'company_id' => $this->company->id],
        );
        WbsItem::create([
            'site_id' => $this->site->id,
            'project_code' => 'HFF-E2E',
            'wbs_code' => 'M-101',
            'level' => WbsItem::LEVEL_SUBTASK,
            'name' => '3층 주배관 입상 및 행거',
            'status' => WbsItem::STATUS_IN_PROGRESS,
            'progress' => 40,
            'planned_start' => now()->toDateString(),
            'planned_end' => now()->addDays(5)->toDateString(),
        ]);

        $this->pipeEmp = Employee::create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'name' => '박배관', 'role' => '배관', 'position' => 'foreman', 'employment_status' => 'active',
        ]);
        $this->pipeUser = User::factory()->create([
            'name' => '박배관', 'employee_id' => $this->pipeEmp->id,
            'access_role' => 'site_manager', 'account_status' => 'active',
        ]);

        $this->elecEmp = Employee::create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'name' => '이전기', 'role' => '전기', 'position' => 'foreman', 'employment_status' => 'active',
        ]);
        $this->elecUser = User::factory()->create([
            'name' => '이전기', 'employee_id' => $this->elecEmp->id,
            'access_role' => 'site_manager', 'account_status' => 'active',
        ]);

        $this->officeEmp = Employee::create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'name' => '정사무', 'role' => null, 'position' => 'office', 'employment_status' => 'active',
        ]);
        $this->officeUser = User::factory()->create([
            'name' => '정사무', 'employee_id' => $this->officeEmp->id,
            'access_role' => 'admin', 'account_status' => 'active',
        ]);
    }

    private function fakeAi(array $items): void
    {
        config(['services.gemini.api_key' => 'test-key', 'services.gemini.model' => 'gemini-3.5-flash']);
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode(['items' => $items])]]]]],
            ]),
        ]);
    }

    public function test_site_ops_message_auto_routes_labor_and_actions_links_chat_photo_and_archives_wbs_photo(): void
    {
        Storage::fake('local');
        Storage::fake(OpsPhotoController::disk());

        $today = now()->toDateString();
        $this->fakeAi([
            [
                'raw_text' => '나손 배관 5명 출역', 'speaker' => '박배관', 'category' => 'labor', 'confidence' => 95,
                'summary' => '나손 배관 5명 출역', 'target_type' => '', 'target_code' => '', 'target_name' => '',
                'occurred_on' => $today, 'proposed' => ['company' => '나손엠이피', 'trade' => '배관', 'headcount' => 5], 'question' => '',
            ],
            [
                'raw_text' => '내일 화기작업 승인 요청', 'speaker' => '박배관', 'category' => 'approval', 'confidence' => 92,
                'summary' => '내일 화기작업 승인 요청', 'target_type' => '', 'target_code' => '', 'target_name' => '',
                'occurred_on' => $today, 'proposed' => ['title' => '2층 배관 용접 화기작업 허가 승인', 'due_on' => now()->addDay()->toDateString(), 'is_blocker' => true], 'question' => '',
            ],
            [
                'raw_text' => '3층 주배관 75% 완료', 'speaker' => '박배관', 'category' => 'progress', 'confidence' => 93,
                'summary' => '3층 주배관 75% 완료', 'target_type' => 'wbs', 'target_code' => 'M-101', 'target_name' => '3층 주배관 입상 및 행거',
                'occurred_on' => $today, 'proposed' => ['progress' => 75], 'question' => '',
            ],
        ]);

        $rooms = app(CommunicationService::class)->ensureSiteRooms($this->site);
        $opsRoom = $rooms['ops'];

        $msg = CommunicationMessage::withoutEvents(fn () => CommunicationMessage::create([
            'communication_room_id' => $opsRoom->id,
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'sender_user_id' => $this->pipeUser->id,
            'sender_employee_id' => $this->pipeEmp->id,
            'kind' => CommunicationMessage::KIND_MESSAGE,
            'body' => '오늘 나손 배관 5명 출역, 3층 주배관 75% 완료, 내일 화기작업 승인 요청드립니다.',
            'status' => 'active',
        ]));

        Storage::disk('local')->put('chat-attachments/pipe-3f.png', $this->tinyPng);
        CommunicationMessageFile::create([
            'communication_message_id' => $msg->id,
            'disk' => 'local',
            'path' => 'chat-attachments/pipe-3f.png',
            'original_name' => 'pipe-3f.png',
            'mime_type' => 'image/png',
            'extension' => 'png',
            'file_size' => strlen($this->tinyPng),
            'kind' => CommunicationMessageFile::KIND_IMAGE,
            'processing_status' => 'stored',
        ]);

        app(OpsRoomAutoReader::class)->handle($msg->fresh(['room', 'files']));

        // 1) 인원 보고(OpsLaborReport) 및 지시·승인(OpsActionItem)이 즉시 자동 기록돼야 한다.
        $this->assertSame(1, OpsLaborReport::where('site_id', $this->site->id)->count());
        $this->assertSame(5, (int) OpsLaborReport::where('site_id', $this->site->id)->value('headcount'));
        $this->assertSame(1, OpsActionItem::where('site_id', $this->site->id)->where('is_blocker', true)->count());

        // 2) 배치 상태·시각·첨부 사진이 누락 없이 기록돼야 한다.
        $batch = OpsIntakeBatch::where('communication_message_id', $msg->id)->firstOrFail();
        $this->assertSame('done', $batch->status);
        $this->assertNotNull($batch->analyzed_at);
        $this->assertSame(2, (int) $batch->auto_applied);
        $this->assertSame(1, (int) $batch->image_count);
        $this->assertCount(1, (array) $batch->photo_paths);

        // 3) 상황실 AI 답글은 자동 반영된 항목을 ❓가 아니라 ✅ 로 표시하고 사진 연결을 알려야 한다.
        $reply = CommunicationMessage::where('communication_room_id', $opsRoom->id)
            ->where('parent_id', $msg->id)
            ->firstOrFail();
        $this->assertStringContainsString('✅ 나손 배관 5명 출역', $reply->body);
        $this->assertStringContainsString('✅ 내일 화기작업 승인 요청', $reply->body);
        $this->assertStringContainsString('📷 첨부 사진 1장 연결됨', $reply->body);
        $this->assertStringNotContainsString('❓', $reply->body);

        // 4) 공정 항목을 반영하면 대화방 첨부 시공 사진이 wbs_photos 원장에도 멱등 연결돼 마감 집계에 잡힌다.
        $progressItem = OpsIntakeItem::where('ops_intake_batch_id', $batch->id)->where('category', 'progress')->firstOrFail();
        $applyRes = app(OpsIntakeService::class)->apply($progressItem->id, null, $this->pipeUser->id);
        $this->assertTrue($applyRes['success'] ?? false);
        $this->assertSame(1, WbsPhoto::where('site_id', $this->site->id)->where('wbs_code', 'M-101')->count());
    }

    public function test_site_ops_photo_only_message_is_saved_and_acknowledged(): void
    {
        Storage::fake('local');
        Storage::fake(OpsPhotoController::disk());

        $rooms = app(CommunicationService::class)->ensureSiteRooms($this->site);
        $opsRoom = $rooms['ops'];

        $msg = CommunicationMessage::withoutEvents(fn () => CommunicationMessage::create([
            'communication_room_id' => $opsRoom->id,
            'company_id' => $this->company->id,
            'site_id' => $this->site->id,
            'sender_user_id' => $this->pipeUser->id,
            'sender_employee_id' => $this->pipeEmp->id,
            'kind' => CommunicationMessage::KIND_MESSAGE,
            'body' => '',
            'status' => 'active',
        ]));

        Storage::disk('local')->put('chat-attachments/only-photo.png', $this->tinyPng);
        CommunicationMessageFile::create([
            'communication_message_id' => $msg->id,
            'disk' => 'local',
            'path' => 'chat-attachments/only-photo.png',
            'original_name' => 'only-photo.png',
            'mime_type' => 'image/png',
            'extension' => 'png',
            'file_size' => strlen($this->tinyPng),
            'kind' => CommunicationMessageFile::KIND_IMAGE,
            'processing_status' => 'stored',
        ]);

        app(OpsRoomAutoReader::class)->handle($msg->fresh(['room', 'files']));

        $batch = OpsIntakeBatch::where('communication_message_id', $msg->id)->first();
        $this->assertNotNull($batch);
        $this->assertSame(1, (int) $batch->image_count);
        $reply = CommunicationMessage::where('parent_id', $msg->id)->first();
        $this->assertNotNull($reply);
        $this->assertStringContainsString('사진 1장', $reply->body);
    }

    public function test_new_site_chat_room_reads_first_messages_and_preserves_multi_sender_trade_reports(): void
    {
        Storage::fake('local');
        Storage::fake(OpsPhotoController::disk());

        $today = now()->toDateString();
        $this->fakeAi([
            [
                'raw_text' => '전기 5명 출역', 'speaker' => '이전기', 'category' => 'labor', 'confidence' => 95,
                'summary' => '전기 5명 출역', 'target_type' => '', 'target_code' => '', 'target_name' => '',
                'occurred_on' => $today, 'proposed' => ['company' => '나손엠이피', 'trade' => '전기', 'headcount' => 5], 'question' => '',
            ],
        ]);

        // 새로 생성된 site_chat 방은 ops_read_cursor=0 이 초기화되어 첫 메시지부터 읽혀야 한다.
        $rooms = app(CommunicationService::class)->ensureSiteRooms($this->site);
        $chatRoom = $rooms['chat'];
        $this->assertSame(0, $chatRoom->payload[RoomConversationReader::CURSOR] ?? null);

        $m1 = CommunicationMessage::withoutEvents(fn () => CommunicationMessage::create([
            'communication_room_id' => $chatRoom->id, 'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'sender_user_id' => $this->elecUser->id, 'sender_employee_id' => $this->elecEmp->id,
            'kind' => CommunicationMessage::KIND_MESSAGE,
            'body' => '오늘 전기 5명 출역, 2층 주간선 트레이 포설 진행했습니다.',
            'status' => 'active',
        ]));
        $m1->forceFill(['created_at' => now()->subMinutes(10)])->saveQuietly();

        $m2 = CommunicationMessage::withoutEvents(fn () => CommunicationMessage::create([
            'communication_room_id' => $chatRoom->id, 'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'sender_user_id' => $this->officeUser->id, 'sender_employee_id' => $this->officeEmp->id,
            'kind' => CommunicationMessage::KIND_MESSAGE,
            'body' => '2층 간선 케이블 승인서 원청 제출 완료했습니다.',
            'status' => 'active',
        ]));
        $m2->forceFill(['created_at' => now()->subMinutes(8)])->saveQuietly();

        $res = app(RoomConversationReader::class)->readRoom($chatRoom->fresh());

        // 첫 실행에서 initialized 스킵 없이 두 발언자가 각자 배치로 판독돼야 한다.
        $this->assertArrayNotHasKey('initialized', $res);
        $this->assertSame(2, $res['batches']);

        $elecBatch = OpsIntakeBatch::where('created_by_id', $this->elecUser->id)->first();
        $officeBatch = OpsIntakeBatch::where('created_by_id', $this->officeUser->id)->first();
        $this->assertNotNull($elecBatch);
        $this->assertNotNull($officeBatch);
        $this->assertNotNull($elecBatch->daily_trade_report_id, '다자 대화에서도 전기 반장 공종 보고가 연결돼야 한다.');
        $this->assertNotNull($officeBatch->daily_trade_report_id, '다자 대화에서도 사무 부서 보고가 연결돼야 한다.');

        $trades = DailyTradeReport::where('site_id', $this->site->id)->pluck('trade')->all();
        $this->assertContains('전기', $trades);
        $this->assertContains('사무', $trades);
    }

    public function test_same_day_submitted_submittal_is_not_marked_overdue_and_composer_deduplicates_and_keeps_db_facts_on_ai_failure(): void
    {
        $date = '2026-12-07';

        // 1) 당일 예정·당일 정상 제출 완료 → overdue=false 여야 한다.
        Submittal::create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'seq' => 2, 'csi' => '26 05 19', 'section' => '전기설비', 'category' => 'Action 제출물',
            'title' => '2층 간선 케이블 승인서', 'gate' => false, 'status' => '제출',
            'planned_on' => $date, 'submitted_on' => $date,
        ]);

        // 2) 기한 지난 미제출 필수 게이트 → overdue=true 여야 한다.
        Submittal::create([
            'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'seq' => 1, 'csi' => '23 05 00', 'section' => '기계설비', 'category' => 'Action 제출물',
            'title' => '주방 후드 샵드로잉', 'gate' => true, 'status' => '작성중',
            'planned_on' => '2026-12-05',
        ]);

        $metrics = app(DailyClosingService::class)->metrics($this->site->id, $date);
        $bySeq = collect($metrics['ledgers']['submittals'])->keyBy('csi');

        $this->assertFalse($bySeq->get('26 05 19')['overdue'], '당일 정상 제출 완료 건은 지연으로 표시되면 안 된다.');
        $this->assertTrue($bySeq->get('23 05 00')['overdue'], '기한 경과 미제출 필수 건은 지연으로 표시돼야 한다.');
        $this->assertSame(1, $metrics['ledgers']['overdueGateSubmittals']);

        // 3) Composer: workToday 중복 제거 + AI 실패 시 DB actions/expenses 유지 + 제출 대기 상태 구분
        $report = DailyClosingReport::create([
            'site_id' => $this->site->id,
            'report_date' => $date,
            'status' => DailyClosingReport::DONE,
            'closed_by_id' => $this->officeUser->id,
            'closed_at' => Carbon::parse($date.' 17:00:00'),
            'work_today' => '3층 주배관 75% 완료',
            'work_tomorrow' => '3층 수압시험 준비',
            'metrics' => [
                'labor' => ['reported' => 5, 'actualQr' => 5, 'gap' => 0, 'final' => 5, 'byCompany' => []],
                'tradeReports' => [
                    'total' => 2, 'submitted' => 1, 'missing' => 1, 'missingTrades' => ['전기'],
                    'rows' => [
                        ['trade' => '배관', 'submitted' => true, 'submittedAt' => '16:30', 'headcount' => 5, 'submittedBy' => '박배관', 'entries' => 1, 'highlights' => ['3층 주배관 75% 완료']],
                        ['trade' => '전기', 'submitted' => false, 'submittedAt' => null, 'headcount' => 3, 'submittedBy' => null, 'entries' => 2, 'highlights' => ['트레이 포설']],
                    ],
                ],
                'expenses' => [
                    ['summary' => 'Home Depot 행거 자재', 'amount' => 245.50, 'status' => 'pending'],
                ],
                'actions' => [
                    'blockers' => [['title' => '2층 화기작업 승인', 'isBlocker' => true, 'dueOn' => '2026-12-08']],
                    'overdue' => [],
                    'doneToday' => [['kind' => '승인', 'title' => '고소작업 허가 완료']],
                    'tomorrow' => [['kind' => '준비', 'title' => '보안경 2박스 확보']],
                    'undated' => [],
                ],
            ],
            'narrative' => [
                'headline' => '자동 요약을 생성하지 못했습니다(집계는 정상).',
                'done' => ['3층 주배관 75% 완료', '2층 트레이 65% 완료'],
                'tomorrow' => ['3층 수압시험 준비'],
                'attention' => [],
                'aiFailed' => true,
            ],
        ]);

        $composed = app(DailyReportComposer::class)->closing($report->fresh(['site', 'closedBy']));

        // workToday/workTomorrow 중복 제거 검증 (금일 작업 실적·익일 계획 각 1회씩만)
        $this->assertSame(1, substr_count($composed['html'], '3층 주배관 75% 완료') - 1, '금일 작업 실적 목록에서 중복되지 않아야 한다(공종표 1회 + 실적 1회).');
        $this->assertSame(1, substr_count($composed['html'], '3층 수압시험 준비'));
        // 제출 대기 구분 검증
        $this->assertStringContainsString('제출 대기 (2건 접수)', $composed['html']);
        $this->assertStringContainsString('제출 대기 (2건 접수)', $composed['text']);
        // 지출 표 & AI 실패 시 DB actions 폴백 검증
        $this->assertStringContainsString('Home Depot 행거 자재', $composed['html']);
        $this->assertStringContainsString('$245.50', $composed['html']);
        $this->assertStringContainsString('[막힘] 2층 화기작업 승인', $composed['html']);
        $this->assertStringContainsString('[승인] 고소작업 허가 완료', $composed['html']);
        $this->assertStringContainsString('[준비] 보안경 2박스 확보', $composed['html']);
        $this->assertStringContainsString('[막힘] 2층 화기작업 승인', $composed['text']);
    }
}
