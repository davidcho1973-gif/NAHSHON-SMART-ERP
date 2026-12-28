<?php

namespace App\Support;

use App\Http\Controllers\OpsPhotoController;
use App\Models\AttendanceLog;
use App\Models\AttendanceQrCode;
use App\Models\BillingReceipt;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Equipment;
use App\Models\ExpensePreApproval;
use App\Models\Housing;
use App\Models\MemberRegistration;
use App\Models\MobileExpense;
use App\Models\PayApplication;
use App\Models\PayrollRun;
use App\Models\Project;
use App\Models\ProjectContract;
use App\Models\SafetyPermit;
use App\Models\Site;
use App\Models\SiteContractor;
use App\Models\SmartRecord;
use App\Models\SystemHeartbeat;
use App\Models\Team;
use App\Models\Vehicle;
use App\Models\VehicleRental;
use App\Models\Vendor;
use App\Services\Admin\ApplicantAdminService;
use App\Services\Admin\AttendanceLogAdminService;
use App\Services\Admin\BillingAdminService;
use App\Services\Admin\BoqSheetService;
use App\Services\Admin\CommunicationAdminService;
use App\Services\Admin\ContractAdminService;
use App\Services\Admin\CorrespondenceService;
use App\Services\Admin\CrewSetupService;
use App\Services\Admin\EmployeeAdminService;
use App\Services\Admin\EquipmentCheckAdminService;
use App\Services\Admin\EquipmentSheetService;
use App\Services\Admin\GuestLinkService;
use App\Services\Admin\ItemMasterService;
use App\Services\Admin\JobAccessService;
use App\Services\Admin\KakaoReminderAdminService;
use App\Services\Admin\LegacyActions;
use App\Services\Admin\MailDiagnosticsService;
use App\Services\Admin\OrgSettingService;
use App\Services\Admin\PayProfileService;
use App\Services\Admin\ProjectRegisterService;
use App\Services\Admin\ReportRecipientService;
use App\Services\Admin\SiteAdminService;
use App\Services\Admin\UserAccessService;
use App\Services\Alerts\UnifiedAlertService;
use App\Services\Attendance\AttendanceGeoService;
use App\Services\Attendance\DailyHeadcountService;
use App\Services\Attendance\SiteWifiService;
use App\Services\AttendanceQrService;
use App\Services\Auth\ManagerInvitationService;
use App\Services\CommandCenter\ConstructionCommandCenterService;
use App\Services\DashboardService;
use App\Services\DocumentExpiryService;
use App\Services\Drawings\DrawingMarkService;
use App\Services\Drawings\SectionDrawingService;
use App\Services\Finance\ClaimEditingService;
use App\Services\Finance\ClaimEvidenceAutomation;
use App\Services\Finance\ClaimEvidenceInboxService;
use App\Services\Finance\ClaimEvidenceService;
use App\Services\Finance\ClaimLineWorkspaceService;
use App\Services\Finance\ClaimSourceImportService;
use App\Services\Finance\ClaimSubmissionService;
use App\Services\Finance\ClaimToCashControlService;
use App\Services\Finance\ClaimWorklistService;
use App\Services\Finance\ContractChangeService;
use App\Services\Finance\ContractSheetImportService;
use App\Services\Finance\ExpenseReviewService;
use App\Services\Finance\GcClaimWorkbookService;
use App\Services\Finance\ProgressBillingDrafter;
use App\Services\Finance\ReceiptClaimConnector;
use App\Services\Finance\SiteCostLedger;
use App\Services\Finance\TransactionCostDeduplicator;
use App\Services\GeminiReceiptAnalyzer;
use App\Services\Hr\GlobalHrService;
use App\Services\IntegratedDocumentService;
use App\Services\Inventory\InventoryService;
use App\Services\Inventory\MaterialReceiptService;
use App\Services\Ops\DailyClosingService;
use App\Services\Ops\DailyPlanService;
use App\Services\Ops\DailyReportMailer;
use App\Services\Ops\OpsActionService;
use App\Services\Ops\OpsDigestService;
use App\Services\Ops\OpsIntakeService;
use App\Services\Ops\OpsLaborService;
use App\Services\Ops\TradeReportService;
use App\Services\Payroll\PayrollCalculator;
use App\Services\Payroll\PayrollExpenseConnector;
use App\Services\Procurement\ProcurementService;
use App\Services\Safety\SafetyPermitService;
use App\Services\Safety\SafetyWorkService;
use App\Services\Takeoff\AiJobQueue;
use App\Services\Wbs\ClaudeWbsAnalyzer;
use App\Services\Wbs\GeminiWbsAnalyzer;
use App\Services\Wbs\LaborAllocationService;
use App\Services\Wbs\WbsLaborService;
use App\Services\Wbs\WbsService;
use App\Services\Wbs\WeekBoardService;
use App\Services\Wbs\WeeklyPlanService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class SmartCompanyData
{
    public static function handle(string $method, array $args = [], string $siteId = 'ALL'): mixed
    {
        JobEndpointPolicy::authorizeLegacy(auth()->user(), $method, $args);

        return match ($method) {
            'api_getGlobalHrOverview' => self::globalHrOverview((string) ($args[0] ?? 'ALL')),
            'api_getTeamBoard' => self::teamBoard((string) ($args[0] ?? '')),
            'api_assignEmployeeTeam' => self::assignEmployeeTeam((int) ($args[0] ?? 0), $args[1] !== null && $args[1] !== '' ? (int) $args[1] : null),
            'api_getHRData' => self::realHrData($siteId),
            'api_getPersonnelList' => self::realPersonnel($siteId),
            'api_getPersonnelStats' => self::realPersonnelStats($siteId),
            'api_getGlobalAttendance' => self::realGlobalAttendance(),
            'api_getAttendanceLive' => self::realAttendanceLive($siteId),
            'api_getDailyTeamMatrix' => self::realDailyTeamMatrix($siteId),
            'api_getDailyAttendanceDetail', 'api_getAttendanceDetailed' => self::realDailyAttendanceDetail($siteId, (isset($args[1]) && is_string($args[1]) && $args[1] !== '') ? $args[1] : null),
            'api_getEmployeeDetail' => self::realEmployeeDetail((string) ($args[0] ?? ''), $siteId),
            'api_uploadEmployeePhoto' => ['success' => false, 'error' => '이 사진 등록 연결은 구현되지 않았습니다. 사진이 저장되지 않았습니다.'],
            'api_getHrDirectory' => self::hrDirectory($siteId),
            'api_getHrAttendanceRecords' => self::hrAttendanceRecords($args[0] ?? null, $args[1] ?? null, $args[2] ?? null),
            'api_getHrAttendanceEvents' => self::hrAttendanceEvents($args[0] ?? null, $args[1] ?? null, $args[2] ?? null),
            'api_getHrAttendanceSummary' => self::hrAttendanceSummary($args[0] ?? null, $args[1] ?? null, $args[2] ?? null),
            'api_clockIn' => self::clockIn($args[0] ?? null),
            'api_clockOut' => self::clockOut($args[0] ?? null),
            'api_requestCorrection' => self::requestCorrection($args[0] ?? null, $args[1] ?? null, $args[2] ?? null),
            'api_clockInWithGps' => self::clockInWithGps($args[0] ?? null, $args[1] ?? null, $args[2] ?? null, $args[3] ?? null, $args[4] ?? null, $args[5] ?? null),
            'api_syncOfflineAttendance' => self::syncOfflineAttendance($args[0] ?? []),
            'api_clockInWithTeamQr' => self::clockInWithTeamQr($args[0] ?? null, $args[1] ?? null),
            'api_submitNfcTag' => self::submitNfcTag($args[0] ?? null, $args[1] ?? null, $args[2] ?? null),
            'api_submitBatchPhotoScan' => self::submitBatchPhotoScan($args[0] ?? null, $args[1] ?? null, $args[2] ?? null, $args[3] ?? null, $args[4] ?? null),
            'api_getPendingAttendanceLogs' => self::getPendingAttendanceLogs($siteId),
            'api_approveAttendanceLog' => self::approveAttendanceLog($args[0] ?? null),
            'api_rejectAttendanceLog' => self::rejectAttendanceLog($args[0] ?? null),

            'api_getFinanceStats' => self::financeStats($siteId),
            'api_getExpenses' => self::expenses($siteId, true, is_array($args[0] ?? null) ? $args[0] : null),
            // 재무 목록 원클릭 승인/반려/지급 — 규칙은 ExpenseReviewService 한 곳에 있다.
            'api_reviewExpense' => self::reviewExpense((int) ($args[0] ?? 0), (string) ($args[1] ?? '')),
            'api_getPayrollDashboard' => self::payrollDashboard($args[1] ?? null, $siteId),
            'api_runPayroll' => self::runPayroll($args[1] ?? $args[0] ?? null, $siteId),
            'api_approvePayroll' => self::approvePayroll($args[0] ?? null),
            'api_payPayroll' => self::payPayroll($args[0] ?? null),
            'api_setupSite' => self::setupSite($args[0] ?? null, $args[1] ?? []),
            'api_getSetupWizardAssets' => self::getSetupWizardAssets(),

            'api_getEquipmentStats' => self::equipmentStats($siteId),
            'api_getEquipmentList' => self::equipmentList($siteId),
            'api_getToolStats' => self::toolStats(),
            'api_getToolList' => self::toolList(),
            'api_getToolTransactions' => self::toolTransactions(),
            'api_getInventoryDashboard' => self::inventoryDashboard($siteId),
            'api_getInventoryAssetDetail' => self::inventoryAssetDetail((string) ($args[0] ?? '')),

            // 자재·장비 대장 정리 — 내보내기 · 골라 지우기 · 전부 비우기.
            // 장비를 지우면 수불 이력과 QR 점검 기록이 CASCADE 로 함께 사라지므로,
            // 지우기 전에 그 숫자를 세어 보여 준다(EquipmentSheetService 주석).
            'api_exportEquipment' => app(EquipmentSheetService::class)
                ->export($siteId, (string) ($args[0] ?? 'ALL')),
            'api_deleteEquipmentMany' => app(EquipmentSheetService::class)
                ->deleteMany(is_array($args[0] ?? null) ? $args[0] : []),
            'api_clearEquipment' => app(EquipmentSheetService::class)->clear(
                $siteId,
                (string) ($args[0] ?? 'ALL'),
                is_string($args[1] ?? null) ? $args[1] : '',
                (bool) ($args[2] ?? false),
            ),
            'api_processInventoryPhotos', 'setupInventorySheets', 'setupInventoryFolders' => ['success' => true, 'processed' => 0, 'saved' => 0, 'errors' => 0, 'results' => []],

            'api_getAlerts' => self::alerts($args[0] ?? 'all'),
            'api_updateAlertStatus' => self::updateAlertStatus((string) ($args[0] ?? ''), (string) ($args[1] ?? '')),
            'api_getSafetyWorkItems' => self::safetyWorkItems($siteId),
            'api_saveSafetyWorkItems' => self::saveSafetyWorkItems($args[0] ?? [], $siteId),
            'api_clearSafetyWork' => self::clearSafetyWork($siteId),
            'api_deleteSafetyWork' => app(SafetyWorkService::class)->deleteWork((string) ($args[0] ?? ''), $siteId),
            'api_generateSafetyPlan' => self::generateSafetyPlan($args[0] ?? null, $siteId),
            'api_saveSafetyPlan' => app(SafetyWorkService::class)->savePlan((string) ($args[0] ?? ''), is_array($args[1] ?? null) ? $args[1] : [], (bool) ($args[2] ?? false)),
            'api_issuePermitsForCard' => app(SafetyPermitService::class)->issueFromCard((string) ($args[0] ?? ''), auth()->id()),
            'api_getCardPermits' => ['success' => true, 'permits' => app(SafetyPermitService::class)->forWorkCode((string) ($args[0] ?? ''))],
            'api_actPermit' => app(SafetyPermitService::class)->act((int) ($args[0] ?? 0), (string) ($args[1] ?? ''), auth()->id(), ($args[2] ?? null) !== null ? (string) $args[2] : null),
            'api_recommendSafetyProgress' => self::recommendSafetyProgress($args[0] ?? null, $siteId),
            'api_getOpsDashboard' => app(DashboardService::class)->overview($siteId),
            'api_getLaborAllocation' => app(LaborAllocationService::class)->forSite((string) ($args[0] ?? $siteId)),

            // 현장 WiFi(BSSID) 등록 — 하이브리드 자동 출퇴근의 실내 확인 기반
            'api_setMySiteGeofence' => self::setMySiteGeofence($args[0] ?? null, $args[1] ?? null, $args[2] ?? null, $args[3] ?? null),
            'api_getGeofenceSites' => self::getGeofenceSites(),
            'api_suggestSiteGeofence' => self::suggestSiteGeofence($args[0] ?? null),

            // 장비 사용 점검 — QR 로 들어온 기록을 보고, 못 쓰게 세워 둔 장비를 풀고,
            // 질문지를 고친다.
            'api_getEquipmentChecks' => app(EquipmentCheckAdminService::class)
                ->board($siteId, (int) ($args[0] ?? 14)),
            'api_clearEquipmentBlock' => app(EquipmentCheckAdminService::class)
                ->clearBlock($args[0] ?? null, isset($args[1]) && is_string($args[1]) ? $args[1] : null),
            'api_getEquipmentChecklistTemplates' => app(EquipmentCheckAdminService::class)->templates(),
            'api_saveEquipmentChecklistItem' => app(EquipmentCheckAdminService::class)
                ->saveItem($args[0] ?? null, is_array($args[1] ?? null) ? $args[1] : []),
            'api_finalizeAttendanceNow' => self::finalizeAttendanceNow($args[0] ?? null),
            // 회사 구분(자사/협력사) — 작업자 간편 등록의 고용 형태가 여기서 정해진다.
            'api_getCompanyTypes' => self::companyTypes(),
            'api_setCompanyType' => self::setCompanyType($args[0] ?? null, (string) ($args[1] ?? '')),

            // 계정 · 권한 관리 (Filament Access Control 을 SPA 로 옮긴 것).
            // 권한 판단은 전부 서비스 안에서 한다 — 화면에서 버튼을 숨기는 건 방어가 아니다.
            'api_getUserAccessList' => app(UserAccessService::class)->list(),
            'api_createManagerInvitation' => app(ManagerInvitationService::class)->issue(is_array($args[0] ?? null) ? $args[0] : []),
            'api_revokeManagerInvitation' => app(ManagerInvitationService::class)->revoke((int) ($args[0] ?? 0)),
            'api_revokeNewManagerInvitation' => app(ManagerInvitationService::class)->revokeNew((int) ($args[0] ?? 0)),
            'api_getUserAccessOptions' => app(UserAccessService::class)->options(),
            'api_setJobAccess' => app(JobAccessService::class)->save((int) ($args[0] ?? 0), is_array($args[1] ?? null) ? $args[1] : []),
            'api_saveUserAccess' => app(UserAccessService::class)->save(is_array($args[0] ?? null) ? $args[0] : []),
            'api_setUserAccessStatus' => app(UserAccessService::class)->setStatus((int) ($args[0] ?? 0), (string) ($args[1] ?? '')),
            'api_deleteUserAccess' => app(UserAccessService::class)->delete((int) ($args[0] ?? 0)),

            // 출퇴근 기록 수정 (Filament AttendanceLogResource 를 SPA 로 옮긴 것).
            'api_getAttendanceLogs' => app(AttendanceLogAdminService::class)->list(is_array($args[0] ?? null) ? $args[0] : []),
            'api_getAttendanceLogOptions' => app(AttendanceLogAdminService::class)->options(),
            'api_getAttendanceLogHistory' => app(AttendanceLogAdminService::class)->history((int) ($args[0] ?? 0)),
            'api_saveAttendanceLog' => app(AttendanceLogAdminService::class)->save(is_array($args[0] ?? null) ? $args[0] : []),
            'api_setAttendanceLogStatus' => app(AttendanceLogAdminService::class)->setStatus((int) ($args[0] ?? 0), (string) ($args[1] ?? '')),
            'api_deleteAttendanceLog' => app(AttendanceLogAdminService::class)->delete((int) ($args[0] ?? 0)),
            'api_restoreAttendanceLog' => app(AttendanceLogAdminService::class)->restore((int) ($args[0] ?? 0)),

            // 임금 프로필 (Filament EmployeePayrollProfileResource 를 SPA 로 옮긴 것).
            'api_getPayProfiles' => app(PayProfileService::class)->list(),
            'api_getPayProfileOptions' => app(PayProfileService::class)->options(),
            'api_savePayProfile' => app(PayProfileService::class)->save(is_array($args[0] ?? null) ? $args[0] : []),
            'api_deletePayProfile' => app(PayProfileService::class)->delete((int) ($args[0] ?? 0)),

            // 현장 · 프로젝트 (Filament SiteResource / ProjectResource 를 SPA 로 옮긴 것).
            // api_saveSiteWifi 와 이름이 겹치지 않도록 Admin 접미사를 붙인다.
            'api_getSiteAdmin' => app(SiteAdminService::class)->list(),
            'api_getSiteAdminOptions' => app(SiteAdminService::class)->options(),
            'api_saveSiteAdmin' => app(SiteAdminService::class)->saveSite(is_array($args[0] ?? null) ? $args[0] : []),
            'api_saveProjectAdmin' => app(SiteAdminService::class)->saveProject(is_array($args[0] ?? null) ? $args[0] : []),
            'api_deleteSiteAdmin' => app(SiteAdminService::class)->deleteSite((int) ($args[0] ?? 0)),
            'api_deleteProjectAdmin' => app(SiteAdminService::class)->deleteProject((int) ($args[0] ?? 0)),

            // 메신저 방 · 메시지 관리 (Filament CommunicationRoom/Message 를 SPA 로 옮긴 것).
            'api_getCommunicationAdmin' => app(CommunicationAdminService::class)->list(
                is_array($args[0] ?? null) ? $args[0] : []
            ),
            'api_getCommunicationAdminOptions' => app(CommunicationAdminService::class)->options(),
            'api_saveCommunicationRoom' => app(CommunicationAdminService::class)->saveRoom(is_array($args[0] ?? null) ? $args[0] : []),
            'api_syncCommunicationRoomMembers' => app(CommunicationAdminService::class)->syncRoomMembers((int) ($args[0] ?? 0)),
            'api_deleteCommunicationRoom' => app(CommunicationAdminService::class)->deleteRoom((int) ($args[0] ?? 0)),
            'api_saveCommunicationMessage' => app(CommunicationAdminService::class)->saveMessage(is_array($args[0] ?? null) ? $args[0] : []),
            'api_deleteCommunicationMessage' => app(CommunicationAdminService::class)->deleteMessage((int) ($args[0] ?? 0)),

            // 품목 · 분류 마스터 (Filament Item/ItemCategory 를 SPA 로 옮긴 것).
            'api_getItemMaster' => app(ItemMasterService::class)->list(),
            'api_getItemMasterOptions' => app(ItemMasterService::class)->options(),
            'api_saveItem' => app(ItemMasterService::class)->saveItem(is_array($args[0] ?? null) ? $args[0] : []),
            'api_saveItemCategory' => app(ItemMasterService::class)->saveCategory(is_array($args[0] ?? null) ? $args[0] : []),
            'api_deleteItem' => app(ItemMasterService::class)->deleteItem((int) ($args[0] ?? 0)),
            'api_deleteItemCategory' => app(ItemMasterService::class)->deleteCategory((int) ($args[0] ?? 0)),

            // 제출물 대장 + 물량/BOQ — 시방·도면에서 뽑은 계약 요구 추적 (703K 에서 시작).
            // 대장은 현장의 것이다 — 화면이 고른 현장을 그대로 넘긴다.
            'api_getSubmittals' => app(ProjectRegisterService::class)->listSubmittals((($args[0] ?? null) !== null) ? (int) $args[0] : null, $siteId),
            // 조항 → 관련 도면 찾기(AI 미사용 — 대장·본문·공종 신호로)
            'api_relatedDrawings' => app(ProjectRegisterService::class)->relatedDrawings((int) ($args[0] ?? 0)),
            'api_saveSubmittal' => app(ProjectRegisterService::class)->saveSubmittal(is_array($args[0] ?? null) ? $args[0] : []),
            // 조항 → 업체 자료 요청서(문서함 편철)
            'api_requestVendorData' => AiJobQueue::push(
                'vendor_request', 'submittal', (int) ($args[0] ?? 0),
                '업체 자료요청서 작성',
                ['vendor' => isset($args[1]) ? (string) $args[1] : null],
            ),
            // 제출물 소통 — 담당자·요청 메일·자료 연결·원청 전달·이력
            'api_submittalComms' => app(ProjectRegisterService::class)->submittalComms(
                (string) ($args[0] ?? ''),
                (int) ($args[1] ?? 0),
                is_array($args[2] ?? null) ? $args[2] : [],
            ),
            // 제품 자료 AI 웹 조사 → 후보 중 고른 것을 문서함에 편철·연결
            'api_researchSubmittal' => AiJobQueue::push(
                'research', 'submittal', (int) ($args[0] ?? 0), 'AI 자료 조사'
            ),
            // 번호표로 진행 상태를 묻는 곳 — 오래 걸리는 AI 작업은 전부 이 문을 쓴다.
            'api_getAiJob' => AiJobQueue::status((int) ($args[0] ?? 0)),
            'api_fileSubmittalResearch' => app(ProjectRegisterService::class)->fileSubmittalResearch((int) ($args[0] ?? 0), (int) ($args[1] ?? -1)),
            'api_getBoq' => app(ProjectRegisterService::class)->listBoq((($args[0] ?? null) !== null) ? (int) $args[0] : null, $siteId),
            'api_saveBoqItem' => app(ProjectRegisterService::class)->saveBoqItem(is_array($args[0] ?? null) ? $args[0] : []),

            // 물량 대장을 표 파일로 주고받는다 — 내보내기 · 올리기 · 비우기.
            // 지금까지 대장에 줄을 «새로 넣는» 길이 아예 없었다(수정은 기존 줄만 고친다).
            'api_exportBoq' => app(BoqSheetService::class)->export($args[0] ?? null),
            'api_deleteBoqItem' => app(BoqSheetService::class)->deleteItem($args[0] ?? null),
            'api_clearBoq' => app(BoqSheetService::class)->clear(
                $args[0] ?? null,
                is_string($args[1] ?? null) ? $args[1] : '',
                (bool) ($args[2] ?? false),
            ),
            'api_importBoq' => app(BoqSheetService::class)->import(
                $args[0] ?? null,
                is_string($args[1] ?? null) ? $args[1] : '',
                ($args[2] ?? 'replace') === 'append' ? 'append' : 'replace',
            ),
            // 대장 한 줄 → 그 줄을 뽑아 온 원본 문서. 대장과 근거가 한 화면에 있게.
            'api_getSourceDocument' => app(ProjectRegisterService::class)->sourceDocument((int) ($args[0] ?? 0)),

            // 조직 설정 — 이 배포가 누구의 것인지. 고객사 관리자가 직접 고친다.
            'api_getOrgSettings' => app(OrgSettingService::class)->load(),
            'api_getCrewSetup' => app(CrewSetupService::class)->overview(),
            'api_getKakaoReminders' => app(KakaoReminderAdminService::class)->overview(),
            'api_saveKakaoReminder' => app(KakaoReminderAdminService::class)->save(is_array($args[0] ?? null) ? $args[0] : []),
            'api_saveCrewCompany' => app(CrewSetupService::class)->saveCompany(is_array($args[0] ?? null) ? $args[0] : []),
            'api_saveCrewTeam' => app(CrewSetupService::class)->saveTeam(is_array($args[0] ?? null) ? $args[0] : []),
            'api_assignCrewEmployee' => app(CrewSetupService::class)->assign(is_array($args[0] ?? null) ? $args[0] : []),
            'api_saveOrgSettings' => app(OrgSettingService::class)->save(is_array($args[0] ?? null) ? $args[0] : []),

            // 직원 등록 · 수정 (Filament EmployeeResource 를 SPA 로 옮긴 것).
            // 화면 자체 현장 필터가 비어 있으면 상단 전환기를 따른다 — 화면에서 직접
            // 고른 값이 있으면 그게 이긴다(사람이 고른 것이 자동보다 우선).
            'api_getEmployeeAdminList' => app(EmployeeAdminService::class)->list(
                self::withSiteDefault(is_array($args[0] ?? null) ? $args[0] : [], $siteId),
            ),
            'api_getEmployeeAdminOptions' => app(EmployeeAdminService::class)->options(),
            'api_saveEmployeeAdmin' => app(EmployeeAdminService::class)->save(is_array($args[0] ?? null) ? $args[0] : []),
            // 이름을 치면 서류에서 읽어 둔 국적·비자·입출국을 미리 채운다.
            'api_lookupPersonnelFacts' => app(EmployeeAdminService::class)->lookupPersonnelFacts(is_array($args[0] ?? null) ? $args[0] : []),
            // 현장 QR 등록자 «확인» — 회사·팀·(자사일 때) 시급 셋만 정하면 끝난다.
            'api_confirmSelfRegistration' => app(EmployeeAdminService::class)->confirmSelfRegistration(
                (int) ($args[0] ?? 0),
                is_array($args[1] ?? null) ? $args[1] : [],
            ),
            'api_deleteEmployeeAdmin' => app(EmployeeAdminService::class)->delete((int) ($args[0] ?? 0)),
            // 직원 정보를 그대로 써서 로그인 계정을 만든다 — 이름·이메일을 또 치지 않는다.
            'api_grantEmployeeAccount' => app(EmployeeAdminService::class)->grantAccount(
                (int) ($args[0] ?? 0),
                is_array($args[1] ?? null) ? $args[1] : []
            ),

            // 원청 계약 · 서류 (Filament ProjectContractResource 를 SPA 로 옮긴 것).
            // 서류 업로드만 multipart 라 별도 라우트(admin.contract-document.upload)를 쓴다.
            'api_getContracts' => app(ContractAdminService::class)->list(
                self::withSiteDefault(is_array($args[0] ?? null) ? $args[0] : [], $siteId),
            ),
            'api_getContractOptions' => app(ContractAdminService::class)->options(),
            'api_getContractDocuments' => app(ContractAdminService::class)->documents((int) ($args[0] ?? 0)),
            'api_saveContract' => app(ContractAdminService::class)->save(is_array($args[0] ?? null) ? $args[0] : []),
            'api_deleteContract' => app(ContractAdminService::class)->delete((int) ($args[0] ?? 0)),
            'api_deleteContractDocument' => app(ContractAdminService::class)->deleteDocument((int) ($args[0] ?? 0)),

            // 기성 청구 · 수금 — 수주 계약의 청구 원장 (재무 대시보드 수금 카드의 데이터 공급원).
            // 조회 3개는 api_get* 접두사라 읽기전용 계정 게이트·프론트 캐시가 그대로 작동하고,
            // 쓰기 6개는 read-only 계정에 403 이 떨어진다. 산식·전이 규칙은 서비스 안에서 방어한다.
            'api_getClaimWorklist' => app(ClaimWorklistService::class)->get((array) ($args[0] ?? [])),
            'api_getClaimSubmissionWorkspace' => app(ClaimSubmissionService::class)->workspace((int) ($args[0] ?? 0)),
            'api_saveClaimSubmissionEvidence' => app(ClaimSubmissionService::class)->saveEvidence((array) ($args[0] ?? [])),
            'api_prepareClaimSubmission' => app(ClaimSubmissionService::class)->prepare((int) ($args[0] ?? 0), (bool) ($args[1] ?? false)),
            'api_transitionClaimSubmission' => app(ClaimSubmissionService::class)->transition((array) ($args[0] ?? [])),
            'api_getBillingContracts' => app(BillingAdminService::class)->getBillingContracts(is_array($args[0] ?? null) ? $args[0] : []),
            'api_getClaimEvidence' => app(ClaimEvidenceService::class)->getLedger((int) ($args[0] ?? 0)),
            'api_getClaimLineWorkspace' => app(ClaimLineWorkspaceService::class)->get((int) ($args[0] ?? 0), (int) ($args[1] ?? 0), (int) ($args[2] ?? 1)),
            'api_attachClaimDocument' => app(ClaimEvidenceInboxService::class)->attachDocument((array) ($args[0] ?? [])),
            'api_getClaimEvidenceSources' => app(ClaimEvidenceService::class)->searchSources((int) ($args[0] ?? 0), (string) ($args[1] ?? '')),
            'api_saveClaimEvidenceRequirements' => app(ClaimEvidenceService::class)->saveRequirements((array) ($args[0] ?? [])),
            'api_getClaimEditor' => app(ClaimEditingService::class)->workspace((int) ($args[0] ?? 0)),
            'api_saveClaimEditDraft' => app(ClaimEditingService::class)->save((array) ($args[0] ?? [])),
            'api_commitClaimEditDraft' => app(ClaimEditingService::class)->commit((array) ($args[0] ?? [])),
            'api_askClaimDrawing' => app(ClaimEditingService::class)->ask((array) ($args[0] ?? [])),
            'api_prepareClaimEditor' => app(ClaimEditingService::class)->prepare((int) ($args[0] ?? 0), (string) ($args[1] ?? '')),
            'api_bulkClaimEdit' => app(ClaimEditingService::class)->bulk((array) ($args[0] ?? [])),
            'api_saveClaimDrawingImage' => app(ClaimEditingService::class)->saveDrawingImage((array) ($args[0] ?? [])),
            'api_getClaimEvidenceInbox' => app(ClaimEvidenceAutomation::class)->workspace((int) ($args[0] ?? 0), (array) ($args[1] ?? [])),
            'api_matchClaimEvidence' => app(ClaimEvidenceAutomation::class)->enqueue((int) ($args[0] ?? 0)),
            'api_reviewClaimEvidence' => app(ClaimEvidenceInboxService::class)->review((array) ($args[0] ?? [])),
            'api_saveClaimLine' => app(ClaimEvidenceService::class)->saveLine(is_array($args[0] ?? null) ? $args[0] : []),
            'api_recordInstallation' => app(ClaimEvidenceService::class)->recordInstallation(is_array($args[0] ?? null) ? $args[0] : []),
            'api_saveClaimRecord' => app(ClaimEvidenceService::class)->saveRecord(is_array($args[0] ?? null) ? $args[0] : []),
            'api_reviewClaimRecord' => app(ClaimEvidenceService::class)->reviewRecord(is_array($args[0] ?? null) ? $args[0] : []),
            'api_draftClaimEvidence' => app(ClaimEvidenceService::class)->draft((int) ($args[0] ?? 0), isset($args[1]) ? (string) $args[1] : null),
            'api_getClaimPacket' => app(ClaimEvidenceService::class)->getPacket((int) ($args[0] ?? 0)),
            'api_getSectionLines' => app(SectionDrawingService::class)->sectionLines((int) ($args[0] ?? 0)),
            'api_getSheetMarks' => app(DrawingMarkService::class)->sheet((int) ($args[0] ?? 0), (string) ($args[1] ?? '')),
            'api_saveDrawingMark' => app(DrawingMarkService::class)->save(is_array($args[0] ?? null) ? $args[0] : []),
            'api_setSheetScale' => app(DrawingMarkService::class)->setScale((int) ($args[0] ?? 0), (string) ($args[1] ?? ''), $args[2] ?? null, (string) ($args[3] ?? '')),
            'api_deleteDrawingMark' => app(DrawingMarkService::class)->delete((int) ($args[0] ?? 0)),
            'api_listGcClaims' => app(GcClaimWorkbookService::class)->applications((int) ($args[0] ?? 0)),
            'api_previewGcClaim' => app(GcClaimWorkbookService::class)->preview((int) ($args[0] ?? 0)),
            'api_getReceiptClaims' => app(ReceiptClaimConnector::class)->view((int) ($args[0] ?? 0)),
            // 현장 손익표 — 계약 줄마다 받을 돈 대 들어간 돈, 그리고 BOQ 줄 → 계약 줄 연결.
            'api_getSiteCostReport' => app(SiteCostLedger::class)->report((int) ($args[0] ?? 0)),
            'api_getSiteCostLinks' => app(SiteCostLedger::class)->links((int) ($args[0] ?? 0)),
            'api_linkBoqToContractLine' => app(SiteCostLedger::class)->link(is_array($args[0] ?? null) ? $args[0] : []),
            'api_getClaimToCashReport' => app(ClaimToCashControlService::class)->evaluateContract((int) ($args[0] ?? 0), (float) ($args[1] ?? 0)),
            'api_syncDeferredReceiptClaims' => app(ClaimToCashControlService::class)->syncDeferredReceipts((int) ($args[0] ?? 0)),
            'api_mergeDuplicateExpense' => app(TransactionCostDeduplicator::class)->linkAsSupportingEvidence(
                (int) (($args[0]['canonicalExpenseId'] ?? 0)),
                (int) (($args[0]['supportingExpenseId'] ?? 0)),
                isset($args[0]['transactionGroupKey']) ? (string) $args[0]['transactionGroupKey'] : null,
                isset($args[0]['note']) ? (string) $args[0]['note'] : null,
            ),
            'api_linkReceiptLine' => app(ReceiptClaimConnector::class)->link(is_array($args[0] ?? null) ? $args[0] : []),
            'api_submitRfi' => app(ContractChangeService::class)->submit(is_array($args[0] ?? null) ? $args[0] : []),
            'api_decideRfi' => app(ContractChangeService::class)->decide(is_array($args[0] ?? null) ? $args[0] : []),
            'api_linkExpenseToChange' => app(ContractChangeService::class)->linkExpense(is_array($args[0] ?? null) ? $args[0] : []),
            'api_previewContractSheet' => app(ContractSheetImportService::class)->preview((int) ($args[0] ?? 0)),
            'api_importContractSheet' => app(ContractSheetImportService::class)->import(is_array($args[0] ?? null) ? $args[0] : []),
            'api_importClaimSource' => app(ClaimSourceImportService::class)->import((int) ($args[0] ?? 0), is_array($args[1] ?? null) ? $args[1] : [], (int) ($args[2] ?? 0), (int) ($args[3] ?? 0)),
            'api_getBillings' => app(BillingAdminService::class)->getBillings((int) ($args[0] ?? 0)),
            'api_getBillingOptions' => app(BillingAdminService::class)->getBillingOptions(),
            'api_saveBilling' => app(BillingAdminService::class)->saveBilling(is_array($args[0] ?? null) ? $args[0] : []),
            'api_updateCollectionFollowup' => app(BillingAdminService::class)->updateCollectionFollowup(is_array($args[0] ?? null) ? $args[0] : []),
            'api_draftBillingFromProgress' => app(ProgressBillingDrafter::class)->draft((int) ($args[0] ?? 0), isset($args[1]) ? (string) $args[1] : null),
            'api_setBillingStatus' => app(BillingAdminService::class)->setBillingStatus(is_array($args[0] ?? null) ? $args[0] : []),
            'api_deleteBilling' => app(BillingAdminService::class)->deleteBilling((int) ($args[0] ?? 0)),
            'api_saveBillingReceipt' => app(BillingAdminService::class)->saveBillingReceipt(is_array($args[0] ?? null) ? $args[0] : []),
            'api_assignBillingReceipt' => app(BillingAdminService::class)->assignBillingReceipt(is_array($args[0] ?? null) ? $args[0] : []),
            'api_deleteBillingReceipt' => app(BillingAdminService::class)->deleteBillingReceipt((int) ($args[0] ?? 0)),

            // 입사지원 → 면접 → 안전교육 → 배지 → 활성화 (Filament MemberRegistrationResource).
            // 배지 사진 업로드만 multipart 라 별도 라우트를 쓴다.
            'api_getApplicants' => app(ApplicantAdminService::class)->list(is_array($args[0] ?? null) ? $args[0] : []),
            'api_getApplicantOptions' => app(ApplicantAdminService::class)->options(),
            'api_inviteApplicant' => app(ApplicantAdminService::class)->invite(is_array($args[0] ?? null) ? $args[0] : []),
            'api_setApplicantInterview' => app(ApplicantAdminService::class)->setInterview((int) ($args[0] ?? 0), (string) ($args[1] ?? ''), $args[2] ?? null),
            'api_setApplicantSafety' => app(ApplicantAdminService::class)->setSafetyTraining((int) ($args[0] ?? 0), $args[1] ?? null, $args[2] ?? null),
            'api_registerApplicantBadge' => app(ApplicantAdminService::class)->registerBadge((int) ($args[0] ?? 0), is_array($args[1] ?? null) ? $args[1] : []),
            'api_activateApplicant' => app(ApplicantAdminService::class)->activate((int) ($args[0] ?? 0)),
            'api_rejectApplicant' => app(ApplicantAdminService::class)->reject((int) ($args[0] ?? 0), $args[1] ?? null),
            'api_resyncApplicant' => app(ApplicantAdminService::class)->resync((int) ($args[0] ?? 0)),

            // 오늘 출역 현황 — 직접고용은 시간, 협력사는 인원 관점으로 나눠 본다.
            'api_getDailyHeadcount' => app(DailyHeadcountService::class)->today(
                self::resolveSiteId(($args[0] ?? null) !== null && $args[0] !== '' ? (string) $args[0] : $siteId),
                ($args[1] ?? null) ? (string) $args[1] : null
            ),
            'api_getSiteWifi' => app(SiteWifiService::class)->list((string) ($args[0] ?? $siteId)),
            'api_saveSiteWifi' => app(SiteWifiService::class)->save((string) ($args[0] ?? ''), is_array($args[1] ?? null) ? $args[1] : [], auth()->id()),
            'api_deleteSiteWifi' => app(SiteWifiService::class)->delete((int) ($args[0] ?? 0)),
            'api_getConstructionCommandCenter' => self::commandCenter($siteId),
            // 프로젝트 코드는 화면이 넘긴다. 없으면 그 사실을 말한다 — 예전에는 특정
            // 고객사의 프로젝트 코드로 넘어가서, 새 현장 화면에 남의 공정표가 뜰 수 있었다.
            'api_getProjectWbsTree' => self::wbsTree((string) ($args[0] ?? ''), $siteId),
            'api_getProjectProgressSummary' => self::projectProgressSummary((string) ($args[0] ?? ''), $siteId),
            'api_markWbsStatus' => app(WbsService::class)->markStatus((string) ($args[0] ?? ''), (string) ($args[1] ?? '')),
            'api_createSafetyCardForWbs' => app(WbsService::class)->createSafetyCard(
                (string) ($args[0] ?? ''),
                ($args[1] ?? null) ? (string) $args[1] : null,
                auth()->id()
            ),
            'api_assignSafetySigner' => app(WbsLaborService::class)->assignEmployee(
                (int) ($args[0] ?? 0),
                ($args[1] ?? null) !== null ? (int) $args[1] : null
            ),
            'api_getWbsLabor' => app(WbsLaborService::class)->laborFor((string) ($args[0] ?? '')),
            // 주간 리듬(LPS): 3주 선행 뷰 + 지난주 PPC / 이번 주 약속 토글.
            'api_getWeeklyPlan' => app(WeeklyPlanService::class)->lookahead((string) ($args[0] ?? ''), $siteId),
            'api_toggleWeekCommit' => app(WeeklyPlanService::class)->toggleCommit((string) ($args[0] ?? '')),
            'api_getAssignableEmployees' => self::assignableEmployees($siteId, ($args[0] ?? null) ? (string) $args[0] : null),
            'api_getTodayWbsWork' => app(WbsService::class)->todayWork((string) ($args[0] ?? ''), $siteId),
            'api_getWbsPickList' => app(WbsService::class)->pickList((string) ($args[0] ?? ''), $siteId, ($args[1] ?? null) ? (string) $args[1] : null),
            'api_addManualWbsWork' => app(WbsService::class)->addManualActivity((string) ($args[0] ?? ''), is_array($args[1] ?? null) ? $args[1] : [], $siteId, auth()->id()),
            'api_updateWbsRow' => app(WbsService::class)->updateRow((string) ($args[0] ?? ''), is_array($args[1] ?? null) ? $args[1] : []),
            // 기준 행 바로 뒤에 같은 레벨의 행을 끼워 넣는다 — 계획 중간에 빠진 작업을 넣기 위해.
            'api_insertWbsRow' => app(WbsService::class)->insertAfter((string) ($args[0] ?? ''), is_array($args[1] ?? null) ? $args[1] : [], auth()->id()),
            'api_processWbsManual' => self::processWbsManual((string) ($args[0] ?? ''), $siteId),

            // 손님 전용 링크 — 로그인 없이 현장 공정 현황만 보는 열람 토큰. 발급·회수는
            // 관리자·현장소장만(서비스 안에서 검사) — api_get 접두사의 열람 전용 통과와 별개다.
            'api_getGuestLinks' => app(GuestLinkService::class)->list((string) ($args[0] ?? $siteId)),
            'api_createGuestLink' => app(GuestLinkService::class)->create(
                (string) ($args[0] ?? ''),
                ($args[1] ?? null) !== null ? (string) $args[1] : null,
                is_numeric($args[2] ?? null) ? (int) $args[2] : null,
            ),
            'api_revokeGuestLink' => app(GuestLinkService::class)->revoke((int) ($args[0] ?? 0)),

            // 이번 주 작업판 — 공종별로, 현장의 말로, 한 주. 정식 공정표와 별개의 사실.
            'api_getWeekBoard' => app(WeekBoardService::class)->board($siteId, ($args[0] ?? null) !== null ? (string) $args[0] : null),
            // 공정별 도면 — 계약서 공정마다 쓸 도면(도면 번호로 잇는다).
            'api_getSectionDrawings' => app(SectionDrawingService::class)->board($siteId),
            'api_setSectionSheets' => app(SectionDrawingService::class)->setSheets((int) ($args[0] ?? 0), is_array($args[1] ?? null) ? $args[1] : [], isset($args[2]) ? (int) $args[2] : null),
            'api_saveWorkSection' => app(SectionDrawingService::class)->saveSection(is_array($args[0] ?? null) ? $args[0] : [], $siteId),
            'api_updateDrawingSheet' => app(SectionDrawingService::class)->updateSheet((int) ($args[0] ?? 0), isset($args[1]) ? (string) $args[1] : null, isset($args[2]) ? (string) $args[2] : null),
            // 3주 나란히 — 지난주 · 이번 주 · 다음 주. 가운데가 보고 있는 주.
            'api_getWeekBoard3Weeks' => app(WeekBoardService::class)->threeWeeks($siteId, ($args[0] ?? null) !== null ? (string) $args[0] : null),
            'api_saveWeekBoardLine' => app(WeekBoardService::class)->save(is_array($args[0] ?? null) ? $args[0] : [], $siteId),
            'api_setWeekBoardStatus' => app(WeekBoardService::class)->setStatus(
                (int) ($args[0] ?? 0), (string) ($args[1] ?? ''), ($args[2] ?? null) !== null ? (string) $args[2] : null,
            ),
            'api_deleteWeekBoardLine' => app(WeekBoardService::class)->delete((int) ($args[0] ?? 0)),
            'api_saveWeekBoardLines' => app(WeekBoardService::class)->saveMany(
                is_array($args[0] ?? null) ? $args[0] : [], $siteId,
                ($args[1] ?? null) !== null ? (string) $args[1] : null,
                ($args[2] ?? null) !== null ? (string) $args[2] : null,
            ),
            'api_carryOverWeekBoard' => app(WeekBoardService::class)->carryOver($siteId, ($args[0] ?? null) !== null ? (string) $args[0] : null),

            // 조달 관리 (공정관리 하위 — 발주·조달성 공정의 납기 추적)
            'api_getProcurement' => app(ProcurementService::class)->list((string) ($args[0] ?? ''), $siteId),
            'api_updateProcurement' => app(ProcurementService::class)->update(
                (string) ($args[0] ?? ''),
                (string) ($args[1] ?? ''),
                is_array($args[2] ?? null) ? $args[2] : [],
                $siteId,
                auth()->id()
            ),

            // 자재 입고 (자재·장비 하위 — 공정표 없이, 수량과 함께)
            'api_getMaterialReceipts' => app(MaterialReceiptService::class)->list(
                $siteId,
                ($args[0] ?? null) !== null ? (string) $args[0] : null,
                ($args[1] ?? null) !== null ? (string) $args[1] : null,
            ),
            'api_saveMaterialReceipt' => app(MaterialReceiptService::class)->save(
                is_array($args[0] ?? null) ? $args[0] : [],
                $siteId,
                auth()->id(),
            ),
            'api_confirmMaterialReceipt' => app(MaterialReceiptService::class)->confirm(
                (int) ($args[0] ?? 0),
                ! isset($args[1]) || (bool) $args[1],
            ),
            'api_deleteMaterialReceipt' => app(MaterialReceiptService::class)->delete((int) ($args[0] ?? 0)),

            // 문서통합관리 (공정관리 하위 SPA 페이지)
            'api_getDocDashboard' => app(IntegratedDocumentService::class)->dashboard(self::resolveSiteId($siteId)),
            'api_getDocFolders' => app(IntegratedDocumentService::class)->folders(self::resolveSiteId($siteId)),
            'api_getDocFolder' => app(IntegratedDocumentService::class)->browse(self::resolveSiteId($siteId), (string) ($args[0] ?? '03')),
            'api_getDocDetail' => app(IntegratedDocumentService::class)->detail((int) ($args[0] ?? 0)),
            'api_searchDocs' => app(IntegratedDocumentService::class)->search(self::resolveSiteId($siteId), (string) ($args[0] ?? '')),
            'api_confirmDoc' => app(IntegratedDocumentService::class)->confirm((int) ($args[0] ?? 0), ($args[1] ?? null) !== null && $args[1] !== '' ? (string) $args[1] : null),
            'api_deleteDoc' => app(IntegratedDocumentService::class)->deleteDocument((int) ($args[0] ?? 0)),
            'api_linkDoc' => app(IntegratedDocumentService::class)->linkDocument((int) ($args[0] ?? 0), is_array($args[1] ?? null) ? $args[1] : []),
            'api_getDocsForEntity' => app(IntegratedDocumentService::class)->forEntity((string) ($args[0] ?? ''), $args[1] ?? 0),
            'api_getDocExpiring' => app(DocumentExpiryService::class)->overview(self::resolveSiteId($siteId), (int) ($args[0] ?? 60)),
            // 현장 상황실 — 자유 형식 글/카톡 붙여넣기 판독
            // 판독 예약 — 사진이 많아도 요청은 즉시 끝나고, 실제 판독은 응답 후에 돈다(504 방지).
            // 공종별 오늘 보고 현황판 — 소장이 "누가 아직 안 냈나" 를 본다.
            'api_tradeReportBoard', 'api_getTradeReportBoard' => app(TradeReportService::class)->board(
                // 일일보고는 현장의 것이다. 상단에서 고른 현장이 최우선이고, '전체' 이면
                // 보는 사람의 소속 현장으로 떨어진다(현장 사람은 대개 자기 현장을 본다).
                // 둘 다 없으면 board() 가 "현장을 먼저 고르세요" 라고 말한다 — 현장을
                // 안 골랐을 뿐인데 "출근 기록이 없습니다" 라고 하면 그건 거짓말이다.
                (int) (Site::query()->where('code', $siteId)->value('id')
                    ?: DefaultScope::siteId(auth()->user())
                    ?: 0),
                isset($args[0]) ? (string) $args[0] : null,
            ),
            'api_tradeReportReopen' => app(TradeReportService::class)->reopen(
                (int) ($args[0] ?? 0),
                (string) ($args[1] ?? ''),
                auth()->user(),
            ),
            'api_opsIngest' => app(OpsIntakeService::class)->queue(
                (string) ($args[0] ?? ''),
                self::resolveSiteId($siteId) ? Site::find(self::resolveSiteId($siteId)) : null,
                auth()->id(),
                OpsPhotoController::resolve(is_array($args[1] ?? null) ? $args[1] : [], auth()->id()),
                // 어디서 보냈나 — 현장앱은 'app', 관리자 화면 붙여넣기는 'paste'. 상황실 카드가
                // «현장앱 / 붙여넣기 / 톡방» 으로 갈라 보여 주므로 값이 맞아야 한다.
                in_array($args[2] ?? null, ['app', 'paste'], true) ? $args[2] : 'paste',
            ),
            'api_getOpsJob' => app(OpsIntakeService::class)->job((int) ($args[0] ?? 0)),
            // 인원 보고 — 상황실이 읽은 "오늘 몇 명" 과 게이트 QR 실적을 나란히 본다.
            'api_getOpsLabor' => app(OpsLaborService::class)->forDate(
                self::resolveSiteId($siteId),
                ($args[0] ?? null) ? (string) $args[0] : null,
            ),
            'api_saveOpsLabor' => app(OpsLaborService::class)->save(
                self::resolveSiteId($siteId), is_array($args[0] ?? null) ? $args[0] : [], auth()->id(),
            ),
            'api_deleteOpsLabor' => app(OpsLaborService::class)->delete((int) ($args[0] ?? 0)),

            // 일일 마감 — 버튼 한 번으로 그날 올라온 내용을 정리한 보고서를 만든다.
            'api_startDailyClosing' => app(DailyClosingService::class)->start(
                self::resolveSiteId($siteId), ($args[0] ?? null) ? (string) $args[0] : null, auth()->id(),
            ),
            'api_getDailyClosing' => app(DailyClosingService::class)->show((int) ($args[0] ?? 0)),
            'api_getDailyClosings' => app(DailyClosingService::class)->recent(self::resolveSiteId($siteId)),

            // 서신 원장 — 우리가 무엇을 언제 누구에게 보냈는가. 다툼이 났을 때 내미는 기록.
            'api_getCorrespondence' => app(CorrespondenceService::class)->threads(
                self::resolveSiteId($siteId), is_array($args[0] ?? null) ? $args[0] : [],
            ),
            'api_getCorrespondenceThread' => app(CorrespondenceService::class)->thread((int) ($args[0] ?? 0)),

            // 메일 진단 — "설정했다" 와 "실제로 나간다" 는 다르다. 테스트 발송만이 답한다.
            // 수신자는 인자로 받지 않는다(서비스가 로그인한 본인 주소로 고정한다) —
            // 주소를 받는 순간 이 창구가 아무 데나 메일을 쏘는 통로가 된다.
            'api_getMailStatus' => app(MailDiagnosticsService::class)->status(),
            'api_sendTestMail' => app(MailDiagnosticsService::class)->sendTest(),

            // ── 일일 보고: ERP 안에서 쓰고, 정해진 사람에게 보낸다.
            // 아침 작업계획서 — 열면 이미 절반이 채워져 있다(안전 작업카드·장비·전날 마감).
            'api_getDailyPlan' => app(DailyPlanService::class)->get(
                self::resolveSiteId($siteId), ($args[0] ?? null) ? (string) $args[0] : null,
            ),
            'api_saveDailyPlan' => app(DailyPlanService::class)->save(
                self::resolveSiteId($siteId),
                ($args[1] ?? null) ? (string) $args[1] : null,
                is_array($args[0] ?? null) ? $args[0] : [],
                auth()->id(),
                (bool) ($args[2] ?? false),
            ),
            // 보내기 전에 눈으로 보는 자리 — 화면과 메일이 같은 HTML 을 쓴다.
            'api_getDailyReportPreview' => app(DailyReportMailer::class)->preview(
                self::resolveSiteId($siteId),
                ($args[1] ?? null) ? (string) $args[1] : null,
                (string) ($args[0] ?? 'closing'),
            ),
            'api_sendDailyReport' => app(DailyReportMailer::class)->send(
                self::resolveSiteId($siteId),
                ($args[1] ?? null) ? (string) $args[1] : null,
                (string) ($args[0] ?? 'closing'),
                auth()->id(),
            ),
            'api_getReportDispatches' => app(DailyReportMailer::class)->history(
                self::resolveSiteId($siteId), ($args[0] ?? null) ? (string) $args[0] : null,
            ),

            // 수신처 — 원청·감리·본사는 받는 문서가 서로 다르다.
            'api_getReportRecipients' => app(ReportRecipientService::class)->list(self::resolveSiteId($siteId)),
            'api_saveReportRecipient' => app(ReportRecipientService::class)->save(
                is_array($args[0] ?? null) ? $args[0] : [], auth()->id(),
            ),
            'api_deleteReportRecipient' => app(ReportRecipientService::class)->delete((int) ($args[0] ?? 0)),

            // 오늘 한 일 · 내일 할 일 — 공정·자재·인원 어디에도 안 들어가는 것들의 종착지.
            'api_getOpsActions' => app(OpsActionService::class)->board(
                self::resolveSiteId($siteId), ($args[0] ?? null) ? (string) $args[0] : null,
            ),
            'api_saveOpsAction' => app(OpsActionService::class)->save(
                self::resolveSiteId($siteId), is_array($args[0] ?? null) ? $args[0] : [],
            ),
            'api_completeOpsAction' => app(OpsActionService::class)->complete((int) ($args[0] ?? 0), auth()->id()),
            'api_deleteOpsAction' => app(OpsActionService::class)->delete((int) ($args[0] ?? 0)),
            'api_getOpsDigest' => app(OpsDigestService::class)->summary(self::resolveSiteId($siteId)),
            'api_getOpsBatches' => self::opsBatches($siteId),
            'api_getOpsBatch' => app(OpsIntakeService::class)->batch((int) ($args[0] ?? 0)),
            'api_getOpsPending' => app(OpsIntakeService::class)->pending(self::resolveSiteId($siteId)),
            // 상황실 피드 — 보낸 사람 단위 카드(사진·판독 결과 포함). 화면이 이것 하나로 «오늘» 을 그린다.
            'api_getOpsFeed' => app(OpsIntakeService::class)->feed(self::resolveSiteId($siteId), max(1, min(7, (int) ($args[0] ?? 2))), 80, auth()->user()),
            'api_applyOpsItem' => app(OpsIntakeService::class)->apply((int) ($args[0] ?? 0), is_array($args[1] ?? null) ? $args[1] : null, auth()->id()),
            'api_applyAllOpsItems' => app(OpsIntakeService::class)->applyAll(self::resolveSiteId($siteId), auth()->id(), is_array($args[0] ?? null) ? $args[0] : null),
            'api_revertOpsItem' => app(OpsIntakeService::class)->revert((int) ($args[0] ?? 0), auth()->id()),
            'api_dismissOpsItem' => app(OpsIntakeService::class)->dismiss((int) ($args[0] ?? 0)),
            // 원문 기록 수정·삭제 — 근거 자료라 관리자만 손댈 수 있다.
            'api_updateOpsBatch' => self::opsBatchGuard()
                ?? app(OpsIntakeService::class)->updateBatch((int) ($args[0] ?? 0), (string) ($args[1] ?? ''), auth()->id()),
            'api_deleteOpsBatch' => self::opsBatchGuard()
                ?? app(OpsIntakeService::class)->deleteBatch((int) ($args[0] ?? 0)),
            'api_getDocStorageHealth' => app(IntegratedDocumentService::class)->storageHealth(),
            'api_createDocFolder' => app(IntegratedDocumentService::class)->createFolder((string) ($args[0] ?? ''), ($args[1] ?? null) !== '' ? ($args[1] ?? null) : null, auth()->id()),
            'api_deleteDocFolder' => app(IntegratedDocumentService::class)->deleteFolder((string) ($args[0] ?? '')),

            'api_getVehicleList' => self::vehicleList($siteId),
            'api_getVehicleStats' => self::vehicleStats(),
            'api_getRentalList' => self::rentalList($siteId),
            'api_getRentalStats' => self::rentalStats($siteId),
            'api_createRental' => self::createRental($args[0] ?? []),
            'api_returnRental', 'api_processRentalContracts', 'api_processEquipmentRentalContracts', 'setupRentalSheet', 'generateSampleRentalContracts', 'api_cleanEmptyRentalRows' => ['success' => false, 'error' => '레거시 일괄처리는 지원되지 않습니다. 자재·장비의 계약 및 반납 화면을 이용하세요.'],
            'api_getHousingList' => self::housingList($siteId),
            'api_getHousingStats' => self::housingStats($siteId),
            'api_getVendorList' => self::vendors(),
            'api_getCompanyList' => Company::query()->where('status', 'active')->orderBy('name')->get()->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->all(),
            'api_getWbsCompanyOptions' => self::wbsCompanyOptions($siteId),
            'api_getTeamList' => Team::query()->where('status', 'active')->orderBy('name')->get()->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'site_id' => $t->site_id])->all(),
            'api_getEmployeeList' => Employee::query()->where('employment_status', 'active')->orderBy('name')->get()->map(fn ($e) => ['id' => $e->id, 'name' => $e->name, 'company_id' => $e->company_id, 'team_id' => $e->team_id])->all(),
            'api_getSiteList' => Schema::hasTable('sites') ? Site::query()->where('status', 'active')->orderBy('code')->get()->map(fn ($s) => ['id' => $s->id, 'code' => $s->code, 'name' => $s->name])->all() : [],
            'api_getProjectList' => Schema::hasTable('projects') ? Project::query()->orderByDesc('id')->get()->map(fn ($p) => ['id' => $p->id, 'code' => $p->project_code, 'name' => $p->name, 'site_id' => $p->site_id])->all() : [],
            'api_createVendor' => self::createVendor(is_array($args[0] ?? null) ? $args[0] : []),
            'api_generateVendorEmailPrompt' => app(LegacyActions::class)->writeEnglish((string) ($args[0] ?? ''), true),
            // Vendor tools use real translation, delivery and the shared mail ledger.
            'api_translateToEnglish' => app(LegacyActions::class)->writeEnglish((string) ($args[0] ?? '')),
            'api_sendVendorEmail' => app(LegacyActions::class)->sendVendor($args, $siteId),
            'api_getVendorReplies' => app(CorrespondenceService::class)->vendorReplies((string) ($args[0] ?? '')),

            'api_getAllFolderFiles' => ['success' => false, 'error' => '이 레거시 연결은 지원되지 않습니다. 해당 관리 화면에서 처리하세요.'],
            'api_bulkProcessDriveFolder' => ['success' => false, 'error' => '이 레거시 연결은 지원되지 않습니다. 해당 관리 화면에서 처리하세요.'],
            'api_getFinanceExcelBase64' => app(LegacyActions::class)->financeExcel($siteId, is_array($args[0] ?? null) ? $args[0] : []),
            'api_getPersonnelCard' => self::realPersonnelCard((string) ($args[0] ?? '')),
            'api_syncWorkerStatus' => app(EmployeeAdminService::class)->setStatus((string) ($args[0] ?? ''), (string) ($args[1] ?? '')),
            'api_universalAIScan' => self::universalAIScan($args),
            'api_nfcAssignVehicle' => self::nfcAssignVehicle($args),
            'api_nfcAssignHousing' => ['success' => false, 'error' => '이 레거시 연결은 지원되지 않습니다. 해당 관리 화면에서 처리하세요.'],

            default => self::defaultResponse($method),
        };
    }

    public static function seedRecords(): array
    {
        $records = [];
        foreach (self::projects() as $project) {
            $records[] = self::record('wbs', $project['code'], $project['name'], 'Project', $project['code'], $project['status'] ?? 'Active', null, $project);
        }
        foreach (self::equipmentList() as $item) {
            $records[] = self::record('equipment', $item['id'], $item['name'], $item['type'], $item['site'], $item['status'], null, $item);
        }
        foreach (self::expenses('ALL', false) as $expense) {
            $records[] = self::record(
                'finance',
                (string) ($expense['id'] ?? ('EXP-'.md5(json_encode($expense)))),
                (string) ($expense['vendor'] ?? $expense['vendor_name'] ?? $expense['detail'] ?? $expense['description'] ?? $expense['category'] ?? 'Expense'),
                $expense['category'] ?? $expense['account'] ?? 'Other',
                $expense['site'] ?? 'ALL',
                $expense['status'] ?? 'pending',
                $expense['amount'] ?? null,
                $expense
            );
        }
        foreach (self::alerts('all') as $alert) {
            $records[] = self::record('safety', $alert['id'], $alert['title'], $alert['type'], $alert['site'] ?? 'ALL', $alert['status'], null, $alert);
        }
        foreach (self::vendors() as $vendor) {
            $records[] = self::record('vendors', $vendor['id'], $vendor['name'], $vendor['category'], $vendor['site'] ?? 'ALL', $vendor['contractStatus'] ?? 'Active', null, $vendor);
        }

        return $records;
    }

    private static function record(string $module, string $key, string $name, ?string $category, ?string $site, ?string $status, mixed $amount, array $payload): array
    {
        return [
            'module' => $module,
            'record_key' => $key,
            'name' => $name,
            'category' => $category,
            'site' => $site,
            'status' => $status,
            'amount' => $amount,
            'occurred_on' => Carbon::now()->toDateString(),
            'payload' => $payload,
        ];
    }

    public static function nfcAssignVehicle(array $args): array
    {
        OperationalAccess::assertManage();
        $uid = $args[0] ?? null;
        $vehicleCode = $args[1] ?? null;

        if (blank($uid) || blank($vehicleCode)) {
            return ['success' => false, 'error' => 'NFC 카드 UID 또는 차량 ID가 비어있습니다.'];
        }

        try {
            $normalizedNfc = MemberRegistration::normalizeNfcUid($uid);

            $employee = Employee::where('badge_number', $normalizedNfc)->first();
            if (! $employee) {
                return ['success' => false, 'error' => '해당 NFC 카드를 소지한 직원을 찾을 수 없습니다. (NFC ID: '.$normalizedNfc.')'];
            }

            $vehicle = Vehicle::where('vehicle_code', $vehicleCode)->first();
            if (! $vehicle) {
                return ['success' => false, 'error' => '차량을 찾을 수 없습니다.'];
            }

            OperationalAccess::assertRecord($vehicle);
            OperationalAccess::assertRecord($employee);
            DB::transaction(function () use ($vehicle, $employee): void {
                // Terminate active rentals for this vehicle
                VehicleRental::where('vehicle_id', $vehicle->id)
                    ->whereNull('returned_at')
                    ->update([
                        'returned_at' => now(),
                        'end_mileage' => $vehicle->current_mileage,
                        'status' => 'returned',
                    ]);

                // Terminate active rentals for this employee
                VehicleRental::where('employee_id', $employee->id)
                    ->whereNull('returned_at')
                    ->update([
                        'returned_at' => now(),
                        'status' => 'returned',
                    ]);

                // Create active rental
                VehicleRental::create([
                    'vehicle_id' => $vehicle->id,
                    'employee_id' => $employee->id,
                    'company_id' => $employee->company_id,
                    'site_id' => $employee->site_id,
                    'rented_at' => now(),
                    'start_mileage' => $vehicle->current_mileage,
                    'status' => 'active',
                    'notes' => 'NFC 태그 배정',
                ]);

                // Update vehicle
                $vehicle->update(['status' => '운행중']);
            });

            return [
                'success' => true,
                'message' => "NFC 카드 매핑 성공: {$employee->name}님에게 차량({$vehicle->model})이 배정되었습니다.",
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    private static function smartRecords(string $module): array
    {
        try {
            if (class_exists(Schema::class) && Schema::hasTable('smart_records')) {
                $rows = SmartRecord::query()->where('module', $module)->get();
                if ($rows->isNotEmpty()) {
                    return $rows->map(fn (SmartRecord $record): array => array_merge($record->payload ?? [], [
                        'id' => $record->record_key,
                        'name' => $record->name,
                        'category' => $record->category,
                        'site' => $record->site,
                        'status' => $record->status,
                        'amount' => $record->amount !== null ? (float) $record->amount : ($record->payload['amount'] ?? null),
                    ]))->all();
                }
            }
        } catch (\Throwable) {
            // Static fallback keeps the SPA usable before migrations run.
        }

        return [];
    }

    public static function sites(): array
    {
        return [
            'HFF-02' => 'HFF-02 — Logistics Hub',
            'LGES-AZ' => 'LGES-AZ — Battery Plant',
            'NV-05' => 'NV-05 — Nevada EV Plant',
        ];
    }

    public static function personnel(string $siteId = 'ALL'): array
    {
        $fromDb = self::smartRecords('hr');
        $people = $fromDb ?: [
            ['id' => 'EMP-1001', 'badgeId' => '1001', 'nameEn' => 'James Kim', 'nameKr' => '김제임스', 'company' => Org::name(), 'team' => 'Electrical A', 'role' => 'Foreman', 'site' => 'HFF-02', 'visa' => 'E-2', 'visaExpiry' => '2026-09-30', 'safety' => '정상', 'workerStatus' => '파견중', 'phone' => '480-555-0101'],
            ['id' => 'EMP-1002', 'badgeId' => '1002', 'nameEn' => 'Min Lee', 'nameKr' => '이민', 'company' => 'AI Korea', 'team' => 'Pipe Crew', 'role' => 'Pipefitter', 'site' => 'HFF-02', 'visa' => 'B-1', 'visaExpiry' => '2026-08-15', 'safety' => '만료임박', 'workerStatus' => '파견중', 'phone' => '480-555-0102'],
            ['id' => 'EMP-1003', 'badgeId' => '1003', 'nameEn' => 'Carlos Rivera', 'nameKr' => '', 'company' => 'Local Union', 'team' => 'Electrical B', 'role' => 'Journeyman', 'site' => 'LGES-AZ', 'visa' => '-', 'visaExpiry' => '-', 'safety' => '정상', 'workerStatus' => '파견중', 'phone' => '480-555-0103'],
            ['id' => 'EMP-1004', 'badgeId' => '1004', 'nameEn' => 'Sophia Park', 'nameKr' => '박소피아', 'company' => Org::name(), 'team' => 'Controls', 'role' => 'Engineer', 'site' => 'NV-05', 'visa' => 'H-1B', 'visaExpiry' => '2027-01-10', 'safety' => '정상', 'workerStatus' => '파견중', 'phone' => '480-555-0104'],
            ['id' => 'EMP-1005', 'badgeId' => '1005', 'nameEn' => 'Daniel Cho', 'nameKr' => '조다니엘', 'company' => 'M-SOL', 'team' => 'QA/QC', 'role' => 'Inspector', 'site' => 'LGES-AZ', 'visa' => 'E-2', 'visaExpiry' => '2026-07-20', 'safety' => '주의', 'workerStatus' => '파견중', 'phone' => '480-555-0105'],
        ];

        return array_values(array_filter($people, fn ($p) => $siteId === 'ALL' || ($p['site'] ?? null) === $siteId));
    }

    public static function personnelStats(string $siteId = 'ALL'): array
    {
        $people = self::personnel($siteId);
        $byCompany = [];
        foreach ($people as $person) {
            $company = $person['company'] ?? 'Unknown';
            $byCompany[$company] = ($byCompany[$company] ?? 0) + 1;
        }

        return [
            'total' => count($people),
            'active' => count($people),
            'onLeave' => 0,
            'visaExpiringSoon' => count(array_filter($people, fn ($p) => ($p['safety'] ?? '') !== '정상')),
            'safetyExpiring' => count(array_filter($people, fn ($p) => ($p['safety'] ?? '') !== '정상')),
            'byCompany' => array_map(fn ($name, $count) => ['name' => $name, 'count' => $count], array_keys($byCompany), $byCompany),
        ];
    }

    public static function hrData(string $siteId = 'ALL'): array
    {
        return [
            'success' => true,
            'stats' => self::personnelStats($siteId),
            'list' => self::personnel($siteId),
            'attendance' => self::attendanceLive($siteId === 'ALL' ? 'HFF-02' : $siteId),
        ];
    }

    public static function globalAttendance(): array
    {
        $people = self::personnel('ALL');
        $checkedIn = array_map(fn ($p) => [
            'name' => $p['nameEn'], 'company' => $p['company'], 'team' => $p['team'], 'site' => $p['site'], 'checkIn' => '07:'.random_int(5, 45), 'checkOut' => null, 'nfcUid' => $p['badgeId'],
        ], array_slice($people, 0, 4));
        $notCheckedIn = array_map(fn ($p) => ['name' => $p['nameEn'], 'company' => $p['company'], 'site' => $p['site'], 'nfcUid' => $p['badgeId']], array_slice($people, 4));
        $siteStats = [];
        foreach (self::sites() as $id => $name) {
            $sitePeople = self::personnel($id);
            $present = count(array_filter($checkedIn, fn ($p) => $p['site'] === $id));
            $siteStats[$id] = ['siteName' => $name, 'totalActive' => count($sitePeople), 'presentCount' => $present];
        }

        return [
            'success' => true, 'mode' => 'global', 'date' => Carbon::now()->toDateString(), 'checkedIn' => $checkedIn,
            'notCheckedIn' => $notCheckedIn, 'siteStats' => $siteStats, 'totalPresent' => count($checkedIn), 'totalWorkers' => count($people),
            'absentCount' => count($notCheckedIn), 'activeSiteCount' => count($siteStats),
        ];
    }

    public static function attendanceLive(string $siteId): array
    {
        $people = self::personnel($siteId);
        $checkedIn = array_map(fn ($p) => ['name' => $p['nameEn'], 'company' => $p['company'], 'team' => $p['team'], 'checkIn' => '07:2'.random_int(0, 9), 'checkOut' => null, 'nfcUid' => $p['badgeId']], array_slice($people, 0, max(1, count($people) - 1)));
        $notCheckedIn = array_map(fn ($p) => ['name' => $p['nameEn'], 'company' => $p['company'], 'nfcUid' => $p['badgeId']], array_slice($people, max(1, count($people) - 1)));
        $summary = [];
        foreach ($checkedIn as $row) {
            $summary[$row['team']] = ($summary[$row['team']] ?? 0) + 1;
        }

        return ['success' => true, 'checkedIn' => $checkedIn, 'notCheckedIn' => $notCheckedIn, 'teamSummary' => array_map(fn ($team, $count) => ['team' => $team, 'count' => $count], array_keys($summary), $summary), 'totalActive' => count($people), 'presentCount' => count($checkedIn), 'absentCount' => count($notCheckedIn), 'date' => Carbon::now()->toDateString()];
    }

    public static function dailyTeamMatrix(string $siteId): array
    {
        $people = self::personnel($siteId);
        $teams = array_values(array_unique(array_map(fn ($p) => $p['team'] ?? 'General', $people)));

        return ['success' => true, 'date' => Carbon::now()->toDateString(), 'teams' => $teams, 'matrix' => [], 'foremen' => [], 'subtotals' => [], 'totals' => ['total' => count($people)]];
    }

    public static function dailyAttendanceDetail(string $siteId, mixed $date): array
    {
        $people = self::personnel($siteId === 'ALL' ? 'HFF-02' : $siteId);
        $teams = [];
        foreach ($people as $person) {
            $teams[$person['team']][] = array_merge($person, ['isOpen' => true, 'todayIn' => '07:20', 'todayOut' => '미마감']);
        }

        return [
            'success' => true, 'date' => $date ?: Carbon::now()->toDateString(), 'availableDates' => [Carbon::now()->toDateString()],
            'companies' => [[
                'name' => Org::name(), 'total' => count($people), 'divide' => ['manager' => 1, 'korean' => 2, 'local' => max(0, count($people) - 3)],
                'teams' => array_map(fn ($team, $members) => ['team' => $team, 'members' => array_values($members), 'count' => count($members)], array_keys($teams), $teams),
            ]],
            'teamStats' => array_map(fn ($team, $members) => ['team' => $team, 'count' => count($members)], array_keys($teams), $teams),
            'totalAttended' => count($people),
        ];
    }

    public static function employeeDetail(string $badgeId, string $siteId): array
    {
        $person = collect(self::personnel('ALL'))->first(fn ($p) => ($p['badgeId'] ?? $p['id']) === $badgeId || ($p['id'] ?? '') === $badgeId) ?: self::personnel($siteId)[0] ?? null;

        return ['success' => (bool) $person, 'employee' => $person ? array_merge($person, ['todayIn' => '07:20', 'todayOut' => '미마감', 'isOpen' => true]) : null];
    }

    public static function personnelCard(string $uid): array
    {
        $person = collect(self::personnel('ALL'))->first(fn ($p) => ($p['id'] ?? '') === $uid || ($p['badgeId'] ?? '') === $uid) ?? self::personnel('ALL')[0];

        return [
            'success' => true,
            'person' => array_merge($person, [
                'passport' => 'M12345678',
                'birthday' => '1988-04-12',
                'nationality' => $person['company'] === 'Local Union' ? 'USA' : 'Korea',
            ]),
            'vehicle' => ['model' => 'Ford F-250', 'plate' => 'AZ-MEP-102', 'rentEnd' => '2026-07-01', 'mileage' => 21450],
            'housing' => ['building' => 'Mesa House A', 'unit' => 'Room 2', 'address' => 'Mesa, AZ', 'rent' => 1200],
            'flights' => self::flightList(),
        ];
    }

    /**
     * 안전카드 서명란에 배정할 수 있는 직원 목록 (현장 스코프 적용).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function assignableEmployees(string $siteId = 'ALL', ?string $date = null): array
    {
        if (! Schema::hasTable('employees')) {
            return [];
        }

        $query = Employee::query()->orderBy('name');

        if ($siteId !== 'ALL') {
            $resolved = Site::query()->where('code', $siteId)->value('id');
            $query->where(function ($q) use ($resolved): void {
                $q->whereNull('site_id')->orWhere('site_id', $resolved);
            });
        }

        // 퇴사자 등은 배정 대상에서 제외 — 상태값 표기가 현장마다 달라 '재직' 계열만 통과시킨다.
        $query->where(function ($q): void {
            $q->whereNull('employment_status')
                ->orWhereNotIn('employment_status', ['퇴사', 'terminated', 'resigned', 'inactive']);
        });

        $employees = $query->limit(500)->get();

        // 그날 출근(clock_in)한 직원 집합 — TBM 서명은 "실제 출석자"로 배정한다.
        // 계획 인원은 미리 잡되, 실제 누가 일했는지는 출근 기록으로 확정(사장님 설계).
        $presentIds = [];
        $clockIn = [];
        if ($date !== null && Schema::hasTable('attendance_logs')) {
            $siteRowId = $siteId !== 'ALL' ? Site::query()->where('code', $siteId)->value('id') : null;
            AttendanceLog::query()
                ->where('attendance_date', $date)
                ->where('event_type', 'clock_in')
                ->when($siteRowId !== null, fn ($q) => $q->where('site_id', $siteRowId))
                ->orderBy('event_at')
                ->get(['employee_id', 'site_id', 'event_at'])
                ->each(function ($log) use (&$presentIds, &$clockIn): void {
                    if ($log->employee_id) {
                        $presentIds[$log->employee_id] = true;
                        // 현장 시계로 — 서버 시계로 적으면 사바나 07:50 이 04:50 이 된다.
                        $clockIn[$log->employee_id] ??= SiteClock::show($log->site_id, $log->event_at);
                    }
                });
        }

        $mapped = $employees->map(fn (Employee $e) => [
            'id' => $e->id,
            'name' => trim((string) ($e->name ?: trim(((string) $e->last_name).' '.((string) $e->first_name)))) ?: ('EMP-'.$e->id),
            'number' => $e->employee_number ?? $e->badge_number,
            'siteId' => $e->site_id,
            'present' => isset($presentIds[$e->id]),          // 그날 출근했는가
            'clockIn' => $clockIn[$e->id] ?? null,             // 출근 시각(HH:MM)
        ])->all();

        // 출근자 먼저, 그 안에서 이름순.
        usort($mapped, fn ($a, $b) => (($b['present'] ? 1 : 0) <=> ($a['present'] ? 1 : 0)) ?: strcmp((string) $a['name'], (string) $b['name']));

        return $mapped;
    }

    public static function projects(): array
    {
        $fromDb = self::smartRecords('wbs');

        return $fromDb ?: [
            ['code' => 'HFF-02', 'name' => 'Logistics Hub', 'manager' => 'James Kim', 'progress' => 68, 'color' => '#2563eb', 'endDate' => '2026-09-15', 'status' => 'On Track', 'signal' => 'Schedule risk: low', 'action' => 'Close RFI-104'],
            ['code' => 'LGES-AZ', 'name' => 'Battery Plant AZ', 'manager' => 'Sophia Park', 'progress' => 42, 'color' => '#10b981', 'endDate' => '2026-11-30', 'status' => 'Watch', 'signal' => 'Material delivery', 'action' => 'Confirm conduit ETA'],
            ['code' => 'NV-05', 'name' => 'Nevada EV Plant', 'manager' => 'Daniel Cho', 'progress' => 24, 'color' => '#f59e0b', 'endDate' => '2027-02-20', 'status' => 'At Risk', 'signal' => 'Labor ramp-up', 'action' => 'Approve overtime plan'],
        ];
    }

    public static function commandCenter(string $siteId): array
    {
        $user = auth()->user();

        return $user
            ? app(ConstructionCommandCenterService::class)->snapshot($user, $siteId)
            : ['success' => false, 'error' => '로그인이 필요합니다.'];
    }

    public static function financeStats(string $siteId = 'ALL'): array
    {
        try {
            if (class_exists(Schema::class) && Schema::hasTable('mobile_expenses')) {
                $startOfMonth = Carbon::now()->startOfMonth();
                // Aggregate in PostgreSQL: SELECT * previously loaded every receipt blob twice.
                $query = self::financeExpenseQuery($siteId)->whereIn('status', ['pending', 'approved', 'paid']);
                $totals = (clone $query)->selectRaw("COALESCE(SUM(CASE WHEN expense_date >= ? THEN amount ELSE 0 END),0) AS mtd,
                    COUNT(CASE WHEN status = 'pending' THEN 1 END) AS pending_count,
                    COALESCE(SUM(CASE WHEN status = 'pending' THEN amount ELSE 0 END),0) AS pending,
                    COALESCE(SUM(CASE WHEN status = 'paid' THEN amount ELSE 0 END),0) AS paid,
                    COALESCE(SUM(CASE WHEN status = 'approved' THEN amount ELSE 0 END),0) AS approved,
                    COALESCE(SUM(CASE WHEN status = 'approved' AND payment_type = 'personal' THEN amount ELSE 0 END),0) AS claimable",
                    [$startOfMonth->toDateString()])->first();
                $mtdTotal = (float) $totals->mtd;
                $totalSpend = (float) $totals->approved + (float) $totals->paid;
                $pendingTotal = (float) $totals->pending;

                // 총 수주 금액 — 계약 관리의 원청 수주 계약(receivable) 유효 금액 합.
                // 사전예산(mtdBudget)을 "총 수주"로 보여주던 라벨-데이터 불일치의 교정값.
                // draft(작성중)·under_review(미체결)·terminated(해지)는 수주로 세지 않는다.
                $contractTotal = 0.0;
                if (Schema::hasTable('project_contracts')) {
                    $contractQuery = ProjectContract::query()
                        ->where('direction', 'receivable')
                        ->whereIn('status', ['active', 'suspended', 'completed', 'expired']);
                    $resolvedSiteId = self::resolveSiteId($siteId);
                    if ($resolvedSiteId !== null) {
                        // 재무 스코프 규약(applyFinanceSiteScope 참고): 현장 + 본사 공통.
                        $contractQuery->where(function ($q) use ($resolvedSiteId): void {
                            $q->where('site_id', $resolvedSiteId)->orWhereNull('site_id');
                        });
                    }
                    $contractTotal = (float) $contractQuery->sum('current_amount');
                }

                // 기성 청구·수금 지표 (§5.1) — 신설 원장. 마이그레이션 전 배포에서도 죽지
                // 않게 테이블 존재를 먼저 확인한다. 산식 주의 두 가지:
                //  - billedTotal 은 approved·paid 만. 미인증(submitted) 청구를 섞으면 AR 이
                //    과대계상되므로 submittedPending 으로 분리한다.
                //  - retainageHeld 는 회차 합산이 아니라 계약별 최신 확정 회차의 "누계" 값.
                //    합산하면 이중 계상이다.
                $billedTotal = 0.0;
                $submittedPending = 0.0;
                $receivedTotal = 0.0;
                $acceptedDeductions = 0.0;
                $disputedDeductions = 0.0;
                $retainageHeld = 0.0;
                if (Schema::hasTable('pay_applications') && Schema::hasTable('billing_receipts')) {
                    $appQuery = PayApplication::query();
                    self::applyFinanceSiteScope($appQuery, $siteId);   // site_id = X OR NULL 본사 공통 규약
                    $billedTotal = (float) (clone $appQuery)
                        ->whereIn('status', ['approved', 'paid'])
                        ->sum(DB::raw('COALESCE(approved_amount, amount_due)'));
                    $submittedPending = (float) (clone $appQuery)
                        ->where('status', 'submitted')
                        ->sum('amount_due');

                    // 계약별 최신 (approved∪paid) 회차의 retainage_held 합 — application_no
                    // 오름차순 keyBy 로 마지막(최신) 회차만 남긴다.
                    $retainageHeld = round((float) (clone $appQuery)
                        ->whereIn('status', ['approved', 'paid'])
                        ->orderBy('application_no')
                        ->get(['project_contract_id', 'application_no', 'retainage_held'])
                        ->keyBy('project_contract_id')
                        ->sum(fn (PayApplication $a): float => (float) $a->retainage_held), 2);

                    $receiptQuery = BillingReceipt::query();
                    self::applyFinanceSiteScope($receiptQuery, $siteId);
                    $receiptTotals = $receiptQuery->selectRaw(
                        'COALESCE(SUM(amount), 0) as received, '
                        .'COALESCE(SUM(CASE WHEN deduction_accepted IS TRUE THEN deduction_amount ELSE 0 END), 0) as accepted, '
                        .'COALESCE(SUM(CASE WHEN deduction_accepted IS FALSE THEN deduction_amount ELSE 0 END), 0) as disputed'
                    )->first();
                    $receivedTotal = (float) ($receiptTotals->received ?? 0);
                    $acceptedDeductions = (float) ($receiptTotals->accepted ?? 0);
                    $disputedDeductions = (float) ($receiptTotals->disputed ?? 0);
                }

                $preTotals = (object) ['pending_count' => 0, 'pending' => 0, 'approved' => 0, 'budget' => 0];
                if (Schema::hasTable('expense_pre_approvals')) {
                    $preTotals = self::financePreApprovalQuery($siteId)->selectRaw("COUNT(CASE WHEN status = 'pending' THEN 1 END) AS pending_count,
                        COALESCE(SUM(CASE WHEN status = 'pending' THEN estimated_amount ELSE 0 END),0) AS pending,
                        COALESCE(SUM(CASE WHEN status = 'approved' THEN estimated_amount ELSE 0 END),0) AS approved,
                        COALESCE(SUM(CASE WHEN status = 'approved' AND planned_date >= ? THEN estimated_amount ELSE 0 END),0) AS budget",
                        [$startOfMonth->toDateString()])->first();
                }
                $mtdBudget = (float) $preTotals->budget;
                $palette = ['#2563eb', '#10b981', '#f59e0b', '#7c3aed', '#ef4444', '#06b6d4', '#eab308'];
                $grouped = (clone $query)->where('expense_date', '>=', $startOfMonth->toDateString())
                    ->selectRaw("COALESCE(NULLIF(accounting_account,''),NULLIF(category,''),?) AS label, SUM(amount) AS total", [FinanceChartOfAccounts::FALLBACK_ACCOUNT])
                    ->groupBy('accounting_account', 'category')->get()->groupBy('label')
                    ->map(fn ($group): float => (float) $group->sum('total'))->sortDesc();

                $byCategory = [];
                $i = 0;
                foreach ($grouped as $name => $amount) {
                    $byCategory[] = ['name' => $name, 'amount' => $amount, 'color' => $palette[$i % count($palette)]];
                    $i++;
                }

                return [
                    'mtdTotal' => $mtdTotal,
                    'mtdBudget' => $mtdBudget,
                    'pendingApproval' => (int) $totals->pending_count + (int) $preTotals->pending_count,
                    'pendingAmount' => $pendingTotal + (float) $preTotals->pending,
                    'claimable' => (float) $totals->claimable,
                    'paidAmount' => (float) $totals->paid,
                    'approvedPreApprovalAmount' => (float) $preTotals->approved,
                    'pendingPreApprovalAmount' => (float) $preTotals->pending,
                    'approvedExpenseAmount' => (float) $totals->approved,
                    'budgetBalance' => $mtdBudget - $mtdTotal,
                    'totalSpend' => $totalSpend,
                    // 승인대기(자동 계상 포함) — 확정 숫자에 안 들어간 지출이 얼마인지 표시용.
                    'pendingSpend' => round($pendingTotal, 2),
                    'contractTotal' => $contractTotal,
                    'contractBalance' => $contractTotal - $totalSpend,
                    // 승인대기까지 반영한 전망 잔액 — "승인 안 누르면 조용히 틀리던" 숫자의 예고편.
                    'projectedBalance' => round($contractTotal - $totalSpend - $pendingTotal, 2),
                    // 기성 청구·수금 원장 지표 (§5.1) — 기존 키는 절대 불변, 여기부터 추가분
                    'billedTotal' => round($billedTotal, 2),
                    'submittedPending' => round($submittedPending, 2),
                    'receivedTotal' => round($receivedTotal, 2),
                    'arOutstanding' => round($billedTotal - $receivedTotal - $acceptedDeductions, 2),
                    'disputedDeductions' => round($disputedDeductions, 2),
                    'retainageHeld' => $retainageHeld,
                    // 수금률(%): receivedTotal ÷ billedTotal × 100 — 0 나눗셈 가드. 예: 332,000/403,000 → 82.4
                    'collectionRate' => $billedTotal > 0 ? round($receivedTotal / $billedTotal * 100, 1) : 0.0,
                    'byCategory' => $byCategory,
                    // 이 숫자에 본사 공통(현장 미지정)이 섞여 있다는 사실을 화면이 말할 수
                    // 있게 한다. 규약은 유지하되(applyFinanceSiteScope) 침묵하지 않는다 —
                    // 표시가 없으면 현장 소장은 이 숫자를 "우리 현장 것" 으로 읽고,
                    // 현장 둘의 숫자를 더해서 본사 공통을 두 번 세게 된다.
                    'includesHqCommon' => self::resolveSiteId($siteId) !== null,
                ];
            }
        } catch (\Throwable) {
            // Fall back to empty totals when the table is not ready.
        }

        return ['mtdTotal' => 0, 'mtdBudget' => 0, 'pendingApproval' => 0, 'pendingAmount' => 0, 'claimable' => 0, 'totalSpend' => 0, 'contractTotal' => 0, 'contractBalance' => 0, 'billedTotal' => 0, 'submittedPending' => 0, 'receivedTotal' => 0, 'arOutstanding' => 0, 'disputedDeductions' => 0, 'retainageHeld' => 0, 'collectionRate' => 0, 'byCategory' => [], 'includesHqCommon' => false];
    }

    public static function expenses(string $siteId = 'ALL', bool $applyUserScope = true, ?array $options = null, bool $paginate = true): array
    {
        try {
            if (class_exists(Schema::class) && Schema::hasTable('mobile_expenses')) {
                $canReview = app(ExpenseReviewService::class)->canReview(auth()->user());

                $query = self::financeExpenseQuery($siteId, $applyUserScope)
                    ->withoutReceiptContent()
                    ->with(['site:id,code', 'employee:id,first_name,last_name,email', 'preApproval:id,title,estimated_amount'])
                    ->orderByDesc('expense_date')
                    ->orderByDesc('id');
                $filters = self::financeFilters($options ?? []);
                foreach (['dateFrom' => '>=', 'dateTo' => '<='] as $key => $operator) {
                    if ($filters[$key] !== '') {
                        $query->whereDate('expense_date', $operator, $filters[$key]);
                    }
                }
                if ($filters['status'] !== '') {
                    $query->where('status', $filters['status']);
                }
                if ($filters['payment'] !== '') {
                    $query->where('payment_type', $filters['payment']);
                }
                $search = $filters['search'];
                if ($search !== '') {
                    $search = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                    $query->where(function ($q) use ($search): void {
                        $q->where('description', 'ilike', '%'.$search.'%')->orWhere('accounting_account', 'ilike', '%'.$search.'%')
                            ->orWhere('category', 'ilike', '%'.$search.'%')
                            ->orWhereHas('employee', fn ($employee) => $employee->select('employees.id')->where('first_name', 'ilike', '%'.$search.'%')->orWhere('last_name', 'ilike', '%'.$search.'%')->orWhereRaw("concat_ws(' ', first_name, last_name) ilike ?", ['%'.$search.'%']))
                            ->orWhereHas('site', fn ($site) => $site->select('sites.id')->where('code', 'ilike', '%'.$search.'%')->orWhere('name', 'ilike', '%'.$search.'%'));
                    });
                }
                $page = max(1, (int) ($options['page'] ?? 1));
                $total = $options !== null ? (clone $query)->count() : 0;
                $summary = $options !== null ? (clone $query)->reorder()->select('status')->selectRaw('count(*) as count, COALESCE(SUM(amount), 0) as amount')->groupBy('status')->toBase()->get()->map(fn ($row) => ['status' => $row->status, 'count' => (int) $row->count, 'amount' => (float) $row->amount])->all() : [];
                if ($options !== null && ! $paginate) {
                    abort_if($total > 10000, 422, '조회 결과가 10,000건을 초과합니다. 기간이나 현장을 좁혀서 내보내 주세요.');
                }
                if ($options !== null && $paginate) {
                    $page = min($page, max(1, (int) ceil($total / 25)));
                    $query->forPage($page, 25);
                }
                $items = $query->get()->map(function (MobileExpense $e) use ($canReview): array {
                    $canModify = self::canModifyMobileExpense($e);
                    $employeeName = trim(($e->employee?->first_name ?? '').' '.($e->employee?->last_name ?? ''));

                    return [
                        'id' => 'EXP-'.$e->id,
                        'expenseId' => $e->id,
                        'date' => optional($e->expense_date)->toDateString() ?? '',
                        'site' => $e->site?->code ?: 'Global / Office',
                        'account' => $e->accounting_account ?: ($e->category ?: '-'),
                        'category' => $e->accounting_account ?: ($e->category ?: FinanceChartOfAccounts::FALLBACK_ACCOUNT),
                        'departmentClass' => $e->class ?: '',
                        'detail' => $e->description ?: '-',
                        'amount' => (float) $e->amount,
                        'method' => $e->payment_type,
                        'claimable' => $e->payment_type === 'personal' && $e->status === 'approved',
                        'status' => $e->status,
                        'employeeName' => $employeeName ?: ($e->employee?->email ?: ''),
                        'preApprovalId' => $e->expense_pre_approval_id,
                        'preApprovalTitle' => $e->preApproval?->title ?: '',
                        'preApprovalAmount' => $e->preApproval ? (float) $e->preApproval->estimated_amount : null,
                        'reviewedAt' => optional($e->reviewed_at)->toIso8601String(),
                        'paidAt' => optional($e->paid_at)->toIso8601String(),
                        'receiptUrl' => self::mobileExpenseReceiptUrl($e),
                        'canReview' => JobAccess::managed(auth()->user()) ? JobAccess::can(auth()->user(), 'finance', 'approve') : $canReview,
                        'canPay' => JobAccess::managed(auth()->user()) ? JobAccess::can(auth()->user(), 'finance', 'pay') : $canReview,
                        'canModify' => $canModify,
                        'editUrl' => $canModify ? route('mobile-expense.edit', $e, false) : '',
                        'deleteUrl' => $canModify ? route('mobile-expense.destroy', $e, false) : '',
                    ];
                })
                    ->all();

                return $options === null ? $items : ['items' => $items, 'page' => $page, 'perPage' => 25, 'total' => $total, 'summary' => $summary, 'filters' => $filters, 'lastPage' => max(1, (int) ceil($total / 25))];
            }
        } catch (\Throwable $e) {
            throw $e;
        }

        return [];
    }

    public static function financeFilters(array $options): array
    {
        $filters = array_intersect_key($options, array_flip(['search', 'dateFrom', 'dateTo', 'status', 'payment']));
        validator($filters, [
            'search' => 'nullable|string|max:200',
            'dateFrom' => 'nullable|date_format:Y-m-d',
            'dateTo' => 'nullable|date_format:Y-m-d',
            'status' => 'nullable|in:draft,pending,approved,paid,rejected',
            'payment' => 'nullable|in:personal,corporate',
        ])->validate();
        $filters = array_map(fn ($value) => trim((string) $value), $filters) + array_fill_keys(['search', 'dateFrom', 'dateTo', 'status', 'payment'], '');
        if ($filters['dateFrom'] !== '' && $filters['dateTo'] !== '') {
            validator($filters, ['dateTo' => 'after_or_equal:dateFrom'])->validate();
        }

        return $filters;
    }

    private static function mobileExpenseReceiptUrl(MobileExpense $expense): string
    {
        if (! $expense->receipt_path && ! ($expense->has_receipt ?? $expense->receipt_file)) {
            return '';
        }

        try {
            return route('mobile-expense.receipt', $expense, false);
        } catch (\Throwable) {
            return $expense->receipt_path;
        }
    }

    /**
     * 재무 목록에서의 원클릭 승인/반려/지급 — 권한·상태 전이 규칙은
     * ExpenseReviewService 한 곳에 있고, 영수증 목록의 review 와 같은 규칙을 쓴다.
     */
    private static function reviewExpense(int $expenseId, string $decision): array
    {
        $expense = MobileExpense::query()->find($expenseId);

        if (! $expense) {
            return ['success' => false, 'message' => '해당 비용을 찾을 수 없습니다.'];
        }

        return app(ExpenseReviewService::class)->review($expense, $decision, auth()->user());
    }

    private static function canModifyMobileExpense(MobileExpense $expense): bool
    {
        $user = auth()->user();
        $canManageAll = app(ExpenseReviewService::class)->canReview($user);

        if ($canManageAll) {
            return true;
        }

        return (int) $expense->employee_id === (int) $user?->employee_id
            && in_array($expense->status, ['draft', 'pending', 'rejected'], true);
    }

    private static function financeExpenseQuery(string $siteId = 'ALL', bool $applyUserScope = true)
    {
        $query = MobileExpense::query();

        self::applyFinanceSiteScope($query, $siteId);
        if ($applyUserScope) {
            self::applyFinanceUserScope($query);
        }

        return $query;
    }

    private static function financePreApprovalQuery(string $siteId = 'ALL', bool $applyUserScope = true)
    {
        $query = ExpensePreApproval::query();

        self::applyFinanceSiteScope($query, $siteId);
        if ($applyUserScope) {
            self::applyFinanceUserScope($query);
        }

        return $query;
    }

    /**
     * 재무 화면의 현장 스코프 규약(정본): "그 현장 + 본사 공통(site NULL)".
     *
     * 본사 공통 계약·경비가 현장 화면에서 증발하면 수금·잔액이 틀려 보인다 — 이건
     * 테스트로 고정된 의도된 결정이다(BillingAdminTest·MobileExpenseTest).
     * 대가: 현장별 숫자를 단순 합산하면 공통분이 현장 수만큼 겹친다. 그래서
     * **현장별 숫자는 서로 더하지 말고 전체는 ALL 로 본다** — 이것이 규약이다.
     * (운영 대시보드(DashboardService)는 반대로 엄격 일치 — 현장 실적만 본다.)
     */
    private static function applyFinanceSiteScope($query, string $siteId): void
    {
        $resolvedSiteId = self::resolveSiteId($siteId);

        if ($resolvedSiteId !== null) {
            $query->where(function ($siteQuery) use ($resolvedSiteId): void {
                $siteQuery
                    ->where('site_id', $resolvedSiteId)
                    ->orWhereNull('site_id');
            });
        }
    }

    private static function applyFinanceUserScope($query): void
    {
        $user = auth()->user();

        if (! $user) {
            $query->whereRaw('1 = 0');

            return;
        }

        // 협력사 관리자는 범위를 아무리 넓게 줘도 자기 회사 밖을 못 본다 —
        // 역할이 범위를 이긴다. 남의 회사 인건비가 보이면 그것만으로 사고다.
        if (AccessPolicy::lockedCompanyId($user) !== null) {
            AccessPolicy::applyCompanyLock($query, $user);

            return;
        }

        if (
            AccessPolicy::canManageMoney($user)
            || $user->access_scope === 'all_sites'
        ) {
            return;
        }

        $employee = $user->employee;

        if ($user->access_scope === 'company' && ($user->allowed_company_id || $employee?->company_id)) {
            $query->where('company_id', $user->allowed_company_id ?: $employee?->company_id);

            return;
        }

        if ($user->access_scope === 'site' && ($user->allowed_site_id || $employee?->site_id)) {
            $query->where('site_id', $user->allowed_site_id ?: $employee?->site_id);

            return;
        }

        if ($user->access_scope === 'team' && $user->allowed_team_id) {
            $query->whereHas('employee', fn ($employeeQuery) => $employeeQuery->where('team_id', $user->allowed_team_id));

            return;
        }

        if ($user->employee_id) {
            $query->where('employee_id', $user->employee_id);

            return;
        }

        $query->whereRaw('1 = 0');
    }

    /**
     * 관리자가 "현재 위치를 현장 중심으로" 지오펜스를 설정 — 자동 출퇴근을 즉시 활성화한다.
     *
     * @return array<string, mixed>
     */
    /** 관리자 권한을 가진 역할. 지오펜스 설정/조회의 공통 게이트. */
    private const GEOFENCE_ROLES = ['super_admin', 'admin', 'hr_manager', 'site_manager'];

    /** 상황실 원문 기록을 고치거나 지울 수 있는 역할. */
    private const OPS_BATCH_ROLES = ['super_admin', 'admin', 'site_manager', 'safety_manager'];

    /** 원문 기록 목록 + 이 계정이 수정·삭제할 수 있는지(화면이 버튼을 감추는 데 쓴다). */
    private static function opsBatches(string $siteId): array
    {
        $data = app(OpsIntakeService::class)->batches(self::resolveSiteId($siteId));
        $data['canManage'] = self::opsBatchGuard() === null;

        return $data;
    }

    /** 권한이 없으면 그대로 돌려줄 오류를, 있으면 null 을 반환한다. */
    private static function opsBatchGuard(): ?array
    {
        $user = auth()->user();

        return $user && in_array($user->access_role, self::OPS_BATCH_ROLES, true)
            ? null
            : ['success' => false, 'error' => '원문 기록을 수정·삭제할 권한이 없습니다.'];
    }

    /**
     * 회사 구분 목록 — 미지정 회사가 위로 오게 정렬한다(설정해야 할 것부터 보이도록).
     *
     * @return array<string, mixed>
     */
    private static function companyTypes(): array
    {
        if (! Schema::hasTable('companies')) {
            return ['success' => true, 'companies' => [], 'options' => Company::COMPANY_TYPES, 'unclassified' => 0];
        }

        $companies = Company::query()->where('status', 'active')->orderBy('name')
            ->get(['id', 'code', 'name', 'company_type'])
            ->map(fn (Company $c): array => [
                'id' => $c->id,
                'code' => (string) $c->code,
                'name' => (string) $c->name,
                'type' => (string) ($c->company_type ?: Company::TYPE_UNKNOWN),
                'typeLabel' => $c->companyTypeLabel(),
                'employmentType' => $c->employmentType(),
                'workers' => Employee::query()->where('company_id', $c->id)->count(),
            ])
            ->sortBy(fn (array $c): array => [$c['type'] === Company::TYPE_UNKNOWN ? 0 : 1, $c['name']])
            ->values()->all();

        return [
            'success' => true,
            'companies' => $companies,
            'options' => Company::COMPANY_TYPES,
            'unclassified' => count(array_filter($companies, fn (array $c): bool => $c['type'] === Company::TYPE_UNKNOWN)),
        ];
    }

    /** 회사 구분 저장. 이후 그 회사로 등록되는 작업자의 고용 형태가 자동으로 정해진다. */
    private static function setCompanyType(mixed $companyId, string $type): array
    {
        $user = auth()->user();
        if (! $user || ! in_array($user->access_role, ['super_admin', 'admin', 'hr_manager'], true)) {
            return ['success' => false, 'error' => '회사 구분을 변경할 권한이 없습니다.'];
        }

        if (! array_key_exists($type, Company::COMPANY_TYPES)) {
            return ['success' => false, 'error' => '알 수 없는 회사 구분입니다.'];
        }

        $company = Company::query()->find($companyId);
        if (! $company) {
            return ['success' => false, 'error' => '회사를 찾을 수 없습니다.'];
        }

        $company->company_type = $type;
        $company->save();

        // 이미 소속된 직원의 고용형태 백필 — 분류 전에 등록된 인원은 스키마 기본값
        // 'direct'(시급 직영)로 남아 급여 대상에 잘못 오른다(연계 점검 ②).
        // 사람이 개별로 다르게 정한 값일 수 있는 것은 건드리지 않는다: 기본값(direct)
        // 이거나 빈 값일 때만 회사 분류에서 파생한 형태로 맞춘다.
        $backfilled = 0;
        if (($derived = $company->employmentType()) !== null && $derived !== Employee::TYPE_DIRECT) {
            $backfilled = Employee::query()
                ->where('company_id', $company->id)
                ->where(fn ($q) => $q->whereNull('employment_type')->orWhere('employment_type', Employee::TYPE_DIRECT))
                ->update(['employment_type' => $derived]);
        }

        return ['success' => true, 'id' => $company->id, 'type' => $type, 'typeLabel' => $company->companyTypeLabel(), 'backfilled' => $backfilled];
    }

    public static function setMySiteGeofence(mixed $lat, mixed $lng, mixed $radius, mixed $siteId = null): array
    {
        $user = auth()->user();
        if (! $user || ! in_array($user->access_role, self::GEOFENCE_ROLES, true)) {
            return ['success' => false, 'error' => '현장 지오펜스를 설정할 권한이 없습니다.'];
        }

        // 현장을 직접 고른 경우 그 현장에, 아니면 내 배정 현장에 등록한다.
        $resolvedId = ($siteId !== null && $siteId !== '') ? self::resolveSiteId((string) $siteId) : null;
        $site = $resolvedId ? Site::find($resolvedId) : null;
        if (! $site) {
            $employee = $user->employee_id ? Employee::find($user->employee_id) : null;
            $site = $employee?->site_id ? Site::find($employee->site_id) : null;
        }
        // site_manager/hr_manager 는 자기 배정 현장만 설정 가능.
        if ($site && ! in_array($user->access_role, ['super_admin', 'admin'], true)) {
            $employee = $user->employee_id ? Employee::find($user->employee_id) : null;
            if ($employee?->site_id && $site->id !== $employee->site_id) {
                return ['success' => false, 'error' => '배정된 현장의 지오펜스만 설정할 수 있습니다.'];
            }
        }
        if (! $site) {
            return ['success' => false, 'error' => '현장을 찾을 수 없습니다. 현장을 선택하거나 직원-현장 배정을 확인하세요.'];
        }

        if (! is_numeric($lat) || ! is_numeric($lng)) {
            return ['success' => false, 'error' => 'GPS 좌표가 유효하지 않습니다.'];
        }
        $r = is_numeric($radius) ? max(30, min(5000, (int) $radius)) : 322; // 기본 0.2마일

        $site->update(['latitude' => (float) $lat, 'longitude' => (float) $lng, 'radius_meters' => $r]);

        return ['success' => true, 'site' => $site->code, 'radius' => $r];
    }

    /**
     * 자동 출퇴근 세션 수동 마감 — 자정 스케줄러가 아직 안 돌았거나 미설정일 때의 안전장치(관리자용).
     * 기본은 어제 세션을 마감한다. (오늘을 넣으면 아직 근무 중인 인원이 조기 퇴근될 수 있어 어제로 고정 권장.)
     *
     * @return array<string, mixed>
     */
    public static function finalizeAttendanceNow(mixed $date = null): array
    {
        $user = auth()->user();
        if (! $user || ! in_array($user->access_role, self::GEOFENCE_ROLES, true)) {
            return ['success' => false, 'error' => '출퇴근 마감 실행 권한이 없습니다.'];
        }

        $target = (is_string($date) && $date !== '')
            ? Carbon::parse($date)
            : Carbon::yesterday();

        $r = app(AttendanceGeoService::class)->finalize($target);

        return array_merge($r, ['date' => $target->toDateString()]);
    }

    /**
     * 지오펜스를 등록할 수 있는 현장 목록 + 각 현장의 현재 설정 상태.
     * super_admin/admin 은 전체 현장, site_manager/hr_manager 는 배정 현장만.
     *
     * @return array<string, mixed>
     */
    /**
     * 현장에 <b>가지 않고</b> 그 현장의 중심을 찾는다 — 이미 찍힌 출퇴근 위치로.
     *
     * 지오펜스를 넣는 길이 「현재 위치 등록」 하나뿐이었다. 그러려면 관리자가 그 현장에
     * 서 있어야 한다. 애리조나 사무실에서 조지아 현장을 설정할 방법이 없었고, 그동안
     * 그 현장 사람들은 매일 «확인 필요» 로 쌓였다.
     *
     * 그런데 좌표는 이미 있다. 작업자가 출퇴근을 찍을 때마다 그 위치가 기록에 남는다.
     * 그것들의 <b>중앙값</b>을 쓰면 현장 한가운데가 나온다 — 평균이 아니라 중앙값인
     * 이유는, 집에서 잘못 찍힌 한 건이 평균을 몇 킬로미터씩 끌고 가기 때문이다.
     *
     * 반경은 «찍힌 위치의 90%가 들어오는 거리» 로 제안한다. 다 덮으려고 최대값을 쓰면
     * 이상치 하나 때문에 반경이 도시 하나만큼 커진다.
     *
     * @return array<string, mixed>
     */
    public static function suggestSiteGeofence(mixed $siteId = null): array
    {
        $user = auth()->user();
        if (! $user || ! in_array($user->access_role, self::GEOFENCE_ROLES, true)) {
            return ['success' => false, 'error' => '현장 지오펜스를 설정할 권한이 없습니다.'];
        }

        $resolvedId = ($siteId !== null && $siteId !== '') ? self::resolveSiteId((string) $siteId) : null;
        $site = $resolvedId ? Site::find($resolvedId) : null;
        if (! $site) {
            return ['success' => false, 'error' => '현장을 선택하세요.'];
        }
        if (! in_array($user->access_role, ['super_admin', 'admin'], true)) {
            $employee = $user->employee_id ? Employee::find($user->employee_id) : null;
            if ($employee?->site_id && $site->id !== $employee->site_id) {
                return ['success' => false, 'error' => '배정된 현장만 볼 수 있습니다.'];
            }
        }

        // payload 는 JSON 이지만 여기서는 <b>PHP 로</b> 읽는다. 데이터베이스에서 JSON 을
        // 글자로 꺼내다 널바이트 한 개에 쿼리 전체가 죽는 것을 이 저장소에서 이미 겪었다.
        $rows = AttendanceLog::query()
            ->where('site_id', $site->id)
            ->where('event_at', '>=', now()->subDays(60))
            ->orderByDesc('event_at')
            ->limit(500)
            ->get(['payload']);

        $points = [];
        foreach ($rows as $row) {
            $p = is_array($row->payload) ? $row->payload : [];
            $lat = $p['lat'] ?? null;
            $lng = $p['lng'] ?? null;
            if (is_numeric($lat) && is_numeric($lng)) {
                $points[] = [(float) $lat, (float) $lng];
            }
        }

        if (count($points) < 3) {
            return [
                'success' => false,
                'error' => '위치가 남은 출퇴근 기록이 '.count($points).'건뿐입니다. 최소 3건이 필요합니다.',
                'samples' => count($points),
            ];
        }

        $lat = self::median(array_column($points, 0));
        $lng = self::median(array_column($points, 1));

        $distances = [];
        foreach ($points as [$pLat, $pLng]) {
            $distances[] = app(AttendanceGeoService::class)->distanceMeters($pLat, $pLng, $lat, $lng);
        }
        sort($distances);
        $p90 = $distances[(int) floor(count($distances) * 0.9)] ?? end($distances);
        $radius = max(100, min(2000, (int) ceil($p90 / 50) * 50));

        return [
            'success' => true,
            'lat' => round($lat, 6),
            'lng' => round($lng, 6),
            'radius' => $radius,
            'samples' => count($points),
            'site' => $site->code,
        ];
    }

    /** @param  list<float>  $values */
    private static function median(array $values): float
    {
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);

        return $n % 2 === 1 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
    }

    public static function getGeofenceSites(): array
    {
        $user = auth()->user();
        $canManage = $user && in_array($user->access_role, self::GEOFENCE_ROLES, true);

        $employee = ($user && $user->employee_id) ? Employee::find($user->employee_id) : null;
        $mySiteId = $employee?->site_id;

        $query = Site::query()->where('status', 'active')->orderBy('code');
        if ($canManage && ! in_array($user->access_role, ['super_admin', 'admin'], true) && $mySiteId) {
            $query->whereKey($mySiteId);
        }

        $sites = $query->get()->map(fn (Site $s): array => [
            'id' => $s->id,
            'code' => $s->code,
            'name' => $s->name,
            'radius' => $s->radius_meters,
            'hasGeo' => $s->latitude !== null && $s->longitude !== null && (bool) $s->radius_meters,
            'lat' => $s->latitude,
            'lng' => $s->longitude,
            'isMine' => $mySiteId !== null && $s->id === $mySiteId,
        ])->values()->all();

        return ['success' => true, 'canManage' => (bool) $canManage, 'mySiteId' => $mySiteId, 'sites' => $sites];
    }

    /**
     * 자산 목록(차량·장비·숙소)의 현장 스코프 — <b>그 현장 것만</b>.
     *
     * 예전에는 이 목록들이 상단 현장 전환기를 <b>아예 받지 않아</b>, 애리조나 현장을
     * 띄워 놓고도 조지아 차량·숙소가 함께 떴다. 현장이 하나일 때는 티가 안 났다.
     *
     * 미배정(site_id NULL)도 잠깐 함께 보였으나 사장 결정으로 뺐다. 현장 화면의 숫자는
     * 그 현장의 진실이어야 한다 — 미배정을 섞으면 현장별로 더할 때 겹치고, "우리 현장
     * 차가 몇 대냐" 에 답할 수 없다. 미배정 자산은 '전체 현장' 에서 본다.
     * (재무의 본사 공통은 이와 별개로 ①안 그대로 유지된다.)
     */
    /**
     * 화면 필터에 현장이 비어 있으면 상단 전환기의 현장을 채워 준다.
     *
     * 목록 화면마다 자기 현장 드롭다운이 따로 있는데, 상단에서 현장을 바꿔도 그 값이
     * 전달되지 않아 두 곳이 서로 다른 말을 했다. 사람이 화면에서 직접 고른 값이 있으면
     * 그게 이긴다 — 자동이 사람의 선택을 덮으면 안 된다.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private static function withSiteDefault(array $filters, string $siteId): array
    {
        if (filled($filters['siteId'] ?? null)) {
            return $filters;
        }

        $resolved = self::resolveSiteId($siteId);
        if ($resolved !== null) {
            $filters['siteId'] = $resolved;
        }

        return $filters;
    }

    private static function applyAssetSiteScope($query, string $siteId): void
    {
        $resolved = self::resolveSiteId($siteId);
        if ($resolved === null) {
            return;
        }

        $query->where('site_id', $resolved);
    }

    public static function resolveSiteId(string $siteId): ?int
    {
        $siteId = trim($siteId);

        if ($siteId === '' || in_array(strtoupper($siteId), ['ALL', 'GLOBAL'], true)) {
            return null;
        }

        if (is_numeric($siteId)) {
            return (int) $siteId;
        }

        try {
            if (class_exists(Schema::class) && Schema::hasTable('sites')) {
                $siteCode = str_contains($siteId, ' - ') ? trim(strstr($siteId, ' - ', true)) : $siteId;

                return Site::query()
                    ->where('code', $siteId)
                    ->orWhere('code', $siteCode)
                    ->orWhere('name', $siteId)
                    ->value('id');
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    public static function equipmentStats(string $siteId = 'ALL'): array
    {
        try {
            if (class_exists(Equipment::class) && Schema::hasTable('equipments')) {
                $user = auth()->user();
                $allQuery = Equipment::query()->visibleTo($user);
                self::applyAssetSiteScope($allQuery, $siteId);
                $all = $allQuery->get();

                return [
                    'total' => $all->count(),
                    'operable' => $all->where('status', '사용중')->count() + $all->where('status', '대기중')->count(),
                    'inoperable' => $all->where('status', '정비중')->count(),
                    // 점검 도래 — 점검기한이 오늘까지 온 장비 수. 상수 0 이던 칸(연계 점검: 가짜 데이터).
                    'todayInspections' => $all->filter(fn ($eq) => $eq->inspection_due_on !== null
                        && $eq->inspection_due_on->lte(today()))->count(),
                ];
            }
        } catch (\Throwable) {
        }

        return ['total' => 0, 'operable' => 0, 'inoperable' => 0, 'todayInspections' => 0];
    }

    public static function equipmentList(string $siteId = 'ALL'): array
    {
        try {
            if (class_exists(Equipment::class) && Schema::hasTable('equipments')) {
                $user = auth()->user();

                $query = Equipment::query()->visibleTo($user)->with('site');
                self::applyAssetSiteScope($query, $siteId);

                return $query
                    ->orderByDesc('id')
                    ->get()
                    ->map(function ($eq) {
                        $photoUrl = null;
                        if ($eq->photo_front) {
                            $relativePath = ltrim(str_replace('/storage/', '', $eq->photo_front), '/');
                            $photoUrl = route('equipment.file', ['path' => $relativePath]);
                        }

                        return [
                            'id' => $eq->equipment_code,
                            'assetId' => $eq->equipment_code,
                            'name' => $eq->model,
                            'type' => $eq->equipment_type,
                            'category' => $eq->equipment_type,
                            'site' => $eq->site ? $eq->site->code : 'Global',
                            'inspector' => '-',
                            'lastCheck' => $eq->updated_at->toDateString(),
                            'checkStatus' => '완료',
                            'status' => $eq->status === '사용중' ? '운행가능' : ($eq->status === '정비중' ? '수리필요' : '대기중'),
                            'brand' => $eq->vendor ?: '-',
                            'photoUrl' => $photoUrl,
                        ];
                    })
                    ->all();
            }
        } catch (\Throwable) {
        }

        return [];
    }

    // 공구 대장은 아직 실데이터 원장이 없다. 예전엔 하드코딩 견본(18대·TL-101…)을
    // 돌려줬는데, 가짜 숫자는 빈 것보다 나쁘다 — 화면을 믿고 공구를 찾으러 가게 만든다
    // (연계 점검: 가짜 데이터 제거). 원장이 생기기 전까지는 정직하게 비워 보낸다.
    public static function toolStats(): array
    {
        return ['total' => 0, 'available' => 0, 'checkedOut' => 0, 'damaged' => 0, 'notConfigured' => true];
    }

    public static function toolList(): array
    {
        return [];
    }

    public static function toolTransactions(): array
    {
        return [];
    }

    public static function safetyWorkItems(string $siteId = 'ALL'): array
    {
        try {
            return ['success' => true, 'items' => app(SafetyWorkService::class)->items($siteId)];
        } catch (\Throwable $e) {
            report($e);

            return ['success' => false, 'error' => $e->getMessage(), 'items' => []];
        }
    }

    public static function saveSafetyWorkItems(mixed $items, string $siteId = 'ALL'): array
    {
        if (! is_array($items)) {
            return ['success' => false, 'error' => 'Invalid work items payload.'];
        }

        try {
            $saved = app(SafetyWorkService::class)->save($items, $siteId, auth()->id());

            return ['success' => true, 'saved' => $saved];
        } catch (\Throwable $e) {
            report($e);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * 안전 작업카드와 거기 붙은 TBM 서명·지적사항을 통째로 지운다 — ERP 관리자 전용.
     *
     * 이 엔드포인트는 일반적인 안전 편집보다 의도적으로 더 엄격하다. 되돌릴 수 없는 삭제이고,
     * 현장을 'ALL' 로 두면 모든 현장의 서명(= 법적 기록)까지 한 번에 날아간다. 화면의 확인창은
     * 권한 경계가 아니므로 역할 검사는 서버에 있어야 한다.
     *
     * @return array<string, mixed>
     */
    public static function clearSafetyWork(string $siteId = 'ALL'): array
    {
        $user = auth()->user();

        if (
            ! $user
            || $user->account_status !== 'active'
            || ! in_array($user->access_role, ['super_admin', 'admin'], true)
        ) {
            return ['success' => false, 'error' => '안전관리 전체 초기화 권한이 없습니다.'];
        }

        try {
            return app(SafetyWorkService::class)->clearAll($siteId);
        } catch (\Throwable $e) {
            report($e);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public static function generateSafetyPlan(mixed $item, string $siteId = 'ALL'): array
    {
        if (! is_array($item) || blank($item['id'] ?? null)) {
            return ['success' => false, 'error' => '작업 정보가 올바르지 않습니다.'];
        }

        try {
            $result = app(SafetyWorkService::class)->generatePlan($item, $siteId, auth()->id());

            return ['success' => true, 'item' => $result['item'], 'plan' => $result['plan']];
        } catch (\Throwable $e) {
            report($e);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public static function recommendSafetyProgress(mixed $item, string $siteId = 'ALL'): array
    {
        if (! is_array($item) || blank($item['id'] ?? null)) {
            return ['success' => false, 'error' => '작업 정보가 올바르지 않습니다.'];
        }

        try {
            $result = app(SafetyWorkService::class)->recommendProgress($item, $siteId, auth()->id());

            return ['success' => true, 'item' => $result['item'], 'recommendation' => $result['recommendation']];
        } catch (\Throwable $e) {
            report($e);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public static function alerts(mixed $filter = 'all'): array
    {
        // 알림센터의 읽기와 쓰기가 오랫동안 서로 다른 곳을 봤다 — 목록은 데모 배열,
        // 상태 변경은 unified_alerts. 화면에 뜬 알림을 완료 처리하면 "찾을 수 없음"이
        // 나는 구조였고, 계약·비자·장비 만료를 모으는 refreshKnownModules() 는
        // forUser() 안에서만 불리는데 forUser() 를 부르는 곳이 없어 전부 죽은 코드였다.
        // 이제 읽기도 같은 서비스로 간다 — 수집기가 비로소 돌기 시작한다.
        $user = auth()->user();
        if (! $user) {
            return [];
        }

        try {
            $alerts = app(UnifiedAlertService::class)->forUser($user, 'ALL', is_string($filter) ? $filter : 'all');
        } catch (\Throwable $e) {
            report($e);
            $alerts = [];
        }

        // 스케줄러가 멈추면 아무 알림도 안 뜬다 — 알림을 만드는 수집기 자체가 스케줄러
        // 위에서 돌기 때문이다. 조용한 화면이 곧 "이상 없음"이 아니라는 뜻이라,
        // 이 한 줄만은 스케줄러 없이 지금 이 요청에서 직접 만든다.
        //
        // 다만 특정 모듈만 걸러 보는 중이라면 끼워 넣지 않는다 — 계약만 보려는 사람의
        // 목록에 시스템 알림이 섞이면 필터가 필터 구실을 못 한다.
        $showingEverything = ! is_string($filter) || $filter === '' || strtolower($filter) === 'all';
        if ($showingEverything && $stalled = self::schedulerAlert()) {
            array_unshift($alerts, $stalled);
        }

        return $alerts;
    }

    /**
     * 스케줄러가 멈췄을 때만 뜨는 알림. 정상이면 null.
     *
     * @return array<string, mixed>|null
     */
    private static function schedulerAlert(): ?array
    {
        $health = SystemHeartbeat::health(SystemHeartbeat::SCHEDULER);

        if ($health['running']) {
            return null;
        }

        $howLong = $health['minutes_ago'] === null
            ? '한 번도 돌지 않았습니다'
            : "{$health['minutes_ago']}분째 멈춰 있습니다";

        return [
            'id' => 'SCHEDULER-STALLED',
            'module' => 'SYSTEM',
            'type' => 'scheduler_stalled',
            'site' => 'Global',
            'level' => 'critical',
            'severity' => '긴급',
            'status' => '미처리',
            'title' => '자동 작업이 멈춰 있습니다',
            'content' => "예약 작업이 {$howLong}. 이 상태에서는 자동 퇴근이 기록되지 않아 "
                .'근무시간이 0 으로 계산되고, 문서 AI 분석과 장비·숙소 경비 계상도 진행되지 않습니다. '
                .'Laravel Cloud 에서 스케줄러를 켜 주세요.',
            'date' => now()->toDateString(),
            'ts' => now()->format('Y-m-d H:i:s'),
            'dueAt' => null,
            'relatedId' => null,
            'actionUrl' => null,
        ];
    }

    // 작업허가(PTW)의 정본은 SafetyPermit 모델이다. 예전의 하드코딩 견본 두 줄은
    // 진짜 허가 시스템을 가리는 가짜였다(연계 점검: 가짜 데이터 제거).
    public static function ptwList(): array
    {
        try {
            if (Schema::hasTable('safety_permits')) {
                return SafetyPermit::query()
                    ->orderByDesc('id')
                    ->limit(20)
                    ->get()
                    ->map(fn ($p): array => [
                        'id' => $p->permit_no ?: ('PTW-'.$p->id),
                        'job' => (string) ($p->title ?: $p->type),
                        'status' => (string) $p->status,
                        'owner' => (string) ($p->signed_by ?: ''),
                    ])->all();
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return [];
    }

    public static function payrollDashboard(mixed $periodStart, string $siteId = 'ALL'): array
    {
        try {
            return app(PayrollCalculator::class)
                ->dashboard(is_string($periodStart) && $periodStart !== '' ? $periodStart : null, $siteId);
        } catch (\Throwable $e) {
            report($e);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public static function runPayroll(mixed $periodStart, string $siteId = 'ALL'): array
    {
        $user = auth()->user();
        if (JobAccess::managed($user) && ! JobAccess::can($user, 'payroll', 'edit')) {
            return ['success' => false, 'error' => '급여 edit 권한이 없습니다.'];
        }

        if (! in_array($user?->access_role, ['super_admin', 'admin', 'hr_manager', 'payroll'], true)) {
            return ['success' => false, 'error' => '급여 정산 실행 권한이 없습니다.'];
        }

        try {
            $run = app(PayrollCalculator::class)
                ->runPayroll(is_string($periodStart) && $periodStart !== '' ? $periodStart : null, $siteId, $user?->id);

            return [
                'success' => true,
                'runId' => $run->id,
                'code' => $run->code,
                'headcount' => $run->headcount,
                'totalGross' => (float) $run->total_gross,
                'totalNet' => (float) $run->total_net,
                'certifiedUrl' => route('payroll.certified', $run),
            ];
        } catch (\Throwable $e) {
            report($e);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public static function approvePayroll(mixed $runId): array
    {
        $user = auth()->user();
        if (JobAccess::managed($user) && ! JobAccess::can($user, 'payroll', 'approve')) {
            return ['success' => false, 'error' => '급여 approve 권한이 없습니다.'];
        }

        if (! in_array($user?->access_role, ['super_admin', 'admin', 'hr_manager', 'payroll'], true)) {
            return ['success' => false, 'error' => '급여 확정 권한이 없습니다.'];
        }

        if (! $runId) {
            return ['success' => false, 'error' => '급여 대장 ID가 지정되지 않았습니다.'];
        }

        try {
            $run = PayrollRun::findOrFail($runId);
            if (JobAccess::managed($user) && $user->access_role !== 'super_admin') {
                abort_unless(in_array($run->status, ['draft', 'calculated'], true), 409, '승인 대기 급여만 확정할 수 있습니다.');
                abort_if((int) $run->created_by_id === (int) $user->id, 403, '본인이 작성한 급여는 다른 승인자가 확인해야 합니다.');
            }
            $run->update([
                'status' => 'approved',
                'approved_at' => now(),
            ]);

            return ['success' => true, 'message' => '급여 정산 대장이 확정되었습니다.'];
        } catch (\Throwable $e) {
            report($e);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public static function payPayroll(mixed $runId): array
    {
        $user = auth()->user();
        if (JobAccess::managed($user) && ! JobAccess::can($user, 'payroll', 'pay')) {
            return ['success' => false, 'error' => '급여 pay 권한이 없습니다.'];
        }

        if (! in_array($user?->access_role, ['super_admin', 'admin', 'hr_manager', 'payroll'], true)) {
            return ['success' => false, 'error' => '급여 지급 완료 권한이 없습니다.'];
        }

        if (! $runId) {
            return ['success' => false, 'error' => '급여 대장 ID가 지정되지 않았습니다.'];
        }

        try {
            $run = PayrollRun::findOrFail($runId);

            if (JobAccess::managed($user)) {
                abort_unless($run->status === 'approved', 409, '급여 승인 후 지급할 수 있습니다.');
            }
            DB::transaction(function () use ($run): void {
                $run->update([
                    'status' => 'paid',
                    'pay_date' => now()->toDateString(),
                ]);

                // Update associated payslips status
                $run->payslips()->update(['status' => 'paid']);

                // 개인카드 환급 정산 — 승인된 개인 경비를 이 급여에 태우고 지급 처리.
                app(PayrollExpenseConnector::class)->settleReimbursements($run->fresh('payslips'));

                // Synchronize into the accounting system (generate mobile expenses)
                app(PayrollExpenseConnector::class)->syncExpense($run);
            });

            return ['success' => true, 'message' => '지급 완료 처리 및 회계 전표 반영이 완료되었습니다.'];
        } catch (\Throwable $e) {
            report($e);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public static function setupSite(mixed $siteCode, mixed $data): array
    {
        $user = auth()->user();

        if (! in_array($user?->access_role, ['super_admin', 'admin', 'hr_manager'], true)) {
            return ['success' => false, 'error' => '현장 초기 셋업 권한이 없습니다.'];
        }

        if (! $siteCode) {
            return ['success' => false, 'error' => '현장 코드가 지정되지 않았습니다.'];
        }

        try {
            $site = Site::where('code', $siteCode)->firstOrFail();

            DB::transaction(function () use ($site, $data): void {
                $updateData = ['setup_completed_at' => now()];

                if (! empty($data['manager_id'])) {
                    $updateData['manager_employee_id'] = $data['manager_id'];
                }

                $site->update($updateData);

                // 1. Assign Manager Employee to this Site
                if (! empty($data['manager_id'])) {
                    Employee::where('id', $data['manager_id'])->update(['site_id' => $site->id]);
                }

                // 2. Load Default WBS Template
                if (! empty($data['load_default_wbs'])) {
                    $exists = DB::table('wbs_items')->where('site_id', $site->id)->exists();
                    if (! $exists && Schema::hasTable('wbs_items')) {
                        $stageId = DB::table('wbs_items')->insertGetId([
                            'project_code' => "PRJ-{$site->code}",
                            'level' => 'stage',
                            'wbs_code' => "WBS-{$site->code}-STG1",
                            'node_no' => '1',
                            'name' => 'STAGE 1. Winder (권취 공정)',
                            'status' => '검수완료',
                            'site_id' => $site->id,
                            'company_id' => $site->company_id,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                        $taskId = DB::table('wbs_items')->insertGetId([
                            'project_code' => "PRJ-{$site->code}",
                            'parent_id' => $stageId,
                            'level' => 'task',
                            'wbs_code' => "WBS-{$site->code}-TSK1",
                            'node_no' => '1.1',
                            'name' => 'Air Caster 머신 포지션 이동 (Move-in)',
                            'status' => '진행중',
                            'site_id' => $site->id,
                            'company_id' => $site->company_id,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                        DB::table('wbs_items')->insert([
                            [
                                'project_code' => "PRJ-{$site->code}",
                                'parent_id' => $taskId,
                                'level' => 'subtask',
                                'wbs_code' => "WBS-{$site->code}-SUB1",
                                'node_no' => '1.1.1',
                                'name' => '수령 및 목재 패킹 해체 (Lay-down Area)',
                                'status' => '진행중',
                                'progress' => 0,
                                'site_id' => $site->id,
                                'company_id' => $site->company_id,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ],
                            [
                                'project_code' => "PRJ-{$site->code}",
                                'parent_id' => $taskId,
                                'level' => 'subtask',
                                'wbs_code' => "WBS-{$site->code}-SUB2",
                                'node_no' => '1.1.2',
                                'name' => 'Rough / Final 레벨링',
                                'status' => '진행중',
                                'progress' => 0,
                                'site_id' => $site->id,
                                'company_id' => $site->company_id,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ],
                        ]);
                    }
                }

                // 3. Assign Selected Equipments
                if (! empty($data['equipment_ids']) && is_array($data['equipment_ids'])) {
                    if (Schema::hasTable('equipments')) {
                        DB::table('equipments')
                            ->whereIn('id', $data['equipment_ids'])
                            ->update(['site_id' => $site->id]);
                    }
                }

                // 4. Assign Selected Employees
                if (! empty($data['employee_ids']) && is_array($data['employee_ids'])) {
                    Employee::whereIn('id', $data['employee_ids'])->update(['site_id' => $site->id]);
                }
            });

            return ['success' => true, 'message' => '현장 초기 셋업이 완료되었습니다.'];
        } catch (\Throwable $e) {
            report($e);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public static function getSetupWizardAssets(): array
    {
        try {
            $employees = Employee::query()
                ->where('employment_status', 'active')
                ->get()
                ->map(fn ($e) => [
                    'id' => $e->id,
                    'name' => trim(($e->first_name ?? '').' '.($e->last_name ?? '')),
                    'role' => $e->role,
                ])
                ->all();

            $equipments = [];
            if (Schema::hasTable('equipments')) {
                $equipments = DB::table('equipments')
                    ->whereNull('site_id')
                    ->orWhere('status', '대기중')
                    ->get()
                    ->map(fn ($eq) => [
                        'id' => $eq->id,
                        'name' => trim(($eq->equipment_type ?? '장비').' - '.($eq->model ?? '')),
                        'status' => $eq->status ?? '대기중',
                    ])
                    ->all();
            }

            return [
                'success' => true,
                'employees' => $employees,
                'equipments' => $equipments,
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public static function inventoryDashboard(string $siteId = 'ALL'): array
    {
        try {
            if (! Schema::hasTable('equipments')) {
                return ['success' => true, 'totals' => ['count' => 0, 'value' => 0, 'owned' => 0, 'rented' => 0, 'inUse' => 0, 'inStorage' => 0, 'repair' => 0, 'inspectionDue' => 0], 'matrix' => ['categories' => [], 'sites' => [], 'cells' => [], 'categoryMeta' => []], 'groups' => [], 'assets' => [], 'recent' => [], 'upcomingInspections' => []];
            }

            return app(InventoryService::class)->dashboard($siteId);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public static function inventoryAssetDetail(string $assetId): array
    {
        try {
            if (! Schema::hasTable('equipments')) {
                return ['success' => false, 'error' => '자산 테이블이 없습니다.'];
            }

            return app(InventoryService::class)->assetDetail($assetId);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public static function vehicleStats(): array
    {
        try {
            if (class_exists(Schema::class) && Schema::hasTable('vehicles')) {
                $query = Vehicle::query()->visibleTo(auth()->user());
                $all = $query->get();

                $total = $all->count();
                $active = $all->where('status', '운행중')->count();
                $maintenance = $all->where('status', '정비중')->count();
                $available = $all->where('status', '대기중')->count();

                // Rent expiring within 60 days
                $limit60 = now()->addDays(60)->toDateString();
                $today = now()->toDateString();
                $rentExpiringSoon = $all->filter(fn ($v) => $v->rent_end && $v->rent_end->toDateString() >= $today && $v->rent_end->toDateString() <= $limit60)->count();

                return [
                    'total' => $total,
                    'active' => $active,
                    'maintenance' => $maintenance,
                    'available' => $available,
                    'rentExpiringSoon' => $rentExpiringSoon,
                ];
            }
        } catch (\Throwable $e) {
            Log::error('Error in vehicleStats shim: '.$e->getMessage());
        }

        return ['total' => 0, 'active' => 0, 'available' => 0, 'maintenance' => 0, 'rentExpiringSoon' => 0];
    }

    public static function vehicleList(string $siteId = 'ALL'): array
    {
        try {
            if (class_exists(Schema::class) && Schema::hasTable('vehicles')) {
                $query = Vehicle::query()
                    ->with(['activeRental.employee'])
                    ->visibleTo(auth()->user());
                self::applyAssetSiteScope($query, $siteId);

                return $query
                    ->get()
                    ->map(fn (Vehicle $v): array => [
                        'id' => $v->vehicle_code,
                        'realId' => $v->id,
                        'plate' => $v->plate_number ?: '-',
                        'type' => $v->vehicle_type ?: '차량',
                        'model' => $v->model,
                        'company' => $v->vendor ?: '-',
                        'rentEnd' => $v->rent_end ? $v->rent_end->toDateString() : '-',
                        'insuranceExp' => $v->insurance_expiry ? $v->insurance_expiry->toDateString() : '-',
                        'assignee' => $v->activeRental?->employee?->name ?: '',
                        'mileage' => (int) $v->current_mileage,
                        'nextOil' => (int) $v->next_oil_change_mileage ?: ((int) $v->current_mileage + 5000),
                        'status' => $v->status ?: '대기중',
                        'registrationMethod' => $v->registration_method === 'AI자동분석' ? 'AI자동분석' : 'manual',
                        'photo_front' => $v->photo_front,
                        'photo_rear' => $v->photo_rear,
                        'photo_left' => $v->photo_left,
                        'photo_right' => $v->photo_right,
                        'contract_path' => $v->contract_path,
                    ])
                    ->all();
            }
        } catch (\Throwable $e) {
            Log::error('Error in vehicleList shim: '.$e->getMessage());
        }

        return [];
    }

    public static function rentalStats(string $siteId = 'ALL'): array
    {
        try {
            if (class_exists(Schema::class) && Schema::hasTable('equipments')) {
                $query = Equipment::query()->visibleTo(auth()->user());
                self::applyAssetSiteScope($query, $siteId);
                // 렌탈 통계는 임대·리스분만 — 구매(소유) 장비가 섞이면 "임대 몇 대" 숫자가
                // 부풀어 임대료 검증이 틀어진다(연계 점검: rentalStats 소유 장비 혼입).
                // acquisition_type 미기재(null)는 스키마 기본값 규칙대로 임대로 본다.
                $all = $query->get()->filter(fn (Equipment $e): bool => ($e->acquisition_type ?: '임대') !== '소유')->values();

                $total = $all->count();
                $active = $all->where('status', '사용중')->count();
                $available = $all->where('status', '대기중')->count();

                // Group by company dynamically
                $companies = Company::query()
                    ->where('status', 'active')
                    ->orderBy('name')
                    ->get();

                $byCompany = [];
                foreach ($companies as $comp) {
                    $inUse = $all->where('company_id', $comp->id)->where('status', '사용중')->count();
                    $byCompany[] = [
                        'name' => $comp->name,
                        'count' => $inUse,
                    ];
                }

                return [
                    'total' => $total,
                    'active' => $active,
                    'available' => $available,
                    'byCompany' => $byCompany,
                ];
            }
        } catch (\Throwable $e) {
            Log::error('Error in rentalStats shim: '.$e->getMessage());
        }

        return ['total' => 0, 'active' => 0, 'available' => 0, 'byCompany' => []];
    }

    public static function rentalList(string $siteId = 'ALL'): array
    {
        try {
            if (class_exists(Schema::class) && Schema::hasTable('equipments')) {
                $query = Equipment::query()
                    ->with(['company', 'team', 'employee', 'site', 'project', 'purchasedForSite'])
                    ->visibleTo(auth()->user());
                self::applyAssetSiteScope($query, $siteId);

                return $query
                    ->get()
                    ->map(fn (Equipment $e): array => [
                        'id' => $e->equipment_code,
                        'realId' => $e->id,
                        'equipType' => $e->equipment_type,
                        'group' => $e->resolvedGroup(),
                        'trade' => $e->resolvedTrade(),
                        'acquisitionType' => $e->acquisition_type ?: '임대',
                        'purposeProject' => $e->project?->project_code ?: '-',
                        'purposeSite' => $e->purchasedForSite?->code ?: '-',
                        'model' => $e->model,
                        'vendor' => $e->vendor ?: '-',
                        'startDate' => $e->rent_start ? $e->rent_start->toDateString() : '-',
                        'endDate' => $e->rent_end ? $e->rent_end->toDateString() : '-',
                        'dailyRate' => (int) $e->daily_rate,
                        'deliveryFee' => (int) $e->delivery_fee,
                        'status' => $e->status ?: '대기중',
                        'company' => $e->company?->name ?: '-',
                        'companyId' => $e->company_id,
                        'team' => $e->team?->name ?: '-',
                        'teamId' => $e->team_id,
                        'siteId' => $e->site_id,
                        'siteCode' => $e->site?->code ?: '창고',
                        'operator' => $e->employee?->name ?: ($e->payload['custom_operator'] ?? ''),
                        'operatorId' => $e->employee_id,
                        'contract_path' => $e->contract_path,
                        'photo_front' => $e->photo_front,
                        'photo_rear' => $e->photo_rear,
                        'photo_left' => $e->photo_left,
                        'photo_right' => $e->photo_right,
                        'payload' => $e->payload,
                    ])
                    ->all();
            }
        } catch (\Throwable $e) {
            Log::error('Error in rentalList shim: '.$e->getMessage());
        }

        return [];
    }

    public static function housingStats(string $siteId = 'ALL'): array
    {
        // The summary and cards use the same scoped rows and the same real fields.
        $rows = collect(self::housingList($siteId));
        $capacity = (int) $rows->sum('beds');
        $people = (int) $rows->sum('occupied');
        $full = $rows->filter(fn (array $h): bool => $h['beds'] > 0 && $h['occupied'] >= $h['beds'])->count();

        return [
            'total' => $rows->count(),
            'occupied' => $full,
            'available' => max(0, $rows->count() - $full),
            'maintenance' => $rows->where('status', '수리필요')->count(),
            'occupancyRate' => $capacity > 0 ? (int) round($people / $capacity * 100) : 0,
            'totalCapacity' => $capacity,
            'currentOcc' => $people,
            'monthlyRentTotal' => (float) $rows->sum('monthlyRent'),
        ];
    }

    public static function housingList(string $siteId = 'ALL'): array
    {
        try {
            if (class_exists(Schema::class) && Schema::hasTable('housings')) {
                $query = Housing::query()->with('site');
                self::applyAssetSiteScope($query, $siteId);

                return $query
                    ->orderBy('code')
                    ->get()
                    ->map(fn (Housing $h): array => [
                        'id' => $h->code,
                        'name' => $h->name,
                        'address' => $h->address,
                        'monthlyRent' => (float) $h->monthly_rent,
                        'site' => $h->site?->code ?: '-',
                        'beds' => (int) $h->beds,
                        'occupied' => (int) $h->occupied,
                        'status' => self::housingStatusLabel($h->status),
                    ])
                    ->all();
            }
        } catch (\Throwable) {
            // Fall back to an empty list when the table is not ready.
        }

        return [];
    }

    private static function housingStatusLabel(?string $status): string
    {
        return match ($status) {
            'available' => '정상',
            'full' => '만실',
            'maintenance' => '수리필요',
            'inactive' => '미사용',
            default => (string) $status,
        };
    }

    public static function createRental(array $payload): array
    {
        try {
            // 현장이 안 왔으면 미지정으로 둔다. 예전에는 특정 고객사 현장 코드가
            // 기본값이라, 현장을 안 고른 임대 장비가 남의 현장 자산으로 앉았다.
            $siteCode = trim((string) ($payload['siteId'] ?? ''));
            $siteId = $siteCode !== '' ? Site::where('code', $siteCode)->value('id') : null;

            $equipment = Equipment::create([
                'site_id' => $siteId,
                'equipment_type' => $payload['equipType'] ?? 'Other',
                'model' => $payload['model'] ?? '',
                'vendor' => $payload['vendor'] ?? null,
                'rent_start' => $payload['startDate'] ?? null,
                'rent_end' => $payload['endDate'] ?? null,
                'daily_rate' => (int) ($payload['dailyRate'] ?? 0),
                'delivery_fee' => (int) ($payload['deliveryFee'] ?? 0),
                'status' => '대기중',
                'registration_method' => 'manual',
            ]);

            return ['success' => true, 'id' => $equipment->equipment_code];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * 거래처 마스터 — vendors 테이블 실제 조회. 응답 필드는 SPA renderVendors()/
     * openVendorModal() 이 기대하는 shape(id/name/category/manager/phone/email/
     * contractStatus/site)를 그대로 유지한다.
     */
    public static function vendors(): array
    {
        try {
            if (class_exists(Schema::class) && Schema::hasTable('vendors')) {
                $query = Vendor::query()->orderBy('name');
                self::applyVendorUserScope($query);

                // 스코프 결과 0건이면 빈 배열 그대로 — SPA 빈 상태 UI가 동작해야 한다.
                return $query->get()->map(fn (Vendor $v): array => [
                    'id' => $v->id,
                    'name' => $v->name,
                    'category' => $v->trade ?: '-',
                    'manager' => $v->contact_name ?: '-',
                    'phone' => $v->phone ?: '-',
                    'email' => $v->email ?: '',
                    'contractStatus' => match ($v->status) {
                        'active' => '진행중',
                        'inactive' => '중지',
                        default => (string) $v->status,
                    },
                    'site' => 'ALL',
                ])->all();
            }
        } catch (\Throwable) {
            // Return an empty list instead of fabricated supplier contacts.
        }

        return [];
    }

    /**
     * vendors 테이블은 company_id 만 가지므로 applyFinanceUserScope 의 규칙을
     * 회사 필터로 축약: 특권 역할·all_sites 는 전체, 그 외에는 자기 회사 +
     * 전사 공통(company_id null) 거래처만 보인다.
     */
    private static function applyVendorUserScope($query): void
    {
        $user = auth()->user();

        if (! $user) {
            $query->whereRaw('1 = 0');

            return;
        }

        if (
            in_array($user->access_role, ['super_admin', 'admin', 'hr_manager', 'payroll'], true)
            || $user->access_scope === 'all_sites'
        ) {
            return;
        }

        $companyId = CurrentCompany::id() ?? ($user->allowed_company_id ?: $user->employee?->company_id);

        if ($companyId) {
            $query->where(function ($companyQuery) use ($companyId): void {
                $companyQuery->where('company_id', $companyId)->orWhereNull('company_id');
            });

            return;
        }

        $query->whereRaw('1 = 0');
    }

    /**
     * SPA 신규 거래처 등록 모달({category, name, manager, phone, email}) 저장.
     * 응답 shape 는 프론트 JS 계약 그대로 — 성공 {success:true, id}, 실패 {success:false, error}.
     */
    public static function createVendor(array $payload): array
    {
        $name = trim((string) ($payload['name'] ?? ''));

        if ($name === '') {
            return ['success' => false, 'error' => '업체명을 입력해주세요.'];
        }

        try {
            $user = auth()->user();
            $companyId = CurrentCompany::id() ?? $user?->employee?->company_id ?? $user?->allowed_company_id;

            $vendor = Vendor::create([
                'company_id' => $companyId,
                'name' => $name,
                'contact_name' => trim((string) ($payload['manager'] ?? '')) ?: null,
                'phone' => trim((string) ($payload['phone'] ?? '')) ?: null,
                'email' => trim((string) ($payload['email'] ?? '')) ?: null,
                'trade' => mb_substr(trim((string) ($payload['category'] ?? '')), 0, 120) ?: null,
                'status' => 'active',
                'payload' => $payload,
            ]);

            return ['success' => true, 'id' => $vendor->id];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public static function updateAlertStatus(string $identifier, string $status): array
    {
        $user = auth()->user();

        return $user
            ? app(UnifiedAlertService::class)->updateStatus($user, $identifier, $status)
            : ['success' => false, 'error' => '로그인이 필요합니다.'];
    }

    public static function wbsTree(string $projectId, string $siteId = 'ALL'): array
    {
        try {
            if (trim($projectId) === '') {
                return ['success' => false, 'projectId' => '', 'stages' => [], 'error' => '프로젝트를 먼저 선택하세요.'];
            }

            if (! Schema::hasTable('wbs_items')) {
                return ['success' => true, 'projectId' => $projectId, 'stages' => []];
            }

            return app(WbsService::class)->tree($projectId, $siteId);
        } catch (\Throwable $e) {
            return ['success' => false, 'projectId' => $projectId, 'stages' => [], 'error' => $e->getMessage()];
        }
    }

    public static function projectProgressSummary(string $projectId, string $siteId = 'ALL'): array
    {
        try {
            if (trim($projectId) === '') {
                return ['success' => false, 'projectId' => '', 'progress' => 0, 'stages' => [], 'error' => '프로젝트를 먼저 선택하세요.'];
            }

            if (! Schema::hasTable('wbs_items')) {
                return ['success' => true, 'projectId' => $projectId, 'progress' => 0, 'totalWbsCount' => 0, 'completedCount' => 0, 'inProgressCount' => 0, 'stages' => []];
            }

            return app(WbsService::class)->progressSummary($projectId, $siteId);
        } catch (\Throwable $e) {
            return ['success' => false, 'projectId' => $projectId, 'progress' => 0, 'stages' => [], 'error' => $e->getMessage()];
        }
    }

    public static function processWbsManual(string $projectId, string $siteId = 'ALL'): array
    {
        try {
            if (trim($projectId) === '') {
                return ['success' => false, 'processed' => 0, 'results' => [], 'error' => '프로젝트를 먼저 선택하세요.'];
            }

            return self::wbsAiAnalyzer()->processManual($projectId, $siteId);
        } catch (\Throwable $e) {
            return ['success' => false, 'processed' => 0, 'results' => [], 'error' => $e->getMessage()];
        }
    }

    /**
     * 업로드된 매뉴얼 파일(PDF/이미지 base64)로 WBS 분석. 선택된 엔진(Claude/Gemini)이 본문을 직접 읽는다.
     *
     * @param  array{data: string, media_type?: string}|null  $pdf
     * @return array<string, mixed>
     */
    public static function analyzeWbsManual(string $projectId, string $siteId, ?array $pdf): array
    {
        try {
            return self::wbsAiAnalyzer()->processManual($projectId, $siteId, $pdf);
        } catch (\Throwable $e) {
            return ['success' => false, 'processed' => 0, 'results' => [], 'error' => $e->getMessage()];
        }
    }

    /**
     * WBS 담당사(협력사) 배정 옵션 — "실제 계약사"에서 사람이 고르도록.
     * 현장에 등록된 계약사(site_contractors)를 우선하고, 전체 등록 회사(companies)를 합쳐 중복 제거.
     *
     * @return array<int, string>
     */
    public static function wbsCompanyOptions(string $siteId = 'ALL'): array
    {
        $names = collect();

        if ($siteId !== 'ALL' && class_exists(SiteContractor::class)) {
            $siteRowId = Site::query()->where('code', $siteId)->value('id');
            if ($siteRowId) {
                $names = SiteContractor::query()
                    ->where('site_id', $siteRowId)
                    ->pluck('company_name')
                    ->filter();
            }
        }

        $all = Company::query()->where('status', 'active')->orderBy('name')->pluck('name');

        // 거래처 마스터(vendors)도 후보에 넣는다 — 조달·장비 협력사는 대개 여기 등록돼
        // 있는데 빠져 있으면 사용자가 같은 이름을 손으로 다시 친다(오타 = 집계 분열).
        $vendorNames = Schema::hasTable('vendors')
            ? Vendor::query()->where('status', 'active')->orderBy('name')->pluck('name')
            : collect();

        return $names->merge($all)->merge($vendorNames)
            ->map(fn ($n) => trim((string) $n))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * WBS AI 메뉴얼 분석 엔진 선택.
     * 기본은 Gemini(가장 안정적·설정됨). Claude 는 WBS_AI_ENGINE=claude 로 명시할 때만 사용한다.
     * (ANTHROPIC 크레딧 부족/미설정 시 자동으로 Claude 로 가서 실패하던 문제 방지.)
     */
    private static function wbsAiAnalyzer(): object
    {
        $engine = strtolower(trim((string) config('services.wbs.ai_engine', 'gemini')));

        return $engine === 'claude'
            ? app(ClaudeWbsAnalyzer::class)
            : app(GeminiWbsAnalyzer::class);
    }

    public static function globalHrOverview(string $country = 'ALL'): array
    {
        try {
            if (! Schema::hasTable('sites') || ! Schema::hasTable('employees')) {
                return ['success' => true, 'totals' => ['employees' => 0, 'present' => 0, 'absent' => 0, 'rate' => 0, 'sites' => 0, 'countries' => 0, 'companies' => 0], 'countries' => [], 'matrix' => [], 'recent' => []];
            }

            return app(GlobalHrService::class)->overview($country);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage(), 'countries' => [], 'matrix' => [], 'recent' => []];
        }
    }

    public static function teamBoard(string $siteCode): array
    {
        try {
            return app(GlobalHrService::class)->teamBoard($siteCode);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public static function assignEmployeeTeam(int $employeeId, ?int $teamId): array
    {
        try {
            return app(GlobalHrService::class)->assignTeam($employeeId, $teamId);
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public static function realSites(): array
    {
        try {
            if (! Schema::hasTable('sites')) {
                return [];
            }

            return Site::query()
                ->whereHas('employees', fn ($query) => $query->where('employment_status', 'active'))
                ->orderBy('code')
                ->get()
                ->mapWithKeys(fn (Site $site): array => [$site->code => trim($site->code.' - '.$site->name)])
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    public static function realPersonnel(string $siteId = 'ALL'): array
    {
        return self::employeeRows($siteId)
            ->map(fn (Employee $employee): array => self::formatEmployee($employee))
            ->values()
            ->all();
    }

    public static function realPersonnelStats(string $siteId = 'ALL'): array
    {
        $people = self::realPersonnel($siteId);
        $byCompany = [];

        foreach ($people as $person) {
            $company = $person['company'] ?: 'Unassigned';
            $byCompany[$company] = ($byCompany[$company] ?? 0) + 1;
        }

        return [
            'total' => count($people),
            'active' => count(array_filter($people, fn ($p) => ($p['workerStatus'] ?? '') === 'active')),
            'onLeave' => count(array_filter($people, fn ($p) => ($p['workerStatus'] ?? '') === 'on_leave')),
            'visaExpiringSoon' => count(array_filter($people, fn ($p) => self::dateWithinDays($p['visaExpiry'] ?? null, 60))),
            'safetyExpiring' => count(array_filter($people, fn ($p) => self::dateWithinDays($p['safetyTrainingExpiresOn'] ?? null, 60))),
            'byCompany' => array_map(fn ($name, $count) => ['name' => $name, 'count' => $count], array_keys($byCompany), $byCompany),
        ];
    }

    public static function realHrData(string $siteId = 'ALL'): array
    {
        return [
            'success' => true,
            'stats' => self::realPersonnelStats($siteId),
            'list' => self::realPersonnel($siteId),
            'attendance' => self::realAttendanceLive($siteId),
        ];
    }

    public static function realGlobalAttendance(): array
    {
        $people = self::activeRealPersonnel('ALL');
        [$checkedIn, $notCheckedIn] = self::realAttendanceRows($people);
        $siteStats = [];

        foreach (self::realSites() as $id => $name) {
            $sitePeople = self::activeRealPersonnel($id);
            if (count($sitePeople) === 0) {
                continue;
            }

            $present = count(array_filter($checkedIn, fn ($p) => $p['site'] === $id));
            $siteStats[$id] = ['siteName' => $name, 'totalActive' => count($sitePeople), 'presentCount' => $present];
        }

        return [
            'success' => true,
            'mode' => 'global',
            'date' => Carbon::now()->toDateString(),
            'checkedIn' => $checkedIn,
            'notCheckedIn' => $notCheckedIn,
            'siteStats' => $siteStats,
            'totalPresent' => count($checkedIn),
            'totalWorkers' => count($people),
            'absentCount' => count($notCheckedIn),
            'activeSiteCount' => count($siteStats),
        ];
    }

    public static function realAttendanceLive(string $siteId): array
    {
        $people = self::activeRealPersonnel($siteId);
        [$checkedIn, $notCheckedIn] = self::realAttendanceRows($people);
        $summary = [];

        foreach ($checkedIn as $row) {
            $team = $row['team'] ?: 'Unassigned';
            $summary[$team] = ($summary[$team] ?? 0) + 1;
        }

        return [
            'success' => true,
            'checkedIn' => $checkedIn,
            'notCheckedIn' => $notCheckedIn,
            'teamSummary' => array_map(fn ($team, $count) => ['team' => $team, 'count' => $count], array_keys($summary), $summary),
            'totalActive' => count($people),
            'presentCount' => count($checkedIn),
            'absentCount' => count($notCheckedIn),
            'date' => Carbon::now()->toDateString(),
        ];
    }

    public static function realDailyTeamMatrix(string $siteId): array
    {
        $people = self::activeRealPersonnel($siteId);

        $teamSet = [];
        $foremen = [];
        $companies = [];
        $grand = ['manager' => 0, 'korean' => 0, 'local' => 0];
        $managerByCompany = [];

        foreach ($people as $person) {
            $company = $person['company'] ?: 'Unassigned';
            $team = $person['team'] ?: 'Unassigned';
            $division = self::classifyDivision($person['role'] ?? null, $person['nationality'] ?? null);

            $teamSet[$team] = true;

            $companies[$company] ??= [
                'name' => $company,
                'matrix' => ['관리자' => [], '한국인' => [], '외국인' => []],
                'subtotals' => [],
                'totals' => ['manager' => 0, 'korean' => 0, 'local' => 0, 'total' => 0],
            ];

            $companies[$company]['matrix'][$division][$team] = ($companies[$company]['matrix'][$division][$team] ?? 0) + 1;
            $companies[$company]['subtotals'][$team] = ($companies[$company]['subtotals'][$team] ?? 0) + 1;
            $companies[$company]['totals']['total']++;

            if ($division === '관리자') {
                $companies[$company]['totals']['manager']++;
                $grand['manager']++;
                $managerByCompany[$company] = ($managerByCompany[$company] ?? 0) + 1;
                // 팀장(foreman) 이름: 해당 팀의 첫 관리자.
                if (! isset($foremen[$team]) && $team !== 'Unassigned') {
                    $foremen[$team] = $person['nameEn'] ?: ($person['nameKr'] ?? '—');
                }
            } elseif ($division === '한국인') {
                $companies[$company]['totals']['korean']++;
                $grand['korean']++;
            } else {
                $companies[$company]['totals']['local']++;
                $grand['local']++;
            }
        }

        $teams = array_keys($teamSet);
        sort($teams);
        // MAIN(사무실)을 맨 앞으로.
        usort($teams, fn ($a, $b) => ($a === 'MAIN' ? -1 : ($b === 'MAIN' ? 1 : 0)));

        $byCompany = array_values($companies);
        usort($byCompany, fn ($a, $b) => ($b['totals']['total'] ?? 0) <=> ($a['totals']['total'] ?? 0));

        return [
            'success' => true,
            'date' => Carbon::now()->toDateString(),
            'teams' => $teams,
            'foremen' => $foremen,
            'byCompany' => $byCompany,
            'totals' => [
                'manager' => $grand['manager'],
                'korean' => $grand['korean'],
                'local' => $grand['local'],
                'grandTotal' => $grand['manager'] + $grand['korean'] + $grand['local'],
            ],
            'registered' => [
                'total' => count($people),
                'managerTotal' => $grand['manager'],
                'managerByCompany' => $managerByCompany,
            ],
            'unclassified' => [],
        ];
    }

    /**
     * 인원을 관리자/한국인/외국인으로 분류한다. 직무(role)가 관리직이면 관리자,
     * 아니면 국적(nationality)이 한국이면 한국인, 그 외는 외국인.
     */
    private static function classifyDivision(?string $role, ?string $nationality): string
    {
        $role = trim((string) $role);
        if ($role !== '' && preg_match('/manager|foreman|supervisor|super|lead|director|chief|\bpm\b|소장|관리|감독|팀장|반장/i', $role)) {
            return '관리자';
        }

        $nat = strtolower(trim((string) $nationality));
        $koreanAliases = ['kr', 'kor', 'korea', 'korean', 'south korea', 'republic of korea', '한국', '대한민국', '내국인'];
        if ($nat !== '' && in_array($nat, $koreanAliases, true)) {
            return '한국인';
        }

        return '외국인';
    }

    public static function realDailyAttendanceDetail(string $siteId, mixed $date): array
    {
        $people = self::activeRealPersonnel($siteId);
        try {
            $targetDate = $date ? Carbon::parse($date)->toDateString() : Carbon::now()->toDateString();
        } catch (\Throwable) {
            $targetDate = Carbon::now()->toDateString();
        }
        $attendance = self::realAttendanceMap($people, $targetDate);
        $companies = [];

        foreach ($people as $person) {
            $company = $person['company'] ?: 'Unassigned';
            $team = $person['team'] ?: 'Unassigned';
            $state = $attendance[$person['employeeDbId']] ?? ['isPresent' => false, 'checkIn' => null, 'checkOut' => null];

            $companies[$company]['name'] = $company;
            $companies[$company]['teams'][$team][] = array_merge($person, [
                'isOpen' => $state['isPresent'],
                'todayIn' => $state['checkIn'],
                'todayOut' => $state['checkOut'],
            ]);
        }

        $companyRows = [];
        foreach ($companies as $company) {
            $teamRows = [];
            $total = 0;
            // 고용형태별 인원 — 직영(시급 정산)과 협력사(인원체크만)를 회사 단위로 구분해 보여준다.
            $byType = ['direct' => 0, 'indirect' => 0, 'staff' => 0, 'client' => 0, 'unknown' => 0];
            foreach ($company['teams'] as $team => $members) {
                $count = count($members);
                $total += $count;
                foreach ($members as $m) {
                    $t = $m['employmentType'] ?? null;
                    $byType[array_key_exists((string) $t, $byType) ? $t : 'unknown']++;
                }
                $teamRows[] = ['team' => $team, 'members' => array_values($members), 'count' => $count];
            }

            $companyRows[] = [
                'name' => $company['name'],
                'total' => $total,
                'divide' => ['manager' => 0, 'korean' => 0, 'local' => $total],
                'byType' => $byType,
                'teams' => $teamRows,
            ];
        }

        return [
            'success' => true,
            'date' => $targetDate,
            'availableDates' => [$targetDate],
            'companies' => $companyRows,
            'teamStats' => collect($companyRows)->flatMap(fn ($company) => $company['teams'])->map(fn ($team) => ['team' => $team['team'], 'count' => $team['count']])->values()->all(),
            'totalAttended' => count($people),
        ];
    }

    public static function realEmployeeDetail(string $badgeId, string $siteId): array
    {
        $person = collect(self::realPersonnel('ALL'))->first(fn ($p) => ($p['badgeId'] ?? $p['id']) === $badgeId || ($p['id'] ?? '') === $badgeId);
        if (! $person) {
            return ['success' => false, 'employee' => null];
        }

        $state = self::realAttendanceMap([$person])[$person['employeeDbId']] ?? ['isPresent' => false, 'checkIn' => null, 'checkOut' => null];

        return [
            'success' => true,
            'employee' => array_merge($person, [
                'todayIn' => $state['checkIn'],
                'todayOut' => $state['checkOut'],
                'isOpen' => $state['isPresent'],
            ]),
        ];
    }

    public static function realPersonnelCard(string $uid): array
    {
        $person = collect(self::realPersonnel('ALL'))->first(fn ($p) => ($p['id'] ?? '') === $uid || ($p['badgeId'] ?? '') === $uid);
        if (! $person) {
            return ['success' => false, 'person' => null];
        }

        return [
            'success' => true,
            'person' => array_merge($person, [
                'passport' => null,
                'birthday' => null,
                'nationality' => $person['nationality'] ?? null,
            ]),
            'vehicle' => null,
            'housing' => null,
            'flights' => [],
        ];
    }

    private static function employeeRows(string $siteId = 'ALL')
    {
        try {
            if (! Schema::hasTable('employees')) {
                return collect();
            }

            $query = Employee::query()
                ->with(['company', 'site', 'team'])
                ->when($siteId !== 'ALL', fn ($q) => $q->whereHas('site', fn ($siteQuery) => $siteQuery->where('code', $siteId)));

            // 협력사 계정은 자기 회사 사람만 본다 — 인사 화면·직원 관리에는 이미
            // 걸려 있던 울타리인데 이 조회에만 빠져 있었다. 협력사가 아닌 역할에는
            // 아무 영향이 없다(applyCompanyLock 이 곧바로 반환한다).
            AccessPolicy::applyCompanyLock($query, auth()->user());

            return $query->orderBy('name')->get();
        } catch (\Throwable) {
            return collect();
        }
    }

    private static function formatEmployee(Employee $employee): array
    {
        $payload = is_array($employee->payload) ? $employee->payload : [];
        $siteCode = $employee->site?->code ?? ($payload['site'] ?? '');
        $companyName = $employee->company?->name ?? ($payload['company'] ?? '');
        $teamName = $employee->team?->name ?? ($payload['team'] ?? '');

        return [
            'employeeDbId' => $employee->id,
            'id' => $employee->employee_number,
            'badgeId' => $employee->badge_number ?: $employee->employee_number,
            'nameEn' => $employee->name,
            'nameKr' => $payload['nameKr'] ?? '',
            'company' => $companyName,
            'team' => $teamName,
            'role' => $employee->role,
            'employmentType' => $employee->employment_type,
            'employmentTypeLabel' => $employee->employmentTypeLabel(),
            'site' => $siteCode,
            'visa' => $payload['visa'] ?? null,
            'visaExpiry' => $employee->visa_expires_on?->toDateString(),
            'safety' => self::expiryLabel($employee->safety_training_expires_on),
            'safetyTrainingExpiresOn' => $employee->safety_training_expires_on?->toDateString(),
            'workerStatus' => $employee->employment_status,
            'phone' => $payload['phone'] ?? null,
            'email' => $employee->email,
            'nationality' => $employee->nationality,
        ];
    }

    private static function activeRealPersonnel(string $siteId = 'ALL'): array
    {
        return array_values(array_filter(self::realPersonnel($siteId), fn ($person) => ($person['workerStatus'] ?? null) === 'active'));
    }

    private static function realAttendanceRows(array $people, ?string $date = null): array
    {
        $attendance = self::realAttendanceMap($people, $date);
        $checkedIn = [];
        $notCheckedIn = [];

        foreach ($people as $person) {
            $state = $attendance[$person['employeeDbId']] ?? ['isPresent' => false, 'checkIn' => null, 'checkOut' => null];
            $row = [
                'name' => $person['nameEn'],
                'company' => $person['company'],
                'team' => $person['team'],
                'site' => $person['site'],
                'checkIn' => $state['checkIn'],
                'checkOut' => $state['checkOut'],
                'nfcUid' => $person['badgeId'],
            ];

            if ($state['isPresent']) {
                $checkedIn[] = $row;
            } else {
                $notCheckedIn[] = $row;
            }
        }

        return [$checkedIn, $notCheckedIn];
    }

    private static function realAttendanceMap(array $people, ?string $date = null): array
    {
        $ids = array_values(array_filter(array_map(fn ($person) => $person['employeeDbId'] ?? null, $people)));
        if ($ids === []) {
            return [];
        }

        $targetDate = $date ?: Carbon::now()->toDateString();

        try {
            if (! Schema::hasTable('attendance_logs')) {
                return [];
            }

            $logs = AttendanceLog::query()
                ->whereIn('employee_id', $ids)
                ->whereDate('attendance_date', $targetDate)
                ->where('status', '!=', 'rejected')
                ->orderBy('event_at')
                ->get()
                ->groupBy('employee_id');
        } catch (\Throwable) {
            return [];
        }

        $states = [];
        foreach ($logs as $employeeId => $employeeLogs) {
            $checkIn = null;
            $checkOut = null;

            foreach ($employeeLogs as $log) {
                $type = strtolower((string) $log->event_type);
                if (str_contains($type, 'out')) {
                    $checkOut = $log->event_at;

                    continue;
                }

                if (str_contains($type, 'in') || str_contains($type, 'check')) {
                    $checkIn = $log->event_at;
                }
            }

            $states[$employeeId] = [
                'isPresent' => $checkIn !== null && ($checkOut === null || $checkOut->lessThan($checkIn)),
                'checkIn' => $checkIn?->format('H:i'),
                'checkOut' => $checkOut?->format('H:i'),
            ];
        }

        return $states;
    }

    private static function dateWithinDays(?string $date, int $days): bool
    {
        if (! $date) {
            return false;
        }

        $target = Carbon::parse($date);

        return $target->isFuture() && $target->lte(now()->addDays($days));
    }

    private static function expiryLabel(mixed $date): string
    {
        if (! $date) {
            return 'missing';
        }

        $target = Carbon::parse($date);
        if ($target->isPast()) {
            return 'expired';
        }

        return $target->lte(now()->addDays(60)) ? 'expiring_soon' : 'valid';
    }

    public static function hrDirectory(string $siteId = 'ALL'): array
    {
        try {
            if (! Schema::hasTable('employees')) {
                return ['success' => false, 'message' => 'Employees table not found.'];
            }

            $employees = Employee::query()
                ->with(['company', 'site', 'team'])
                ->where('employment_status', 'active')
                ->when($siteId !== 'ALL', fn ($query) => $query->whereHas('site', fn ($q) => $q->where('code', $siteId)))
                ->get();

            $grouped = [];
            foreach ($employees as $emp) {
                $siteCode = $emp->site?->code ?: 'Office';
                $siteName = $emp->site?->name ?: 'Office Location';
                $siteLabel = "{$siteCode} — {$siteName}";

                $payload = is_array($emp->payload) ? $emp->payload : [];
                $grouped[$siteLabel][] = [
                    'id' => $emp->id,
                    'employee_number' => $emp->employee_number,
                    'name' => $emp->name,
                    'preferred_name' => $payload['preferred_name'] ?? $emp->name,
                    'role' => $emp->role ?: 'Staff',
                    'department' => $emp->team?->name ?: 'Operation',
                    'email' => $emp->email ?: '-',
                    'direct_number' => $payload['direct_number'] ?? '-',
                    'phone' => $payload['phone'] ?? '-',
                    'manager' => $payload['manager'] ?? ($emp->team?->payload['manager'] ?? 'Unassigned'),
                    'type' => 'Regular Employee',
                ];
            }

            return [
                'success' => true,
                'sites' => $grouped,
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public static function clockIn(mixed $employeeId = null): array
    {
        try {
            $employeeId = $employeeId ?: auth()->user()?->employee_id;
            if (! $employeeId) {
                return ['success' => false, 'message' => '현재 계정에 연결된 직원(Employee) 정보가 없습니다. 관리자 패널에서 연동을 확인하세요.'];
            }

            $employee = Employee::find($employeeId);
            if (! $employee) {
                return ['success' => false, 'message' => '해당 직원을 찾을 수 없습니다.'];
            }

            $today = Carbon::today()->toDateString();

            // 하루 1회만 허용: 오늘 이미 출근 기록(반려 제외)이 있으면 차단.
            $alreadyIn = AttendanceLog::query()
                ->where('employee_id', $employeeId)
                ->where('attendance_date', $today)
                ->where('event_type', 'clock_in')
                ->where('status', '!=', 'rejected')
                ->exists();

            if ($alreadyIn) {
                return ['success' => false, 'message' => '오늘은 이미 출근(Clock In) 처리가 완료되었습니다.'];
            }

            AttendanceLog::create([
                'employee_id' => $employeeId,
                'company_id' => $employee->company_id,
                'site_id' => $employee->site_id,
                'team_id' => $employee->team_id,
                'attendance_date' => $today,
                'event_type' => 'clock_in',
                'event_at' => Carbon::now(),
                'source' => 'web_portal',
                'status' => 'approved',
            ]);

            return ['success' => true, 'message' => '출근(Clock In)이 성공적으로 기록되었습니다.'];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public static function clockOut(mixed $employeeId = null): array
    {
        try {
            $employeeId = $employeeId ?: auth()->user()?->employee_id;
            if (! $employeeId) {
                return ['success' => false, 'message' => '현재 계정에 연결된 직원(Employee) 정보가 없습니다.'];
            }

            $employee = Employee::find($employeeId);
            if (! $employee) {
                return ['success' => false, 'message' => '해당 직원을 찾을 수 없습니다.'];
            }

            $today = Carbon::today()->toDateString();

            $hasClockIn = AttendanceLog::query()
                ->where('employee_id', $employeeId)
                ->where('attendance_date', $today)
                ->where('event_type', 'clock_in')
                ->where('status', '!=', 'rejected')
                ->exists();

            if (! $hasClockIn) {
                return ['success' => false, 'message' => '출근(Clock In) 기록이 없습니다. 먼저 출근해 주세요.'];
            }

            // 하루 1회만 허용: 오늘 이미 퇴근 기록(반려 제외)이 있으면 차단.
            $alreadyOut = AttendanceLog::query()
                ->where('employee_id', $employeeId)
                ->where('attendance_date', $today)
                ->where('event_type', 'clock_out')
                ->where('status', '!=', 'rejected')
                ->exists();

            if ($alreadyOut) {
                return ['success' => false, 'message' => '오늘은 이미 퇴근(Clock Out) 처리가 완료되었습니다.'];
            }

            AttendanceLog::create([
                'employee_id' => $employeeId,
                'company_id' => $employee->company_id,
                'site_id' => $employee->site_id,
                'team_id' => $employee->team_id,
                'attendance_date' => $today,
                'event_type' => 'clock_out',
                'event_at' => Carbon::now(),
                'source' => 'web_portal',
                'status' => 'approved',
            ]);

            return ['success' => true, 'message' => '퇴근(Clock Out)이 성공적으로 기록되었습니다.'];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public static function clockInWithGps(mixed $eventType = null, mixed $lat = null, mixed $lng = null, mixed $accuracy = null, mixed $isMocked = null, mixed $clientTimestamp = null): array
    {
        try {
            $employeeId = auth()->user()?->employee_id;
            if (! $employeeId) {
                return ['success' => false, 'message' => '현재 계정에 연결된 직원(Employee) 정보가 없습니다.'];
            }

            $employee = Employee::find($employeeId);
            if (! $employee) {
                return ['success' => false, 'message' => '해당 직원을 찾을 수 없습니다.'];
            }

            // 관리자/사무직은 데스크톱(GPS 없음)에서도 테스트·기록할 수 있도록 정확도/지오펜스 검증을 우회.
            // 현장 작업자에게는 안티-스푸핑 지오펜싱이 그대로 적용된다.
            $authUser = auth()->user();
            $isAdmin = $authUser && in_array($authUser->access_role, ['super_admin', 'admin', 'hr_manager', 'site_manager'], true);

            if (! $employee->site_id) {
                return ['success' => false, 'message' => '배정된 현장 정보가 없습니다.'];
            }

            $site = Site::find($employee->site_id);
            if (! $site) {
                return ['success' => false, 'message' => '배정된 현장 모델을 찾을 수 없습니다.'];
            }

            // 1. 가상 위치(Fake GPS) 및 조작 앱 감지
            if ($isMocked === true || $isMocked === 'true' || $isMocked === 1 || $isMocked === '1') {
                return ['success' => false, 'message' => '가상 위치 조작 앱(Fake GPS) 사용이 감지되어 출퇴근 등록이 차단되었습니다.'];
            }

            // 2. 시간 조작 감지
            if ($clientTimestamp) {
                $diff = abs(time() - (int) $clientTimestamp);
                if ($diff > 300) { // 5분
                    return ['success' => false, 'message' => '휴대폰 기기 시간 조작이 감지되었습니다. 인터넷 표준 시간 설정(자동 설정)을 켜주세요.'];
                }
            }

            // 3. 정확도 상한선 체크 (200m → 500m 완화, 관리자/데스크톱은 예외)
            if (! $isAdmin && (is_null($accuracy) || (float) $accuracy > 500)) {
                return ['success' => false, 'message' => 'GPS 신호 정밀도가 낮거나 유효하지 않습니다. GPS를 켜고 실외에서 다시 시도해 주세요.'];
            }

            // GPS 정보 획득 (DB 컬럼 우선, 없을 시 payload Fallback)
            $siteLat = $site->latitude;
            $siteLng = $site->longitude;
            $radius = $site->radius_meters ?: 150;

            if (is_null($siteLat) || is_null($siteLng)) {
                if ($site->payload && is_array($site->payload)) {
                    $siteLat = $site->payload['latitude'] ?? null;
                    $siteLng = $site->payload['longitude'] ?? null;
                    $radius = $site->payload['radius'] ?? $radius;
                }
            }

            // 현장별 대표 GPS Fallback (HFF-02, LGES-AZ, NV-05)
            if (is_null($siteLat) || is_null($siteLng)) {
                $code = strtoupper($site->code);
                if ($code === 'HFF-02') {
                    $siteLat = 33.4255;
                    $siteLng = -111.9400;
                } elseif ($code === 'LGES-AZ') {
                    $siteLat = 32.8410;
                    $siteLng = -111.7580;
                } elseif ($code === 'NV-05') {
                    $siteLat = 39.5296;
                    $siteLng = -119.8138;
                }
            }

            // 만약 지오펜싱 위치가 설정되어 있다면 거리 계산 수행
            $distance = null;
            if (! is_null($siteLat) && ! is_null($siteLng) && ! is_null($lat) && ! is_null($lng)) {
                $earthRadius = 6371000; // meters
                $latFrom = deg2rad($lat);
                $lonFrom = deg2rad($lng);
                $latTo = deg2rad($siteLat);
                $lonTo = deg2rad($siteLng);

                $latDelta = $latTo - $latFrom;
                $lonDelta = $lonTo - $lonFrom;

                $angle = 2 * asin(sqrt(pow(sin($latDelta / 2), 2) +
                    cos($latFrom) * cos($latTo) * pow(sin($lonDelta / 2), 2)));
                $distance = $angle * $earthRadius;

                if (! $isAdmin && $distance > $radius) {
                    return [
                        'success' => false,
                        'message' => sprintf(
                            '현장 반경을 벗어났습니다. (현재 거리: %.1fm, 허용 반경: %dm)',
                            $distance,
                            $radius
                        ),
                    ];
                }
            } else {
                // GPS 좌표가 넘어오지 않았거나 현장 GPS가 없는 경우
                if (is_null($lat) || is_null($lng)) {
                    return ['success' => false, 'message' => '기기의 GPS 정보가 전송되지 않았습니다.'];
                }
                // 현장 GPS 정보 자체가 셋팅 안되어 있다면 일단 허용
            }

            $today = Carbon::today()->toDateString();
            $eventTime = Carbon::now();

            // 5분 중복 태그 방지
            $fiveMinutesAgo = (clone $eventTime)->subMinutes(5);
            $recentLog = AttendanceLog::query()
                ->where('employee_id', $employeeId)
                ->where('event_at', '>=', $fiveMinutesAgo)
                ->where('event_at', '<=', $eventTime)
                ->orderBy('event_at', 'desc')
                ->first();

            if ($recentLog) {
                return [
                    'success' => false,
                    'message' => '태깅이 너무 빠릅니다. 잠시 후 다시 시도해 주세요. (최근 태깅: '.$recentLog->event_at->toTimeString().')',
                ];
            }

            // 이벤트 타입 결정
            $resolvedType = strtolower($eventType ?: '');
            if ($resolvedType !== 'clock_in' && $resolvedType !== 'clock_out') {
                // 수동 토글 처리
                $lastLog = AttendanceLog::query()
                    ->where('employee_id', $employeeId)
                    ->where('attendance_date', $today)
                    ->where('status', '!=', 'rejected')
                    ->orderBy('event_at', 'desc')
                    ->first();
                $resolvedType = ($lastLog && $lastLog->event_type === 'clock_in') ? 'clock_out' : 'clock_in';
            }

            // 이전 상태 검증
            if ($resolvedType === 'clock_in') {
                $lastTodayIn = AttendanceLog::query()
                    ->where('employee_id', $employeeId)
                    ->where('attendance_date', $today)
                    ->where('event_type', 'clock_in')
                    ->where('status', '!=', 'rejected')
                    ->first();
                if ($lastTodayIn) {
                    return ['success' => false, 'message' => '이미 오늘 출근 처리가 되어 있습니다.'];
                }
            } else {
                // clock_out
                $lastTodayIn = AttendanceLog::query()
                    ->where('employee_id', $employeeId)
                    ->where('attendance_date', $today)
                    ->where('event_type', 'clock_in')
                    ->where('status', '!=', 'rejected')
                    ->first();
                if (! $lastTodayIn) {
                    return ['success' => false, 'message' => '오늘 출근 기록이 존재하지 않습니다.'];
                }
                $lastTodayOut = AttendanceLog::query()
                    ->where('employee_id', $employeeId)
                    ->where('attendance_date', $today)
                    ->where('event_type', 'clock_out')
                    ->where('status', '!=', 'rejected')
                    ->first();
                if ($lastTodayOut) {
                    return ['success' => false, 'message' => '이미 오늘 퇴근 처리가 되어 있습니다.'];
                }
            }

            // AttendanceLog 생성
            AttendanceLog::create([
                'employee_id' => $employeeId,
                'company_id' => $employee->company_id,
                'site_id' => $employee->site_id,
                'team_id' => $employee->team_id,
                'attendance_date' => $today,
                'event_type' => $resolvedType,
                'event_at' => $eventTime,
                'source' => $isAdmin ? 'web_portal' : 'mobile_gps',
                'status' => 'approved',
                'notes' => $isAdmin
                    ? '관리자/데스크톱 예외 등록 (GPS 정밀도·지오펜스 검증 우회).'
                    : '모바일 GPS 기반 셀프 등록 완료.',
                'payload' => [
                    'latitude' => $lat,
                    'longitude' => $lng,
                    'accuracy' => $accuracy,
                    'distance_meters' => $distance,
                    'geofence_lat' => $siteLat,
                    'geofence_lng' => $siteLng,
                    'geofence_radius' => $radius,
                    'admin_bypass' => $isAdmin,
                ],
            ]);

            $eventTypeName = $resolvedType === 'clock_in' ? '출근 (Clock In)' : '퇴근 (Clock Out)';

            return [
                'success' => true,
                'message' => "{$eventTypeName}이 성공적으로 등록되었습니다.",
            ];

        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public static function syncOfflineAttendance(array $queue): array
    {
        $user = auth()->user();
        if (! $user) {
            return ['success' => false, 'message' => '로그인이 필요합니다.'];
        }

        $employeeId = $user->employee_id;
        if (! $employeeId) {
            return ['success' => false, 'message' => '직원 정보가 없습니다.'];
        }

        $employee = Employee::find($employeeId);
        if (! $employee) {
            return ['success' => false, 'message' => '직원 모델을 찾을 수 없습니다.'];
        }

        $site = Site::find($employee->site_id);
        if (! $site) {
            return ['success' => false, 'message' => '배정된 현장 모델을 찾을 수 없습니다.'];
        }

        $successCount = 0;
        $failedLogs = [];

        DB::transaction(function () use ($queue, $employee, $site, &$successCount, &$failedLogs): void {
            $secretKey = AttendanceSignature::key();

            foreach ($queue as $item) {
                $eventType = $item['event_type'] ?? '';
                $eventAtStr = $item['event_at'] ?? '';
                $lat = $item['latitude'] ?? null;
                $lng = $item['longitude'] ?? null;
                $accuracy = $item['accuracy'] ?? null;
                $token = $item['token'] ?? '';
                $teamCode = $item['team_code'] ?? null;

                // 1. 무결성 해시 토큰 검증
                $expectedToken = hash_hmac(
                    'sha256',
                    $employee->id.'_'.$eventType.'_'.$eventAtStr.'_'.$lat.'_'.$lng.'_'.($teamCode ?: ''),
                    $secretKey
                );

                if ($token !== $expectedToken) {
                    $failedLogs[] = [
                        'event_at' => $eventAtStr,
                        'reason' => '출퇴근 데이터 무결성 검증 실패 (시간/위치 임의 조작 의심)',
                    ];

                    continue;
                }

                // 1.5 QR 스캔 오프라인 팀 정합성 검사
                $teamId = $employee->team_id;
                if ($teamCode) {
                    $team = Team::query()
                        ->whereRaw('lower(code) = ?', [strtolower(trim($teamCode))])
                        ->first();
                    if (! $team) {
                        $failedLogs[] = [
                            'event_at' => $eventAtStr,
                            'reason' => "스캔된 팀({$teamCode}) 정보를 찾을 수 없습니다.",
                        ];

                        continue;
                    }
                    if ($team->id !== $employee->team_id) {
                        $failedLogs[] = [
                            'event_at' => $eventAtStr,
                            'reason' => "본인의 소속 팀과 일치하지 않는 QR 코드입니다. (스캔: {$teamCode})",
                        ];

                        continue;
                    }
                    $teamId = $team->id;
                }

                // 2. 오프라인 시간 조작 2차 검사: 미래 시각 방지
                $eventTime = Carbon::parse($eventAtStr);
                if ($eventTime->isFuture() && $eventTime->diffInMinutes(Carbon::now()) > 5) {
                    $failedLogs[] = [
                        'event_at' => $eventAtStr,
                        'reason' => '미래의 시각으로 출퇴근할 수 없습니다.',
                    ];

                    continue;
                }

                // 3. 지오펜싱 거리 판정
                $siteLat = $site->latitude;
                $siteLng = $site->longitude;
                $radius = $site->radius_meters ?: 150;

                if (is_null($siteLat) || is_null($siteLng)) {
                    if ($site->payload && is_array($site->payload)) {
                        $siteLat = $site->payload['latitude'] ?? null;
                        $siteLng = $site->payload['longitude'] ?? null;
                        $radius = $site->payload['radius'] ?? $radius;
                    }
                }

                // Fallback coordinates if unset
                if (is_null($siteLat) || is_null($siteLng)) {
                    $code = strtoupper($site->code);
                    if ($code === 'HFF-02') {
                        $siteLat = 33.4255;
                        $siteLng = -111.9400;
                    } elseif ($code === 'LGES-AZ') {
                        $siteLat = 32.8410;
                        $siteLng = -111.7580;
                    } elseif ($code === 'NV-05') {
                        $siteLat = 39.5296;
                        $siteLng = -119.8138;
                    }
                }

                $distance = null;
                if (! is_null($siteLat) && ! is_null($siteLng) && ! is_null($lat) && ! is_null($lng)) {
                    $earthRadius = 6371000;
                    $latFrom = deg2rad($lat);
                    $lonFrom = deg2rad($lng);
                    $latTo = deg2rad($siteLat);
                    $lonTo = deg2rad($siteLng);

                    $latDelta = $latTo - $latFrom;
                    $lonDelta = $lonTo - $lonFrom;

                    $angle = 2 * asin(sqrt(pow(sin($latDelta / 2), 2) +
                        cos($latFrom) * cos($latTo) * pow(sin($lonDelta / 2), 2)));
                    $distance = $angle * $earthRadius;

                    if ($distance > $radius) {
                        $failedLogs[] = [
                            'event_at' => $eventAtStr,
                            'reason' => sprintf('현장 반경 외에서 오프라인 기록됨 (거리: %.1fm)', $distance),
                        ];

                        continue;
                    }
                }

                // 4. 중복 체크
                $attendanceDate = $eventTime->toDateString();
                $exists = AttendanceLog::query()
                    ->where('employee_id', $employee->id)
                    ->where('attendance_date', $attendanceDate)
                    ->where('event_type', $eventType)
                    ->where('status', '!=', 'rejected')
                    ->exists();

                if ($exists) {
                    $failedLogs[] = [
                        'event_at' => $eventAtStr,
                        'reason' => "이미 해당 일자({$attendanceDate})의 동일한 기록이 존재합니다.",
                    ];

                    continue;
                }

                // 5. 기록 적재
                AttendanceLog::create([
                    'employee_id' => $employee->id,
                    'company_id' => $employee->company_id,
                    'site_id' => $employee->site_id,
                    'team_id' => $teamId,
                    'attendance_date' => $attendanceDate,
                    'event_type' => $eventType,
                    'event_at' => $eventTime,
                    'source' => 'offline_gps_sync',
                    'status' => 'approved',
                    'notes' => '오프라인 저장 후 사후 동기화 완료.',
                    'payload' => [
                        'latitude' => $lat,
                        'longitude' => $lng,
                        'accuracy' => $accuracy,
                        'distance_meters' => $distance,
                        'offline_synced_at' => Carbon::now()->toDateTimeString(),
                        'integrity_token_verified' => true,
                    ],
                ]);

                $successCount++;
            }
        });

        return [
            'success' => true,
            'synced_count' => $successCount,
            'failed_logs' => $failedLogs,
            'message' => "오프라인 기록 동기화 완료: {$successCount}건 성공, ".count($failedLogs).'건 실패.',
        ];
    }

    public static function clockInWithTeamQr(?string $teamCode, ?string $eventType = null): array
    {
        try {
            if ($teamCode) {
                $team = Team::query()
                    ->with(['site', 'company'])
                    ->whereRaw('lower(code) = ?', [strtolower(trim($teamCode))])
                    ->first();

                if (! $team) {
                    return ['success' => false, 'message' => "Team QR code {$teamCode} was not found."];
                }

                $qrCode = AttendanceQrCode::forTeam($team, auth()->id());
                $result = app(AttendanceQrService::class)->recordSelfScan(auth()->user(), $qrCode, $eventType ?: 'auto');

                return [
                    'success' => true,
                    'ignored' => $result['ignored'] ?? false,
                    'event_type' => $result['event_type'] ?? null,
                    'status' => $result['status'] ?? null,
                    'message' => $result['message'] ?? 'QR attendance recorded.',
                ];
            }

            if (! $teamCode) {
                return ['success' => false, 'message' => '스캔한 팀 코드 정보가 비어있습니다.'];
            }

            $employeeId = auth()->user()?->employee_id;
            if (! $employeeId) {
                return ['success' => false, 'message' => '현재 계정에 연결된 직원(Employee) 정보가 없습니다.'];
            }

            $employee = Employee::query()->with('team')->find($employeeId);
            if (! $employee) {
                return ['success' => false, 'message' => '해당 직원을 찾을 수 없습니다.'];
            }

            if (! $employee->team) {
                return ['success' => false, 'message' => '소속 팀이 배정되어 있지 않습니다. 관리자에게 문의하세요.'];
            }

            $myTeamCode = $employee->team->code;
            if (strcasecmp(trim($myTeamCode ?? ''), trim($teamCode)) !== 0) {
                return [
                    'success' => false,
                    'message' => "소속 팀의 QR 코드가 아닙니다. (본인 팀: {$employee->team->name})",
                ];
            }

            $today = Carbon::today()->toDateString();
            $eventTime = Carbon::now();

            // 5분 중복 태그 방지
            $fiveMinutesAgo = (clone $eventTime)->subMinutes(5);
            $recentLog = AttendanceLog::query()
                ->where('employee_id', $employeeId)
                ->where('event_at', '>=', $fiveMinutesAgo)
                ->where('event_at', '<=', $eventTime)
                ->orderBy('event_at', 'desc')
                ->first();

            if ($recentLog) {
                return [
                    'success' => false,
                    'message' => '태깅이 너무 빠릅니다. 잠시 후 다시 시도해 주세요. (최근 태깅: '.$recentLog->event_at->toTimeString().')',
                ];
            }

            // 이벤트 타입 결정
            $resolvedType = strtolower($eventType ?: '');
            if ($resolvedType !== 'clock_in' && $resolvedType !== 'clock_out') {
                $lastLog = AttendanceLog::query()
                    ->where('employee_id', $employeeId)
                    ->where('attendance_date', $today)
                    ->where('status', '!=', 'rejected')
                    ->orderBy('event_at', 'desc')
                    ->first();
                $resolvedType = ($lastLog && $lastLog->event_type === 'clock_in') ? 'clock_out' : 'clock_in';
            }

            // 이전 상태 검증
            if ($resolvedType === 'clock_in') {
                $lastTodayIn = AttendanceLog::query()
                    ->where('employee_id', $employeeId)
                    ->where('attendance_date', $today)
                    ->where('event_type', 'clock_in')
                    ->where('status', '!=', 'rejected')
                    ->first();
                if ($lastTodayIn) {
                    return ['success' => false, 'message' => '이미 오늘 출근 처리가 되어 있습니다.'];
                }
            } else {
                $lastTodayIn = AttendanceLog::query()
                    ->where('employee_id', $employeeId)
                    ->where('attendance_date', $today)
                    ->where('event_type', 'clock_in')
                    ->where('status', '!=', 'rejected')
                    ->first();
                if (! $lastTodayIn) {
                    return ['success' => false, 'message' => '오늘 출근 기록이 존재하지 않습니다.'];
                }
                $lastTodayOut = AttendanceLog::query()
                    ->where('employee_id', $employeeId)
                    ->where('attendance_date', $today)
                    ->where('event_type', 'clock_out')
                    ->where('status', '!=', 'rejected')
                    ->first();
                if ($lastTodayOut) {
                    return ['success' => false, 'message' => '이미 오늘 퇴근 처리가 되어 있습니다.'];
                }
            }

            // AttendanceLog 생성
            AttendanceLog::create([
                'employee_id' => $employeeId,
                'company_id' => $employee->company_id,
                'site_id' => $employee->site_id,
                'team_id' => $employee->team_id,
                'attendance_date' => $today,
                'event_type' => $resolvedType,
                'event_at' => $eventTime,
                'source' => 'team_qr',
                'status' => 'approved',
                'notes' => '팀 QR 코드 스캔을 통해 자동 기록됨.',
                'payload' => [
                    'scanned_team_code' => $teamCode,
                    'employee_team_code' => $myTeamCode,
                    'team_name' => $employee->team->name,
                ],
            ]);

            $eventTypeName = $resolvedType === 'clock_in' ? '출근 (Clock In)' : '퇴근 (Clock Out)';

            return [
                'success' => true,
                'message' => "{$eventTypeName}이 성공적으로 등록되었습니다.",
            ];

        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public static function hrAttendanceRecords(mixed $employeeId = null, ?string $startDate = null, ?string $endDate = null): array
    {
        try {
            $employeeId = $employeeId ?: auth()->user()?->employee_id;
            if (! $employeeId) {
                return ['success' => false, 'message' => '직원 정보가 없습니다.', 'records' => []];
            }

            $start = $startDate ?: Carbon::now()->startOfMonth()->toDateString();
            $end = $endDate ?: Carbon::now()->toDateString();

            if (! Schema::hasTable('attendance_logs')) {
                return ['success' => true, 'records' => []];
            }

            $logs = AttendanceLog::query()
                ->where('employee_id', $employeeId)
                ->whereBetween('attendance_date', [$start, $end])
                ->orderBy('attendance_date', 'desc')
                ->orderBy('event_at', 'asc')
                ->get()
                ->groupBy('attendance_date');

            $records = [];
            foreach ($logs as $dateStr => $dailyLogs) {
                $checkIn = null;
                $checkOut = null;

                foreach ($dailyLogs as $log) {
                    $type = strtolower((string) $log->event_type);
                    if (str_contains($type, 'out')) {
                        $checkOut = Carbon::parse($log->event_at);
                    } elseif (str_contains($type, 'in') || str_contains($type, 'check')) {
                        if (! $checkIn) {
                            $checkIn = Carbon::parse($log->event_at);
                        }
                    }
                }

                $workHours = 0.0;
                if ($checkIn && $checkOut) {
                    $minutes = $checkIn->diffInMinutes($checkOut);
                    $workHours = round($minutes / 60, 2);
                    // 점심시간 1시간 공제 (4시간 이상 근무 시)
                    if ($workHours > 4.0) {
                        $workHours -= 1.0;
                    }
                }

                $carbonDate = Carbon::parse($dateStr);
                $dayOfWeek = $carbonDate->format('N');
                $isWeekend = $dayOfWeek >= 6;
                $status = $isWeekend ? 'Weekend Work' : 'Regular Work';

                $records[] = [
                    'date' => $carbonDate->format('M d, Y'),
                    'raw_date' => $dateStr,
                    'clock_in' => $checkIn ? $checkIn->format('H:i:s') : '-',
                    'clock_out' => $checkOut ? $checkOut->format('H:i:s') : '-',
                    'work_hours' => $workHours > 0 ? "{$workHours} hrs" : '-',
                    'status' => $status,
                    'notes' => $dailyLogs->first()?->notes ?: '',
                ];
            }

            return [
                'success' => true,
                'records' => $records,
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'records' => []];
        }
    }

    /**
     * 일자별 집계가 아니라 개별 출퇴근 이벤트(펀치) 단위로 반환한다.
     */
    public static function hrAttendanceEvents(mixed $employeeId = null, ?string $startDate = null, ?string $endDate = null): array
    {
        try {
            $employeeId = $employeeId ?: auth()->user()?->employee_id;
            if (! $employeeId) {
                return ['success' => false, 'message' => '직원 정보가 없습니다.', 'events' => []];
            }

            $start = $startDate ?: Carbon::now()->startOfMonth()->toDateString();
            $end = $endDate ?: Carbon::now()->endOfMonth()->toDateString();

            if (! Schema::hasTable('attendance_logs')) {
                return ['success' => true, 'events' => []];
            }

            $logs = AttendanceLog::query()
                ->where('employee_id', $employeeId)
                ->whereBetween('attendance_date', [$start, $end])
                ->orderBy('event_at', 'desc')
                ->get();

            $events = $logs->map(function ($log): array {
                $eventAt = $log->event_at ? Carbon::parse($log->event_at) : null;

                return [
                    'date' => Carbon::parse($log->attendance_date)->format('M d, Y'),
                    'raw_date' => Carbon::parse($log->attendance_date)->toDateString(),
                    'time' => $eventAt ? $eventAt->format('H:i:s') : '-',
                    'event_type' => $log->event_type,
                    'source' => $log->source,
                    'status' => $log->status,
                ];
            })->all();

            return ['success' => true, 'events' => $events];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'events' => []];
        }
    }

    public static function hrAttendanceSummary(mixed $employeeId = null, ?string $startDate = null, ?string $endDate = null): array
    {
        try {
            $employeeId = $employeeId ?: auth()->user()?->employee_id;
            if (! $employeeId) {
                return [
                    'success' => false,
                    'message' => '직원 정보가 없습니다.',
                    'kpis' => ['work_hours' => 0, 'lates' => 0, 'early_outs' => 0, 'absences' => 0],
                    'records' => [],
                ];
            }

            $start = $startDate ?: Carbon::now()->startOfMonth()->toDateString();
            $end = $endDate ?: Carbon::now()->toDateString();

            $recordsResult = self::hrAttendanceRecords($employeeId, $start, $end);
            $records = $recordsResult['records'] ?? [];

            // Calculate KPIs
            $totalHours = 0.0;
            $lates = 0;
            $earlyOuts = 0;
            $presentDates = [];

            foreach ($records as $rec) {
                $hoursStr = str_replace(' hrs', '', $rec['work_hours']);
                if ($hoursStr !== '-') {
                    $totalHours += (float) $hoursStr;
                }

                if ($rec['clock_in'] !== '-') {
                    $checkInTime = Carbon::parse($rec['clock_in']);
                    // 지각 기준: 07:05 이후 출근 시 지각 처리
                    if ($checkInTime->format('H:i:s') > '07:05:00') {
                        $lates++;
                    }
                    $presentDates[$rec['raw_date']] = true;
                }

                if ($rec['clock_out'] !== '-') {
                    $checkOutTime = Carbon::parse($rec['clock_out']);
                    // 조기 퇴근 기준: 16:00 이전 퇴근 시 조기 퇴근 처리
                    if ($checkOutTime->format('H:i:s') < '16:00:00') {
                        $earlyOuts++;
                    }
                }
            }

            // Calculate absences for weekdays in range
            $absences = 0;
            $period = new \DatePeriod(
                new \DateTime($start),
                new \DateInterval('P1D'),
                (new \DateTime($end))->modify('+1 day')
            );
            foreach ($period as $date) {
                $dayOfWeek = (int) $date->format('N');
                if ($dayOfWeek <= 5) { // Mon - Fri
                    $dateStr = $date->format('Y-m-d');
                    if (! isset($presentDates[$dateStr])) {
                        $absences++;
                    }
                }
            }

            return [
                'success' => true,
                'kpis' => [
                    'work_hours' => round($totalHours, 1),
                    'lates' => $lates,
                    'early_outs' => $earlyOuts,
                    'absences' => $absences,
                ],
                'records' => $records,
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'kpis' => ['work_hours' => 0, 'lates' => 0, 'early_outs' => 0, 'absences' => 0],
                'records' => [],
            ];
        }
    }

    public static function requestCorrection(mixed $employeeId, ?string $date, ?string $notes): array
    {
        try {
            $employeeId = $employeeId ?: auth()->user()?->employee_id;
            if (! $employeeId) {
                return ['success' => false, 'message' => '직원 정보가 없습니다.'];
            }
            if (! $date || ! $notes) {
                return ['success' => false, 'message' => '날짜와 사유를 모두 입력하세요.'];
            }

            // Find or create a log for this employee on this date to attach the correction notes to
            $log = AttendanceLog::query()
                ->where('employee_id', $employeeId)
                ->where('attendance_date', $date)
                ->first();

            if (! $log) {
                // Create a stub log with type 'correction_requested' so they have a placeholder
                $employee = Employee::find($employeeId);
                $log = AttendanceLog::create([
                    'employee_id' => $employeeId,
                    'company_id' => $employee?->company_id,
                    'site_id' => $employee?->site_id,
                    'team_id' => $employee?->team_id,
                    'attendance_date' => $date,
                    'event_type' => 'correction_requested',
                    'event_at' => Carbon::parse($date)->startOfDay(),
                    'source' => 'web_portal',
                    'status' => 'pending',
                    'notes' => '[수정요청] '.$notes,
                ]);
            } else {
                $log->update([
                    'notes' => '[수정요청] '.$notes,
                    'status' => 'pending', // Mark as pending review
                ]);
            }

            return ['success' => true, 'message' => '근태 수정 요청이 성공적으로 접수되었습니다.'];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public static function submitNfcTag(?string $badgeNumber, ?string $siteCode, ?string $timestamp = null): array
    {
        try {
            if (! $badgeNumber) {
                return ['success' => false, 'message' => 'Badge/NFC number is required.'];
            }

            // Attendance is only valid after HR activates the employee.
            $employee = Employee::query()
                ->where('employment_status', 'active')
                ->where(fn ($query) => $query
                    ->where('badge_number', $badgeNumber)
                    ->orWhere('employee_number', $badgeNumber))
                ->first();

            if (! $employee) {
                return ['success' => false, 'message' => "Active employee with badge/NFC number {$badgeNumber} not found."];
            }

            $site = null;
            if ($siteCode) {
                $site = Site::where('code', $siteCode)->first();
            }
            // Use employee's site if siteCode is not provided or not found
            $siteId = $site ? $site->id : $employee->site_id;

            $eventTime = $timestamp ? Carbon::parse($timestamp) : Carbon::now();
            $today = $eventTime->toDateString();

            // Double tag prevention: check if there's a tag from the same employee within the last 5 minutes
            $fiveMinutesAgo = (clone $eventTime)->subMinutes(5);
            $recentLog = AttendanceLog::query()
                ->where('employee_id', $employee->id)
                ->where('event_at', '>=', $fiveMinutesAgo)
                ->where('event_at', '<=', $eventTime)
                ->orderBy('event_at', 'desc')
                ->first();

            if ($recentLog) {
                return [
                    'success' => true,
                    'ignored' => true,
                    'message' => "태깅이 너무 빠릅니다. 중복 태깅 방지를 위해 무시되었습니다. (최근 태깅: {$recentLog->event_at->toTimeString()})",
                    'employee_name' => $employee->name,
                ];
            }

            // Determine event_type (Clock In vs Clock Out)
            $lastLog = AttendanceLog::query()
                ->where('employee_id', $employee->id)
                ->where('attendance_date', $today)
                ->where('status', '!=', 'rejected')
                ->orderBy('event_at', 'desc')
                ->first();

            $eventType = 'clock_in';
            if ($lastLog && $lastLog->event_type === 'clock_in') {
                $eventType = 'clock_out';
            }

            $log = AttendanceLog::create([
                'employee_id' => $employee->id,
                'company_id' => $employee->company_id,
                'site_id' => $siteId,
                'team_id' => $employee->team_id,
                'attendance_date' => $today,
                'event_type' => $eventType,
                'event_at' => $eventTime,
                'source' => 'nfc_reader',
                'status' => 'approved', // Auto-approved
                'notes' => 'NFC 태그 리더기를 통해 자동 기록됨.',
            ]);

            // 타임시트는 AttendanceLog 저장 훅(AttendanceTimesheetSync)이 이미 갱신했다.

            $eventTypeName = $eventType === 'clock_in' ? '출근 (Clock In)' : '퇴근 (Clock Out)';

            return [
                'success' => true,
                'ignored' => false,
                'event_type' => $eventType,
                'employee_name' => $employee->name,
                'message' => "{$employee->name}님의 {$eventTypeName}이 성공적으로 기록되었습니다.",
                'timestamp' => $eventTime->toIso8601String(),
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public static function submitBatchPhotoScan(?array $scannedBadges, ?string $siteCode, ?string $eventType = 'clock_in', ?string $photoUrl = null, ?string $timestamp = null): array
    {
        try {
            if (empty($scannedBadges)) {
                return ['success' => false, 'message' => 'Scanned badges list is empty.'];
            }

            $site = null;
            if ($siteCode) {
                $site = Site::where('code', $siteCode)->first();
            }

            $eventTime = $timestamp ? Carbon::parse($timestamp) : Carbon::now();
            $today = $eventTime->toDateString();
            $eventType = strtolower($eventType ?: 'clock_in');

            $successCount = 0;
            $failedBadges = [];

            foreach ($scannedBadges as $badgeNumber) {
                $employee = Employee::query()
                    ->where('employment_status', 'active')
                    ->where(fn ($query) => $query
                        ->where('badge_number', $badgeNumber)
                        ->orWhere('employee_number', $badgeNumber))
                    ->first();

                if (! $employee) {
                    $failedBadges[] = $badgeNumber;

                    continue;
                }

                $siteId = $site ? $site->id : $employee->site_id;

                // Check for duplicate in the last 15 minutes to prevent registering same scan multiple times
                $fifteenMinutesAgo = (clone $eventTime)->subMinutes(15);
                $duplicate = AttendanceLog::query()
                    ->where('employee_id', $employee->id)
                    ->where('event_type', $eventType)
                    ->where('attendance_date', $today)
                    ->where('event_at', '>=', $fifteenMinutesAgo)
                    ->first();

                if ($duplicate) {
                    continue; // Skip duplicates
                }

                AttendanceLog::create([
                    'employee_id' => $employee->id,
                    'company_id' => $employee->company_id,
                    'site_id' => $siteId,
                    'team_id' => $employee->team_id,
                    'attendance_date' => $today,
                    'event_type' => $eventType,
                    'event_at' => $eventTime,
                    'source' => 'batch_photo_scan',
                    'status' => 'pending', // Pending approval by manager
                    'notes' => '팀장 사진 인식을 통한 자동 등록 (승인 대기 중).',
                    'payload' => [
                        'photo_url' => $photoUrl,
                        'original_badge_scanned' => $badgeNumber,
                    ],
                ]);

                $successCount++;
            }

            $msg = "총 {$successCount}명의 출퇴근 기록이 승인 대기 상태로 접수되었습니다.";
            if (! empty($failedBadges)) {
                $failedStr = implode(', ', $failedBadges);
                $msg .= " 단, 등록되지 않은 배지 번호({$failedStr})는 스킵되었습니다.";
            }

            return [
                'success' => true,
                'processed_count' => $successCount,
                'failed_badges' => $failedBadges,
                'message' => $msg,
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public static function getPendingAttendanceLogs(string $siteId = 'ALL'): array
    {
        try {
            $logs = AttendanceLog::query()
                ->with(['employee.company', 'employee.site', 'employee.team'])
                ->where('status', 'pending')
                ->when($siteId !== 'ALL', function ($query) use ($siteId) {
                    $query->whereHas('employee.site', function ($q) use ($siteId) {
                        $q->where('code', $siteId);
                    });
                })
                ->orderBy('event_at', 'desc')
                ->get()
                ->map(function ($log) {
                    return [
                        'id' => $log->id,
                        'employee_id' => $log->employee_id,
                        'name' => $log->employee?->name ?: 'Unknown',
                        'company' => $log->employee?->company?->name ?: 'None',
                        'site' => $log->employee?->site?->name ?: 'None',
                        'team' => $log->employee?->team?->name ?: 'None',
                        'attendance_date' => $log->attendance_date?->toDateString(),
                        'event_type' => $log->event_type,
                        'event_at' => $log->event_at?->toIso8601String(),
                        'source' => $log->source,
                        'notes' => $log->notes,
                        'payload' => $log->payload,
                    ];
                });

            return [
                'success' => true,
                'logs' => $logs,
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public static function approveAttendanceLog(mixed $logId): array
    {
        try {
            $log = AttendanceLog::find($logId);
            if (! $log) {
                return ['success' => false, 'message' => 'Attendance log not found.'];
            }

            $user = auth()->user();
            app(AttendanceQrService::class)->approveLog($log, $user);

            return ['success' => true, 'message' => 'Attendance log approved successfully.'];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public static function rejectAttendanceLog(mixed $logId): array
    {
        try {
            $log = AttendanceLog::find($logId);
            if (! $log) {
                return ['success' => false, 'message' => 'Attendance log not found.'];
            }

            app(AttendanceQrService::class)->rejectLog($log);

            return ['success' => true, 'message' => 'Attendance log rejected successfully.'];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    private static function universalAIScan(array $args): array
    {
        $category = (string) ($args[0] ?? 'UNKNOWN');
        $base64Data = (string) ($args[1] ?? '');
        $mimeType = (string) ($args[2] ?? 'image/jpeg');

        if ($category !== 'EXPENSE' && $category !== 'OFFICE') {
            return ['success' => true, 'category' => $category, 'mock' => true];
        }

        try {
            if ($base64Data === '') {
                throw new \RuntimeException('No image data received.');
            }

            if (str_contains($base64Data, ',')) {
                $base64Data = explode(',', $base64Data)[1];
            }

            $imageBytes = base64_decode($base64Data);
            if ($imageBytes === false) {
                throw new \RuntimeException('Invalid base64 data.');
            }

            // Save to temporary file for analysis
            $tempPath = tempnam(sys_get_temp_dir(), 'universal-scan-');
            file_put_contents($tempPath, $imageBytes);

            // Run analysis
            $analyzer = app(GeminiReceiptAnalyzer::class);
            $result = $analyzer->analyze($tempPath, $mimeType);
            @unlink($tempPath);

            // Save to public storage/receipts
            $filename = 'receipts/'.md5(uniqid('', true)).'.'.($mimeType === 'image/png' ? 'png' : 'jpg');
            Storage::disk('public')->put($filename, $imageBytes);
            $receiptPath = '/storage/'.$filename;

            // Fetch authenticated user
            $user = auth()->user();
            if (! $user) {
                throw new \RuntimeException('Unauthenticated.');
            }

            $employee = $user->employee;
            $companyId = $employee?->company_id ?? $user->allowed_company_id;
            $siteId = $employee?->site_id ?? $user->allowed_site_id;
            $employeeId = $user->employee_id;
            $handwrittenNotes = trim((string) ($result['handwritten_notes'] ?? ''));
            $description = '[Desktop AI Scan] '.($result['vendor_name'] ?? 'Receipt').(! empty($result['description']) ? ' - '.$result['description'] : '');
            if ($handwrittenNotes !== '') {
                $description .= "\nHandwritten note: ".$handwrittenNotes;
            }
            $accountingAccount = FinanceChartOfAccounts::normalize(
                $result['accounting_account'] ?? $result['category'] ?? '',
                $description
            );

            // Save to mobile_expenses table
            MobileExpense::create(self::mobileExpensePayload([
                'company_id' => $companyId,
                'site_id' => $siteId,
                'employee_id' => $employeeId,
                'payment_type' => 'personal',
                'category' => $accountingAccount,
                'accounting_account' => $accountingAccount,
                'class' => null,
                'description' => $description,
                'amount' => $result['amount'] ?? 0.0,
                'expense_date' => $result['date'] ?: now()->format('Y-m-d'),
                'receipt_path' => $receiptPath,
                'receipt_mime_type' => $mimeType,
                'receipt_original_name' => basename($filename),
                'receipt_file' => ReceiptFilePayload::encode($imageBytes),
                'ocr_data' => $result,
                'status' => 'pending',
            ]));

            return [
                'success' => true,
                'category' => $category,
                'data' => $result,
                'receipt_path' => $receiptPath,
            ];
        } catch (\Throwable $e) {
            Log::error('Universal AI Scan failed: '.$e->getMessage());

            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    private static function defaultResponse(string $method): mixed
    {
        if (str_starts_with($method, 'api_get')) {
            return [];
        }

        return ['success' => false, 'method' => $method, 'error' => '지원하지 않는 기능입니다. 연결을 확인하세요.'];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private static function mobileExpensePayload(array $attributes): array
    {
        if (! class_exists(Schema::class) || ! Schema::hasTable('mobile_expenses')) {
            return $attributes;
        }

        $columns = array_flip(Schema::getColumnListing('mobile_expenses'));

        return array_intersect_key($attributes, $columns);
    }
}
