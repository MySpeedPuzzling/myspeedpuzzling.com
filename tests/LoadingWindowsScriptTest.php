<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A player's card and the line-up sheet while they load (tests/loading-windows-harness.mjs, DESIGN.md "The Loading Rule"):
 * grey shapes from the start, an error stays in the window ("Try again" there is loading_place_controller.js) and only an
 * answer from elsewhere (signed out meanwhile, the comparison) is a visit.
 */
final class LoadingWindowsScriptTest extends TestCase
{
    public function testTheShapesStandAtOnceAndAnErrorStaysInTheWindow(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/loading-windows-harness.mjs']);
        $process->mustRun();

        $waiting = ['shapes', '/card/anna', 'loading-place'];

        self::assertSame([
            'card' => [$waiting, $waiting, $waiting, null, null],
            'visits' => ['elsewhere', 'error'],
            'tier' => ['shapes of the tier', '/card/tier', 'loading-place'],
            'sheet' => [
                ['shapes', '/line-ups', 0],
                // After a failure the words never stay while it loads again
                ['shapes', '/line-ups', 0],
                // The same list again keeps its rows
                ['Anna and Tom', '/line-ups', 1],
            ],
            'rowsStay' => true,
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
