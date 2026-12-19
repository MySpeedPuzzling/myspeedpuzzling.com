<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A league's points editor (docs/features/leagues/moving-divisions.md Part 2): the boxes write the plain fields back, a
 * row per division, a pasted spreadsheet row, "Later places", "+ place", a place left empty kept where it is - assets/controllers/league_points_controller.js
 * (real Stimulus, jsdom) run by tests/league-points-editor-harness.mjs. Every scenario must report "ok".
 */
final class LeaguePointsEditorScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/league-points-editor-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(9, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
