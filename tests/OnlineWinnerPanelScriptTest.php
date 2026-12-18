<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The winner's card on the compete page (assets/online/winner_panel.js, docs/features/online-competitions/venue-parts.md
 * §6) runs under node: tests/online-winner-panel-harness.mjs - nothing without a win, the card with the prizes left,
 * the turn of earlier winners in plural, "A giveaway by {organisation}" filled, one request per choice, `gone` and a lost
 * connection said with the buttons kept, the organiser's preview never choosing, typed text as text, the paced reads,
 * the Apple sentence only from the texts, the screens it stands on. One node process, fake timers.
 */
final class OnlineWinnerPanelScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-winner-panel-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(10, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
