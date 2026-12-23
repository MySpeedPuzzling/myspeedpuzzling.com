<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The online venue's door scripts (docs/features/online-competitions/venue.md §3 "As built: the door") - a preset paints
 * the switches, a switch picks the preset it equals or Custom, "Same as the venue" leaves them
 * (assets/controllers/venue_door_controller.js), and the check-in's two steps - the name, then the server's "Who is your
 * partner?" and its Back (online_venue_form_controller.js, venue.md "As built: A1"), the robot check running out and the
 * guest's folded form (turnstile_controller.js, venue_guest_door_controller.js, a stand-in widget), "Is this you?" for a
 * signed-in player - real Stimulus in jsdom, tests/venue-door-harness.mjs, one node process. Every
 * scenario must report "ok". The server's side: VenueDoorPolicy::fromForm() in OnlineVenueDoorPagesTest.
 */
final class VenueDoorScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/venue-door-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(11, $results);

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
