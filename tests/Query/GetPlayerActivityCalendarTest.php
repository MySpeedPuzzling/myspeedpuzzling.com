<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use DateTimeZone;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetPlayerActivityCalendar;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GetPlayerActivityCalendarTest extends KernelTestCase
{
    private GetPlayerActivityCalendar $query;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->query = $container->get(GetPlayerActivityCalendar::class);
    }

    public function testActiveDaysInMonthReturnsUniqueSortedDays(): void
    {
        $days = $this->scanYearsOfMonths(
            fn (int $y, int $m): array => $this->query->activeDaysInMonth(PlayerFixture::PLAYER_REGULAR, $y, $m),
        );

        self::assertNotEmpty($days);
        self::assertSame($days, array_values(array_unique($days)), 'Days must be unique');

        $sorted = $days;
        sort($sorted);
        self::assertSame($sorted, $days, 'Days must be ASC sorted');

        foreach ($days as $day) {
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $day);
        }
    }

    public function testActiveDaysInMonthRestrictsToThatMonth(): void
    {
        $now = TestClock::now();
        $year = (int) $now->format('Y');
        $month = (int) $now->format('m');

        $days = $this->query->activeDaysInMonth(PlayerFixture::PLAYER_REGULAR, $year, $month);

        $expectedPrefix = sprintf('%04d-%02d-', $year, $month);
        foreach ($days as $day) {
            self::assertStringStartsWith($expectedPrefix, $day);
        }
    }

    public function testActiveDaysInMonthIncludesTeamParticipationWhenNotOwner(): void
    {
        // PLAYER_PRIVATE appears in team puzzlers for TIME_12 (team-001) and TIME_41 (team-002),
        // but player_id on those rows is PLAYER_REGULAR. The query must detect JSON membership.
        $days = $this->scanYearsOfMonths(
            fn (int $y, int $m): array => $this->query->activeDaysInMonth(PlayerFixture::PLAYER_PRIVATE, $y, $m),
        );

        self::assertNotEmpty($days);
    }

    public function testActiveDaysInMonthThrowsForInvalidPlayerId(): void
    {
        $this->expectException(PlayerNotFound::class);

        $this->query->activeDaysInMonth('not-a-uuid', 2026, 1);
    }

    public function testDayOfWeekBucketsInMonthAlwaysReturnsSevenKeys(): void
    {
        $now = TestClock::now();
        $buckets = $this->query->dayOfWeekBucketsInMonth(
            PlayerFixture::PLAYER_REGULAR,
            (int) $now->format('Y'),
            (int) $now->format('m'),
        );

        self::assertCount(7, $buckets);
        self::assertSame([0, 1, 2, 3, 4, 5, 6], array_keys($buckets));

        foreach ($buckets as $count) {
            self::assertGreaterThanOrEqual(0, $count);
        }
    }

    public function testDayOfWeekBucketsInMonthReturnsZerosForFutureMonth(): void
    {
        $buckets = $this->query->dayOfWeekBucketsInMonth(PlayerFixture::PLAYER_REGULAR, 2999, 1);

        self::assertSame([0, 0, 0, 0, 0, 0, 0], $buckets);
    }

    public function testHourOfDayBucketsInMonthAlwaysReturnsTwentyFourKeys(): void
    {
        $now = TestClock::now();
        $buckets = $this->query->hourOfDayBucketsInMonth(
            PlayerFixture::PLAYER_REGULAR,
            (int) $now->format('Y'),
            (int) $now->format('m'),
            new DateTimeZone('UTC'),
        );

        self::assertCount(24, $buckets);
        self::assertSame(range(0, 23), array_keys($buckets));

        foreach ($buckets as $count) {
            self::assertGreaterThanOrEqual(0, $count);
        }
    }

    public function testHourOfDayBucketsInMonthCoverTrackedEvenIfNotFinished(): void
    {
        // `dayOfWeekBucketsInMonth` filters finished_at IS NOT NULL;
        // `hourOfDayBucketsInMonth` uses tracked_at and includes every row.
        // For a wide window, hour total should be >= dow total.
        $dowTotal = 0;
        $hourTotal = 0;
        $now = TestClock::now();

        for ($offset = 0; $offset <= 3; $offset++) {
            $m = $now->modify("-{$offset} months");
            $dowTotal += array_sum($this->query->dayOfWeekBucketsInMonth(
                PlayerFixture::PLAYER_REGULAR,
                (int) $m->format('Y'),
                (int) $m->format('m'),
            ));
            $hourTotal += array_sum($this->query->hourOfDayBucketsInMonth(
                PlayerFixture::PLAYER_REGULAR,
                (int) $m->format('Y'),
                (int) $m->format('m'),
                new DateTimeZone('UTC'),
            ));
        }

        self::assertGreaterThanOrEqual($dowTotal, $hourTotal);
    }

    /**
     * @return iterable<string, array{string, int, int, list<string>, array<int, int>}> zone, year, month, moments in UTC, hour => results
     */
    public static function momentsOnAPlayersClock(): iterable
    {
        // The clocks go back at 02:00 on the month's first day: 01:30 comes twice, and the month ends an hour later than it began
        yield 'Los Angeles' => ['America/Los_Angeles', 2015, 11, [
            '2015-11-01 06:59:59', // still October there
            '2015-11-01 07:00:00',
            '2015-11-01 08:30:00',
            '2015-11-01 09:30:00',
            '2015-11-01 10:30:00',
            '2015-12-01 07:59:59',
            '2015-12-01 08:00:00', // December
        ], [0 => 1, 1 => 2, 2 => 1, 23 => 1]];
        // The clocks go forward at 02:00 on the 27th: nobody logs anything between two and three
        yield 'Auckland' => ['Pacific/Auckland', 2015, 9, [
            '2015-08-31 11:59:59', // still August there
            '2015-08-31 12:00:00',
            '2015-09-26 13:30:00',
            '2015-09-26 14:30:00',
            '2015-09-30 10:59:59',
            '2015-09-30 11:00:00', // October
        ], [0 => 1, 1 => 1, 3 => 1, 23 => 1]];
        yield 'India, half an hour off' => ['Asia/Kolkata', 2015, 9, ['2015-09-10 18:29:59', '2015-09-10 18:30:00'], [0 => 1, 23 => 1]];
        yield 'New Year\'s Eve in Toronto' => ['America/Toronto', 2015, 12, ['2016-01-01 04:30:00', '2016-01-01 05:00:00'], [23 => 1]];
        yield 'New Year in Toronto' => ['America/Toronto', 2016, 1, ['2016-01-01 04:30:00', '2016-01-01 05:00:00'], [0 => 1]];
    }

    /**
     * @param list<string> $moments
     * @param array<int, int> $expected
     */
    #[DataProvider('momentsOnAPlayersClock')]
    public function testTheHoursAndTheirMonthAreOfThePlayersClock(string $zone, int $year, int $month, array $moments, array $expected): void
    {
        foreach ($moments as $moment) {
            $this->logged($moment, substr($moment, 0, 10));
        }

        $buckets = $this->query->hourOfDayBucketsInMonth(PlayerFixture::PLAYER_REGULAR, $year, $month, new DateTimeZone($zone));

        self::assertSame($expected, array_filter($buckets));
        self::assertCount(24, $buckets);
    }

    /**
     * Solved at 23:30 on New Year's Eve in Toronto, when it is 2027 in UTC: the day is the player's own as they wrote it and no
     * time zone moves it - not in the grid, not among the weekdays, not in the year
     */
    public function testTheDayOfAResultIsNeverConverted(): void
    {
        $this->logged('2016-01-01 04:30:00', '2015-12-31');

        self::assertSame(['2015-12-31'], $this->query->activeDaysInMonth(PlayerFixture::PLAYER_REGULAR, 2015, 12));
        self::assertSame(['2015-12-31'], array_keys($this->query->perDayInMonth(PlayerFixture::PLAYER_REGULAR, 2015, 12)));
        self::assertSame(['2015-12-31'], $this->query->activeDaysInYear(PlayerFixture::PLAYER_REGULAR, 2015));
        self::assertSame([3 => 1], array_filter($this->query->dayOfWeekBucketsInMonth(PlayerFixture::PLAYER_REGULAR, 2015, 12)), 'a Thursday');
        self::assertSame([], $this->query->activeDaysInMonth(PlayerFixture::PLAYER_REGULAR, 2016, 1));
        self::assertSame([], $this->query->activeDaysInYear(PlayerFixture::PLAYER_REGULAR, 2016));
    }

    public function testPerDayInMonthReturnsOnlyRequestedMonth(): void
    {
        $now = TestClock::now();
        $year = (int) $now->format('Y');
        $month = (int) $now->format('m');

        $days = $this->query->perDayInMonth(PlayerFixture::PLAYER_REGULAR, $year, $month);

        $expectedPrefix = sprintf('%04d-%02d-', $year, $month);

        foreach ($days as $key => $day) {
            self::assertStringStartsWith($expectedPrefix, $key);
            self::assertSame($key, $day->date->format('Y-m-d'));
            self::assertGreaterThan(0, $day->totalCount(), 'Days in the map should have at least one solve');
        }

        // Sanity: at least one day exists for player1 in the current/recent window.
        $prev = $now->modify('-1 month');
        $prevDays = $this->query->perDayInMonth(
            PlayerFixture::PLAYER_REGULAR,
            (int) $prev->format('Y'),
            (int) $prev->format('m'),
        );

        self::assertGreaterThan(0, count($days) + count($prevDays));
    }

    public function testPerDayInMonthSplitsCountsByType(): void
    {
        $now = TestClock::now();

        $allDays = [];
        for ($offset = 0; $offset <= 3; $offset++) {
            $month = $now->modify("-{$offset} months");
            $allDays = array_merge($allDays, array_values($this->query->perDayInMonth(
                PlayerFixture::PLAYER_REGULAR,
                (int) $month->format('Y'),
                (int) $month->format('m'),
            )));
        }

        self::assertNotEmpty($allDays);

        foreach ($allDays as $day) {
            self::assertSame(
                $day->soloCount + $day->duoCount + $day->teamCount,
                $day->totalCount(),
            );
            self::assertLessThanOrEqual($day->totalCount(), $day->firstAttemptCount);
            self::assertGreaterThanOrEqual(0, $day->totalSeconds);
        }
    }

    public function testPerDayInMonthReturnsEmptyForFutureMonth(): void
    {
        $days = $this->query->perDayInMonth(PlayerFixture::PLAYER_REGULAR, 2999, 1);

        self::assertSame([], $days);
    }

    private function logged(string $at, string $solvedOn): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, unboxed, suspicious, puzzlers_count, puzzling_type)'
                . " VALUES (:id, :player, :puzzle, 3600, :at, :day, true, false, false, false, 1, 'solo')",
            ['id' => Uuid::uuid7()->toString(), 'player' => PlayerFixture::PLAYER_REGULAR, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'at' => $at, 'day' => $solvedOn],
        );
    }

    /**
     * Collects unique 'Y-m-d' strings across a 6-month window ending at "now", to avoid
     * depending on a specific month of fixture data.
     *
     * @param callable(int, int): list<string> $queryForMonth
     * @return list<string>
     */
    private function scanYearsOfMonths(callable $queryForMonth): array
    {
        $now = TestClock::now();
        $all = [];

        for ($offset = 0; $offset <= 6; $offset++) {
            $m = $now->modify("-{$offset} months");
            $all = array_merge($all, $queryForMonth((int) $m->format('Y'), (int) $m->format('m')));
        }

        sort($all);

        return array_values(array_unique($all));
    }
}
