<section aria-labelledby="slack-history-heading">
    <h2 id="slack-history-heading">{{ __('Slack 원본 보관 기록') }}</h2>
    @if(($slackIntake['exists'] ?? false) && ($slackIntake['enabled'] ?? false))
        @if(($slackIntake['configured'] ?? false) && ($slackIntake['connection_active'] ?? false) && empty($slackIntake['last_error']))
            <p class="drive-note">{{ __('지정한 Slack 대화의 자동 보관이 켜져 있습니다. 약 10분마다 새 자료를 확인하며, 저장 완료 여부는 아래 기록에서 확인하세요.') }}</p>
        @else
            <p role="status">{{ __('Slack 자동 보관 연결 확인이 필요합니다. 이미 보관한 원본은 유지됩니다.') }}</p>
        @endif
        <p class="drive-note">{{ __('자동 보관 폴더') }}: {{ $slackIntake['folder_name'] }} · {{ __('대기·처리 중 :count건', ['count' => ($slackIntake['counts']['queued'] ?? 0) + ($slackIntake['counts']['processing'] ?? 0)]) }} · {{ __('확인 필요 :count건', ['count' => $slackIntake['counts']['failed'] ?? 0]) }}</p>
    @elseif($slackIntake['exists'] ?? false)
        <p class="drive-note">{{ __('Slack 자동 보관이 중지되어 있습니다. 이미 보관한 원본은 유지됩니다.') }}</p>
    @else
        <p class="drive-note">{{ __('지정한 Slack 대화의 보관 결과입니다. 새 메시지 자동 수신은 아직 연결되어 있지 않습니다.') }}</p>
    @endif
    <p class="drive-note">{{ __('표시된 확인 시점에 저장본을 원본과 대조한 기록입니다. 이 화면을 열 때 다시 검증하지는 않습니다.') }}</p>
    @forelse($slackHistory['archives'] as $archive)
        @php
            $receivedVerified = $archive['counts']['total'] > 0 && $archive['counts']['total'] === $archive['counts']['verified'];
            $archiveLabel = $archive['source_complete'] ? __('원본 일치 확인 완료') : match ($archive['status']) {
                'stored_verified' => $receivedVerified ? __('접수된 원본 확인 완료') : __('보관 기록 확인 필요'),
                'collecting', 'saving' => __('원본 보관·검증 중'),
                'queued' => __('원본 보관 대기'),
                'cancelled' => __('자동 보관 취소됨'),
                'partial' => $archive['counts']['verified'] > 0 ? __('일부 원본 보관 완료') : __('보관 기록 확인 필요'),
                'failed' => __('보관 실패 · 확인 필요'),
                default => __('보관 기록 확인 필요'),
            };
            $lastVerified = $archive['last_archived_at']
                ? \Carbon\CarbonImmutable::parse($archive['last_archived_at'])->timezone(config('app.timezone'))->format('Y-m-d H:i P') : null;
        @endphp
        <details class="slack-archive" @if($loop->first) open @endif>
            <summary>
                <strong>{{ $archive['folder_name'] ?: __('보관 폴더') }}</strong>
                <span class="slack-archive-summary">
                    <span class="slack-archive-state {{ $archive['source_complete'] ? '' : 'needs-check' }}">{{ $archiveLabel }}</span>
                    · {{ __('확인된 원본 :verified / :total개', ['verified' => $archive['counts']['verified'], 'total' => $archive['counts']['total']]) }}
                </span>
            </summary>
            <p class="drive-note">{{ __('첨부 원본 :files개 · 대화 원문 :threads개 (이전 버전 포함)', ['files' => $archive['counts']['file'], 'threads' => $archive['counts']['thread']]) }}</p>
            @if($lastVerified)<p class="drive-note">{{ __('마지막 보관 확인: :time', ['time' => $lastVerified]) }}</p>@endif
            @if($archive['status'] === 'stored_verified' && $receivedVerified)<p class="drive-note">{{ __('접수된 원본의 저장본을 확인했습니다. Slack 대화 전체를 수집했는지는 별도 확인이 필요합니다.') }}</p>@endif
            @forelse($archive['items'] as $item)
                @php
                    $verified = $item['status'] === 'verified' && $item['verified_at'] !== null;
                    $itemLabel = $verified ? __('원본 일치 확인 완료') : match ($item['status']) {
                        'queued' => __('보관 대기 중'),
                        'saving' => __('원본 보관·검증 중'),
                        default => __('보관 확인 필요'),
                    };
                @endphp
                <article class="drive-document">
                    <div>
                        <h3>{{ $item['original_name'] ?: __('원본 파일') }}</h3>
                        <p>{{ $item['kind'] === 'thread' ? __('대화 원문') : __('첨부 원본') }} · {{ number_format($item['size']) }} bytes</p>
                        <p>{{ $itemLabel }}@if($verified) · <time datetime="{{ $item['verified_at'] }}">{{ \Carbon\CarbonImmutable::parse($item['verified_at'])->timezone(config('app.timezone'))->format('Y-m-d H:i P') }}</time>@endif</p>
                    </div>
                    @if($item['web_url'])<a href="{{ $item['web_url'] }}" target="_blank" rel="noopener noreferrer">{{ __('OneDrive에서 열기') }}</a>@endif
                </article>
            @empty
                <p class="drive-note">{{ __('아직 표시할 원본 보관 결과가 없습니다.') }}</p>
            @endforelse
            @if($archive['items_truncated'])<p class="drive-note">{{ __('최근 :limit개 원본을 표시합니다. 이전 원본 :omitted개는 목록에서 생략되었으며, 위의 확인 개수에는 포함됩니다.', ['limit' => $slackHistory['item_limit'], 'omitted' => $archive['items_omitted_count']]) }}</p>@endif
        </details>
    @empty
        <p>{{ __('아직 Slack 원본 보관 기록이 없습니다.') }}</p>
    @endforelse
    @if($slackHistory['has_more_archives'])<p class="drive-note">{{ __('전체 :total건 중 최근 :limit건의 보관 기록을 표시합니다.', ['total' => $slackHistory['total_archives'], 'limit' => $slackHistory['archive_limit']]) }}</p>@endif
</section>
