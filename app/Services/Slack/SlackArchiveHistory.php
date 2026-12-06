<?php

namespace App\Services\Slack;

use App\Models\SlackOriginalArchive;
use App\Models\SlackOriginalArchiveItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Read saved verification receipts only; viewing history never contacts a provider. */
class SlackArchiveHistory
{
    private const ARCHIVE_LIMIT = 20;

    private const ITEM_LIMIT = 20;

    public function forOwner(User $actor): array
    {
        abort_unless($actor->exists && User::query()->whereKey($actor->getKey())
            ->where('account_status', 'active')->exists(), 403);

        // A disconnected account keeps its evidence. A mismatched destination owner
        // or identity must never expose an inconsistent receipt to the current user.
        $query = SlackOriginalArchive::query()->where('owner_user_id', $actor->getKey())
            ->whereHas('connection', fn (Builder $connection) => $connection
                ->where('user_id', $actor->getKey())
                ->whereColumn('microsoft_file_connections.provider_user_id', 'slack_original_archives.provider_user_id')
                ->whereColumn('microsoft_file_connections.drive_id', 'slack_original_archives.drive_id'));
        $total = (clone $query)->count();
        $archives = $query->select(['id', 'status', 'intake_state', 'folder_name', 'created_at', 'last_archived_at'])
            ->withCount([
                'items as items_total',
                'items as items_verified' => fn (Builder $items) => $items->where('status', 'verified')->whereNotNull('verified_at'),
                'items as items_file' => fn (Builder $items) => $items->where('kind', 'file'),
                'items as items_thread' => fn (Builder $items) => $items->where('kind', 'thread'),
            ])
            ->with(['items' => fn (HasMany $items) => $items
                ->select(['id', 'slack_original_archive_id', 'original_name', 'kind', 'file_size', 'status', 'verified_at', 'web_url'])
                ->orderByDesc('id')->limit(self::ITEM_LIMIT)])
            ->orderByDesc('id')->limit(self::ARCHIVE_LIMIT)->get();

        return [
            'total_archives' => $total,
            'archive_limit' => self::ARCHIVE_LIMIT,
            'item_limit' => self::ITEM_LIMIT,
            'has_more_archives' => $total > $archives->count(),
            'archives' => $archives->map(function (SlackOriginalArchive $archive): array {
                $total = (int) $archive->items_total;
                $verified = (int) $archive->items_verified;

                return [
                    'status' => $archive->status === 'queued' && in_array($archive->intake_state, ['cancelled', 'failed'], true)
                        ? $archive->intake_state : (string) $archive->status,
                    'source_complete' => $archive->status === 'verified' && $total > 0 && $total === $verified,
                    'folder_name' => $archive->folder_name,
                    'created_at' => $archive->created_at?->toIso8601String(),
                    'last_archived_at' => $archive->last_archived_at?->toIso8601String(),
                    'counts' => ['total' => $total, 'verified' => $verified,
                        'file' => (int) $archive->items_file, 'thread' => (int) $archive->items_thread],
                    'items_truncated' => $total > $archive->items->count(),
                    'items_omitted_count' => max(0, $total - $archive->items->count()),
                    'items' => $archive->items->map(fn (SlackOriginalArchiveItem $item): array => [
                        'original_name' => (string) $item->original_name,
                        'kind' => (string) $item->kind,
                        'size' => (int) $item->file_size,
                        'status' => (string) $item->status,
                        'verified_at' => $item->verified_at?->toIso8601String(),
                        'web_url' => $item->status === 'verified' && $item->verified_at !== null
                            ? $this->safeUrl($item->web_url) : null,
                    ])->all(),
                ];
            })->all(),
        ];
    }

    private function safeUrl(?string $url): ?string
    {
        if ($url === null || $url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || preg_match('/[\x00-\x1f\x7f\\\\]/', rawurldecode($url))) {
            return null;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || ! in_array($parts['host'] ?? '', ['onedrive.live.com', '1drv.ms'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            return null;
        }

        return $url;
    }
}
