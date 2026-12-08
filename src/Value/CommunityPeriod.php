<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * The period the Community page's facts and Most active look at (docs/features/home-feed/phase-1-community.md):
 * the last 7 days, the last 30 days (rolling - never a thin panel on the 1st of a month), the previous calendar month
 * (a closed, stable month) and all time. Carried in the URL as `?period=`; Month is the default and anything unknown
 * means Month, so a mistyped link still shows a page.
 *
 * The windows are computed by the community stats cron and stored with the numbers (community_period_stats.period_start
 * / period_end) - pages label a panel from the stored row, never from their own `now`.
 */
enum CommunityPeriod: string
{
    case Week = 'week';
    case Month = 'month';
    case LastMonth = 'last_month';
    case AllTime = 'all_time';

    public const int WEEK_DAYS = 7;
    public const int MONTH_DAYS = 30;

    public static function default(): self
    {
        return self::Month;
    }

    public static function fromQuery(mixed $value): self
    {
        if (!is_string($value)) {
            return self::default();
        }

        return self::tryFrom(strtolower($value)) ?? self::default();
    }

    public function isDefault(): bool
    {
        return $this === self::default();
    }

    /**
     * The window for a run at $now: [start, end). All time has no start of its own (the first counted result's moment
     * is stored instead) and returns null.
     *
     * @return array{start: null|DateTimeImmutable, end: DateTimeImmutable}
     */
    public function window(DateTimeImmutable $now): array
    {
        $monthStart = $now->modify('first day of this month')->setTime(0, 0);

        return match ($this) {
            self::Week => ['start' => $now->modify(sprintf('-%d days', self::WEEK_DAYS)), 'end' => $now],
            self::Month => ['start' => $now->modify(sprintf('-%d days', self::MONTH_DAYS)), 'end' => $now],
            self::LastMonth => ['start' => $monthStart->modify('-1 month'), 'end' => $monthStart],
            self::AllTime => ['start' => null, 'end' => $now],
        };
    }

    /**
     * Moment chips (new best, milestones, first result) are news: only the two recent periods show them.
     */
    public function showsMoments(): bool
    {
        return $this === self::Week || $this === self::Month;
    }

    /**
     * Busiest day is a date for a week, a weekday for a month, nothing for all time (always the weekend).
     */
    public function hasBusiestDay(): bool
    {
        return $this !== self::AllTime;
    }
}
