<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The compete page's panel seam (docs/features/online-competitions/venue-parts.md §0) runs under node by
 * tests/online-panels-harness.mjs: assets/online/panels.js - a panel mounts only on the screens it names, mount →
 * update → unmount in that order (leaving panels first, no second mount between screens that allow it, updates on a
 * change only), an async mount() (shown and updated only once resolved, cleaned up when the screen let it go meanwhile,
 * one at a time), a panel that throws or rejects is reported and stops neither the others nor the page, unmount on a
 * screen change and when the page goes, stream messages to the mounted panels, what register() refuses, and a panel's
 * own texts before the page's (the test-only tests/fixtures/compete-panels/example_panel.js). Every scenario must
 * report "ok".
 */
final class OnlinePanelsScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-panels-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(17, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
