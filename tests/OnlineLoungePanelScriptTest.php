<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The lounge on the compete page (assets/online/lounge_panel.js, docs/features/online-competitions/venue-parts.md §4)
 * runs under node: tests/online-lounge-panel-harness.mjs - the voice row as the server decided it (refused, speaking,
 * a raised hand and its place, Hands only), a host's mute reflected at the next read, "Hear the talk", the chat as text
 * only (a line whose writer the viewer may not see is not drawn), Hide / Report ("already reported", too many) / Delete,
 * Block (only with the page's token and for a writer with an account, asked first), a refusal that keeps the text,
 * both reads' pacing and resumed(), the non-modal <dialog> Android's Back closes, video down, letting go on unmount.
 * One node process, fake timers.
 */
final class OnlineLoungePanelScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-lounge-panel-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(22, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
