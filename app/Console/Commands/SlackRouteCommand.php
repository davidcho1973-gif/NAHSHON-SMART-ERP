<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\SlackChannelRoute;
use Illuminate\Console\Command;

/** Decide which Slack channel hears which unified alerts. */
class SlackRouteCommand extends Command
{
    protected $signature = 'slack:route
        {channel? : Slack 채널 ID (예: C0C4CJDJ7L5)}
        {--site= : 현장 코드. 비우면 모든 현장}
        {--module= : 알림 모듈 (PROC, DOC, HR, EQUIP, SAFETY …). 비우면 모든 모듈}
        {--severity=warning : 이 중요도 이상만 (info, warning, critical)}
        {--name= : 채널 이름 메모 (예: 703k-kitchen)}
        {--remove : 이 경로를 지운다}
        {--list : 등록된 경로를 보여 준다}';

    protected $description = 'Slack 채널로 보낼 통합 알림 경로를 등록·삭제·조회합니다';

    public function handle(): int
    {
        if ($this->option('list') || ! $this->argument('channel')) {
            $sites = Site::query()->pluck('code', 'id');
            $this->table(['ID', '채널', '이름', '현장', '모듈', '최소 중요도'], SlackChannelRoute::query()->orderBy('id')->get()
                ->map(fn (SlackChannelRoute $r): array => [$r->id, $r->slack_channel_id, $r->channel_name, $sites[$r->site_id] ?? '전체', $r->source_module ?? '전체', $r->min_severity])->all());

            return self::SUCCESS;
        }

        $siteId = null;
        if ($code = $this->option('site')) {
            $siteId = Site::query()->where('code', $code)->value('id');
            if (! $siteId) {
                $this->error("현장 코드 {$code} 를 찾을 수 없습니다.");

                return self::FAILURE;
            }
        }
        $severity = (string) $this->option('severity');
        if (! array_key_exists($severity, SlackChannelRoute::SEVERITY_RANK)) {
            $this->error('--severity 는 info, warning, critical 중 하나입니다.');

            return self::FAILURE;
        }
        $module = $this->option('module') ? strtoupper((string) $this->option('module')) : null;
        $key = ['slack_channel_id' => (string) $this->argument('channel'), 'site_id' => $siteId, 'source_module' => $module];

        if ($this->option('remove')) {
            $deleted = SlackChannelRoute::query()->where($key)->delete();
            $this->info($deleted ? '경로를 지웠습니다.' : '그런 경로가 없습니다.');

            return self::SUCCESS;
        }

        $route = SlackChannelRoute::query()->updateOrCreate($key, [
            'min_severity' => $severity,
            'channel_name' => $this->option('name'),
            'company_id' => $siteId ? Site::query()->whereKey($siteId)->value('company_id') : null,
        ]);
        $this->info("경로 #{$route->id} 저장: {$route->slack_channel_id} ← ".($module ?? '모든 모듈').', '.($this->option('site') ?: '모든 현장').", {$severity} 이상");

        return self::SUCCESS;
    }
}
