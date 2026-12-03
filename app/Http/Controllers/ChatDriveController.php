<?php

namespace App\Http\Controllers;

use App\Jobs\ArchiveChatAttachmentJob;
use App\Jobs\ProcessChatAttachmentJob;
use App\Models\ChatDriveDestination;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\MailboxConnection;
use App\Services\Communication\ChatDriveArchive;
use App\Services\Communication\CommunicationService;
use App\Support\AccessPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ChatDriveController extends Controller
{
    public function index(Request $request)
    {
        $this->manager($request);
        $connections = MailboxConnection::with('company')->where('user_id', $request->user()->id)->where('provider', 'microsoft')->get();

        return view('communication.drive', ['connections' => $connections,
            'destinations' => ChatDriveDestination::whereIn('company_id', $connections->pluck('company_id'))->where('enabled', true)->get(),
        ]);
    }

    public function folders(Request $request, ChatDriveArchive $archive)
    {
        $connection = $this->connection($request);
        $data = $request->validate(['drive' => ['nullable', 'required_with:folder', 'prohibits:path', 'string', 'max:255'],
            'folder' => ['nullable', 'required_with:drive', 'prohibits:path', 'string', 'max:255'],
            'path' => ['nullable', 'string', 'max:1024']]);
        try {
            return response()->json(['success' => true] + $archive->folders($connection, $data['drive'] ?? null, $data['folder'] ?? null, $data['path'] ?? null));
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => __('폴더를 읽지 못했습니다. 공용자료 연결과 폴더 경로·접근 권한을 확인해 주세요.')], 422);
        }
    }

    public function store(Request $request, ChatDriveArchive $archive)
    {
        $connection = $this->connection($request);
        $data = $request->validate(['drive_id' => ['required', 'string', 'max:255'], 'folder_id' => ['required', 'string', 'max:255']]);
        try {
            $item = $archive->item($connection, $data['drive_id'], $data['folder_id']);
            if (! array_key_exists('folder', $item) || isset($item['root'])) {
                return response()->json(['message' => '공용 폴더 안으로 이동한 뒤 선택해 주세요.'], 422);
            }
            // Keep immutable target rows: changing the selected folder must never reroute
            // already queued files to a different audience.
            $destination = new ChatDriveDestination(['company_id' => $connection->company_id,
                'mailbox_connection_id' => $connection->id, 'created_by' => $request->user()->id,
                'drive_id' => $data['drive_id'], 'folder_id' => $item['id'], 'folder_name' => $item['name'],
                'web_url' => $item['webUrl'] ?? null, 'enabled' => false]);
            $destination->setRelation('connection', $connection);
            $archive->initialize($destination);
            DB::transaction(function () use ($connection, $destination): void {
                Company::whereKey($connection->company_id)->lockForUpdate()->firstOrFail();
                if (ChatDriveDestination::where('company_id', $connection->company_id)->where('enabled', true)
                    ->where('mailbox_connection_id', $connection->id)->where('drive_id', $destination->drive_id)
                    ->where('folder_id', $destination->folder_id)->exists()) {
                    return;
                }
                ChatDriveDestination::where('company_id', $connection->company_id)->where('enabled', true)->update(['enabled' => false]);
                $destination->enabled = true;
                $destination->save();
            });

            return response()->json(['success' => true, 'folder' => $destination->folder_name]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'OneDrive 폴더 설정을 완료하지 못했습니다. 선택한 폴더의 쓰기 권한과 연결을 확인해 주세요.'], 422);
        }
    }

    public function retry(Request $request, CommunicationRoom $room, CommunicationMessageFile $file, CommunicationService $communication)
    {
        abort_unless($communication->canAccessRoom($request->user(), $room), 403);
        abort_unless((int) $file->message?->communication_room_id === (int) $room->id && ! $file->message->isRemoved(), 404);
        abort_unless((int) $file->message->sender_user_id === (int) $request->user()->id || AccessPolicy::canManageSystem($request->user()), 403);
        if ($file->processing_status === 'failed' && ! $file->intelligent_document_id) {
            $file->update(['processing_status' => 'queued']);
            ProcessChatAttachmentJob::dispatch($file->id)->afterCommit();
        } elseif (($file->cloud_archive['status'] ?? null) === 'failed' && $file->driveDestination?->enabled) {
            $file->update(['cloud_archive' => array_merge($file->cloud_archive, ['status' => 'queued'])]);
            ArchiveChatAttachmentJob::dispatch($file->id)->afterCommit();
        } else {
            return response()->json(['message' => '현재 파일은 재시도할 수 없습니다.'], 409);
        }

        return response()->json(['success' => true]);
    }

    private function manager(Request $request): void
    {
        abort_unless($request->user()->account_status === 'active' && AccessPolicy::canManageSystem($request->user()), 403);
    }

    private function connection(Request $request): MailboxConnection
    {
        $this->manager($request);
        $data = $request->validate(['connection_id' => ['required', 'integer']]);
        $connection = MailboxConnection::where('user_id', $request->user()->id)->where('provider', 'microsoft')->findOrFail($data['connection_id']);
        abort_unless($connection->company_id && $request->user()->canAccessCompany($connection->company_id)
            && AccessPolicy::canSeeCompany($request->user(), $connection->company_id), 403);

        return $connection;
    }
}
