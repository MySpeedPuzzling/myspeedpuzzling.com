<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The Broadcast's pure parts in the browser (venue-parts.md §3 "As built: B") run under node:
 * tests/online-broadcast-harness.mjs - the overlays (assets/online/broadcast_overlays.js: which are on, the clock's
 * words, the results strip, a layer that fills only what changed) and the program's rules
 * (assets/online/broadcast_program.js: a commentator seat placed like a host's camera, the speaker's name). One node
 * process, no waits.
 */
final class OnlineBroadcastScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-broadcast-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(6, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
