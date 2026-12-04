<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\League\LeagueWizardNight;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * The league wizard's calendar (docs/features/competitions-management/creation-wizard.md "A league"): which night each
 * place plays in each week. Week k is the 7 days from the season's first night + 7 (k - 1), so the places of one week
 * share it whatever their weekday ("Mondays at one place, Tuesdays at the other" = one week); a place plays on the first
 * day of its weekday inside the week. Each night's start is its own local date and time in the league's zone, so a
 * season across a daylight saving change keeps the typed time. Pure.
 */
final readonly class LeagueWizardSeason
{
    /**
     * @param list<array{weekday: int, startTime: string}> $places ISO weekday (1 = Monday), "HH:MM"
     *
     * @return list<LeagueWizardNight> by week, then place
     */
    public static function nights(DateTimeImmutable $firstNight, int $weeks, array $places, string $timezone): array
    {
        $nights = [];

        for ($week = 1; $week <= $weeks; $week++) {
            foreach ($places as $placeIndex => $place) {
                $day = self::dayOf($firstNight, $week, $place['weekday']);
                $nights[] = new LeagueWizardNight(
                    place: $placeIndex,
                    week: $week,
                    day: $day,
                    startsAt: RoundTimezone::toInstant($day->format('Y-m-d') . ' ' . $place['startTime'], $timezone),
                );
            }
        }

        return $nights;
    }

    /**
     * The first day of week $week (1-based)
     */
    public static function weekStart(DateTimeImmutable $firstNight, int $week): DateTimeImmutable
    {
        return $firstNight->setTime(0, 0)->modify(sprintf('+%d days', 7 * ($week - 1)));
    }

    /**
     * The day a place with that ISO weekday plays in week $week - the week after the last one is the awards night's
     */
    public static function dayOf(DateTimeImmutable $firstNight, int $week, int $weekday): DateTimeImmutable
    {
        $start = self::weekStart($firstNight, $week);
        $offset = ($weekday - (int) $start->format('N') + 7) % 7;

        return $start->modify(sprintf('+%d days', $offset));
    }
}
