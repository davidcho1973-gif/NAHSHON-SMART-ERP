<dialog id="assistant-workspace-dialog" class="assistant-workspace-dialog" aria-labelledby="assistant-workspace-title">
    <div class="assistant-workspace-toolbar">
        <h2 id="assistant-workspace-title">{{ __('업무 초안·자료') }}</h2>
        <button type="button" id="assistant-workspace-close" autofocus>{{ __('대화로 돌아가기') }}</button>
    </div>
    <div class="assistant-workspace-content">
        <p>{{ __('자료를 조회하고 입력할 내용을 준비하세요. 변경안은 검토하고 승인한 뒤 ERP에 반영됩니다.') }}</p>
        <a class="assistant-document-link" href="{{ route('attendance-app.docs') }}" target="_blank" rel="noopener">{{ __('문서함·파일 등록 (새 창)') }}</a>
        @include('attendance-app.partials.assistant-workspace')
    </div>
</dialog>
<link rel="stylesheet" href="{{ asset('css/assistant-workspace-dialog.css') }}?v={{ hash_file('sha256', public_path('css/assistant-workspace-dialog.css')) }}">
<script src="{{ asset('js/assistant-workspace-dialog.js') }}?v={{ hash_file('sha256', public_path('js/assistant-workspace-dialog.js')) }}" defer></script>
