<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "146 of 150 ready" on the Round Stopwatch of a round with online timing (online_ready_controller.js,
 * tests/online-ready-harness.mjs): a number or nothing at all, and nobody asks after the start or a refusal.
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
            'opened' => ['text' => '146 of 150 ready', 'missing' => true, 'asked' => 1],
            'everybody' => ['text' => '150 of 150 ready', 'missing' => false, 'asked' => 2],
            'offline' => ['text' => null, 'missing' => false, 'asked' => 3],
            'serverError' => ['text' => null, 'missing' => false, 'asked' => 4],
            'back' => ['text' => '147 of 150 ready', 'missing' => true, 'asked' => 5],
            'nobodyEntered' => ['text' => null, 'missing' => false, 'asked' => 6],
            'started' => ['text' => null, 'missing' => false, 'asked' => 6],
            'refused' => ['text' => null, 'missing' => false, 'asked' => 7],
            'stillAsking' => false,
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
