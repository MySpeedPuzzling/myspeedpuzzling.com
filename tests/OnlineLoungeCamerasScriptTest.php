<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A lounge camera that goes and comes back (docs/features/online-competitions/venue-parts.md §4 "As built: F2"): the panel,
 * the video runtime, people.js and the RealtimeKit adapter together under node -
 * tests/online-lounge-cameras-harness.mjs. Somebody whose camera lapsed and who is back with the round's puzzle camera is
 * never shown by an answer from before - in the lounge, the spotlight, the Puzzle wall and on the strip -, back within the
 * lapse time the camera returns by itself. One node process, a clock moved by hand.
 */
final class OnlineLoungeCamerasScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-lounge-cameras-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(22, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
