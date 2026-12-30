<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The ticks of "Your official times" (assets/controllers/own_times_together_controller.js, real Stimulus) in jsdom
 * (tests/own-times-together-harness.mjs): four rows, at most three at once. What the server does with them is
 * OfficialTimesSavedTogetherTest's.
 */
final class OwnTimesTogetherScriptTest extends TestCase
{
    public function testTheButtonCountsAndTheTicksStayAsThePlayerLeftThem(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/own-times-together-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        $facts = static fn (string $ticked, string $off, string $first, bool|string $all, string $button): array => ['ticked' => $ticked, 'off' => $off, 'first' => $first, 'all' => $all, 'buttons' => [$button, $button]];

        self::assertSame([
            'opened' => $facts('abc', 'd', '', false, 'three'),
            'oneTakenAway' => $facts('ac', '', '', false, 'two'),
            'allFirstTries' => $facts('ac', '', 'ac', true, 'two'),
            'oneMoreIsAFirstTryToo' => $facts('acd', 'b', 'acd', true, 'three'),
            'oneWasNot' => $facts('acd', 'b', 'cd', false, 'three'),
            'cameBack' => $facts('acd', 'b', 'cd', false, 'three'),
            'nothing' => $facts('', '', 'cd', 'off', 'none off'),
            'sent' => $facts('a', '', 'cd', false, 'one off'),
            'noAnswerCame' => $facts('a', '', 'cd', false, 'one'),
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
