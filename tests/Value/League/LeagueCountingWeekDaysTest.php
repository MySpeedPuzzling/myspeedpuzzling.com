<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value\League;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\League\LeagueCountingWeekDays;

/**
 * "How many of the N nights count?" - which nights N are: the first regular night of each week that counts.
 */
final class LeagueCountingWeekDaysTest extends TestCase
{
    public function testTheFirstNightOfEachCountingWeekWithoutTheAwardsNight(): void
    {
        $days = LeagueCountingWeekDays::of(
            [
                self::week('w2', '2027-01-25'),
                self::week('w1', '2027-01-18'),
                self::week('awards', '2027-02-01', counts: false),
            ],
            [
                // Two places, Tuesdays and Mondays: the Monday is the week's first night; the time is dropped
                ['weekId' => 'w1', 'day' => new DateTimeImmutable('2027-01-19 19:00')],
                ['weekId' => 'w1', 'day' => new DateTimeImmutable('2027-01-18 19:00')],
                ['weekId' => 'w2', 'day' => new DateTimeImmutable('2027-01-26 19:00')],
            ],
        );

        self::assertSame(['2027-01-18 00:00', '2027-01-26 00:00'], array_map(static fn (DateTimeImmutable $day): string => $day->format('Y-m-d H:i'), $days->days));
        self::assertFalse($days->oneWeekday);
        self::assertSame([], $days->skipped, 'a night a day later in the next week leaves no week out');
    }

    public function testTheWeeksWithoutPuzzlingBetweenThem(): void
    {
        $days = LeagueCountingWeekDays::of(
            [self::week('w1', '2027-01-18'), self::week('w2', '2027-01-25'), self::week('w3', '2027-02-15'), self::week('w4', '2027-02-22')],
            [
                ['weekId' => 'w1', 'day' => new DateTimeImmutable('2027-01-19 19:00')],
                ['weekId' => 'w2', 'day' => new DateTimeImmutable('2027-01-26 19:00')],
                ['weekId' => 'w3', 'day' => new DateTimeImmutable('2027-02-16 19:00')],
                ['weekId' => 'w4', 'day' => new DateTimeImmutable('2027-02-23 19:00')],
            ],
        );

        self::assertSame(['2027-02-02', '2027-02-09'], array_map(static fn (DateTimeImmutable $day): string => $day->format('Y-m-d'), $days->skipped));
    }

    public function testOneWeekdayAndAWeekWithoutNightsIsItsFirstDay(): void
    {
        $days = LeagueCountingWeekDays::of(
            [self::week('w1', '2026-11-02'), self::week('w2', '2026-11-09')],
            [['weekId' => 'w1', 'day' => new DateTimeImmutable('2026-11-05 18:00')]],
        );

        self::assertSame(['2026-11-05', '2026-11-09'], array_map(static fn (DateTimeImmutable $day): string => $day->format('Y-m-d'), $days->days));
        self::assertTrue($days->oneWeekday);
    }

    public function testNothingWhenACountingWeekHasNoDay(): void
    {
        self::assertSame([], LeagueCountingWeekDays::of([self::week('w1', '2026-11-02'), self::week('w2', null)], [])->days);
    }

    /**
     * @return array{id: string, startsOn: null|DateTimeImmutable, counts: bool}
     */
    private static function week(string $id, null|string $startsOn, bool $counts = true): array
    {
        return ['id' => $id, 'startsOn' => $startsOn === null ? null : new DateTimeImmutable($startsOn), 'counts' => $counts];
    }
}
