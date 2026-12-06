<?php

namespace App\Http\Controllers;

use App\Models\IntelligentDocument;
use App\Models\MicrosoftFileConnection;
use App\Models\User;
use App\Services\Slack\SlackArchiveHistory;
use App\Services\Slack\SlackIncrementalIntake;
use App\Services\Storage\MicrosoftFileClient;
use App\Services\Storage\PersonalOneDriveArchive;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

/** Personal file consent is independent of mailbox identity and company chat storage. */
class PersonalDriveController extends Controller
{
    private const OAUTH_SESSION = 'microsoft_file_oauth';

    public function index(Request $request, MicrosoftFileClient $graph, SlackArchiveHistory $slackHistory, SlackIncrementalIntake $slackIntake): View
    {
        $user = $this->activeUser($request);

        return view('personal-drive.index', [
            'configured' => $graph->configured(),
            'slackHistory' => $slackHistory->forOwner($user),
            'slackIntake' => (int) $user->id === (int) config('slack-intake.owner_user_id') ? $slackIntake->status() : [],
            'connections' => MicrosoftFileConnection::where('user_id', $user->id)->latest()
                ->get(['id', 'email', 'display_name', 'status', 'selected_folder_id', 'selected_folder_name']),
            'documents' => IntelligentDocument::where('owner_user_id', $user->id)
                ->whereIn('source', ['email', 'email_attachment'])->whereNotNull('email_thread_id')
                ->whereHas('emailThread', fn ($query) => $query->where('owner_user_id', $user->id))
                ->where('access_level', 'private')->latest()->limit(50)
                ->get(['id', 'original_file_name', 'file_size', 'personal_archive']),
        ]);
    }

    public function connect(Request $request, MicrosoftFileClient $graph): RedirectResponse
    {
        $user = $this->activeUser($request);
        $data = $request->validate(['connection_id' => ['nullable', 'integer', 'min:1']]);
        $connection = isset($data['connection_id'])
            ? MicrosoftFileConnection::where('user_id', $user->id)->findOrFail($data['connection_id']) : null;
        abort_unless($graph->configured(), 422, '개인 OneDrive 연결 설정을 확인해 주세요.');
        $state = Str::random(64);
        $verifier = Str::random(64);
        $request->session()->put(self::OAUTH_SESSION, [
            'state_hash' => hash('sha256', $state), 'user_id' => $user->id,
            'verifier' => $verifier, 'issued_at' => now()->timestamp, 'connection_id' => $connection?->id,
        ]);

        return redirect()->away($graph->authorizationUrl($state, $verifier));
    }

    public function callback(Request $request, MicrosoftFileClient $graph): RedirectResponse
    {
        // Consume every callback once, including denial, expiration and an actor switch.
        $pending = $request->session()->pull(self::OAUTH_SESSION);
        $user = $this->activeUser($request);
        $state = $request->query('state');
        $age = is_array($pending) && is_int($pending['issued_at'] ?? null)
            ? now()->timestamp - $pending['issued_at'] : null;
        abort_unless(is_array($pending) && (int) ($pending['user_id'] ?? 0) === (int) $user->id
            && is_string($state) && $state !== '' && is_string($pending['state_hash'] ?? null)
            && hash_equals($pending['state_hash'], hash('sha256', $state))
            && is_string($pending['verifier'] ?? null) && strlen($pending['verifier']) === 64
            && $age !== null && $age >= 0 && $age < 600,
            419, 'OneDrive 연결 요청이 만료되었습니다. 다시 시작해 주세요.');
        if ($request->query('error') !== null) {
            return redirect()->route('personal-drive.index')->with('personal_drive_error', 'Microsoft 연결이 취소되었습니다. 다시 연결해 주세요.');
        }
        $code = $request->query('code');
        abort_unless(is_string($code) && $code !== '' && strlen($code) <= 4096, 422, 'OneDrive 연결 응답을 확인하지 못했습니다.');
        $reconnectId = $pending['connection_id'] ?? null;
        if ($reconnectId !== null) {
            MicrosoftFileConnection::where('user_id', $user->id)->findOrFail($reconnectId);
        }

        try {
            $token = $graph->exchangeCode($code, $pending['verifier']);
            $accessToken = (string) ($token['access_token'] ?? '');
            if ($accessToken === '' || ! in_array('Files.ReadWrite', preg_split('/\s+/', trim((string) ($token['scope'] ?? ''))) ?: [], true)) {
                throw new RuntimeException('File write consent missing.');
            }
            $profile = $graph->profile($accessToken);
            $drive = $graph->drive($accessToken);
            $providerId = (string) ($profile['id'] ?? '');
            $driveId = (string) ($drive['id'] ?? '');
            if ($providerId === '' || $driveId === '' || ($drive['driveType'] ?? null) !== 'personal') {
                throw new RuntimeException('Personal drive identity missing.');
            }

            DB::transaction(function () use ($user, $reconnectId, $providerId, $driveId, $profile, $token): void {
                // Neither an account already owned by another ERP login nor an old pinned
                // drive may be reassigned. Database unique keys also guard concurrent inserts.
                $matches = MicrosoftFileConnection::where(function ($query) use ($providerId, $driveId): void {
                    $query->where('provider_user_id', $providerId)->orWhere('drive_id', $driveId);
                })->lockForUpdate()->get();
                if ($matches->contains(fn ($item): bool => (int) $item->user_id !== (int) $user->id) || $matches->count() > 1) {
                    throw new RuntimeException('Drive already connected.');
                }
                $connection = $reconnectId !== null
                    ? MicrosoftFileConnection::where('user_id', $user->id)->lockForUpdate()->findOrFail($reconnectId)
                    : $matches->first();
                if ($connection && ($connection->provider_user_id !== $providerId || $connection->drive_id !== $driveId)) {
                    throw new RuntimeException('Reconnect identity mismatch.');
                }
                $connection ??= new MicrosoftFileConnection([
                    'user_id' => $user->id, 'provider_user_id' => $providerId, 'drive_id' => $driveId,
                ]);
                $clientId = (string) config('services.microsoft_files.client_id');
                // Refresh tokens belong to the OAuth app that issued them, even for the same drive.
                $refreshToken = $token['refresh_token']
                    ?? ($connection->client_id === $clientId ? $connection->refresh_token : null);
                $connection->forceFill([
                    'email' => mb_strtolower(trim((string) ($profile['mail'] ?? $profile['userPrincipalName'] ?? ''))),
                    'display_name' => (string) ($profile['displayName'] ?? ''),
                    'client_id' => $clientId,
                    'access_token' => $token['access_token'],
                    'refresh_token' => $refreshToken,
                    'token_expires_at' => now()->addSeconds(max(60, (int) ($token['expires_in'] ?? 3600))),
                    'granted_scopes' => $token['scope'], 'status' => 'active',
                ])->save();
            });
        } catch (Throwable) {
            // Provider error bodies can contain credentials/account data. Do not echo or log them.
            return redirect()->route('personal-drive.index')->with('personal_drive_error', '개인 OneDrive 연결을 완료하지 못했습니다. 권한과 계정을 확인하고, 재연결할 때는 기존과 같은 계정을 선택해 주세요.');
        }

        return redirect()->route('personal-drive.index')->with('personal_drive_notice', '개인 OneDrive를 연결했습니다. 보관할 비공개 폴더를 선택해 주세요.');
    }

    public function folders(Request $request, MicrosoftFileConnection $connection, MicrosoftFileClient $graph): JsonResponse
    {
        $this->ownConnection($request, $connection);
        $data = $request->validate(['folder' => ['nullable', 'string', 'max:255']]);
        try {
            return response()->json(['success' => true] + $graph->folders($connection, $data['folder'] ?? null));
        } catch (Throwable) {
            return response()->json(['message' => 'OneDrive 폴더를 읽지 못했습니다. 연결과 폴더 접근 권한을 확인해 주세요.'], 422);
        }
    }

    public function selectFolder(Request $request, MicrosoftFileConnection $connection, MicrosoftFileClient $graph): JsonResponse
    {
        $this->ownConnection($request, $connection);
        $data = $request->validate(['folder_id' => ['required', 'string', 'max:255']]);
        try {
            $folder = $graph->folder($connection, $data['folder_id']);
            if (isset($folder['root']) || isset($folder['remoteItem']) || ! array_key_exists('folder', $folder)) {
                throw new RuntimeException('Select an owned subfolder.');
            }
            $graph->assertPrivate($connection, (string) $folder['id']);
            $connection->forceFill([
                'selected_folder_id' => $folder['id'], 'selected_folder_name' => $folder['name'],
                'selected_folder_web_url' => $folder['webUrl'] ?? null,
            ])->save();

            return response()->json(['success' => true, 'folder' => $connection->selected_folder_name]);
        } catch (Throwable) {
            return response()->json(['message' => '본인만 접근할 수 있는 개인 OneDrive의 하위 폴더를 선택해 주세요.'], 422);
        }
    }

    public function disconnect(Request $request, MicrosoftFileConnection $connection): JsonResponse
    {
        $this->ownConnection($request, $connection);
        $connection->forceFill(['status' => 'disconnected', 'access_token' => null, 'refresh_token' => null, 'token_expires_at' => null])->save();

        return response()->json(['success' => true, 'message' => '연결을 해제했습니다. 기존 보관 파일과 확인 기록은 유지됩니다.']);
    }

    public function archive(Request $request, IntelligentDocument $document, PersonalOneDriveArchive $archive): JsonResponse
    {
        $user = $this->ownDocument($request, $document);
        $data = $request->validate(['connection_id' => ['required', 'integer', 'min:1']]);
        $connection = MicrosoftFileConnection::where('user_id', $user->id)->findOrFail($data['connection_id']);
        $metadata = $archive->enqueue($document, $connection, $user);

        return response()->json(['success' => true, 'archive' => $metadata], ($metadata['status'] ?? null) === 'verified' ? 200 : 202);
    }

    public function archiveStatus(Request $request, IntelligentDocument $document, PersonalOneDriveArchive $archive): JsonResponse
    {
        $this->ownDocument($request, $document);

        return response()->json(['success' => true, 'archive' => $archive->publicStatus($document)]);
    }

    private function activeUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && $user->account_status === 'active', 403);

        return $user;
    }

    private function ownConnection(Request $request, MicrosoftFileConnection $connection): void
    {
        $user = $this->activeUser($request);
        abort_unless((int) $connection->user_id === (int) $user->id, 404);
    }

    private function ownDocument(Request $request, IntelligentDocument $document): User
    {
        $user = $this->activeUser($request);
        abort_unless((int) $document->owner_user_id === (int) $user->id
            && in_array($document->source, ['email', 'email_attachment'], true)
            && $document->email_thread_id && $document->access_level === 'private'
            && (int) $document->emailThread?->owner_user_id === (int) $user->id, 404);

        return $user;
    }
}
