<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Small scripts of the wizards - "Add the next dates" never creates a list its answers no longer describe
 * (assets/controllers/stale_preview_controller.js), a day in the past is said (past_day_controller.js), Back and Continue
 * have a ground only while they float over the content (wizard_bar_controller.js), and the Puzzles grid names the automatic
 * reveal time only under a round revealed automatically (event_wizard_puzzles_controller.js) - real Stimulus in jsdom,
 * tests/wizard-small-scripts-harness.mjs. Every scenario must report "ok".
 */
final class WizardSmallScriptsTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/wizard-small-scripts-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(6, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
