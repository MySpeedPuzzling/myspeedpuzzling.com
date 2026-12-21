<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Your event is live" (docs/features/live-event-shortcut.md "When it starts"): assets/live_event_when.js gives the
 * same answer as LiveEventWhen.php for every case of the shared table, and the real live_event_pill_controller.js in
 * jsdom counts down, sets its timer for the start second and says Live with the pulsing dot at it - for one event and
 * for the pill of several. One node process, a fake clock, no real waits.
 */
final class LiveEventPillScriptTest extends TestCase
{
    public function testTheBrowserTellsTheTimeLikeTheServer(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/live-event-pill-harness.mjs']);
        $process->mustRun();

        /** @var array{one: array<string, list<mixed>>, many: array<string, list<mixed>>, connected: array<string, mixed>, halfAMinuteLater: array<string, mixed>, aSecondBefore: array<string, mixed>, atTheStart: array<string, mixed>, elsewhere: array<string, mixed>, shownAgain: array<string, mixed>, gone: array<string, mixed>, manyPill: array<string, mixed>} $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        /** @var array{one: list<array{name: string, expect: list<mixed>}>, many: list<array{name: string, expect: list<mixed>}>} $cases */
        $cases = json_decode((string) file_get_contents(__DIR__ . '/fixtures/live-event-when-cases.json'), true, flags: JSON_THROW_ON_ERROR);

        foreach (['one', 'many'] as $group) {
            $expected = [];
            foreach ($cases[$group] as $case) {
                $expected[$case['name']] = $case['expect'];
            }
            self::assertSame($expected, $facts[$group], "the browser twin, {$group}");
        }

        // One time format: the server's own text for that start - the round's zone named for a viewer whose clock differs
        self::assertSame(['title' => 'starts at 18:00 (Czechia Time)'], $facts['elsewhere']);
        self::assertSame(['words' => 'in 25 min', 'dot' => ['is-upcoming'], 'nextTimerMs' => 30000, 'title' => 'starts at 18:00', 'aria' => 'X is on today – in 25 min (starts at 18:00)'], $facts['connected']);
        self::assertSame(['words' => 'in 25 min', 'dot' => ['is-upcoming']], $facts['halfAMinuteLater']);
        // The next timer is set for the start second (+50 ms), not the next 30 s
        self::assertSame(['words' => 'starting', 'dot' => ['is-upcoming'], 'nextTimerMs' => 1050], $facts['aSecondBefore']);
        self::assertSame(['words' => 'Live', 'dot' => ['is-live'], 'aria' => 'X is on today – Live'], $facts['atTheStart']);
        // Shown again after the round ended: told at once, not at the next timer
        self::assertSame(['words' => 'Today', 'dot' => ['is-today'], 'toldAtOnce' => true, 'hidden' => false], $facts['shownAgain']);
        // data-gone-at: the pill goes by itself
        self::assertSame(['hidden' => true], $facts['gone']);
        self::assertSame([
            'connected' => ['label' => '2 events · next in 40 min', 'rows' => ['in 40 min', 'in 6 h']],
            'whenOneStarts' => ['label' => 'Live · 2 events', 'rows' => ['Live', 'in 5 h']],
            // Its row goes, the pill stays for the other (the count is the next page's to say)
            'whenOneIsGone' => ['hidden' => [true, false], 'pillHidden' => false, 'label' => '2 events · next in 4 h'],
        ], $facts['manyPill']);
    }
}
