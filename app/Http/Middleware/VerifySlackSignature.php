<?php

namespace App\Http\Middleware;

use App\Services\Slack\SlackClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Slack signs every request with the app's signing secret (v0:{timestamp}:{raw body}, HMAC-SHA256).
 * Without this check anyone who learns the URL could press "완료" on our alerts.
 * Requests older than five minutes are refused so a captured request cannot be replayed.
 */
class VerifySlackSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(SlackClient::enabled(), 404);

        $timestamp = (string) $request->header('X-Slack-Request-Timestamp', '');
        $signature = (string) $request->header('X-Slack-Signature', '');
        abort_unless(ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= 300, 401, 'stale');

        $expected = 'v0='.hash_hmac('sha256', 'v0:'.$timestamp.':'.$request->getContent(), (string) config('services.slack.signing_secret'));
        abort_unless($signature !== '' && hash_equals($expected, $signature), 401, 'bad signature');

        return $next($request);
    }
}
