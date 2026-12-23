<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The puzzle page's one Solo · Pair · Team switch keeps the prediction and the times on the same kind
 * (docs/features/insights/estimates.md "One switch"). Runs puzzle_kind_switch_controller.js in jsdom
 * (tests/puzzle-kind-switch-harness.mjs).
 */
final class PuzzleKindSwitchScriptTest extends TestCase
{
    public function testTheTimesFollowTheCardAndARefreshedPageAsksForItsCardAgain(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/puzzle-kind-switch-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        self::assertSame([
            // The tapped button renders the times by itself - a second render would be one too many
            'afterATap' => [],
            'afterATeamWasChosen' => [['changeResultsCategory', 'group']],
            'afterTheSameKind' => [],
            'afterAnotherFrame' => [],
            'afterAFailure' => ['cardKept' => true, 'times' => [['changeResultsCategory', 'group']]],
            'firstRefresh' => ['src' => 'https://msp.test/en/puzzle/p1/estimate-card?tab=team&team=t1', 'quiet' => true],
            'afterTheRefresh' => [],
            'quietAfterwards' => false,
            'reloaded' => 1,
            'reloadedWithoutKinds' => 0,
            'reloadedOnALeftPage' => 0,
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
