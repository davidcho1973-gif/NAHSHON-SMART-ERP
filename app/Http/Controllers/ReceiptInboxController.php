<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessReceiptInboxItemJob;
use App\Jobs\ScanReceiptInboxJob;
use App\Models\ChatDriveDestination;
use App\Models\CommunicationRoom;
use App\Models\MobileExpense;
use App\Models\ReceiptInbox;
use App\Models\ReceiptInboxItem;
use App\Services\Communication\ChatAttachmentService;
use App\Services\Communication\CommunicationService;
use App\Services\ReceiptInbox\ReceiptInboxAccess;
use App\Services\ReceiptInbox\ReceiptInboxGraph;
use App\Services\ReceiptInbox\ReceiptInboxService;
use App\Support\AccessPolicy;
use App\Support\PersonalAppAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ReceiptInboxController extends Controller
{
    private function manager(Request $request): void
    {
        abort_unless(PersonalAppAccess::authenticated($request) && AccessPolicy::canManageSystem($request->user()), 403);
    }

    public function index(Request $request, ReceiptInboxAccess $access)
    {
        abort_unless(PersonalAppAccess::authenticated($request), 403);
        $canManage = AccessPolicy::canManageSystem($request->user());
        $inboxes = ReceiptInbox::with('room', 'destination')->orderByDesc('id')->get()->filter(function ($inbox) use ($request, $access) {
            try {
                $access->view($inbox, $request->user());

                return true;
            } catch (AuthorizationException $e) {
                return false;
            }
        });
        $destinations = ChatDriveDestination::with('connection')->where('enabled', true)->get()->filter(fn ($d) => $request->user()->canAccessCompany($d->company_id) && AccessPolicy::canSeeCompany($request->user(), $d->company_id));
        $rooms = CommunicationRoom::with('site')->whereIn('company_id', $destinations->pluck('company_id'))->whereNotNull('site_id')->get()
            ->filter(fn ($room) => ChatAttachmentService::shouldFileToHub($room) && app(CommunicationService::class)->canAccessRoom($request->user(), $room));
        $focus = $request->validate(['item' => 'nullable|integer|min:1']);
        $items = ReceiptInboxItem::with('inbox', 'document')->whereIn('receipt_inbox_id', $inboxes->pluck('id'))
            ->when($focus['item'] ?? null, fn ($query, $id) => $query->whereKey($id))->latest('id')->paginate(30)->withQueryString();
        $expenses = MobileExpense::whereIn('source_ref', $items->getCollection()->pluck('intelligent_document_id')->filter()->map(fn ($id) => 'document:'.$id))->get()->keyBy('source_ref');

        return view('communication.receipt-inboxes', compact('inboxes', 'destinations', 'rooms', 'items', 'expenses', 'canManage'));
    }

    private function mapping(Request $request): ReceiptInbox
    {
        $this->manager($request);
        $data = $request->validate(['destination_id' => 'required|integer', 'room_id' => 'required|integer', 'folder_id' => 'nullable|string|max:255']);
        $destination = ChatDriveDestination::findOrFail($data['destination_id']);
        $room = CommunicationRoom::findOrFail($data['room_id']);
        $inbox = new ReceiptInbox(['chat_drive_destination_id' => $destination->id, 'communication_room_id' => $room->id, 'company_id' => $destination->company_id,
            'site_id' => $room->site_id, 'created_by' => $request->user()->id, 'folder_id' => $data['folder_id'] ?? $destination->folder_id]);
        app(ReceiptInboxAccess::class)->authorize($inbox, $request->user());

        return $inbox;
    }

    public function folders(Request $request, ReceiptInboxGraph $graph)
    {
        $inbox = $this->mapping($request);
        $folder = $graph->item($inbox, $inbox->folder_id);
        abort_unless(array_key_exists('folder', $folder) && ! isset($folder['remoteItem']) && ($inbox->folder_id === $inbox->destination->folder_id || $graph->inside($inbox, $folder, $inbox->destination->folder_id, true)), 422);
        $data = $request->validate(['cursor' => 'nullable|string|max:8000']);
        $page = $graph->children($inbox, $inbox->folder_id, $data['cursor'] ?? null);

        return response()->json(['folder' => ['id' => $folder['id'], 'name' => $folder['name']], 'folders' => array_values(array_filter($page['value'] ?? [], fn ($item) => array_key_exists('folder', $item) && ! isset($item['remoteItem']))), 'next' => $page['@odata.nextLink'] ?? null]);
    }

    public function store(Request $request, ReceiptInboxService $service)
    {
        $inbox = $this->mapping($request);
        $data = $request->validate(['is_sample' => 'required|boolean', 'include_children' => 'required|boolean', 'folder_id' => 'required|string|max:255']);
        abort_if(ReceiptInbox::where('chat_drive_destination_id', $inbox->chat_drive_destination_id)->where('folder_id', $inbox->folder_id)->exists(), 422, '이미 등록된 폴더입니다. 기존 설정을 확인하세요.');
        $folder = app(ReceiptInboxGraph::class)->item($inbox, $inbox->folder_id);
        $inbox->fill(['folder_name' => $folder['name'] ?? '영수증 접수', 'web_url' => $folder['webUrl'] ?? null, 'is_sample' => $data['is_sample'], 'include_children' => $data['include_children']]);
        try {
            $service->activate($inbox, $request->user());
            $inbox->save();
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => $service->safeError($e)], 422);
        }

        return response()->json(['success' => true, 'id' => $inbox->id]);
    }

    public function update(Request $request, ReceiptInbox $inbox, ReceiptInboxService $service, ReceiptInboxAccess $access)
    {
        $this->manager($request);
        $access->view($inbox, $request->user());
        $data = $request->validate(['action' => 'required|in:pause,resume,scan']);
        if ($data['action'] === 'pause') {
            $inbox->update(['enabled' => false, 'status' => 'paused']);
        } else {
            try {
                $service->activate($inbox, $request->user());
            } catch (\Throwable $e) {
                report($e);

                return response()->json(['message' => $service->safeError($e)], 422);
            }ScanReceiptInboxJob::dispatch($inbox->id);
        }

        return response()->json(['success' => true]);
    }

    public function retry(Request $request, ReceiptInboxItem $item, ReceiptInboxAccess $access)
    {
        $this->manager($request);
        $access->authorize($item->inbox, $request->user());
        abort_unless($item->inbox->enabled, 409, '접수 폴더를 먼저 활성화하세요.');
        DB::transaction(function () use ($item) {
            $item = ReceiptInboxItem::lockForUpdate()->findOrFail($item->id);
            abort_unless(in_array($item->status, ['failed', 'review_required'], true) && ! $item->lease_until?->isFuture(), 409);
            // Re-run analysis, not a financial approval. Modified versions remain preview-only on every retry.
            $item->update(['status' => $item->path ? 'stored' : 'queued', 'attempts' => 0, 'error' => null]);
            ProcessReceiptInboxItemJob::dispatch($item->id)->afterCommit();
        });

        return response()->json(['success' => true]);
    }

    public function dismiss(Request $request, ReceiptInboxItem $item, ReceiptInboxAccess $access)
    {
        $this->manager($request);
        $access->view($item->inbox, $request->user());
        $data = $request->validate(['reason' => 'required|string|min:5|max:1000']);
        DB::transaction(function () use ($item, $request, $data) {
            $item = ReceiptInboxItem::lockForUpdate()->findOrFail($item->id);
            // A withdrawn draft can leave a historical ready item. Exclusion may
            // reconcile that state, but must never withdraw an existing finance row.
            abort_unless(in_array($item->status, ['ready', 'failed', 'review_required', 'unsupported', 'superseded', 'duplicate'], true) && ! $item->lease_until?->isFuture(), 409);
            abort_if($item->intelligent_document_id && (MobileExpense::where('source_ref', 'document:'.$item->intelligent_document_id)->exists()
             || in_array($item->document?->ai_status, ['queued', 'analyzing'], true)), 409, '연결된 재무 초안이나 분석 작업을 먼저 처리하세요.');
            $item->update(['status' => 'dismissed', 'error' => null, 'metadata' => array_merge($item->metadata, ['resolution' => ['reason' => $data['reason'], 'user_id' => $request->user()->id, 'at' => now()->toIso8601String()]])]);
        });

        return response()->json(['success' => true]);
    }

    public function original(Request $request, ReceiptInboxItem $item, ReceiptInboxAccess $access)
    {
        abort_unless(PersonalAppAccess::authenticated($request), 403);
        $access->view($item->inbox, $request->user());
        abort_unless($item->path, 404);

        return Storage::disk($item->disk)->download($item->path, $item->name, ['Cache-Control' => 'private, no-store']);
    }
}
