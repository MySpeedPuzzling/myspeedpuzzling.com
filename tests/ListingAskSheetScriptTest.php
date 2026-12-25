<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** An eleventh puzzle offered in exchange is taken back, and the window says why. */
final class ListingAskSheetScriptTest extends TestCase
{
    public function testATickTooManyIsTakenBackAndTheWordsSayWhy(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/listing-ask-sheet-harness.mjs']);
        $process->mustRun();

        self::assertSame([
            'ten' => ['ticked' => 10, 'said' => [], 'shown' => 0],
            'eleventh' => ['ticked' => 10, 'said' => ['anna'], 'shown' => 1],
            // The limit is per seller: the other list neither says it nor takes the words away
            'anotherSeller' => ['ticked' => 10, 'said' => ['anna'], 'shown' => 1],
            'oneTakenOut' => ['ticked' => 9, 'said' => [], 'shown' => 1],
            'tenAgain' => ['ticked' => 10, 'said' => [], 'shown' => 1],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
