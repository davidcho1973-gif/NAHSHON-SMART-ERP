<?php

namespace App\Console\Commands;

use App\Models\AiJob;
use App\Models\CommunicationRoom;
use App\Models\PurchaseRequest;
use App\Models\User;
use App\Services\WorkFollowup\OperationalFollowupDiscovery;
use App\Services\WorkFollowup\WorkFollowupService;
use App\Services\WorkIntake\WorkFollowupIntake;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class WorkFollowupTick extends Command
{
    protected $signature = 'work:follow-up';

    protected $description = 'Discover opted-in work and revisit unfinished followups without creating orders or sending external messages';

    public function handle(WorkFollowupService $service, WorkFollowupIntake $intake): int
    {
        if (! config('work_followup.enabled')) {
            return self::SUCCESS;
        }
        // Reap only this feature's jobs; never restart the intentionally stopped documents queue.
        AiJob::whereIn('kind', ['work_followup', 'work_followup_demo'])->where(function ($q): void {
            $q->where(fn ($queued) => $queued->where('status', 'queued')->where('created_at', '<', now()->subHour()))
                ->orWhere(fn ($running) => $running->where('status', 'running')->where('started_at', '<', now()->subMinutes(20)));
        })->update(['status' => 'failed', 'finished_at' => now(), 'error' => '처리 제한 시간을 넘었습니다. 업무 추적 큐와 연결 상태를 확인하세요.']);
        $sources = 0;
        $errors = 0;
        CommunicationRoom::where('status', 'active')->where('payload->work_followup_enabled', true)->whereNotNull('site_id')
            ->whereNotIn('type', CommunicationRoom::MEMBERS_ONLY)->chunkById(50, function ($rooms) use ($service, &$sources, &$errors): void {
                foreach ($rooms as $room) {
                    PurchaseRequest::where('communication_room_id', $room->id)->where('status', '!=', 'cancelled')->orderBy('id')->chunkById(100, function ($requests) use ($service, &$sources, &$errors): void {
                        foreach ($requests as $request) {
                            try {
                                // Enabling a room does not grant its creator access to everyone's purchases.
                                $actor = User::findOrFail($request->requested_by_id);
                                $service->track($actor, ['source_type' => 'purchase_request', 'source_id' => (string) $request->id, 'site_id' => $request->site_id,
                                    'title' => '구매요청 PR-'.str_pad((string) $request->id, 6, '0', STR_PAD_LEFT), 'due_at' => $request->need_by?->toIso8601String()]);
                                $sources++;
                            } catch (Throwable $e) {
                                $errors++;
                                report($e);
                            }
                        }
                    });
                }
            });
        $discovery = $intake->runDue();
        $operations = app(OperationalFollowupDiscovery::class)->run();
        $result = $service->runDue();
        Cache::put('work_followup:last_tick', ['at' => now()->toIso8601String(), 'source_errors' => $errors], now()->addDays(2));
        $this->line(json_encode(['sources_checked' => $sources, 'source_errors' => $errors, 'discovery' => $discovery, 'operations' => $operations, 'followup' => $result], JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
