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
        self::assertEveryScenarioPasses('online-profile-panel-harness.mjs', 10);
    }

    /**
     * The player card (assets/online/player_card.js) and the board's names that open it - its own harness
     */
    public function testEveryScenarioOfThePlayerCardHarnessPasses(): void
    {
        self::assertEveryScenarioPasses('online-player-card-harness.mjs', 5);
    }

    private static function assertEveryScenarioPasses(string $harness, int $atLeast): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/' . $harness]);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual($atLeast, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
