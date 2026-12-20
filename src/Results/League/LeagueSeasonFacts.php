<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * The season facts box of a public league page (GetLeaguePublicHead, docs/features/leagues/README.md "Public"): the
 * first and last night, the weekday and time when the season really is weekly ("Every Saturday from 12:30" - never said of
 * a fortnightly or monthly one, isWeekly()), the places, how many teams in how many
 * divisions. Read only from the regular nights (not make-ups) of counting weeks whose event is publicly visible - a
 * draft event's night never shows its date, time or place here; a week without such a night is dated by its own
 * `starts_on`.
 */
readonly final class LeagueSeasonFacts
{
    public const int PLACES_SHOWN = 3;
    // "Every …" is said from this many dates on, with at most this many breaks (a holiday), none longer than this many days
    public const int WEEKLY_DATES_MIN = 3;
    public const int WEEKLY_BREAKS_MAX = 2;
    public const int WEEKLY_BREAK_DAYS_MAX = 28;

    /**
     * @param null|int $weekday ISO-8601 (1 = Monday) - only when every night shares it and the time, and the dates are weekly
     * @param null|string $time `H:i` in the nights' own zone - null exactly when $weekday is
     * @param list<string> $places distinct, in the order of the nights, at most PLACES_SHOWN
     */
    public function __construct(
        public null|DateTimeImmutable $firstDay,
        public null|DateTimeImmutable $lastDay,
        public int $weeks,
        public null|int $weekday,
        public null|string $time,
        public array $places,
        public bool $morePlaces,
        public int $teams,
        public int $divisions,
        // Without the teams that have no division in a league with divisions - what visitors are told
        public int $teamsInTables = 0,
    ) {
    }

    public static function empty(): self
    {
        return new self(null, null, 0, null, null, [], false, 0, 0);
    }

    /**
     * @param list<array{id: string, starts_on: null|string}> $weeks the counting weeks, in order
     * @param list<array{week_id: string, starts_at: string, timezone: null|string, country: null|string, series_country: null|string, time_known: bool, day_known?: bool, place: null|string}> $nights by start
     */
    public static function fromRows(array $weeks, array $nights, int $teams, int $divisions, int $teamsInTables): self
    {
        $utc = new DateTimeZone('UTC');
        /** @var array<string, string> $firstNightDayOfWeek week id => Y-m-d */
        $firstNightDayOfWeek = [];
        /** @var array<string, true> $slots weekday|time */
        $slots = [];
        /** @var array<string, true> $dates Y-m-d of every night, in its own zone */
        $dates = [];
        $places = [];
        // A night whose day or time is not known yet: nothing can be said of every night (RoundDay)
        $startUnknown = false;

        foreach ($nights as $night) {
            $zone = new DateTimeZone(RoundTimezone::resolve($night['timezone'], $night['country'], $night['series_country']));
            $local = (new DateTimeImmutable($night['starts_at'], $utc))->setTimezone($zone);
            $firstNightDayOfWeek[strtolower($night['week_id'])] ??= $local->format('Y-m-d');

            if (($night['day_known'] ?? true) === false || $night['time_known'] === false) {
                $startUnknown = true;
            } else {
                $slots[$local->format('N|H:i')] = true;
                $dates[$local->format('Y-m-d')] = true;
            }

            $place = trim((string) $night['place']);

            if ($place !== '' && !in_array($place, $places, true)) {
                $places[] = $place;
            }
        }

        $days = [];

        foreach ($weeks as $week) {
            $day = $week['starts_on'] ?? $firstNightDayOfWeek[strtolower($week['id'])] ?? null;

            if ($day !== null) {
                $days[] = substr($day, 0, 10);
            }
        }

        sort($days);
        $weekday = null;
        $time = null;

        if (count($slots) === 1 && $startUnknown === false && self::isWeekly(array_map(strval(...), array_keys($dates)))) {
            [$weekdayPart, $time] = explode('|', array_key_first($slots));
            $weekday = (int) $weekdayPart;
        }

        return new self(
            firstDay: $days !== [] ? new DateTimeImmutable($days[0], $utc) : null,
            lastDay: $days !== [] ? new DateTimeImmutable($days[count($days) - 1], $utc) : null,
            weeks: count($weeks),
            weekday: $weekday,
            time: $time,
            places: array_slice($places, 0, self::PLACES_SHOWN),
            morePlaces: count($places) > self::PLACES_SHOWN,
            teams: $teams,
            divisions: $divisions,
            teamsInTables: $teamsInTables,
        );
    }

    /**
     * Dates 7 days apart, a skipped week here and there aside: at least WEEKLY_DATES_MIN of them, at least two 7-day steps
     * for every longer one, few and short breaks. Fortnightly, monthly and "the first two Saturdays of a month" are not.
     *
     * @param list<string> $dates distinct Y-m-d, all of one weekday
     */
    private static function isWeekly(array $dates): bool
    {
        if (count($dates) < self::WEEKLY_DATES_MIN) {
            return false;
        }

        sort($dates);
        $utc = new DateTimeZone('UTC');
        $breaks = [];

        for ($i = 1; $i < count($dates); $i++) {
            $days = (int) (new DateTimeImmutable($dates[$i - 1], $utc))->diff(new DateTimeImmutable($dates[$i], $utc))->days;

            if ($days !== 7) {
                $breaks[] = $days;
            }
        }

        $weekly = count($dates) - 1 - count($breaks);

        return count($breaks) <= self::WEEKLY_BREAKS_MAX
            && $weekly >= 2 * count($breaks)
            && ($breaks === [] || max($breaks) <= self::WEEKLY_BREAK_DAYS_MAX);
    }
}
