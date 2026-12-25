<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A wrong number in a closed part of the online timing settings opens it, on the round's page and for all dates
 * (online_round_settings_controller.js), as in every organiser form read first and edited on demand
 * (organizer_edit_form_controller.js). "Allow late times" shows its days only while on, "Extra time after the limit" its
 * minutes, a form without a save bar keeps its own Save after a move, and an empty label shows the letter of its place.
 * The real Stimulus in jsdom, tests/online-round-settings-harness.mjs. Every scenario must report "ok".
 */
final class OnlineRoundSettingsScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-round-settings-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(7, $results);

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
