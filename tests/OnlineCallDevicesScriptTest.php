<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Choose camera and microphone (docs/features/online-competitions/venue-parts.md §3 "As built: choose camera and
 * microphone"), with fake devices: the lists and their names (front / back cameras of the apps, "System default (…)"),
 * the memory per browser and its fallback, the speaker only where it can be chosen, HostPublisher.useDevice() keeping
 * the publication and the mute (a phone's one camera at a time), the meter's own clone, "You're muted" after 1.5 s and
 * the bar's ▾ menu in jsdom (unplugged → the default + a notice). tests/online-call-devices-harness.mjs, one node
 * process; every scenario must report "ok". The switch against the real RealtimeKit adapter:
 * OnlineRealtimeKitScriptTest.
 */
final class OnlineCallDevicesScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-call-devices-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(33, count($results), 'all 33 scenarios ran');

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
