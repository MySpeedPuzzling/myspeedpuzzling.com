<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Exceptions\InvalidSolveDate;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\SolveDate;

final class SolveDateTest extends TestCase
{
    private const string TODAY = '2026-10-14 12:00:00';

    public function testNothingGivenIsNoDate(): void
    {
        self::assertNull(SolveDate::fromParts('', '', ' ', self::today()));
    }

    /**
     * @return iterable<string, array{string, string, string, string, DatePrecision}>
     */
    public static function accepted(): iterable
    {
        yield 'a day' => ['2024', '3', '15', '2024-03-15', DatePrecision::Day];
        yield 'a month: its first day' => ['2024', '03', '', '2024-03-01', DatePrecision::Month];
        yield 'a year: its first day' => ['2019', '', '', '2019-01-01', DatePrecision::Year];
        yield 'today' => ['2026', '10', '14', '2026-10-14', DatePrecision::Day];
        yield 'this month' => ['2026', '10', '', '2026-10-01', DatePrecision::Month];
        yield 'this year' => ['2026', '', '', '2026-01-01', DatePrecision::Year];
        yield 'a leap day' => ['2024', '2', '29', '2024-02-29', DatePrecision::Day];
    }

    #[DataProvider('accepted')]
    public function testAcceptedDates(string $year, string $month, string $day, string $stored, DatePrecision $precision): void
    {
        $date = SolveDate::fromParts($year, $month, $day, self::today());

        self::assertNotNull($date);
        self::assertSame($stored . ' 00:00:00', $date->finishedAt->format('Y-m-d H:i:s'));
        self::assertSame($precision, $date->precision);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function refused(): iterable
    {
        yield 'tomorrow' => ['2026', '10', '15', 'future'];
        yield 'next month' => ['2026', '11', '', 'future'];
        yield 'next year' => ['2027', '', '', 'future'];
        yield 'no such day' => ['2023', '2', '29', 'invalid'];
        yield 'month 13' => ['2023', '13', '', 'invalid'];
        yield 'a day without its month' => ['2023', '', '5', 'invalid'];
        yield 'a month without a year' => ['', '5', '', 'invalid'];
        yield 'not a number' => ['20x3', '', '', 'invalid'];
        yield 'before puzzling began here' => ['1949', '', '', 'invalid'];
    }

    #[DataProvider('refused')]
    public function testRefusedDates(string $year, string $month, string $day, string $reason): void
    {
        try {
            SolveDate::fromParts($year, $month, $day, self::today());
            self::fail('Must be refused');
        } catch (InvalidSolveDate $refused) {
            self::assertSame($reason, $refused->reason);
        }
    }

    public function testTodayIsThePlayersToday(): void
    {
        // 22:00 UTC is already the next day in Tokyo
        $now = new DateTimeImmutable('2026-10-14 22:00:00', new DateTimeZone('UTC'));

        self::assertSame('2026-10-15', SolveDate::todayOf($now, 'Asia/Tokyo')->format('Y-m-d'));
        self::assertSame('2026-10-14', SolveDate::todayOf($now, null)->format('Y-m-d'));
        self::assertSame('2026-10-14', SolveDate::todayOf($now, 'Not/AZone')->format('Y-m-d'));
        self::assertNotNull(SolveDate::fromParts('2026', '10', '15', SolveDate::todayOf($now, 'Asia/Tokyo')));
    }

    /**
     * @return iterable<string, array{string, null|string, string}>
     */
    public static function days(): iterable
    {
        yield 'Los Angeles in the evening' => ['2026-10-15 03:30:00', 'America/Los_Angeles', '2026-10-14'];
        yield 'Auckland in the morning' => ['2026-10-14 20:00:00', 'Pacific/Auckland', '2026-10-15'];
        yield 'no zone known' => ['2026-10-15 03:30:00', null, '2026-10-15'];
        // The same UTC time on both sides of the clock change
        yield 'Los Angeles, the last night of summer time' => ['2026-11-01 07:30:00', 'America/Los_Angeles', '2026-11-01'];
        yield 'Los Angeles, the first night of winter time' => ['2026-11-02 07:30:00', 'America/Los_Angeles', '2026-11-01'];
        yield 'Auckland, the last night of winter time' => ['2026-09-26 11:30:00', 'Pacific/Auckland', '2026-09-26'];
        yield 'Auckland, the first night of summer time' => ['2026-09-27 11:30:00', 'Pacific/Auckland', '2026-09-28'];
    }

    #[DataProvider('days')]
    public function testThePlayersDayIsMidnightUtcOfTheirDay(string $now, null|string $timezone, string $day): void
    {
        $stored = SolveDate::dayOf(new DateTimeImmutable($now, new DateTimeZone('UTC')), $timezone);

        self::assertSame($day . 'T00:00:00+00:00', $stored->format('c'));
    }

    /**
     * @return iterable<string, array{0: string, 1: null|string, 2: string, 3?: string}>
     */
    public static function latestDays(): iterable
    {
        yield 'Auckland in the morning' => ['2026-10-14 20:00:00', 'Pacific/Auckland', '2026-10-15'];
        yield 'Los Angeles in the evening: not the server\'s tomorrow' => ['2026-10-15 03:30:00', 'America/Los_Angeles', '2026-10-14'];
        yield 'the stored zone, not the country' => ['2026-10-14 20:00:00', 'Europe/Prague', '2026-10-14', 'nz'];
        yield 'no zone known: the country\'s day' => ['2026-10-14 20:00:00', null, '2026-10-15', 'nz'];
        yield 'no zone known, New Year\'s Eve in Prague' => ['2026-12-31 20:00:00', null, '2026-12-31', 'cz'];
        yield 'no zone known, a wide country: its east' => ['2026-10-14 15:00:00', null, '2026-10-15', 'ru'];
        yield 'neither known, a day that has begun somewhere' => ['2026-10-14 10:00:00', null, '2026-10-15'];
        yield 'neither known, no day has begun anywhere yet' => ['2026-10-14 09:59:59', null, '2026-10-14'];
        yield 'a zone nobody knows is no zone' => ['2026-10-14 10:00:00', 'Not/AZone', '2026-10-15'];
    }

    #[DataProvider('latestDays')]
    public function testOnlyADayThatHasNotBegunForThePlayerIsRefused(string $now, null|string $timezone, string $latest, null|string $country = null): void
    {
        $today = SolveDate::latestDayOf(new DateTimeImmutable($now, new DateTimeZone('UTC')), $timezone, $country);
        self::assertSame($latest, $today->format('Y-m-d'));

        $next = $today->modify('+1 day');
        $this->expectException(InvalidSolveDate::class);
        SolveDate::fromParts($next->format('Y'), $next->format('m'), $next->format('d'), $today);
    }

    private static function today(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::TODAY);
    }
}
