<?php

namespace App\Services\Slack;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Thin Slack Web API wrapper. Every call needs the bot token; nothing here holds state. */
class SlackClient
{
    public static function enabled(): bool
    {
        return filled(config('services.slack.notifications.bot_user_oauth_token'))
            && filled(config('services.slack.signing_secret'));
    }

    /** @return array<string, mixed> */
    public function call(string $method, array $payload, bool $form = false): array
    {
        // Slack read methods (users.info) only take form/query arguments; write methods take JSON.
        $request = Http::withToken((string) config('services.slack.notifications.bot_user_oauth_token'))->acceptJson();
        $response = ($form ? $request->asForm() : $request->asJson())
            ->timeout(10)
            ->retry(2, 1000, fn ($e, $request) => ($e->response?->status() ?? 0) === 429, throw: false)
            ->post('https://slack.com/api/'.$method, $payload);

        $body = $response->json() ?? [];
        if (! $response->successful() || ($body['ok'] ?? false) !== true) {
            throw new RuntimeException('Slack '.$method.' failed: '.($body['error'] ?? 'http_'.$response->status()));
        }

        return $body;
    }

    public function postMessage(string $channel, string $text, array $blocks): string
    {
        return (string) $this->call('chat.postMessage', ['channel' => $channel, 'text' => $text, 'blocks' => $blocks, 'unfurl_links' => false])['ts'];
    }

    public function updateMessage(string $channel, string $ts, string $text, array $blocks): void
    {
        $this->call('chat.update', ['channel' => $channel, 'ts' => $ts, 'text' => $text, 'blocks' => $blocks]);
    }

    public function postEphemeral(string $channel, string $user, string $text): void
    {
        $this->call('chat.postEphemeral', ['channel' => $channel, 'user' => $user, 'text' => $text]);
    }

    public function userEmail(string $slackUserId): ?string
    {
        $email = $this->call('users.info', ['user' => $slackUserId], form: true)['user']['profile']['email'] ?? null;

        return is_string($email) && $email !== '' ? strtolower($email) : null;
    }
}
