<?php

namespace App\Services\Communication;

use App\Jobs\ArchiveChatAttachmentJob;
use App\Jobs\ProcessChatAttachmentJob;
use App\Models\ChatDriveDestination;
use App\Models\CommunicationMessage;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationRoom;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * 방에 올라온 파일을 메시지에 붙이고, 같은 파일을 문서함으로도 들여보낸다.
 *
 * 현장에서는 영수증도 자재 라벨도 도면 사진도 대화창에 던져진다. 그 파일이
 * 메신저 안에서만 살면 같은 내용을 누군가 문서함에 다시 올리고 재무에 또
 * 입력해야 한다 — 두 번 일하거나, 안 하면 장부에서 빠진다.
 *
 * 분석·분류·모듈 배달(재무 경비·장비 대장)은 문서함 쪽에 이미 다 지어져 있다.
 * 그래서 여기서 하는 일은 <b>같은 창구(DocumentIntake)로 들여보내고 연결을
 * 기록하는 것</b>뿐이다. 새 분석 경로를 만들지 않는다 — 두 벌이 되는 순간
 * 어느 쪽이 진짜 규칙인지 알 수 없게 된다.
 *
 * 지키는 것:
 *  - 1:1 대화(DM)의 첨부는 문서함으로 보내지 않는다. 개인 대화는 회사 장부가 아니다.
 *  - 문서함 접수가 실패해도 첨부 자체는 남는다 — 대화에 붙은 사진이 사라지면 안 된다.
 *  - 같은 파일을 다시 올리면 문서는 새로 생기지 않고 기존 문서에 연결된다(중복 방지).
 */
class ChatAttachmentService
{
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'heic'];

    /**
     * @param  array<int, UploadedFile>  $files
     * @return array<int, CommunicationMessageFile>
     */
    public function attachAll(CommunicationMessage $message, array $files, User $user): array
    {
        $attached = [];

        try {
            foreach ($files as $file) {
                if ($file instanceof UploadedFile) {
                    $attached[] = $this->attach($message, $file, $user);
                }
            }
        } catch (Throwable $e) {
            foreach ($attached as $attachment) {
                Storage::disk($attachment->disk)->delete($attachment->path);
            }
            throw $e;
        }

        return $attached;
    }

    public function attach(CommunicationMessage $message, UploadedFile $file, User $user): CommunicationMessageFile
    {
        $room = $message->room;
        $extension = strtolower((string) $file->getClientOriginalExtension());

        $diskName = (string) config('document-intelligence.disk', 'local');
        // Private chat must never use public storage or an ephemeral production disk.
        if ($diskName === 'public' || config("filesystems.disks.{$diskName}.visibility") === 'public'
            || (app()->environment('production') && config("filesystems.disks.{$diskName}.driver") === 'local')) {
            throw ValidationException::withMessages(['files' => __('비공개 영구 파일 저장소 설정이 필요합니다. 파일은 전송되지 않았습니다.')]);
        }
        $path = null;
        try {
            $disk = Storage::disk($diskName);
            $path = $disk->putFileAs('chat-attachments/'.$room->id, $file, (string) Str::uuid(), ['visibility' => 'private']);
            if (! $path || $disk->size($path) !== $file->getSize()) {
                throw new \RuntimeException('Chat attachment storage verification failed.');
            }
            $attachment = CommunicationMessageFile::query()->create([
                'communication_message_id' => $message->id,
                'disk' => $diskName,
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?: $file->getClientMimeType(),
                'extension' => $extension,
                'file_size' => $file->getSize() ?: 0,
                'kind' => in_array($extension, self::IMAGE_EXTENSIONS, true)
                    ? CommunicationMessageFile::KIND_IMAGE
                    : CommunicationMessageFile::KIND_DOCUMENT,
                'processing_status' => self::shouldFileToHub($room) ? 'queued' : null,
                // Snapshot the explicitly configured destination; setup never shares old private files.
                'chat_drive_destination_id' => self::shouldFileToHub($room)
                    ? ChatDriveDestination::where('company_id', $room->company_id)->where('enabled', true)->latest('id')->value('id') : null,
            ]);
        } catch (Throwable $e) {
            if ($path) {
                Storage::disk($diskName)->delete($path);
            }
            report($e);
            throw ValidationException::withMessages(['files' => __('파일 저장에 실패했습니다. 전송을 다시 시도해 주세요.')]);
        }

        // The original is available independently of document analysis. A rejected or
        // compressed hub copy must never replace the private, byte-for-byte attachment.
        if (self::shouldFileToHub($room)) {
            // afterCommit previously still copied/decoded files inside the send request.
            // Queue only the permanent id so delivery never waits for document intake.
            if ($attachment->chat_drive_destination_id) {
                ArchiveChatAttachmentJob::dispatch($attachment->id)->afterCommit();
            } else {
                ProcessChatAttachmentJob::dispatch($attachment->id)->afterCommit();
            }
        }

        return $attachment;
    }

    /**
     * 개인 대화는 회사 문서함으로 흘려보내지 않는다. 이 선을 분명히 긋지 않으면
     * 사람들이 메신저 자체를 쓰지 않는다 — 신뢰가 기능보다 먼저다.
     * 비공개 그룹방도 같다: "명단에 있는 사람만" 이라고 약속한 방의 파일이 문서함에서
     * 다른 사람에게 보이면 그 약속이 깨진다.
     */
    public static function shouldFileToHub(?CommunicationRoom $room): bool
    {
        return $room !== null && ! in_array($room->type, CommunicationRoom::MEMBERS_ONLY, true);
    }
}
