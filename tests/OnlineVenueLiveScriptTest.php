<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The online venue's live pages (assets/online_venue_live.js, docs/features/online-competitions/venue.md §3) run under
 * node by tests/online-venue-live-harness.mjs with fake timers and a fake stream: a signal asks, polling asks behind
 * the stream, a hidden page waits, an answer that moves on stops everything, a swapped list keeps the host's ticks, and
 * nothing moves under a host's finger: the list waits until it is left alone, a button that appeared or moved a moment ago
 * takes no tap - in the hosts' moderation and messages lists too, where a button that stood still through a redraw
 * keeps taking clicks (formControlKeyOf) and a swallowed tap is told to the page,
 * and to the host. Every scenario must report "ok".
 */
final class OnlineVenueLiveScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-venue-live-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(19, $results);

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
