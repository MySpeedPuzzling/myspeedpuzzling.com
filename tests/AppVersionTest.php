<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Both apps carry one version number, the newest one of their changelog - docs/features/mobile-apps/releasing.md
 * "Versions and changelog".
 */
final class AppVersionTest extends TestCase
{
    public function testBothAppsCarryTheNewestVersionOfTheChangelog(): void
    {
        $changelog = $this->firstMatch('docs/features/mobile-apps/CHANGELOG.md', '/^## (\d+\.\d+\.\d+) - \S/m');

        self::assertSame($changelog, $this->firstMatch('ios/project.yml', '/^\s+MARKETING_VERSION: "([^"]+)"$/m'), 'iOS: MARKETING_VERSION in ios/project.yml');
        self::assertSame($changelog, $this->firstMatch('android/app/build.gradle.kts', '/versionName = .*\?: "([^"]+)"/'), 'Android: versionName in android/app/build.gradle.kts');
    }

    private function firstMatch(string $file, string $pattern): string
    {
        $content = file_get_contents(__DIR__ . '/../' . $file);
        self::assertIsString($content);
        self::assertSame(1, preg_match($pattern, $content, $matches), sprintf('No version found in %s', $file));

        return $matches[1];
    }
}
