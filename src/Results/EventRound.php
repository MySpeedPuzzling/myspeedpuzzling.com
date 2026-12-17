<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\EventTime;
use SpeedPuzzling\Web\Value\League\LeagueNightState;

/**
 * One round of an event as its manage pages show it (EventRounds): the day it is played on at the venue and how far its
 * results are.
 */
readonly final class EventRound implements RoundToWorkOn
{
    public function __construct(
        public CompetitionRoundForManagement $round,
        public RoundResultsOverview $results,
        // Its local day (midnight UTC)
        public DateTimeImmutable $day,
        // Null = only its day is known
        public null|EventTime $time,
        public bool $today,
        public bool $toCome,
        // Played in another year than now - its day alone would not say which
        public bool $otherYear,
        // Null for a past round nobody is in: there is nothing to enter and it never asks for it
        public null|LeagueNightState $state,
        // People, pairs or teams in the round, and how many of them have a result
        public int $entries,
        public int $withResult,
        // The same round as the official results tools take it - its public page only when asked for (EventRounds)
        public OfficialResultsRound $official,
    ) {
    }
}
