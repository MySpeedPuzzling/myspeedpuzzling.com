<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Api;

use SpeedPuzzling\Web\Value\League\LeagueValueFormat;

/**
 * A league number as text in its unit (LeagueValueFormat - a closed fact, so any scoring mode, side rule or award
 * line formats generically, never by a strategy key) - the same text the organiser page shows
 * (templates/league_manage/_value.html.twig): seconds as h:mm:ss / m:ss, basis points as "97.50 %", hundredths with two
 * decimals, points and counts as they are. Null stays null.
 */
final class LeagueValueText
{
    public static function of(null|int $value, LeagueValueFormat $format): null|string
    {
        if ($value === null) {
            return null;
        }

        return match ($format) {
            LeagueValueFormat::Seconds => self::duration($value),
            LeagueValueFormat::BasisPoints => number_format($value / 100, 2, '.', '') . ' %',
            LeagueValueFormat::Hundredths => number_format($value / 100, 2, '.', ''),
            LeagueValueFormat::Points, LeagueValueFormat::Count => (string) $value,
        };
    }

    private static function duration(int $seconds): string
    {
        $sign = $seconds < 0 ? '-' : '';
        $seconds = abs($seconds);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $rest = $seconds % 60;

        return $hours > 0
            ? sprintf('%s%d:%02d:%02d', $sign, $hours, $minutes, $rest)
            : sprintf('%s%d:%02d', $sign, $minutes, $rest);
    }
}
