<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Results\SolveOfPuzzle;

/**
 * Does this solve finish a puzzle that waits on a To do list since `$since`? (docs/features/collections/types-and-look.md
 * "Done (To do, Ordered, Wishlist)"): solved on a later day, or on that very day and logged after the puzzle came onto the list. So
 * an import of old results finishes nothing, and neither does this morning's result a puzzle listed for a rematch.
 *
 * A solve's day is the player's calendar day (midnight, no zone), the list's moment is an instant: the two are compared
 * in the player's time zone. While the zone is not known, the player may be a day behind the server.
 */
final class ToDoRule
{
    public static function isFinishedBy(SolveOfPuzzle $solve, DateTimeImmutable $since, null|string $timezone): bool
    {
        $zone = $timezone !== null && in_array($timezone, DateTimeZone::listIdentifiers(), true) ? new DateTimeZone($timezone) : null;
        $sinceDay = $zone !== null ? $since->setTimezone($zone) : $since;

        $solvedDay = $solve->finishedAt;

        // No date, or one with a time of day (an instant, not a picked day)
        if ($solvedDay === null || $solvedDay->format('H:i:s') !== '00:00:00') {
            $solvedDay = $solvedDay ?? $solve->trackedAt;
            $solvedDay = $zone !== null ? $solvedDay->setTimezone($zone) : $solvedDay;
        }

        $solved = self::period($solvedDay, $solve->precision);

        if ($solved > self::period($sinceDay, $solve->precision)) {
            return true;
        }

        $earliestDay = $zone !== null ? $sinceDay : $sinceDay->modify('-1 day');

        return $solved >= self::period($earliestDay, $solve->precision) && $solve->trackedAt >= $since;
    }

    /**
     * The day - or, of a solve known to its month or year only, the first day of that month or year.
     */
    private static function period(DateTimeImmutable $day, DatePrecision $precision): string
    {
        return $precision->anchorOf($day)->format('Y-m-d');
    }
}
