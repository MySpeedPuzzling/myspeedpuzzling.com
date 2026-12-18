<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Your time-lapse is ready" on the compete page (assets/online/timelapse_video_panel.js, docs/features/online-competitions/
 * venue.md §5 "As built: G, pull request 2") runs under node: tests/online-timelapse-video-harness.mjs - who gets the
 * panel, when it reads (at once, every POLL_MS while the video is made, never after ready/failed nor past POLL_FOR_MS),
 * the player with fresh links once, the owner's download and the share switch. One node process, fake timers.
 */
final class OnlineTimelapseVideoPanelScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-timelapse-video-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(9, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
