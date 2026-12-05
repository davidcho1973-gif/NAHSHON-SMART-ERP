<?php

namespace App\Support;

final class BuildVersion
{
    /** Read the build artifact without bootstrapping any business-data query. */
    public static function read(): array
    {
        $path = public_path('build/version.json');
        $version = is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($version) ? $version : [];
    }

    /** An explicit allowlist keeps new build metadata private by default. */
    public static function publicSnapshot(): array
    {
        $version = self::read();
        $commit = is_string($version['commit'] ?? null) ? $version['commit'] : null;

        return [
            'commit' => $commit,
            'commit_short' => $commit !== null ? substr($commit, 0, 7) : null,
            'built_at' => is_string($version['built_at'] ?? null) ? $version['built_at'] : null,
            'checked_at' => now()->toIso8601String(),
            'diagnostics' => ['restricted' => true, 'path' => '/system/diagnostics'],
        ];
    }
}
