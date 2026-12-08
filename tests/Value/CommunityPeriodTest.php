<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\CommunityPeriod;

final class CommunityPeriodTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, CommunityPeriod}>
     */
    public static function queries(): iterable
    {
        yield 'nothing' => [null, CommunityPeriod::Month];
        yield 'empty' => ['', CommunityPeriod::Month];
        yield 'unknown' => ['year', CommunityPeriod::Month];
        yield 'array' => [['week'], CommunityPeriod::Month];
        yield 'week' => ['week', CommunityPeriod::Week];
        yield 'upper case' => ['WEEK', CommunityPeriod::Week];
        yield 'last month' => ['last_month', CommunityPeriod::LastMonth];
        yield 'all time' => ['all_time', CommunityPeriod::AllTime];
    }

    #[DataProvider('queries')]
    public function testFromQuery(mixed $value, CommunityPeriod $expected): void
    {
        self::assertSame($expected, CommunityPeriod::fromQuery($value));
    }

    public function testRollingWindows(): void
    {
        $now = new DateTimeImmutable('2026-12-01 00:30:00');

        self::assertSame('2026-11-24 00:30:00', CommunityPeriod::Week->window($now)['start']?->format('Y-m-d H:i:s'));
        self::assertSame('2026-11-01 00:30:00', CommunityPeriod::Month->window($now)['start']?->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-01 00:30:00', CommunityPeriod::Month->window($now)['end']->format('Y-m-d H:i:s'));
        self::assertNull(CommunityPeriod::AllTime->window($now)['start']);
    }

    public function testLastMonthIsTheClosedCalendarMonth(): void
    {
        $window = CommunityPeriod::LastMonth->window(new DateTimeImmutable('2026-12-01 00:30:00'));
        self::assertSame('2026-11-01 00:00:00', $window['start']?->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-01 00:00:00', $window['end']->format('Y-m-d H:i:s'));

        // January looks back at December of the year before
        $january = CommunityPeriod::LastMonth->window(new DateTimeImmutable('2027-01-15 10:00:00'));
        self::assertSame('2026-12-01 00:00:00', $january['start']?->format('Y-m-d H:i:s'));
        self::assertSame('2027-01-01 00:00:00', $january['end']->format('Y-m-d H:i:s'));

        // The 31st does not skip a month
        $march = CommunityPeriod::LastMonth->window(new DateTimeImmutable('2027-03-31 10:00:00'));
        self::assertSame('2027-02-01 00:00:00', $march['start']?->format('Y-m-d H:i:s'));
    }

    public function testMomentsAndBusiestDay(): void
    {
        self::assertTrue(CommunityPeriod::Week->showsMoments());
        self::assertTrue(CommunityPeriod::Month->showsMoments());
        self::assertFalse(CommunityPeriod::LastMonth->showsMoments());
        self::assertFalse(CommunityPeriod::AllTime->showsMoments());
        self::assertFalse(CommunityPeriod::AllTime->hasBusiestDay());
    }
}
