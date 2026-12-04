<?php

namespace App\Http\Controllers;

use App\Models\UnifiedAlert;
use App\Services\Alerts\UnifiedAlertService;
use App\Services\Slack\SlackAlertPublisher;
use App\Services\Slack\SlackClient;
use App\Services\Slack\SlackUserResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * Button presses from Slack. Slack only tells us *who* pressed *what*; whether that person may
 * change the alert is decided by UnifiedAlertService::updateStatus, the same rule the ERP screen
 * uses. Nothing here grants access on its own.
 */
class SlackInteractionController extends Controller
{
    public function __invoke(Request $request, SlackUserResolver $users, UnifiedAlertService $alerts, SlackAlertPublisher $publisher, SlackClient $slack): Response
    {
        // Read the payload from the exact bytes whose signature was verified, not a re-parsed copy.
        parse_str($request->getContent(), $form);
        $payload = json_decode((string) ($form['payload'] ?? ''), true);
        if (! is_array($payload) || ($payload['type'] ?? null) !== 'block_actions') {
            return response('', 200);
        }

        $action = $payload['actions'][0] ?? [];
        if (! str_starts_with((string) ($action['action_id'] ?? ''), SlackAlertPublisher::ACTION_ID.'_')) {
            return response('', 200); // e.g. the "ERP에서 열기" link button
        }

        $slackUserId = (string) ($payload['user']['id'] ?? '');
        $channel = (string) ($payload['channel']['id'] ?? '');
        [$alertId, $status] = array_pad(explode(':', (string) ($action['value'] ?? ''), 2), 2, '');
        $tell = function (string $text) use ($slack, $channel, $slackUserId): void {
            try {
                $slack->postEphemeral($channel, $slackUserId, $text);
            } catch (Throwable $e) {
                report($e);
            }
        };

        $user = $slackUserId !== '' ? $users->resolve($slackUserId) : null;
        if (! $user || $user->account_status !== 'active') {
            $tell('ERP 계정과 연결되지 않은 Slack 계정입니다. 관리자에게 계정 연결을 요청하세요.');

            return response('', 200);
        }
        if (! ctype_digit($alertId) || ! in_array($status, ['in_progress', 'completed', 'ignored'], true)) {
            return response('', 200);
        }

        $result = $alerts->updateStatus($user, $alertId, $status, via: 'slack');
        if (! ($result['success'] ?? false)) {
            $tell('처리하지 못했습니다: '.($result['error'] ?? '권한이 없습니다.'));

            return response('', 200);
        }

        // Edit the message now so the presser sees the result; the queued job then finds nothing to change.
        $alert = UnifiedAlert::query()->find((int) $alertId);
        if ($alert && $channel !== '') {
            try {
                $publisher->publishTo($alert, $channel);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return response('', 200);
    }
}
