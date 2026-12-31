<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The names of a stopwatch's people stand on at most two lines, and who does not fit is counted: no name is cut
 * (assets/controllers/names_fit_controller.js)
 */
final class NamesFitScriptTest extends TestCase
{
    public function testTheLongestTextThatFitsOnTwoLinesIsShown(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $all = 'With Eva Sommer, Tom Berger and Ida Lind'; // 40 letters
        $two = 'With Eva Sommer, Tom Berger and 1 more'; // 38
        $one = 'With Eva Sommer and 2 more'; // 26
        $process = new Process([$node, __DIR__ . '/names-fit-harness.mjs']);
        // Two lines hold 40, 38, 30 and 16 letters, nothing in a closed fold (what stood there stays), and 40 again
        $process->setInput(json_encode(['texts' => [$all, $two, $one], 'widths' => [20, 19, 15, 8, 0, 20]], JSON_THROW_ON_ERROR));
        $process->mustRun();

        self::assertSame([$all, $two, $one, $one, $one, $all], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
