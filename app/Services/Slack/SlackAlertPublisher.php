<?php

namespace App\Services\Slack;

use App\Models\Site;
use App\Models\SlackAlertMessage;
use App\Models\SlackChannelRoute;
use App\Models\UnifiedAlert;
use Illuminate\Support\Carbon;

/**
 * Renders a unified alert as one Slack message per routed channel and keeps it current.
 * The alert row is the only state; a Slack message is always re-rendered from it.
 */
class SlackAlertPublisher
{
    public const ACTION_ID = 'alert_status';

    private const OPEN = ['unresolved', 'in_progress'];

    public function __construct(private readonly SlackClient $slack) {}

    public function publish(UnifiedAlert $alert): void
    {
        if (! SlackClient::enabled()) {
            return;
        }

        $routed = SlackChannelRoute::query()->get()
            ->filter(fn (SlackChannelRoute $route): bool => $route->accepts($alert))
            ->pluck('slack_channel_id');
        $posted = SlackAlertMessage::query()->where('unified_alert_id', $alert->id)->pluck('slack_channel_id');

        foreach ($routed->merge($posted)->unique() as $channel) {
            $this->publishTo($alert, (string) $channel);
        }
    }

    /** Post once per channel; afterwards only edit that same message when its rendering changes. */
    public function publishTo(UnifiedAlert $alert, string $channel): void
    {
        [$text, $blocks] = $this->render($alert);
        $hash = hash('sha256', json_encode($blocks, JSON_UNESCAPED_UNICODE));
        $message = SlackAlertMessage::query()
            ->where('unified_alert_id', $alert->id)->where('slack_channel_id', $channel)->first();

        if ($message) {
            if (! hash_equals($message->rendered_hash, $hash)) {
                $this->slack->updateMessage($channel, $message->ts, $text, $blocks);
                $message->update(['rendered_hash' => $hash]);
            }

            return;
        }

        // A closed alert is not news: never open a new post for it.
        if (! in_array($alert->status, self::OPEN, true)) {
            return;
        }

        $ts = $this->slack->postMessage($channel, $text, $blocks);
        SlackAlertMessage::query()->create([
            'unified_alert_id' => $alert->id, 'slack_channel_id' => $channel, 'ts' => $ts, 'rendered_hash' => $hash,
        ]);
    }

    /** @return array{0: string, 1: array<int, array<string, mixed>>} */
    public function render(UnifiedAlert $alert): array
    {
        $severity = match ($alert->severity) {
            'critical' => '🔴 긴급',
            'warning' => '🟠 주의',
            default => '⚪ 일반',
        };
        $status = match ($alert->status) {
            'in_progress' => '처리중',
            'completed' => '완료',
            'ignored' => '무시',
            default => '미처리',
        };
        $site = $alert->site_id ? Site::query()->whereKey($alert->site_id)->value('name') : null;

        $blocks = [
            ['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => mb_strimwidth((string) $alert->title, 0, 148, '…'), 'emoji' => true]],
            ['type' => 'section', 'fields' => [
                ['type' => 'mrkdwn', 'text' => "*현장*\n".$this->escape($site ?: '전체')],
                ['type' => 'mrkdwn', 'text' => "*중요도 · 상태*\n{$severity} · {$status}"],
            ]],
        ];
        if (filled($alert->content)) {
            $blocks[] = ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => mb_strimwidth($this->escape((string) $alert->content), 0, 2900, '…')]];
        }

        $buttons = [];
        if (in_array($alert->status, self::OPEN, true)) {
            if ($alert->status === 'unresolved') {
                $buttons[] = $this->button('처리중', $alert, 'in_progress');
            }
            $buttons[] = $this->button('완료', $alert, 'completed', 'primary');
            $buttons[] = $this->button('무시', $alert, 'ignored');
        }
        if (filled($alert->action_url) && filled(config('app.url'))) {
            $url = str_starts_with((string) $alert->action_url, 'http') ? $alert->action_url : rtrim((string) config('app.url'), '/').'/'.ltrim((string) $alert->action_url, '/');
            $buttons[] = ['type' => 'button', 'action_id' => 'open_erp', 'text' => ['type' => 'plain_text', 'text' => 'ERP에서 열기'], 'url' => $url];
        }
        if ($buttons !== []) {
            $blocks[] = ['type' => 'actions', 'block_id' => 'alert_actions', 'elements' => $buttons];
        }

        $context = [$alert->alert_code.' · '.($alert->source_module ?: '-')];
        $change = $alert->metadata['last_status_change'] ?? null;
        if (is_array($change) && isset($change['user_name'], $change['at'])) {
            $when = Carbon::parse($change['at'])->setTimezone(config('app.timezone'))->format('m/d H:i');
            $context[] = ($alert->status === 'completed' ? '✔ ' : '').$status.' — '.$this->escape((string) $change['user_name']).", {$when}"
                .(($change['via'] ?? '') === 'slack' ? ' (Slack)' : ' (ERP)');
        }
        $blocks[] = ['type' => 'context', 'elements' => [['type' => 'mrkdwn', 'text' => implode('  |  ', $context)]]];

        return ["[{$status}] ".$alert->title, $blocks];
    }

    /** @return array<string, mixed> */
    private function button(string $label, UnifiedAlert $alert, string $status, ?string $style = null): array
    {
        return array_filter([
            'type' => 'button',
            'action_id' => self::ACTION_ID.'_'.$status,
            'text' => ['type' => 'plain_text', 'text' => $label],
            'value' => $alert->id.':'.$status,
            'style' => $style,
        ]);
    }

    private function escape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }
}
