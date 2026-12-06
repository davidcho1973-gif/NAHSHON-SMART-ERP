<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class ScheduledQueueWork
{
    public static function available(string $connection, string $queues): bool
    {
        $configuration = config('queue.connections.'.$connection, []);
        // Other backends keep their existing worker behavior. This optimization
        // applies only to database queues whose eligibility we can inspect.
        if (($configuration['driver'] ?? null) !== 'database') {
            return true;
        }

        $now = now()->getTimestamp();
        $expiration = $now - ($configuration['retry_after'] ?? 60);

        // Empty scheduled workers boot the entire application concurrently every
        // minute. Check first, without reserving work. Match DatabaseQueue::pop:
        // due unreserved jobs OR expired reservations, scoped to this worker only.
        return DB::connection($configuration['connection'] ?? null)
            ->table($configuration['table'] ?? 'jobs')
            ->whereIn('queue', explode(',', $queues))
            ->where(function ($query) use ($now, $expiration): void {
                $query->where(function ($query) use ($now): void {
                    $query->whereNull('reserved_at')->where('available_at', '<=', $now);
                })->orWhere('reserved_at', '<=', $expiration);
            })->exists();
    }
}
