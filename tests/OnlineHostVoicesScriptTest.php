<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Who hears whom in the hall of an online event (docs/features/online-competitions/venue-parts.md §3 "Whose microphone is
 * heard") runs under node: tests/online-host-voices-harness.mjs - the table of every speaker (a stage host on and off air,
 * push-to-talk, a lounge voice, nobody) against every listener (solving with "Hear the talk" off and on, finished, waiting,
 * before the server's first answer), and one host with the stage and the control room open at once. One node process, no waits.
 */
final class OnlineHostVoicesScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-host-voices-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(14, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
