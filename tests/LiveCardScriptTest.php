<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The stopwatch on the apps' lock screen (assets/live_card.js, native_live_card_controller.js, docs/features/mobile-apps/lock-screen.md)
 * with the real stopwatch page under node by tests/live-card-harness.mjs. What matters most: an app that throws, never answers
 * or is offline changes nothing about a tap's time, the outbox or the digits; a tap the app noted goes the way of a finger,
 * once, never an old one and never for somebody else's stopwatch.
 */
final class LiveCardScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/live-card-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(28, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
