<?php

namespace App\Services\ReceiptInbox;

use App\Jobs\ProcessReceiptInboxItemJob;
use App\Models\CommunicationMessageFile;
use App\Models\MobileExpense;
use App\Models\ReceiptInbox;
use App\Models\ReceiptInboxItem;
use App\Models\User;
use App\Services\ReceiptInbox\ReceiptInboxException as RuntimeException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReceiptInboxService
{
    public function __construct(private ReceiptInboxAccess $access, private ReceiptInboxGraph $graph) {}

    public function activate(ReceiptInbox $inbox, User $actor): void
    {
        $this->access->authorize($inbox, $actor);
        $folder = $this->graph->item($inbox, $inbox->folder_id);
        if (! array_key_exists('folder', $folder) || (isset($folder['root']) || isset($folder['remoteItem']))
         || $inbox->folder_id === $inbox->destination->folder_id
         || ! $this->graph->inside($inbox, $folder, $inbox->destination->folder_id, true)) {
            throw new RuntimeException('회사 공용자료 아래의 전용 영수증 접수 하위 폴더를 선택해 주세요.');
        }
        foreach (ReceiptInbox::where('chat_drive_destination_id', $inbox->chat_drive_destination_id)->where('id', '!=', $inbox->id ?? 0)->get() as $other) {
            $otherFolder = $this->graph->item($inbox, $other->folder_id);
            if (($other->include_children && $this->graph->inside($inbox, $folder, $other->folder_id, true))
             || ($inbox->include_children && $this->graph->inside($inbox, $otherFolder, $inbox->folder_id, true))) {
                throw new RuntimeException('다른 접수 설정과 폴더 범위가 겹칩니다. 현장별로 별도 폴더를 선택해 주세요.');
            }
        }
        // Reactivation resumes its durable cursor. First activation explicitly starts now, not with historical files.
        $cursor = $inbox->cursor;
        if (! $cursor) {
            $page = $this->graph->page($inbox, $this->graph->url($inbox).'/delta?token=latest');
            $cursor = $page['@odata.deltaLink'] ?? null;
            if (! $cursor || ! empty($page['value'])) {
                throw new RuntimeException('현재 시점의 폴더 변경 커서를 만들지 못했습니다. 기존 파일은 수집하지 않았습니다.');
            }
        }
        $inbox->fill(['cursor' => $cursor, 'enabled' => true, 'status' => 'active', 'started_at' => $inbox->started_at ?? now(), 'last_error' => null])->save();
    }

    public function scan(int $inboxId): void
    {
        $inbox = DB::transaction(function () use ($inboxId) {
            $row = ReceiptInbox::lockForUpdate()->findOrFail($inboxId);
            if (! $row->enabled || ! $row->cursor || $row->lease_until?->isFuture()) {
                return null;
            }
            $row->update(['lease_until' => now()->addMinutes(5)]);

            return $row;
        });
        if (! $inbox) {
            return;
        }
        try {
            $this->access->authorize($inbox);
            for ($pageNumber = 0; $pageNumber < 5; $pageNumber++) {
                $inbox->refresh();
                if (! $inbox->enabled) {
                    break;
                }
                $this->access->authorize($inbox);
                $page = $this->graph->page($inbox, $inbox->cursor);
                $next = $page['@odata.nextLink'] ?? $page['@odata.deltaLink'] ?? null;
                if (! $next || ! is_array($page['value'] ?? null)) {
                    throw new RuntimeException('OneDrive 변경 응답이 올바르지 않습니다. 커서는 보존했습니다.');
                }
                // Entries and cursor advance commit together. A crash cannot lose an acknowledged page.
                DB::transaction(function () use ($inbox, $page, $next) {
                    foreach ($page['value'] as $remote) {
                        $this->receive($inbox, $remote);
                    }
                    $inbox->update(['cursor' => $next, 'last_scanned_at' => now(), 'last_error' => null, 'status' => 'active']);
                });
                if (! isset($page['@odata.nextLink'])) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            $inbox->update(['status' => 'failed', 'last_error' => $this->safeError($e)]);
            throw $e;
        } finally {
            $inbox->update(['lease_until' => null]);
        }
    }

    private function receive(ReceiptInbox $inbox, array $remote): void
    {
        $id = (string) ($remote['id'] ?? '');
        if ($id === '') {
            throw new RuntimeException('OneDrive 항목 ID가 없습니다.');
        }
        if (isset($remote['deleted'])) {
            $inbox->items()->where('remote_item_id', $id)->update(['remote_deleted_at' => now()->toIso8601String()]);

            // Deleting the cloud file is not authorization to delete ERP originals or financial records.
            return;
        }
        if (array_key_exists('folder', $remote)) {
            return;
        }
        if (! $this->graph->inside($inbox, $remote, $inbox->folder_id, $inbox->include_children)) {
            return;
        }
        $version = (string) ($remote['eTag'] ?? '');
        if ($version === '') {
            throw new RuntimeException('원본 버전 정보가 없어 안전하게 접수할 수 없습니다.');
        }
        $identity = hash('sha256', implode('|', [$inbox->id, $inbox->destination->drive_id, $id, $version]));
        if (ReceiptInboxItem::where('identity_hash', $identity)->exists()) {
            return;
        }
        $previous = $inbox->items()->where('remote_item_id', $id)->latest('id')->first();
        $ext = strtolower(pathinfo($remote['name'] ?? '', PATHINFO_EXTENSION));
        $export = CommunicationMessageFile::where('cloud_archive->drive_id', $inbox->destination->drive_id)
            ->where('cloud_archive->item_id', $id)->where(fn ($q) => $q->whereNull('cloud_archive->origin')->orWhere('cloud_archive->origin', '!=', 'receipt_inbox'))->exists();
        $status = $export ? 'export_ignored' : (! in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'tif', 'tiff'], true) || isset($remote['remoteItem']) ? 'unsupported' : 'queued');
        if ((int) ($remote['size'] ?? 0) <= 0 || (int) ($remote['size'] ?? 0) > 20 * 1024 * 1024) {
            $status = 'unsupported';
        }
        $item = $inbox->items()->create(['remote_item_id' => $id, 'remote_version' => $version, 'identity_hash' => $identity,
            'name' => Str::limit((string) ($remote['name'] ?? $id), 250, ''), 'metadata' => array_intersect_key($remote, array_flip(['id', 'name', 'size', 'eTag', 'cTag', 'file', 'parentReference', 'webUrl', 'lastModifiedDateTime'])),
            'previous_item_id' => $previous?->id, 'status' => $status, 'error' => $status === 'unsupported' ? 'PDF·JPEG·PNG·WebP·TIFF, 20 MB 이하 원본을 사용해 주세요. HEIC·바로가기는 분석하지 않습니다.' : null]);
        if ($status === 'queued') {
            ProcessReceiptInboxItemJob::dispatch($item->id)->afterCommit();
        }
    }

    public function safeError(\Throwable $e): string
    {
        if ($e instanceof AuthorizationException) {
            return '회사·현장·접수 담당자의 현재 권한을 확인해 주세요.';
        }
        if ($e instanceof RequestException) {
            return match ($e->response->status()) {
                401,403 => 'Microsoft 연결이 만료되었거나 폴더 권한이 없습니다. 연결을 복구한 뒤 재시도해 주세요.',
                410 => 'OneDrive 변경 커서가 만료되었습니다. 누락 방지를 위해 자동 초기화하지 않았습니다. 담당자가 재접수 범위를 확인해야 합니다.',
                429 => 'OneDrive 요청이 일시적으로 제한되었습니다. 자동 재시도 후에도 지속되면 연결 상태를 확인해 주세요.',
                default => 'OneDrive 요청 실패 (HTTP '.$e->response->status().'). 원본과 마지막 접수 커서는 보존했습니다.'
            };
        }

        return $e instanceof RuntimeException && ! str_contains($e->getMessage(), 'http') ? Str::limit($e->getMessage(), 500) : '영수증 접수 처리에 실패했습니다. 원본을 보존했으며 담당자 확인 또는 재시도가 필요합니다.';
    }

    public function followupCandidates(User $actor, int $siteId, int $afterId, int $limit = 50): array
    {
        $ids = [];
        foreach (ReceiptInbox::where('site_id', $siteId)->where('is_sample', false)->get() as $inbox) {
            try {
                $this->access->view($inbox, $actor);
                $ids[] = $inbox->id;
            } catch (AuthorizationException $e) {
            }
        }

        return ReceiptInboxItem::whereIn('receipt_inbox_id', $ids)->where('status', '!=', 'export_ignored')->where('id', '>', $afterId)->orderBy('id')->limit(max(1, min(100, $limit)))->pluck('id')->all();
    }

    public function followupState(User $actor, int $itemId): array
    {
        $item = ReceiptInboxItem::with('inbox', 'document')->findOrFail($itemId);
        $inbox = $item->inbox;
        $this->access->view($inbox, $actor);
        abort_if($inbox->is_sample, 404);
        $expense = $item->intelligent_document_id ? MobileExpense::where('source_ref', 'document:'.$item->intelligent_document_id)->first() : null;
        $complete = $expense && in_array($expense->status, ['approved', 'paid'], true);
        $stage = $complete ? 'complete' : ($expense ? 'finance_review' : $item->status);
        $action = match (true) {
            $complete => '담당자가 재무 내역을 확정했습니다.',$expense?->status === 'rejected' => '반려 사유를 확인하고 영수증·계정·금액을 보완하세요.',(bool) $expense => '원본과 금액·계정·결제자를 대조하여 재무 초안을 확정하세요.',default => '접수 상태와 원본을 확인하고 실패한 분석을 재시도하거나 필요한 정보를 보완하세요.'
        };

        return ['company_id' => $inbox->company_id, 'site_id' => $inbox->site_id, 'owner_id' => $inbox->created_by, 'title' => '영수증 접수: '.$item->name,
            'stage' => $stage, 'next_action' => $action, 'complete' => (bool) $complete, 'cancelled' => ! $expense && $item->status === 'dismissed',
            'fingerprint' => hash('sha256', json_encode([$item->status, $item->error, $expense?->status, $expense?->updated_at?->toIso8601String()])), 'source_url' => '/attendance-app/messages/receipt-inboxes?item='.$item->id, 'due_at' => null];
    }

    public function followupInboxCandidates(User $actor, int $siteId, int $afterId, int $limit = 50): array
    {
        // Mapping belongs to a public room. Returning IDs does not grant access to its files.
        return ReceiptInbox::where('site_id', $siteId)->where('is_sample', false)->where('id', '>', $afterId)
            ->orderBy('id')->limit(max(1, min(50, $limit)))->pluck('id')->all();
    }

    public function followupInboxState(User $actor, int $inboxId): array
    {
        $inbox = ReceiptInbox::findOrFail($inboxId);
        $this->access->view($inbox, $actor);
        abort_if($inbox->is_sample, 404);
        $paused = ! $inbox->enabled && $inbox->status === 'paused';
        $healthy = $inbox->enabled && $inbox->status === 'active' && $inbox->last_scanned_at && $inbox->last_scanned_at->gte(now()->subMinutes(15)) && ! $inbox->last_error;

        return ['company_id' => $inbox->company_id, 'site_id' => $inbox->site_id, 'owner_id' => $inbox->created_by,
            'title' => 'OneDrive 영수증 접수 연결 확인', 'stage' => $healthy ? 'completed' : 'intake_connection_error',
            'next_action' => $healthy ? '접수 폴더 변경 감지 정상' : '영수증 접수 설정에서 연결 권한·폴더·최근 점검 오류를 확인하고 재개하세요.',
            'complete' => (bool) $healthy, 'cancelled' => $paused,
            'fingerprint' => hash('sha256', json_encode([$inbox->enabled, $inbox->status, $inbox->last_error, (bool) $inbox->last_scanned_at, (bool) $healthy])),
            'source_url' => '/attendance-app/messages/receipt-inboxes', 'due_at' => null];
    }
}
