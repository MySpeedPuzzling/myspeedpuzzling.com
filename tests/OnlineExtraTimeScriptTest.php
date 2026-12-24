<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The extra time on the puzzler's phone (docs/features/online-competitions/extra-time.md) runs under node, the page on
 * its real markup: tests/online-extra-time-harness.mjs - the view at and after the limit, keeping going, "I have not
 * finished" and its way back, the beep and the alarm, and a round without extra time unchanged.
 */
final class OnlineExtraTimeScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-extra-time-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertGreaterThanOrEqual(3, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
