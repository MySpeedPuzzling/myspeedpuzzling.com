<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Your event is live" (docs/features/live-event-shortcut.md "Put away"): the real live_event_pill_controller.js in
 * jsdom - shown unless put away for the event day, × remembers the day, the next event day shows it again. One node
 * process for every scenario.
 */
final class LiveEventPillScriptTest extends TestCase
{
    public function testPutAwayForOneEventDay(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/live-event-pill-harness.mjs']);
        $process->mustRun();

        self::assertSame([
            'shownAtFirst' => true,
            'hiddenAfterTheX' => true,
            'storedKeys' => ['a1:2026-10-14'],
            'shownOnTheNextPageOfTheDay' => false,
            'shownOnTheNextEventDay' => true,
            'shownWithAnotherEventToo' => true,
            'storedAfterTheSecondX' => ['a1:2026-10-14', 'b2:2026-10-14'],
            'storedAfterPruning' => ['a1:2026-10-14', 'a1:2026-10-15'],
            'shownWithBrokenStorage' => true,
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
