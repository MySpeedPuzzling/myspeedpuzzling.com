<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "146 of 150 ready" on the Round Stopwatch of a round with online timing (online_ready_controller.js,
 * tests/online-ready-harness.mjs): the line always says something (the start button below it
 * never moves), never an old number, and nobody asks after the start or a refusal.
 */
final class OnlineReadyScriptTest extends TestCase
{
    public function testTheLineCountsWhoIsReadyBeforeTheStart(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-ready-harness.mjs']);
        $process->mustRun();

        self::assertSame([
            'firstPaint' => ['text' => 'Checking', 'missing' => false, 'asked' => 0],
            'opened' => ['text' => '146 of 150 ready', 'missing' => true, 'asked' => 1],
            'everybody' => ['text' => '150 of 150 ready', 'missing' => false, 'asked' => 2],
            'offline' => ['text' => 'Can\'t see', 'missing' => false, 'asked' => 3],
            'serverError' => ['text' => 'Can\'t see', 'missing' => false, 'asked' => 4],
            'back' => ['text' => '147 of 150 ready', 'missing' => true, 'asked' => 5],
            'nobodyEntered' => ['text' => 'Nobody', 'missing' => false, 'asked' => 6],
            'somebodyEntered' => ['text' => '0 of 2 ready', 'missing' => true, 'asked' => 7],
            'started' => ['text' => '0 of 2 ready', 'missing' => true, 'asked' => 7],
            // The pairs to confirm: an answer without the number (a solo round) and no answer change nothing
            'pairs' => ['three' => '3 pairs to confirm', 'offline' => '3 pairs to confirm', 'one' => '1 pair to confirm', 'none' => null, 'soloRound' => null],
            'refused' => ['text' => 'Can\'t see', 'missing' => false, 'asked' => 13],
            'stillAsking' => false,
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
