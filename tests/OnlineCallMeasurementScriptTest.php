<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The counting of the call's measuring page (assets/online/call_measurement.js and call_measurement_peers.js) run under node by
 * tests/online-call-measurement-harness.mjs: the steps, pictures per second over changing connections, late and missed
 * pictures, what a browser does not tell, a reload in the middle, the computer's page without a click, a finished
 * run that stays out of the way, two tabs,
 * a result on its way to our server (call_measurement_outbox.js). Every scenario must report "ok".
 */
final class OnlineCallMeasurementScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-call-measurement-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(33, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
