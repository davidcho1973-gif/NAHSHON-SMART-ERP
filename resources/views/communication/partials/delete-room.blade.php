{{-- Reuse the server's room-management permission; deleting here archives even empty rooms. --}}
<form method="POST" action="{{ route('communication.room.destroy', ['room' => $room]) }}"
      class="chat-room-delete-form" data-room-delete="{{ $room->id }}"
      data-confirm="{{ __('“:name” 대화방을 삭제할까요?', ['name' => $roomLabel ?? $room->name]) }}&#10;&#10;{{ __('모든 참여자의 대화방 목록에서 제거됩니다. 기존 대화와 파일은 보존됩니다.') }}"
      onsubmit="return confirm(this.dataset.confirm)">
    @csrf
    @method('DELETE')
    <button type="submit" class="chat-room-delete" aria-label="{{ __(':name 대화방 삭제', ['name' => $roomLabel ?? $room->name]) }}">{{ __('대화방 삭제') }}</button>
</form>
