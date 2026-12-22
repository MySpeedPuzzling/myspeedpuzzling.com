<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The RealtimeKit adapter and the provider switch (assets/online/realtimekit_session.js, assets/online/live_session.js,
 * docs/features/online-competitions/venue.md §2.4) run under node by tests/online-realtimekit-harness.mjs against a
 * fake @cloudflare/realtimekit whose behaviour follows what was measured against the real service (venue.md §2.1):
 * MANUAL mode, clones of the page's tracks, subscriptions that follow a person across new peer ids, voices nobody may
 * hear neither shown nor played, people our server does not name (blocked ones), layer hints, connection states - and what the SDK throws at or
 * refuses: nothing half published, no microphone left open, a clone that lets the lens go before camera.js opens another. Every scenario must report "ok".
 */
final class OnlineRealtimeKitScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-realtimekit-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(54, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
