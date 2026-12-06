<?php

namespace App\Services\WorkFollowup;

use App\Models\CommunicationRoom;
use App\Models\User;
use App\Models\WorkFollowup;
use App\Services\Communication\CommunicationService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class OperationalFollowupDiscovery
{
    public function run(): array
    {
        $result = ['sites' => 0, 'visited' => 0, 'tracked' => 0, 'failed' => 0];
        $seen = [];
        CommunicationRoom::where('status', 'active')->where('payload->work_followup_enabled', true)
            ->whereNotNull('site_id')->whereNotIn('type', CommunicationRoom::MEMBERS_ONLY)->orderBy('id')
            ->chunkById(50, function ($rooms) use (&$result, &$seen): void {
                foreach ($rooms as $room) {
                    $key = $room->site_id.':'.data_get($room->payload, 'work_followup_enabled_by');
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $result['sites']++;
                    foreach (OperationalFollowupSources::TYPES as $type) {
                        $batch = $this->visit($room->id, $type);
                        foreach (['visited', 'tracked', 'failed'] as $field) {
                            $result[$field] += $batch[$field];
                        }
                    }
                }
            });

        return $result;
    }

    private function visit(int $roomId, string $type): array
    {
        return DB::transaction(function () use ($roomId, $type): array {
            $out = ['visited' => 0, 'tracked' => 0, 'failed' => 0];
            $room = CommunicationRoom::lockForUpdate()->find($roomId);
            if (! $room || $room->status !== 'active' || ! data_get($room->payload, 'work_followup_enabled')
                || in_array($room->type, CommunicationRoom::MEMBERS_ONLY, true)) {
                return $out;
            }
            $actor = User::find(data_get($room->payload, 'work_followup_enabled_by'));
            if (! $actor || $actor->account_status !== 'active' || ! app(CommunicationService::class)->canAccessRoom($actor, $room)) {
                return $out;
            }
            $sources = app(OperationalFollowupSources::class);
            $cursor = max(0, (int) data_get($room->payload, 'operational_followup_cursors.'.$type, 0));
            $message = null;
            try {
                $ids = DB::transaction(fn () => $sources->candidates($actor, $type, (int) $room->site_id, $cursor));
                if ($ids === [] && $cursor > 0) {
                    $cursor = 0;
                    $ids = DB::transaction(fn () => $sources->candidates($actor, $type, (int) $room->site_id, 0));
                }
                foreach (array_slice($ids, 0, 50) as $id) {
                    if (! is_numeric($id) || (int) $id <= $cursor) {
                        throw new \LogicException('Operational candidates must have increasing numeric IDs.');
                    }
                    $cursor = (int) $id;
                    $out['visited']++;
                    try {
                        $tracked = DB::transaction(function () use ($sources, $actor, $type, $cursor, $room): bool {
                            // Each source owns permission and completion checks. A room opt-in never grants payroll/finance rights.
                            $state = $sources->snapshot($actor, $type, $cursor);
                            abort_unless((int) $state['site_id'] === (int) $room->site_id && (int) $state['company_id'] === (int) $room->company_id, 403);
                            if (($state['complete'] || $state['cancelled']) && ! WorkFollowup::where('site_id', $room->site_id)
                                ->where('source_type', $type)->where('source_id', (string) $cursor)->where('is_sample', false)->exists()) {
                                return false;
                            }
                            app(WorkFollowupService::class)->track($actor, ['site_id' => $room->site_id, 'source_type' => $type,
                                'source_id' => (string) $cursor, 'title' => mb_substr($state['title'], 0, 200),
                                'next_action' => $state['next_action'], 'due_at' => $state['due_at'] ?? null]);

                            return true;
                        });
                        $out['tracked'] += (int) $tracked;
                    } catch (\Throwable $e) {
                        $out['failed']++;
                        $message = '일부 업무의 현재 권한·원장 상태를 확인하세요.';
                        if (! ($e instanceof HttpException && in_array($e->getStatusCode(), [403, 404], true))) {
                            report($e);
                        }
                    }
                }
            } catch (\Throwable $e) {
                $out['failed']++;
                $message = $e instanceof HttpException && $e->getStatusCode() === 403
                    ? '이 추적 관리자의 해당 업무 조회 권한을 확인하세요.' : '업무 발견을 완료하지 못했습니다. 다음 점검에서 다시 확인합니다.';
                if (! ($e instanceof HttpException && $e->getStatusCode() === 403)) {
                    report($e);
                }
            }
            $payload = $room->payload ?? [];
            data_set($payload, 'operational_followup_cursors.'.$type, $cursor);
            data_set($payload, 'operational_followup_checks.'.$type, $out + ['at' => now()->toIso8601String(), 'message' => $message]);
            $room->update(['payload' => $payload]);

            return $out;
        });
    }
}
