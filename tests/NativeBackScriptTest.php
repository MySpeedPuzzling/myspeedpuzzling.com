<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The Back in the apps' bar and the iPhone's swipe close what lies open over the page before they leave it
 * (assets/controllers/native_leave_guard_controller.js, assets/open_overlays.js; docs/features/mobile-apps/native-chrome.md
 * "Back closes what is open") - tests/native-back-harness.mjs. Android's system Back: ViewerLockScriptTest.
 */
final class NativeBackScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/native-back-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(24, $results);

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }

    public function testEveryPageOfTheAppsHasItExceptThoseOfOnlineEvents(): void
    {
        self::assertMatchesRegularExpression(
            "~\{% if native_bridge_component\('leave-guard'\) and not links_as_before %\}\s*<div hidden data-controller=\"native-leave-guard\" data-native-leave-guard-windows-value=\"true\"></div>~",
            (string) file_get_contents(__DIR__ . '/../templates/base.html.twig'),
        );
    }
}
