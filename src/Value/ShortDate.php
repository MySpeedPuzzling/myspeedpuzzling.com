<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeInterface;
use IntlDateFormatter;
use SpeedPuzzling\Web\Services\DateLocale;

/**
 * A day in as little room as it needs: "8 Oct 2026" in English, "08.10.2026" in the other languages - where a table, an
 * e-mail or a sentence has no place for more. In the zone the date is in.
 */
final class ShortDate
{
    public static function day(DateTimeInterface $date, null|string $locale): string
    {
        return self::formatted($date, $locale, 'd MMM y', 'd.m.Y');
    }

    /** "8 Oct 2026, 19:30" / "08.10.2026 19:30" */
    public static function dayAndTime(DateTimeInterface $date, null|string $locale): string
    {
        return self::formatted($date, $locale, 'd MMM y, HH:mm', 'd.m.Y H:i');
    }

    private static function formatted(DateTimeInterface $date, null|string $locale, string $english, string $others): string
    {
        $locale = DateLocale::of($locale ?? 'en');

        if (!str_starts_with($locale, 'en')) {
            return $date->format($others);
        }

        $formatted = new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $date->getTimezone(), IntlDateFormatter::GREGORIAN, $english)->format($date);

        return is_string($formatted) ? $formatted : $date->format($others);
    }
}
