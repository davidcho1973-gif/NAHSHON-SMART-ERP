<?php

namespace App\Services\Push;

/** Browser endpoints are untrusted input, not general-purpose callback URLs. */
final class PushEndpoint
{
    public static function isAllowed(string $endpoint): bool
    {
        if (strlen($endpoint) > 1000 || preg_match('/[\x00-\x20\x7f\\\\]/', $endpoint)
            || filter_var($endpoint, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($endpoint);
        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || array_key_exists('user', $parts)
            || array_key_exists('pass', $parts) || array_key_exists('port', $parts)
            || array_key_exists('fragment', $parts)) {
            return false;
        }

        $host = strtolower($parts['host'] ?? '');
        if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return false;
        }

        // Fixed providers avoid DNS lookups/rebinding of arbitrary subscriber-controlled hosts.
        // Apple and WNS officially require variable subdomains beneath these exact domains.
        return in_array($host, ['fcm.googleapis.com', 'updates.push.services.mozilla.com'], true)
            || str_ends_with($host, '.push.apple.com')
            || str_ends_with($host, '.notify.windows.com');
    }
}
