<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Add my result to my profile" on the compete page (assets/online/profile_panel.js, docs/features/online-competitions/
 * venue-parts.md §1 "As built: B") runs under node: tests/online-profile-panel-harness.mjs - the Get ready switch (on by
 * default, stored once at "I'm ready", an answer kept), a guest's sentence, the window after Done (first try never
 * preselected, the photo with Remove, a burst's frame sliced once), the reads while the result is on its way, never in a
 * preview. One node process, fake timers.
 */
final class OnlineProfilePanelScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-profile-panel-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(8, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
