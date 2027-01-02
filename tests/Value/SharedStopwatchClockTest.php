<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\SharedStopwatchClock;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use SpeedPuzzling\Web\Value\StopwatchTap;
use SpeedPuzzling\Web\Value\StopwatchTapAction;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * One clock on several phones: which taps count. tests/stopwatch-same-clock.json has the cases of docs/features/stopwatch.md "The same
 * clock" and sixty random games, played with the rule as it was written down before there was any code. The server's rule and the
 * script's (by tests/stopwatch-same-clock-harness.mjs) have to say the same about each of them
 */
final class SharedStopwatchClockTest extends TestCase
{
    public function testTheServerDecidesAsWrittenDown(): void
    {
        $outcomes = [];

        foreach (self::cases() as $name => $steps) {
            $clock = new SharedStopwatchClock();

            foreach ($steps as $number => $step) {
                $outcome = $clock->hear(new StopwatchTap(
                    Uuid::fromString($step['tap']['id']),
                    $step['tap']['on'] === null ? null : Uuid::fromString($step['tap']['on']),
                    StopwatchTapAction::from($step['tap']['action']),
                    $step['tap']['atMs'],
                    $step['tap']['shownTotalMs'] ?? null,
                ), $step['nowMs']);

                self::assertSame([$step['outcome'], $step['status'], $step['laps']], [$outcome->value, $clock->status->value, $clock->laps], "{$name}, tap {$number}");
                $outcomes[$outcome->value] = true;
            }
        }

        self::assertCount(4, $outcomes, 'every answer is among them');
    }

    public function testASavedClockHearsNothingAnyMore(): void
    {
        $id = Uuid::uuid7();
        $clock = new SharedStopwatchClock(StopwatchStatus::Finished, [[1_000, 2_000]], $id);

        foreach ([$id, Uuid::uuid7()] as $tap) {
            self::assertFalse($clock->hear(new StopwatchTap($tap, $id, StopwatchTapAction::Continue, 3_000), 4_000)->hasChangedTheClock());
        }

        self::assertSame([[1_000, 2_000]], $clock->laps);
    }

    public function testThePhoneShowsTheSameBeforeItHasHeard(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, dirname(__DIR__) . '/stopwatch-same-clock-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThan(count(self::cases()), count($results));
        self::assertSame([], array_filter($results, static fn (string $result): bool => $result !== 'ok'));
    }

    /**
     * @return array<string, list<array{tap: array{id: string, on: null|string, action: string, atMs: int, shownTotalMs?: int}, nowMs: int, outcome: string, status: string, laps: list<array{int, null|int}>}>>
     */
    private static function cases(): array
    {
        /** @var array<string, list<array{tap: array{id: string, on: null|string, action: string, atMs: int, shownTotalMs?: int}, nowMs: int, outcome: string, status: string, laps: list<array{int, null|int}>}>> */
        return json_decode((string) file_get_contents(dirname(__DIR__) . '/stopwatch-same-clock.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
