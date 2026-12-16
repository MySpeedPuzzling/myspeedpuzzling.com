<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use DateTimeImmutable;
use IntlDateFormatter;

/**
 * The weekday names of the league wizard in the page's language (ICU), Monday first
 */
final readonly class LeagueWizardWeekdays
{
    /**
     * @return array<int, string> ISO weekday (1 = Monday) => name
     */
    public static function names(string $locale): array
    {
        $formatter = new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', null, 'EEEE');
        $monday = new DateTimeImmutable('2024-01-01 12:00:00 UTC');
        $names = [];

        for ($day = 1; $day <= 7; $day++) {
            $name = $formatter->format($monday->modify(sprintf('+%d days', $day - 1)));
            $names[$day] = is_string($name) ? $name : (string) $day;
        }

        return $names;
    }
}
