<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\MonthRecapCalendar;

/**
 * When a finished month is shown (docs/features/month-recap.md "When"): the player's own 1st to 10th, December 2026 first
 */
final class MonthRecapCalendarTest extends TestCase
{
    /**
     * @return iterable<string, array{string, null|string, null|CountryCode, null|string}> UTC now, zone, country, the card's month
     */
    public static function days(): iterable
    {
        yield 'the last evening of the year' => ['2026-12-31 22:59', 'Europe/Prague', CountryCode::cz, null];
        yield 'midnight in Prague' => ['2026-12-31 23:00', 'Europe/Prague', CountryCode::cz, '2026-12'];
        yield 'New Year in Auckland, still December elsewhere' => ['2026-12-31 11:00', 'Pacific/Auckland', null, '2026-12'];
        yield 'New Year in UTC, still December in Honolulu' => ['2027-01-01 09:59', 'Pacific/Honolulu', null, null];
        yield 'New Year in Honolulu' => ['2027-01-01 10:00', 'Pacific/Honolulu', null, '2026-12'];
        yield 'the last day' => ['2027-01-10 22:59', 'Europe/Prague', null, '2026-12'];
        yield 'the 11th' => ['2027-01-10 23:00', 'Europe/Prague', null, null];
        yield 'no zone: the country\'s' => ['2026-12-31 23:00', null, CountryCode::cz, '2026-12'];
        yield 'no zone, a wide country: its last zone, Hawaii' => ['2027-01-01 09:59', null, CountryCode::us, null];
        yield 'nothing known: the world\'s last zone' => ['2027-01-01 11:59', null, null, null];
        yield 'nothing known, January everywhere' => ['2027-01-01 12:00', null, null, '2026-12'];
        yield 'an unknown zone is no zone' => ['2027-01-01 12:00', 'Mars/Olympus', null, '2026-12'];
        yield 'before the first recap' => ['2026-12-02 12:00', 'Europe/Prague', null, null];
        yield 'the next month' => ['2027-03-05 12:00', 'Europe/Prague', null, '2027-02'];
    }

    #[DataProvider('days')]
    public function testTheCardsDays(string $now, null|string $zone, null|CountryCode $country, null|string $month): void
    {
        self::assertSame($month, self::calendar($now, $zone, $country)->cardMonth()?->format('Y-m'));
    }

    public function testEveryPastMonthOpensOnceTheFirstRecapIsOut(): void
    {
        $month = static fn (string $month): DateTimeImmutable => new DateTimeImmutable($month . '-01', new DateTimeZone('UTC'));
        $before = self::calendar('2026-12-20 12:00', 'Europe/Prague', null);
        $after = self::calendar('2027-01-20 12:00', 'Europe/Prague', null);

        self::assertFalse($before->isOpen($month('2026-11')));
        self::assertTrue($before->isOpen($month('2026-11'), early: true), 'an admin looks before');
        self::assertFalse($before->isOpen($month('2026-12'), early: true), 'not finished yet');
        self::assertTrue($after->isOpen($month('2026-12')));
        self::assertTrue($after->isOpen($month('2021-03')));
        self::assertFalse($after->isOpen($month('2027-01')));
    }

    private static function calendar(string $now, null|string $zone, null|CountryCode $country): MonthRecapCalendar
    {
        return MonthRecapCalendar::at(new DateTimeImmutable($now, new DateTimeZone('UTC')), $zone, $country);
    }
}
