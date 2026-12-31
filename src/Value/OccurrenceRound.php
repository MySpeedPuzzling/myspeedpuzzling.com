<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * A round as the events page dates it (OccurrenceDates::sessions()): its start instant and the zone its day is read in
 * (RoundTimezone::resolve() of the round's zone, the event's and the series' country). `zoneAssumed`: nobody said where
 * the event is (RoundTimezone::isAssumed()); `hasResults`: the round has a time logged (not suspicious) or published
 * official results; `resultsCount`: how many its page lists for this viewer, the larger of its
 * two lists (ShownRoundResults); `category`: RoundCategory's value; `puzzleNames`: its revealed round puzzles' names (never a secret
 * one) - those four only GetEventOccurrences reads (OccurrenceRounds::SQL_JOIN_WITH_RESULTS).
 */
readonly final class OccurrenceRound
{
    /**
     * @param list<string> $puzzleNames
     */
    public function __construct(
        public string $id,
        public string $name,
        public DateTimeImmutable $startsAt,
        public string $zone,
        public bool $zoneAssumed = false,
        public bool $hasResults = false,
        public null|string $category = null,
        public array $puzzleNames = [],
        // false = only the day is known, $startsAt is noon of it (CompetitionRound::$startTimeKnown)
        public bool $startTimeKnown = true,
        // false = played on one of the 7 days from $startsAt, which one is not known yet: it dates its session as that
        // whole week, never as its first day (RoundDay)
        public bool $dayKnown = true,
        public int $resultsCount = 0,
    ) {
    }

    /**
     * The calendar day the round starts on in its zone, at 00:00 UTC
     */
    public function localDay(): DateTimeImmutable
    {
        return OccurrenceDates::localDay($this->startsAt, $this->zone);
    }

    /**
     * The last calendar day the round may be on: its day, or the last of its week while that is not known (RoundDay)
     */
    public function lastLocalDay(): DateTimeImmutable
    {
        return $this->dayKnown ? $this->localDay() : $this->localDay()->modify(sprintf('+%d days', RoundDay::DAYS_OF_WEEK - 1));
    }
}
