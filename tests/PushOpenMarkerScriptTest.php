<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The push open marker's clean-up (assets/push_open_marker.js, docs/features/mobile-apps/push-notifications.md "Opens")
 * run under node by tests/push-open-marker-harness.mjs: the `?pushed=` marker leaves the address once the page loaded,
 * every other parameter, the fragment and Turbo's history state stay.
 */
final class PushOpenMarkerScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/push-open-marker-harness.mjs']);
        $process->mustRun();

        /** @var array{scenarios: array<string, string>} $output */
        $output = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(5, count($output['scenarios']));

        foreach ($output['scenarios'] as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
