<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The live board on the compete page (assets/online/board_panel.js, docs/features/online-competitions/venue-parts.md
 * §2) runs under node: tests/online-board-panel-harness.mjs - the rows in the answer's order, a row whose person the
 * viewer may not see is not drawn and the places around it keep their numbers, a pair or team is one row, the own row
 * (also before the names came), the running screen's last finishers, names set as text, when the board is read (at
 * once, a signal within 0-2 s, never closer than 3 s, every 20 s only without a live stream, nothing once it left the
 * screen) and the "Live results" switch (on by default, off = no reads and no names). One node process, fake timers.
 */
final class OnlineBoardPanelScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-board-panel-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(21, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
