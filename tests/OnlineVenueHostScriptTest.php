<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A host answering check-ins (assets/controllers/online_venue_live_controller.js, docs/features/online-competitions/
 * venue.md §3) in jsdom (tests/online-venue-host-harness.mjs): a double tap answers one person, never the next one who
 * moved up; quick answers to different people all arrive; the list stands still while the host works in it.
 */
final class OnlineVenueHostScriptTest extends TestCase
{
    public function testNothingMovesUnderAHostsFinger(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-venue-host-harness.mjs']);
        $process->mustRun();

        /** @var array{doubleTaps: array<string, string>, doubleNo: string, fast: string, fastRows: list<string>, afterQuiet: list<string>, whileWorking: list<string>, afterWork: list<string>, refused: list<string>, undo: string, question: list<mixed>, readsAfterTheStart: int, reads: int, errors: list<string>} $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame([], $facts['errors']);

        // latency of the server / pause between two taps on the same place
        foreach ($facts['doubleTaps'] as $case => $told) {
            self::assertSame('yes Sophia', $told, $case);
        }

        self::assertSame('no Sophia', $facts['doubleNo']);

        // 300 ms apart while the server takes 700 ms: ten answers, every row in its place
        self::assertSame('yes A, yes B, yes C, yes D, yes E, yes F, yes G, yes H, yes I, yes J', $facts['fast']);
        self::assertSame(array_map(static fn (string $name): string => $name . ' is in', range('A', 'J')), $facts['fastRows']);
        self::assertSame([], $facts['afterQuiet']);

        // Ethan was answered by another host, Nora is new: both only once this host pauses
        self::assertSame(['Sophia is in', 'Ethan', 'Jack'], $facts['whileWorking']);
        self::assertSame(['Jack', 'Nora'], $facts['afterWork']);

        self::assertSame(['Somebody here has that name already.', 'Ethan'], $facts['refused']);
        self::assertSame('yes Sophia, undo Sophia', $facts['undo']);

        $question = 'Together? Finished already, in 48:12.';
        self::assertSame([
            $question,
            // The second half of a double tap
            $question, 'yes Paired',
            null, 'Paired, Ethan', 0,
            null, 'yes Paired, yes Paired, yes Paired row:finished', 'Paired is in, Ethan',
        ], $facts['question']);

        self::assertSame(1, $facts['readsAfterTheStart']);
        self::assertLessThanOrEqual(4, $facts['reads'], 'Once, not again and again');
    }
}
