<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The compete page as a whole (assets/controllers/compete_controller.js in jsdom, its live video on - only the network, the
 * video room and the clock are fakes): who is on the strip of "other participants" when another round of the event starts,
 * also when the page can not learn of it (docs/features/online-competitions/venue-parts.md §4 "As built: F2"). Runs under
 * node by tests/online-compete-page-harness.mjs; every scenario must report "ok".
 */
final class OnlineCompetePageScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-compete-page-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(5, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
