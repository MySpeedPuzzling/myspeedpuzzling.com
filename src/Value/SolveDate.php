<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Exceptions\InvalidSolveDate;

/**
 * The one "When?" of "Mark as solved" (docs/features/collections/bulk-actions.md "Mark as solved"): a day, a month or
 * only a year - stored the way the data import stores a date it knows only so exactly (docs/features/data-import/
 * date-precision.md): `finished_at` = the first day of the period at midnight, `finished_at_precision` = month / year.
 * So a backlog never makes a streak, a calendar day or today's numbers. No date at all is null, not a SolveDate.
 */
readonly final class SolveDate
{
    // The earliest year offered and accepted - no puzzler's backlog starts before it
    public const int EARLIEST_YEAR = 1950;

    // Where a day begins first (UTC+14)
    private const string EARLIEST_ZONE = 'Pacific/Kiritimati';

    private function __construct(
        // The first day of the period (or the day), midnight in the server's zone - like ImportedResult::finishedAt()
        public DateTimeImmutable $finishedAt,
        public DatePrecision $precision,
    ) {
    }

    /**
     * The three fields of the form: a year, a month (1-12) and a day, each may be empty. Year empty (and the rest too)
     * = no date. A month without a year or a day without a month is refused, never guessed.
     *
     * @param DateTimeImmutable $today the latest day the player may give (SolveDate::latestDayOf())
     * @throws InvalidSolveDate
     */
    public static function fromParts(string $year, string $month, string $day, DateTimeImmutable $today): null|self
    {
        $year = trim($year);
        $month = trim($month);
        $day = trim($day);

        if ($year === '' && $month === '' && $day === '') {
            return null;
        }

        if ($year === '' || ($month === '' && $day !== '')) {
            throw new InvalidSolveDate('invalid');
        }

        foreach ([$year, $month, $day] as $part) {
            if ($part !== '' && preg_match('/^\d{1,4}$/', $part) !== 1) {
                throw new InvalidSolveDate('invalid');
            }
        }

        $y = (int) $year;
        $m = $month === '' ? 1 : (int) $month;
        $d = $day === '' ? 1 : (int) $day;

        if ($y < self::EARLIEST_YEAR || checkdate($m, $d, $y) === false) {
            throw new InvalidSolveDate('invalid');
        }

        $precision = match (true) {
            $month === '' => DatePrecision::Year,
            $day === '' => DatePrecision::Month,
            default => DatePrecision::Day,
        };

        return self::of(
            new DateTimeImmutable(sprintf('%04d-%02d-%02d 00:00:00', $y, $m, $d), new DateTimeZone(date_default_timezone_get())),
            $precision,
            $today,
        );
    }

    /**
     * @throws InvalidSolveDate
     */
    public static function of(DateTimeImmutable $date, DatePrecision $precision, DateTimeImmutable $today): self
    {
        $anchor = $precision->anchorOf($date);

        // A period that has begun is fine - this month, this year; a day must not be ahead of the player's today
        if ($anchor->format('Y-m-d') > $today->format('Y-m-d')) {
            throw new InvalidSolveDate('future');
        }

        return new self($anchor, $precision);
    }

    /**
     * The player's today: in their time zone when they have one (a player far east is a day ahead of the server).
     */
    public static function todayOf(DateTimeImmutable $now, null|string $timezone): DateTimeImmutable
    {
        $zone = TimezoneIdentifier::normalize($timezone);

        return $zone !== null ? $now->setTimezone(new DateTimeZone($zone)) : $now;
    }

    /**
     * The latest day a player may give as a solve's day: their today. Without a time zone it is the latest one of their
     * country's zones (a morning in Vladivostok, not Moscow's evening before), without a country too only a day that has
     * not begun anywhere yet is refused.
     */
    public static function latestDayOf(DateTimeImmutable $now, null|string $timezone, null|string $country): DateTimeImmutable
    {
        $zone = TimezoneIdentifier::normalize($timezone);
        $zones = $zone !== null ? [$zone] : (TimezoneIdentifier::ofCountry($country) ?: [self::EARLIEST_ZONE]);
        $latest = self::todayOf($now, $zones[0]);

        foreach ($zones as $candidate) {
            $day = self::todayOf($now, $candidate);

            if ($day->format('Y-m-d') > $latest->format('Y-m-d')) {
                $latest = $day;
            }
        }

        return $latest;
    }

    /**
     * That day as `finished_at` holds a day: midnight UTC of the player's calendar day, never the moment itself - a form
     * field shows a date in UTC, so a moment with a zone would come out as the server's day again.
     */
    public static function dayOf(DateTimeImmutable $now, null|string $timezone): DateTimeImmutable
    {
        return new DateTimeImmutable(self::todayOf($now, $timezone)->format('Y-m-d') . ' 00:00:00', new DateTimeZone('UTC'));
    }
}
