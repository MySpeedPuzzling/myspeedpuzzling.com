<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetCompetitionRoundsForManagement;
use SpeedPuzzling\Web\Results\EventRound;
use SpeedPuzzling\Web\Value\EventTime;
use SpeedPuzzling\Web\Value\League\LeagueNightState;
use SpeedPuzzling\Web\Value\RoundDay;

/**
 * The rounds of one event for its organiser (Overview, Rounds, Results): when each is played at the venue and what it waits for -
 * the same states as a league's nights (LeagueNightState), so LeagueNightsNow picks the one to work on. Two statements.
 */
readonly final class EventRounds
{
    public function __construct(
        private GetCompetitionRoundsForManagement $getCompetitionRoundsForManagement,
        private OfficialResultsRounds $officialResultsRounds,
        private GetCompetitionEvents $getCompetitionEvents,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param bool $withPublicPages the address of each round's public results page too (a statement more)
     *
     * @return list<EventRound> by start
     */
    public function of(string $competitionId, bool $withPublicPages = false): array
    {
        $now = $this->clock->now();
        $managed = [];

        foreach ($this->getCompetitionRoundsForManagement->ofCompetition($competitionId) as $round) {
            $managed[$round->id] = $round;
        }

        $rounds = [];

        foreach ($this->officialResultsRounds->ofRounds($competitionId, $managed, $withPublicPages ? $this->getCompetitionEvents->referenceById($competitionId) : null) as $resultsRound) {
            $round = $managed[$resultsRound->id()];
            $results = $resultsRound->overview;
            $zone = new DateTimeZone($round->timezone);
            $day = $round->startsAt->setTimezone($zone)->format('Y-m-d');
            $today = $now->setTimezone($zone)->format('Y-m-d');
            // A round whose day is not known yet is on some day of its week (RoundDay): never "today", to come until its
            // week is over, begun from its latest start
            $lastDay = $round->dayKnown ? $day : new DateTimeImmutable($day)->modify(sprintf('+%d days', RoundDay::DAYS_OF_WEEK - 1))->format('Y-m-d');

            $rounds[] = new EventRound(
                round: $round,
                results: $results,
                day: new DateTimeImmutable($day, new DateTimeZone('UTC')),
                time: $round->startTimeKnown ? new EventTime($round->startsAt, $round->timezone, $round->timezoneAssumed) : null,
                today: $round->dayKnown && $day === $today,
                toCome: $lastDay >= $today && ($round->dayKnown === false || $day > $today),
                otherYear: substr($day, 0, 4) !== substr($today, 0, 4),
                state: $lastDay < $today && $results->entriesTotal === 0 && $results->resultsPublishedAt === null
                    ? null
                    : LeagueNightState::of($results->resultsPublishedAt !== null, RoundDay::latestStart($round->startsAt, $round->dayKnown) <= $now, $results->entriesTotal, $results->entriesWithResult, $day, $today),
                entries: $results->entriesTotal,
                withResult: $results->entriesWithResult,
                official: $resultsRound,
            );
        }

        return $rounds;
    }
}
