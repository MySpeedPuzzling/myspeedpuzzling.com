<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;
use SpeedPuzzling\Web\Value\League\LeagueWizardWeekPlan;

/**
 * The league wizard's "Where and when do you play?" (creation-wizard.md "A league", J5): one draft event per place
 * holding all its nights (AddCompetition under an organization home, AddEdition of a series home), a round per night
 * and division (AddCompetitionRound), the divisions (SetLeagueDivisions) and sides (SetLeagueGroups), then the weeks
 * with their nights (SetLeagueWeeks); groups sharing a round: the events' divisions too (SetCompetitionDivisions) and the
 * league's divisions taken from the event - one transaction under the league's lock. A league that has weeks already gets
 * nothing (a re-sent page, or weeks set on the league's own pages): the wizard never re-writes weeks, so nothing is
 * created twice and no week added elsewhere is lost. An orchestration of existing messages.
 */
readonly final class SetUpLeagueWizardPlaces implements SerializedByLock
{
    /**
     * @param list<AddCompetition|AddEdition> $events
     * @param list<AddCompetitionRound> $rounds each of an event of $events
     * @param list<string> $divisions names, in order - empty = no divisions
     * @param list<string> $sides names, in order - empty = no sides
     * @param list<LeagueWizardWeekPlan> $weeks every round of $rounds in exactly one week
     * @param list<SetCompetitionDivisions> $eventDivisions each of an event of $events - given = the groups share a round
     * @param bool $sidesRankedApart each side has its own tables (LeagueSideTables::Own)
     */
    public function __construct(
        public string $leagueId,
        public string $actingPlayerId,
        public array $events,
        public array $rounds,
        public array $divisions,
        public array $sides,
        public array $weeks,
        public array $eventDivisions = [],
        public bool $sidesRankedApart = false,
    ) {
        $eventIds = [];

        foreach ($events as $event) {
            $eventIds[$event->competitionId->toString()] = true;
        }

        foreach ($eventDivisions as $divisionsOfEvent) {
            if (isset($eventIds[strtolower($divisionsOfEvent->competitionId)]) === false) {
                throw new \InvalidArgumentException('Divisions are set on an event the wizard creates.');
            }
        }

        $roundIds = [];

        foreach ($rounds as $round) {
            if (isset($eventIds[strtolower($round->competitionId)]) === false) {
                throw new \InvalidArgumentException('Every night belongs to an event the wizard creates.');
            }

            $roundIds[$round->roundId->toString()] = true;
        }

        foreach ($weeks as $week) {
            foreach ($week->rounds as $weekRound) {
                if (isset($roundIds[$weekRound['roundId']]) === false) {
                    throw new \InvalidArgumentException('Every night of a week is a round the wizard creates.');
                }

                if ($weekRound['division'] !== null && in_array($weekRound['division'], $divisions, true) === false) {
                    throw new \InvalidArgumentException('A night is for a division of the list.');
                }
            }
        }
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
