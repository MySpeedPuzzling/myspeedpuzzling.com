<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Nobody is woken up by something that can wait: from eight in the morning to ten in the evening by their own clock
 */
final class DayHours
{
    public const int FROM = 8;
    public const int UNTIL = 22;

    public static function isDay(DateTimeImmutable $now, DateTimeZone $zone): bool
    {
        $hour = (int) $now->setTimezone($zone)->format('G');

        return $hour >= self::FROM && $hour < self::UNTIL;
    }

    /**
     * Ten in the evening of the day $moment is in
     */
    public static function endOf(DateTimeImmutable $moment, DateTimeZone $zone): DateTimeImmutable
    {
        return $moment->setTimezone($zone)->setTime(self::UNTIL, 0);
    }

    public static function isSameDay(DateTimeImmutable $one, DateTimeImmutable $other, DateTimeZone $zone): bool
    {
        return $one->setTimezone($zone)->format('Y-m-d') === $other->setTimezone($zone)->format('Y-m-d');
    }
}
