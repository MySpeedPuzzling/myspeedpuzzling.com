<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * What the apps' JavaScript error beacon reported in December 2026 (docs/features/mobile-apps/native-chrome.md "JS error
 * beacon"): the barcode decoder's scripts run once and in order (assets/zbar_scripts.js), zoom on a photo still loading or
 * failed (assets/viewer_zoom.js), a window closing as its page goes (assets/left_page_release.js), a live component that
 * is late or gone (assets/live_component_ready.js), the comparison table without its header strip. Run under node by
 * tests/app-js-errors-harness.mjs, with the real polyfill and the real zoom plugin.
 */
final class AppJsErrorsScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/app-js-errors-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(10, $results);

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
