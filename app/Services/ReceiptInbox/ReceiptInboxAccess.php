<?php

namespace App\Services\ReceiptInbox;

use App\Models\IntelligentDocument;
use App\Models\ReceiptInbox;
use App\Models\ReceiptInboxItem;
use App\Models\User;
use App\Services\Communication\ChatAttachmentService;
use App\Services\Communication\ChatDriveArchive;
use App\Services\Communication\CommunicationService;
use App\Support\AccessPolicy;
use App\Support\AiInformationAccess;
use Illuminate\Auth\Access\AuthorizationException;

class ReceiptInboxAccess
{
    public function authorizeDocumentCommit(IntelligentDocument $document, ?string $runToken): void
    {
        $item = ReceiptInboxItem::where('intelligent_document_id', $document->id)
            // Only inbox-owned analyses; duplicate links to paused historical documents have no token.
            ->whereNotNull('metadata->_analysis_run_token')->first();
        if (! $item) {
            return;
        }
        $this->authorize($item->inbox);
        if (! $item->inbox->enabled || $item->file?->message?->isRemoved()
            || (int) $document->company_id !== (int) $item->inbox->company_id || (int) $document->site_id !== (int) $item->inbox->site_id) {
            throw new AuthorizationException('접수 범위가 변경되어 분석 결과 반영을 중단했습니다.');
        }
    }

    public function view(ReceiptInbox $inbox, User $actor): void
    {
        $inbox->loadMissing('room', 'site');
        if ($actor->account_status !== 'active' || ! $actor->canAccessCompany($inbox->company_id)
         || ! AccessPolicy::canSeeCompany($actor, $inbox->company_id) || ! $inbox->site || ! AiInformationAccess::canUseSite($actor, $inbox->site)
         || (int) $inbox->site->company_id !== (int) $inbox->company_id
         || ! $inbox->room || ! ChatAttachmentService::shouldFileToHub($inbox->room)
         || (int) $inbox->room->company_id !== (int) $inbox->company_id || (int) $inbox->room->site_id !== (int) $inbox->site_id
         || ! app(CommunicationService::class)->canAccessRoom($actor, $inbox->room)) {
            throw new AuthorizationException('접수 현장과 공개 대화방 접근 권한이 필요합니다.');
        }
    }

    public function authorize(ReceiptInbox $inbox, ?User $actor = null): void
    {
        $inbox->loadMissing('destination.connection.user', 'room', 'site', 'creator');
        $actor ??= $inbox->creator;
        $destination = $inbox->destination;
        $connection = $destination?->connection;
        foreach ([$actor, $inbox->creator, $connection?->user] as $user) {
            if (! $user || $user->account_status !== 'active' || ! AccessPolicy::canManageSystem($user)
             || ! $user->canAccessCompany($inbox->company_id) || ! AccessPolicy::canSeeCompany($user, $inbox->company_id)
             || ! $inbox->site || ! AiInformationAccess::canUseSite($user, $inbox->site)
             || ! $inbox->room || ! app(CommunicationService::class)->canAccessRoom($user, $inbox->room)) {
                throw new AuthorizationException('현재 회사·현장·접수 담당자 권한을 확인해 주세요.');
            }
        }
        if (! $destination?->enabled || ! $connection || (int) $connection->company_id !== (int) $inbox->company_id
         || (int) $destination->company_id !== (int) $inbox->company_id || (int) $inbox->site->company_id !== (int) $inbox->company_id
         || (int) $inbox->room->site_id !== (int) $inbox->site_id || (int) $inbox->room->company_id !== (int) $inbox->company_id
         || ! ChatAttachmentService::shouldFileToHub($inbox->room)) {
            throw new AuthorizationException('회사의 공개 현장 대화방과 공용 OneDrive 연결을 선택해 주세요.');
        }
        app(ChatDriveArchive::class)->assertConnection($connection);
    }
}
