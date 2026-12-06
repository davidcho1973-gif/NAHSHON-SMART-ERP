<?php

namespace Tests\Feature;

use App\Models\ReportRecipient;
use App\Models\Site;
use App\Models\UnifiedAlert;
use App\Services\Ops\DailyReportMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 자동 발송에서 "아직 안 쓴 보고서" 는 보류이지 실패가 아니다.
 *
 * 운영에서 실제로 일어난 일(2026-12-06 점검): 보고서 기록이 아예 없는 날마다
 * 자동 발송이 '실패' 를 돌려줘 현장별 긴급 알림이 매일 두 건씩(계획서·마감) 쌓였다.
 * 알림 센터의 미처리 긴급 362건 중 151건이 이것이었고, 휴일·종료 현장도 포함됐다.
 * 제출 전·마감 미완료는 이미 보류로 조용히 넘기는데, 기록이 없는 경우만 빠져 있었다.
 * 미제출은 '오늘 보고 미제출' 알림이 따로 챙기므로 같은 일을 두 번 알릴 이유도 없다.
 *
 * 지키는 것:
 *  1. 자동 발송에서 기록 없음·빈 계획서는 보류 — 긴급 알림을 만들지 않는다.
 *  2. 손으로 보낼 때는 지금처럼 이유를 보여 준다(보류 표시 없음).
 *  3. 끝난 현장은 자동 발송 대상이 아니다.
 */
class DailyReportAutoSendHoldTest extends TestCase
{
    use RefreshDatabase;

    private function site(string $code, string $status = 'active'): Site
    {
        return Site::create([
            'code' => $code, 'name' => "현장 {$code}",
            'timezone' => 'America/Phoenix', 'status' => $status,
        ]);
    }

    private function recipient(?int $siteId): void
    {
        ReportRecipient::create([
            'site_id' => $siteId, 'name' => '원청 담당', 'email' => 'gc@example.test',
            'org' => 'GC', 'role' => 'PM', 'active' => true,
        ]);
    }

    private function failureAlerts()
    {
        return UnifiedAlert::query()->where('event_type', 'daily_report_send_failed')->get();
    }

    public function test_missing_report_is_held_in_automatic_send_and_raises_no_alert(): void
    {
        $site = $this->site('HOLD-1');
        $this->recipient($site->id);

        foreach (['plan', 'closing'] as $kind) {
            $this->artisan('reports:send-daily', ['kind' => $kind, '--date' => '2026-12-06'])
                ->assertExitCode(0);
        }

        $this->assertCount(0, $this->failureAlerts(),
            '보고서를 아직 안 쓴 날의 자동 발송은 보류입니다 — 긴급 알림을 만들면 매일 쌓여 진짜 실패가 묻힙니다.');
    }

    public function test_mailer_marks_missing_report_as_held_only_for_automatic_send(): void
    {
        $site = $this->site('HOLD-2');
        $mailer = app(DailyReportMailer::class);

        $auto = $mailer->send($site->id, '2026-12-06', ReportRecipient::CLOSING, null, true);
        $this->assertFalse($auto['success']);
        $this->assertTrue($auto['held'] ?? false, '자동 발송의 기록 없음은 보류로 표시해야 합니다.');

        $manual = $mailer->send($site->id, '2026-12-06', ReportRecipient::CLOSING, null, false);
        $this->assertFalse($manual['success']);
        $this->assertArrayNotHasKey('held', $manual, '손으로 보낼 때는 보류가 아니라 이유를 보여 줘야 합니다.');
        $this->assertStringContainsString('먼저 작성해 주세요', (string) $manual['error']);
    }

    public function test_inactive_sites_are_not_targets_of_automatic_send(): void
    {
        $this->site('LIVE-1');
        $closed = $this->site('DONE-1', 'inactive');
        $this->recipient(null); // 공통 수신처 → 운영 중인 모든 현장
        $this->recipient($closed->id); // 끝난 현장에 남은 수신처

        $this->artisan('reports:send-daily', ['kind' => 'closing', '--date' => '2026-12-06'])
            ->doesntExpectOutputToContain('현장 DONE-1')
            ->assertExitCode(0);

        $this->assertCount(0, $this->failureAlerts());
    }
}
