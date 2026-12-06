<?php

namespace App\Services\Slack;

/** The archive lease assumes that the queue worker can enforce its 600-second timeout. */
class SlackWorkerRuntime
{
    public function supportsTimeouts(): bool
    {
        return extension_loaded('pcntl') && function_exists('pcntl_alarm')
            && function_exists('pcntl_async_signals') && function_exists('pcntl_signal');
    }
}
