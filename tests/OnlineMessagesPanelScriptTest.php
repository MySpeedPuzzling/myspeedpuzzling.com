<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The messages on the compete page (assets/online/messages_panel.js, docs/features/online-competitions/venue-parts.md
 * §2) run under node: tests/online-messages-panel-harness.mjs - a host's message over the top with a sound until OK, OK
 * kept per device (a reload shows only what was not answered), a device that only films while another device of the
 * entry has the sound stays quiet, typed text set as text, `after=` paging and a new round read from its start, the
 * pacing (a signal spread over 0-2 s, never closer than 3 s, every 20 s only without a live stream), the link to the
 * hosts (where it shows, never in a preview, the tap's moment and round time), the outbox through a lost connection and
 * a refusal dropped. One node process, fake timers.
 */
final class OnlineMessagesPanelScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-messages-panel-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(9, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
