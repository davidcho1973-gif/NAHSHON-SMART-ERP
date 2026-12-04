<details class="chat-room-management" @if($errors->has('confirmation_name')) open @endif>
    <summary class="peo">{{ __('방 관리') }}</summary>
    <form method="POST" action="{{ route('communication.room.destroy', ['room' => $room]) }}"
          class="chat-room-delete-form" data-room-delete="{{ $room->id }}" data-room-name="{{ $room->name }}"
          data-mismatch="{{ __('방 이름이 일치하지 않습니다.') }}"
          onsubmit="var field=this.elements.confirmation_name;field.setCustomValidity(field.value===this.dataset.roomName?'':this.dataset.mismatch);return field.reportValidity()">
        @csrf
        @method('DELETE')
        @error('confirmation_name')<p role="alert">{{ __('방 이름이 일치하지 않습니다.') }}</p>@enderror
        <p>{{ __('모든 참여자의 대화방 목록에서 제거됩니다. 기존 대화와 파일은 보존됩니다.') }}</p>
        <label>{{ __('보관하려면 방 이름을 입력하세요.') }}
            <strong>{{ $room->name }}</strong>
            <input name="confirmation_name" oninput="this.setCustomValidity('')" required autocomplete="off" placeholder="{{ $room->name }}">
        </label>
        <button type="submit" class="chat-room-delete">{{ __('대화방 보관') }}</button>
    </form>
</details>
