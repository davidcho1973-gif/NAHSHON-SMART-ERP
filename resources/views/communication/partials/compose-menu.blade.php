<details class="chat-compose-menu" data-compose-menu>
    <summary class="plus" id="btn-file" aria-label="{{ __('자료 추가') }}">＋</summary>
    <div class="chat-compose-options">
        <strong>{{ __('자료 추가') }}</strong>
        <button type="button" data-chat-camera>{{ __('사진 촬영') }}</button>
        <button type="button" id="btn-attach">{{ __('사진 · 파일 선택') }}</button>
        @if($canSharedReceipt)
            <button type="button" data-receipt-camera>{{ __('영수증 촬영') }}</button>
            <button type="button" data-receipt-files>{{ __('영수증 사진 · PDF 선택') }}</button>
            <small>{{ __('영수증은 이 방에 공유되고 ERP 초안으로 접수됩니다.') }}</small>
        @endif
        @if($canRoomPurchase && in_array('purchase', $workFeatures, true))
            <button type="button" id="chat-purchase-new">{{ __('구매요청') }}</button>
        @endif
        @if(in_array('report', $workFeatures, true))
            <button type="button" data-work-screen="report">{{ __('작업사진 · 오늘 보고') }}</button>
        @endif
        @if(in_array($room->type, \App\Models\CommunicationRoom::MEMBERS_ONLY, true))<small>{{ __('이 방의 첨부는 회사 업무로 자동 등록하지 않습니다.') }}</small>@endif
    </div>
</details>
