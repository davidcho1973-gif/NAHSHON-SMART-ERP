<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * 아이콘 스타일은 partials/phosphor-icons 한 곳에서, 고정된 버전으로만 넣는다.
 *
 * 2026-12-03: 8개 화면이 버전 없는 unpkg 스크립트를 각자 넣고 있었다. 배포 없이도
 * 아이콘이 바뀔 수 있었고, 렌더를 막는 스크립트가 쓰지도 않는 굵기 5종을 더 받았다.
 */
class PhosphorIconsTest extends TestCase
{
    public function test_icons_come_only_from_the_shared_pinned_partial(): void
    {
        $partial = 'partials/phosphor-icons.blade.php';
        $offenders = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));
        foreach ($files as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', str_replace(resource_path('views').DIRECTORY_SEPARATOR, '', $file->getPathname()));
            $body = (string) file_get_contents($file->getPathname());

            if ($relative !== $partial && preg_match('/@phosphor-icons\/web/', $body)) {
                $offenders[] = $relative;
            }
        }

        $this->assertSame([], $offenders, '아이콘은 @include(\'partials.phosphor-icons\') 로만 넣으세요.');

        $shared = (string) file_get_contents(resource_path('views/'.$partial));
        $this->assertMatchesRegularExpression('/@phosphor-icons\/web@\d+\.\d+\.\d+\//', $shared, '아이콘 버전이 고정돼 있지 않습니다.');
        $this->assertStringNotContainsString('unpkg.com', $shared);
    }
}
