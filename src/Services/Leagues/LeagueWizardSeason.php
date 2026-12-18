<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\League\LeagueWizardCalendarWeek;
use SpeedPuzzling\Web\Value\League\LeagueWizardNight;
use SpeedPuzzling\Web\Exceptions\InvalidLocalTime;
use SpeedPuzzling\Web\Exceptions\LeagueWizardNightTimeRefused;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * The league wizard's calendar (docs/features/competitions-management/creation-wizard.md "A league"): which night each
 * place plays in each week. The season is cut into 7 days from its first night (calendar()); a week the organiser
 * skips has no nights and no number, and the season runs on until every week is played. The places of one week share it
 * whatever their weekday ("Mondays at one place, Tuesdays at the other" = one week); a place plays on the first day of
 * its weekday inside the week. Each night's start is its own local date and time, so a season across a daylight saving
 * change keeps the typed time, in each place's own zone. A place whose day changes plays on the day picked for each
 * week, else on a day not known yet (nights()). Pure.
 */
final readonly class LeagueWizardSeason
{
    /**
     * Every 7 days from the first night to the last played week, the skipped ones among them. The first week is always
     * played - skipping it would only move the first night.
     *
     * @param list<DateTimeImmutable> $skipped any day of each week without puzzling - days outside the season are ignored
     *
     * @return list<LeagueWizardCalendarWeek>
     */
    public static function calendar(DateTimeImmutable $firstNight, int $weeks, array $skipped = []): array
    {
        $start = $firstNight->setTime(0, 0);
        $skippedPositions = [];

        foreach ($skipped as $day) {
            $days = (int) $start->diff($day->setTime(0, 0))->format('%r%a');

            if ($days >= 7) {
                $skippedPositions[intdiv($days, 7)] = true;
            }
        }

        $calendar = [];

        for ($position = 0, $week = 1; $week <= $weeks; $position++) {
            $isSkipped = isset($skippedPositions[$position]);
            $calendar[] = new LeagueWizardCalendarWeek($start->modify(sprintf('+%d days', 7 * $position)), $isSkipped ? null : $week);
            $week += $isSkipped ? 0 : 1;
        }

        return $calendar;
    }

    /**
     * A place whose day changes (weekday null) plays on the day picked for the week (`days`, by the week's first day,
     * a day of that week) - a week without one has its night on the week's first day with its day not known yet
     * (RoundDay), never a made-up day.
     *
     * @param list<LeagueWizardCalendarWeek> $calendar
     * @param list<array{weekday: null|int, startTime: string, timezone: string, days?: array<string, DateTimeImmutable>}> $places
     *        ISO weekday (1 = Monday) or null = the day changes, "HH:MM", the place's IANA zone, the days picked
     *
     * @return list<LeagueWizardNight> by week, then place
     *
     * @throws LeagueWizardNightTimeRefused a start skipped or doubled by a clock change at its place
     */
    public static function nights(array $calendar, array $places): array
    {
        $nights = [];

        foreach ($calendar as $calendarWeek) {
            if ($calendarWeek->week === null) {
                continue;
            }

            foreach ($places as $placeIndex => $place) {
                $picked = $place['days'][$calendarWeek->startsOn->format('Y-m-d')] ?? null;
                $dayKnown = $place['weekday'] !== null || $picked !== null;
                $day = match (true) {
                    $place['weekday'] !== null => self::dayOf($calendarWeek->startsOn, $place['weekday']),
                    $picked !== null => $picked,
                    default => $calendarWeek->startsOn,
                };

                try {
                    $startsAt = RoundTimezone::toInstant($day->format('Y-m-d') . ' ' . $place['startTime'], $place['timezone']);
                } catch (InvalidLocalTime) {
                    throw new LeagueWizardNightTimeRefused($placeIndex, $day);
                }

                $nights[] = new LeagueWizardNight(
                    place: $placeIndex,
                    week: $calendarWeek->week,
                    day: $day,
                    startsAt: $startsAt,
                    dayKnown: $dayKnown,
                );
            }
        }

        return $nights;
    }

    /**
     * The day a place with that ISO weekday plays in the week starting on $weekStart
     */
    public static function dayOf(DateTimeImmutable $weekStart, int $weekday): DateTimeImmutable
    {
        $offset = ($weekday - (int) $weekStart->format('N') + 7) % 7;

        return $weekStart->modify(sprintf('+%d days', $offset));
    }
}
