<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueRoster;

use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * What a league roster lands in (GetLeagueRosterTargets): the league's divisions and sides, its events with the rounds
 * of its weeks, and its teams by ticket. `stateHash` covers the teams and tickets - the confirm is refused when they
 * changed since the preview.
 */
readonly final class LeagueRosterTargets
{
    /**
     * @param list<array{id: string, name: string}> $divisions
     * @param list<array{id: string, name: string}> $sides
     * @param list<LeagueRosterEvent> $events
     * @param array<string, array{entrantId: string, name: string, removed: bool, divisionId: null|string, sideId: null|string}> $teamsByTicket ticket key => its team
     * @param array<string, string> $eventOfTicket ticket key => the league event a participant holds it in
     */
    public function __construct(
        public string $leagueId,
        public string $name,
        public RoundCategory $category,
        public array $divisions,
        public array $sides,
        public array $events,
        public array $teamsByTicket,
        public array $eventOfTicket,
        /** The league's teams, removed ones included - what League::MAX_ENTRANTS counts */
        public int $teamCount,
        public string $stateHash,
    ) {
    }

    public function event(string $competitionId): null|LeagueRosterEvent
    {
        foreach ($this->events as $event) {
            if ($event->id === $competitionId) {
                return $event;
            }
        }

        return null;
    }

    public function hasDivision(string $divisionId): bool
    {
        return in_array($divisionId, array_column($this->divisions, 'id'), true);
    }

    public function hasSide(string $sideId): bool
    {
        return in_array($sideId, array_column($this->sides, 'id'), true);
    }

    public function divisionName(null|string $divisionId): null|string
    {
        foreach ($this->divisions as $division) {
            if ($division['id'] === $divisionId) {
                return $division['name'];
            }
        }

        return null;
    }

    public function sideName(null|string $sideId): null|string
    {
        foreach ($this->sides as $side) {
            if ($side['id'] === $sideId) {
                return $side['name'];
            }
        }

        return null;
    }
}
