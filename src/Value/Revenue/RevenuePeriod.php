<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Revenue;

use DateTimeImmutable;

/**
 * The time spans of the revenue dashboard's cards, in Prague days (docs/features/revenue.md "Dashboard")
 */
enum RevenuePeriod: string
{
    case Today = 'today';
    case Yesterday = 'yesterday';
    case ThisMonth = 'this_month';
    case LastMonth = 'last_month';
    case Last30Days = 'last_30_days';
    case ThisYear = 'this_year';
    case AllTime = 'all_time';

    /** Stripe's first payment - "all time" starts here */
    public const string FIRST_DAY = '2024-11-01';

    public function label(): string
    {
        return match ($this) {
            self::Today => 'Today',
            self::Yesterday => 'Yesterday',
            self::ThisMonth => 'This month',
            self::LastMonth => 'Last month',
            self::Last30Days => 'Last 30 days',
            self::ThisYear => 'This year',
            self::AllTime => 'All time',
        };
    }

    /**
     * @return array{DateTimeImmutable, DateTimeImmutable} first and last Prague day, both included
     */
    public function days(DateTimeImmutable $today): array
    {
        $today = $today->setTime(0, 0);

        return match ($this) {
            self::Today => [$today, $today],
            self::Yesterday => [$today->modify('-1 day'), $today->modify('-1 day')],
            self::ThisMonth => [$today->modify('first day of this month'), $today],
            self::LastMonth => [$today->modify('first day of last month'), $today->modify('last day of last month')],
            self::Last30Days => [$today->modify('-29 days'), $today],
            self::ThisYear => [$today->modify('first day of January this year'), $today],
            self::AllTime => [new DateTimeImmutable(self::FIRST_DAY), $today],
        };
    }
}
