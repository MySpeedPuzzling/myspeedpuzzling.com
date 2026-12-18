<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * The season facts box of a public league page (GetLeaguePublicHead, docs/features/leagues/README.md "Public"): the
 * first and last night, the weekday and time when every night shares them, the places, how many teams in how many
 * divisions. Read only from the regular nights (not make-ups) of counting weeks whose event is publicly visible - a
 * draft event's night never shows its date, time or place here; a week without such a night is dated by its own
 * `starts_on`.
 */
readonly final class LeagueSeasonFacts
{
    public const int PLACES_SHOWN = 3;

    /**
     * @param null|int $weekday ISO-8601 (1 = Monday) - only when every night with a known start shares it
     * @param null|string $time `H:i` in the nights' own zone - only when every night with a known start shares it (and the weekday)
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
        $places = [];
        $dayUnknown = false;

        foreach ($nights as $night) {
            $zone = new DateTimeZone(RoundTimezone::resolve($night['timezone'], $night['country'], $night['series_country']));
            $local = (new DateTimeImmutable($night['starts_at'], $utc))->setTimezone($zone);
            $firstNightDayOfWeek[strtolower($night['week_id'])] ??= $local->format('Y-m-d');

            // A night whose day is not known yet: no weekday is common to every night (RoundDay)
            if (($night['day_known'] ?? true) === false) {
                $dayUnknown = true;
            } elseif ($night['time_known']) {
                $slots[$local->format('N|H:i')] = true;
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

        if (count($slots) === 1 && $dayUnknown === false) {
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
}
