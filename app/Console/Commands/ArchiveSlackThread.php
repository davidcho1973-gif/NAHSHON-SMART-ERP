<?php

namespace App\Console\Commands;

use App\Models\MicrosoftFileConnection;
use App\Models\SlackOriginalArchive;
use App\Models\User;
use App\Services\Slack\SlackOriginalClient;
use App\Services\Slack\SlackThreadArchive;
use App\Services\Storage\MicrosoftFileClient;
use Illuminate\Console\Command;
use Throwable;

/** Explicit bounded pilot; never a scheduler or historical mailbox/AI queue operation. */
class ArchiveSlackThread extends Command
{
    protected $signature = 'slack:archive-thread {message_ts : Exact root message timestamp}
        {--connection= : Owner personal OneDrive connection ID}
        {--retry-stored : Copy only previously received originals for this anchor, without reading Slack}
        {--store : Fetch and preserve this thread and its files; otherwise check local setup only}';

    protected $description = 'Archive one configured private Slack thread to its owner personal OneDrive without AI';

    public function handle(SlackOriginalClient $slack, MicrosoftFileClient $graph, SlackThreadArchive $archive): int
    {
        $anchor = (string) $this->argument('message_ts');
        $connectionId = (string) $this->option('connection');
        if (! preg_match('/^[0-9]{10}\.[0-9]{6}$/D', $anchor)
            || ! ctype_digit($connectionId) || (int) $connectionId < 1) {
            $this->error('원문 시각과 --connection 개인 OneDrive 연결 번호를 지정해 주세요.');

            return self::FAILURE;
        }
        $owner = User::find((int) config('slack-intake.owner_user_id'));
        $connection = $owner ? MicrosoftFileConnection::where('user_id', $owner->id)->find((int) $connectionId) : null;
        $retryStored = (bool) $this->option('retry-stored');
        $stored = $owner && $connection ? SlackOriginalArchive::where('owner_user_id', $owner->id)
            ->where('team_id', config('slack-intake.team_id'))->where('channel_id', config('slack-intake.channel_id'))
            ->where('slack_user_id', config('slack-intake.user_id'))->where('peer_user_id', config('slack-intake.peer_user_id'))
            ->where('anchor_ts', $anchor)->where('microsoft_file_connection_id', $connection->id)->first() : null;
        if ((! $retryStored && ! $slack->configured()) || ! config('slack-intake.enabled')
            || ! $graph->configured() || $owner?->account_status !== 'active'
            || ! $connection || $connection->status !== 'active'
            || (blank($connection->selected_folder_id) && ! $stored) || ($retryStored && ! $stored)) {
            $this->error('전용 Slack 사용자 연결, 본인의 개인 OneDrive 로그인과 보관 폴더 설정이 필요합니다.');

            return self::FAILURE;
        }
        if (! $this->option('store')) {
            $this->info($retryStored
                ? '로컬 설정 확인 완료. 파일 보관은 실행하지 않았습니다. --store를 지정하면 이미 수신한 이 원문의 파일만 보관하며 Slack은 조회하지 않습니다.'
                : '로컬 설정 확인 완료. 원문 조회·파일 보관은 실행하지 않았습니다. --store를 지정하면 해당 원문과 답글만 보관합니다.');

            return self::SUCCESS;
        }
        try {
            $summary = $retryStored ? $archive->retryStored($anchor, $connection, $owner)
                : $archive->archive($anchor, $connection, $owner);
            $this->line(json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return in_array($summary['status'] ?? null, ['verified', 'stored_verified'], true) ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            // Never emit provider bodies, credentials or private message contents to command logs.
            $this->error('Slack 원본 보관이 완료되지 않았습니다. 연결·비공개 폴더·자료 한도를 확인하고 같은 요청으로 재시도해 주세요.');

            return self::FAILURE;
        }
    }
}
