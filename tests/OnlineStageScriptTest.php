<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The online venue's stage in the browser (docs/features/online-competitions/venue-parts.md §3) runs under node:
 * tests/online-stage-harness.mjs - the pure layout (assets/online/stage_layout.js, "Keep the door open" rule 3) for every
 * scene, a blocked host, a venue camera, video down and Off air; the compete page's panel (assets/online/stage_panel.js):
 * its reads and their pace, what it draws and hands the page's video, the results, a filming-only device, letting go;
 * the hosts' publisher (assets/online/host_publisher.js: camera + microphone, muted, a new session, the screen);
 * and its look in compete.scss (page tokens, AA in light and dark, text wraps). One node process, fake timers. The
 * page's video side of the stage is a scenario of tests/online-compete-video-harness.mjs.
 */
final class OnlineStageScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-stage-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(22, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
