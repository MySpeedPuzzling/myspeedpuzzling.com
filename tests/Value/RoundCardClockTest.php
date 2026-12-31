<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\RoundCardClock;
use SpeedPuzzling\Web\Value\RoundCardPhase;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;

/**
 * Where a round stands, for its card on the lock screen: the schedule, the organiser's stopwatch, the time limit and the
 * published results, of which the later word wins
 */
final class RoundCardClockTest extends TestCase
{
    /**
     * @param array{RoundCardPhase, string, string} $expected phase, gone at, next turn
     */
    #[DataProvider('provideRounds')]
    public function testTheRoundIs(
        string $now,
        array $expected,
        null|string $status = null,
        null|string $started = null,
        null|string $stopped = null,
        null|int $limit = 90,
        null|string $published = null,
        bool $isOnline = false,
        int $extraMinutes = 0,
    ): void {
        $clock = RoundCardClock::of(self::at('10:00'), $status, self::at($started), self::at($stopped), $limit, self::at($published), $isOnline, $extraMinutes, new DateTimeImmutable('2026-10-15 ' . $now . ' UTC'));

        self::assertNotNull($clock);
        self::assertSame($expected, [
            $clock->phase,
            gmdate('H:i', intdiv($clock->goneAtMs, 1000)),
            gmdate('H:i', intdiv($clock->nextTurnMs((int) new DateTimeImmutable('2026-10-15 ' . $now . ' UTC')->format('Uv')), 1000)),
        ]);
    }

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function provideRounds(): iterable
    {
        $running = ['status' => RoundStopwatchStatus::RUNNING, 'started' => '10:05'];
        $stopped = ['status' => RoundStopwatchStatus::STOPPED, 'started' => '10:05', 'stopped' => '10:35'];

        yield 'waiting for the schedule' => ['now' => '09:50', 'expected' => [RoundCardPhase::Waiting, '10:30', '10:00']];
        yield 'nobody pressed Start' => ['now' => '10:10', 'expected' => [RoundCardPhase::Waiting, '10:30', '10:30']];
        yield 'a start counted down to' => ['now' => '10:03', 'expected' => [RoundCardPhase::Waiting, '10:35', '10:05'], 'status' => RoundStopwatchStatus::SCHEDULED, 'started' => '10:05'];
        yield 'that start has come, nothing was written' => ['now' => '10:05', 'expected' => [RoundCardPhase::Running, '13:35', '11:35'], 'status' => RoundStopwatchStatus::SCHEDULED, 'started' => '10:05'];
        yield 'running' => ['now' => '10:40', 'expected' => [RoundCardPhase::Running, '13:35', '11:35'], ...$running];
        yield 'the limit is over' => ['now' => '11:35', 'expected' => [RoundCardPhase::Over, '13:35', '13:35'], ...$running];
        yield 'without a limit' => ['now' => '12:00', 'expected' => [RoundCardPhase::Running, '18:05', '18:05'], ...$running, 'limit' => null];
        yield 'online with extra time' => ['now' => '11:40', 'expected' => [RoundCardPhase::Running, '13:45', '11:45'], ...$running, 'isOnline' => true, 'extraMinutes' => 10];
        yield 'a stop in a hall is a pause' => ['now' => '10:40', 'expected' => [RoundCardPhase::Paused, '12:35', '12:35'], ...$stopped];
        yield 'a stop online is the end' => ['now' => '10:40', 'expected' => [RoundCardPhase::Over, '12:35', '12:35'], ...$stopped, 'isOnline' => true];
        yield 'the results are out while it runs' => ['now' => '10:40', 'expected' => [RoundCardPhase::Over, '12:38', '12:38'], ...$running, 'published' => '10:38'];
    }

    public function testThereIsNothingToCountToWithoutATimeOfDay(): void
    {
        self::assertNull(RoundCardClock::of(null, null, null, null, 90, null, false, 0, new DateTimeImmutable('2026-10-15 UTC')));
    }

    /**
     * @return ($time is null ? null : DateTimeImmutable)
     */
    private static function at(null|string $time): null|DateTimeImmutable
    {
        return $time !== null ? new DateTimeImmutable('2026-10-15 ' . $time . ' UTC') : null;
    }
}
