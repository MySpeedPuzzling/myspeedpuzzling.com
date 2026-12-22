<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The host stays on air (docs/features/online-competitions/venue-parts.md §3 "As built: the host stays on air"): no
 * click takes a host off air without asking - the real Turbo in jsdom with assets/online/on_air_guard.js (a link, a form,
 * a closing tab, the own links in a new tab, the apps' Back and `_blank` links) - and the pure parts around it: away on a
 * hidden phone and back (host_away.js), the "Go back on air" memory, the connection's quality, the call's keys and the
 * page's own question. tests/online-on-air-guard-harness.mjs, one node process; every scenario must report "ok".
 */
final class OnlineOnAirGuardScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-on-air-guard-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(17, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
