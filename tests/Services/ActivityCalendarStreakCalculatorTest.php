<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\ActivityCalendarStreakCalculator;
use Symfony\Component\Clock\MockClock;

final class ActivityCalendarStreakCalculatorTest extends TestCase
{
    public function testEmptyInput(): void
    {
        $calculator = new ActivityCalendarStreakCalculator(new MockClock('2026-04-16 12:00:00'));

        $streak = $calculator->calculate([]);

        self::assertSame(0, $streak->current);
        self::assertSame(0, $streak->longest);
        self::assertSame([], $streak->currentStreakDates);
        self::assertSame([], $streak->longestStreakDates);
    }

    public function testSingleDayToday(): void
    {
        $calculator = new ActivityCalendarStreakCalculator(new MockClock('2026-04-16 12:00:00'));

        $streak = $calculator->calculate(['2026-04-16']);

        self::assertSame(1, $streak->current);
        self::assertSame(1, $streak->longest);
        self::assertSame(['2026-04-16'], $streak->currentStreakDates);
        self::assertSame(['2026-04-16'], $streak->longestStreakDates);
    }

    /** The apps' widget asks for the player's own day; without one it stays the clock's */
    public function testTheDayMayBeGiven(): void
    {
        $calculator = new ActivityCalendarStreakCalculator(new MockClock('2026-04-16 12:00:00'));
        $days = ['2026-04-14', '2026-04-15'];

        self::assertSame(2, $calculator->calculate($days)->current);
        self::assertSame(2, $calculator->calculate($days, new \DateTimeImmutable('2026-04-15'))->current);
        self::assertSame(0, $calculator->calculate($days, new \DateTimeImmutable('2026-04-17'))->current);
        self::assertSame(2, $calculator->calculate($days, new \DateTimeImmutable('2026-04-17'))->longest);
    }

    /** A morning in Auckland: the result carries the player's day, which is UTC's tomorrow */
    public function testAStreakThatReachedUtcsTomorrowIsRunning(): void
    {
        $calculator = new ActivityCalendarStreakCalculator(new MockClock('2026-04-16 20:00:00'));

        $streak = $calculator->calculate(['2026-04-15', '2026-04-16', '2026-04-17']);

        self::assertSame(3, $streak->current);
        self::assertTrue($streak->puzzledToday);
        // Two days ahead is nobody's today
        self::assertSame(0, $calculator->calculate(['2026-04-17', '2026-04-18'])->current);
        // A given day is the player's own: nothing after it counts
        self::assertSame(0, $calculator->calculate(['2026-04-17'], new \DateTimeImmutable('2026-04-16'))->current);
    }

    /**
     * The calendar's streak by its player's clock
     *
     * @param list<string> $days
     */
    #[TestWith([['2026-12-29', '2026-12-30'], '2027-01-01 01:00:00', 'America/Toronto', 2, false], 'the evening of the 31st in Toronto, 2027 in UTC: still time')]
    #[TestWith([['2026-12-30', '2026-12-31'], '2027-01-01 01:00:00', 'America/Toronto', 2, true], 'puzzled on that evening')]
    #[TestWith([['2026-12-31', '2027-01-01'], '2027-01-01 01:00:00', 'America/Toronto', 2, true], 'an evening that was saved under the day of UTC')]
    #[TestWith([['2026-12-29', '2026-12-30'], '2027-01-01 05:00:00', 'America/Toronto', 0, false], 'midnight in Toronto')]
    #[TestWith([['2026-12-30', '2026-12-31'], '2026-12-31 20:00:00', 'Pacific/Auckland', 2, false], 'New Year\'s morning in Auckland: yesterday is not today')]
    #[TestWith([['2026-12-29', '2026-12-30'], '2026-12-31 20:00:00', 'Pacific/Auckland', 0, false], 'a whole day missed in Auckland')]
    #[TestWith([['2026-12-31', '2027-01-01'], '2026-12-31 20:00:00', 'Pacific/Auckland', 2, true], 'puzzled on that morning')]
    #[TestWith([['2026-12-31', '2027-01-01'], '2026-12-31 20:00:00', 'UTC', 2, true], 'a zone nobody knows: as before')]
    public function testAStreakRunsByThePlayersOwnClock(array $days, string $now, string $zone, int $current, bool $puzzledToday): void
    {
        $now = new DateTimeImmutable($now, new \DateTimeZone('UTC'));

        $streak = new ActivityCalendarStreakCalculator(new MockClock($now))->calculateAt($days, $now->setTimezone(new \DateTimeZone($zone)));

        self::assertSame([$current, $puzzledToday], [$streak->current, $streak->puzzledToday]);
        self::assertSame(2, $streak->longest);
    }

    public function testThreeConsecutiveDaysEndingToday(): void
    {
        $calculator = new ActivityCalendarStreakCalculator(new MockClock('2026-04-16 12:00:00'));

        $streak = $calculator->calculate(['2026-04-14', '2026-04-15', '2026-04-16']);

        self::assertSame(3, $streak->current);
        self::assertSame(3, $streak->longest);
        self::assertSame(['2026-04-14', '2026-04-15', '2026-04-16'], $streak->currentStreakDates);
        self::assertSame(['2026-04-14', '2026-04-15', '2026-04-16'], $streak->longestStreakDates);
    }

    public function testThreeConsecutiveDaysEndingYesterdayStillCountsAsCurrent(): void
    {
        $calculator = new ActivityCalendarStreakCalculator(new MockClock('2026-04-16 12:00:00'));

        $streak = $calculator->calculate(['2026-04-13', '2026-04-14', '2026-04-15']);

        self::assertSame(3, $streak->current);
        self::assertSame(3, $streak->longest);
        self::assertSame(['2026-04-13', '2026-04-14', '2026-04-15'], $streak->currentStreakDates);
        self::assertSame(['2026-04-13', '2026-04-14', '2026-04-15'], $streak->longestStreakDates);
    }

    /**
     * The flame is red once the player has puzzled today, a line until then
     *
     * @param list<string> $days
     */
    #[TestWith([['2026-04-15', '2026-04-16'], null, 2, true])]
    #[TestWith([['2026-04-14', '2026-04-15'], null, 2, false])]
    #[TestWith([['2026-04-13', '2026-04-14'], null, 0, false])]
    #[TestWith([[], null, 0, false])]
    #[TestWith([['2026-04-15', '2026-04-16'], '2026-04-17', 2, false])]
    public function testAStreakKnowsWhetherItHasReachedToday(array $days, null|string $today, int $current, bool $puzzledToday): void
    {
        $calculator = new ActivityCalendarStreakCalculator(new MockClock('2026-04-16 12:00:00'));

        $streak = $calculator->calculate($days, $today === null ? null : new DateTimeImmutable($today));

        self::assertSame($current, $streak->current);
        self::assertSame($puzzledToday, $streak->puzzledToday);
    }

    public function testStreakEndingTwoDaysAgoIsNotCurrent(): void
    {
        $calculator = new ActivityCalendarStreakCalculator(new MockClock('2026-04-16 12:00:00'));

        $streak = $calculator->calculate(['2026-04-12', '2026-04-13', '2026-04-14']);

        self::assertSame(0, $streak->current);
        self::assertSame(3, $streak->longest);
        self::assertSame([], $streak->currentStreakDates);
        self::assertSame(['2026-04-12', '2026-04-13', '2026-04-14'], $streak->longestStreakDates);
    }

    public function testLongestIsGreaterThanCurrent(): void
    {
        $calculator = new ActivityCalendarStreakCalculator(new MockClock('2026-04-16 12:00:00'));

        $streak = $calculator->calculate([
            '2026-03-01', '2026-03-02', '2026-03-03', '2026-03-04', '2026-03-05', // 5-day run
            '2026-04-15', '2026-04-16', // 2-day current run
        ]);

        self::assertSame(2, $streak->current);
        self::assertSame(5, $streak->longest);
        self::assertSame(['2026-04-15', '2026-04-16'], $streak->currentStreakDates);
        self::assertSame(
            ['2026-03-01', '2026-03-02', '2026-03-03', '2026-03-04', '2026-03-05'],
            $streak->longestStreakDates,
        );
    }

    public function testMultipleRunsTiedForLongestAreAllIncluded(): void
    {
        $calculator = new ActivityCalendarStreakCalculator(new MockClock('2026-04-16 12:00:00'));

        $streak = $calculator->calculate([
            '2026-04-01', '2026-04-02', '2026-04-03', // 3-day run
            '2026-04-10', '2026-04-11', '2026-04-12', // 3-day run
        ]);

        self::assertSame(0, $streak->current);
        self::assertSame(3, $streak->longest);
        self::assertSame(
            ['2026-04-01', '2026-04-02', '2026-04-03', '2026-04-10', '2026-04-11', '2026-04-12'],
            $streak->longestStreakDates,
        );
    }

    public function testDuplicateDatesAreCollapsed(): void
    {
        $calculator = new ActivityCalendarStreakCalculator(new MockClock('2026-04-16 12:00:00'));

        $streak = $calculator->calculate(['2026-04-16', '2026-04-16', '2026-04-15', '2026-04-15']);

        self::assertSame(2, $streak->current);
        self::assertSame(2, $streak->longest);
    }

    public function testUnsortedInputIsHandled(): void
    {
        $calculator = new ActivityCalendarStreakCalculator(new MockClock('2026-04-16 12:00:00'));

        $streak = $calculator->calculate(['2026-04-16', '2026-04-14', '2026-04-15']);

        self::assertSame(3, $streak->current);
        self::assertSame(3, $streak->longest);
    }
}
