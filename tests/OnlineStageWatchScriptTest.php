<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Watch the stage" (docs/features/online-competitions/venue-parts.md §3 "As built: S") run under node + jsdom by
 * tests/online-stage-watch-harness.mjs: the publishers' mirror into the public stage meeting
 * (assets/online/stage_public_room.js - the key's address, the hall's publications sent after the join and every change
 * after it, the smaller camera, refusals and losses asked again, a guest only while standing, the hall untouched) and
 * what the page draws (assets/controllers/online_stage_watch_controller.js - cameras named, a blocked host, a slide,
 * results and clock, the curtains). One node process; every scenario must report "ok".
 */
final class OnlineStageWatchScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-stage-watch-harness.mjs']);
        $process->mustRun();
        self::assertJson($process->getOutput(), $process->getOutput() . $process->getErrorOutput());

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(13, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
