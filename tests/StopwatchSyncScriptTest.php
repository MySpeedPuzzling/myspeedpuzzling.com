<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The player's stopwatch offline and precise (assets/stopwatch_sync.js) run under node by
 * tests/stopwatch-sync-harness.mjs: a tap kept before it is sent, sent in order after a flaky reconnect with its own
 * values, nothing lost behind a failure, a sign-in redirect never counted as sent, backoff, a timeout tried again, a
 * duplicate or stale tap changing nothing, a reload going on from what the phone showed, the switch at the answer's
 * instant, the old queue moved in. Every scenario must report "ok".
 */
final class StopwatchSyncScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/stopwatch-sync-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(17, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
