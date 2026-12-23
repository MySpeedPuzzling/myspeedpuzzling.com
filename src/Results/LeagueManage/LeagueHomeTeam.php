<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

/**
 * A team that manages a league because of where the league lives (GetLeagueHomeTeams): its series' or its organization's.
 * `kind` = LeagueHomeChoice::SERIES / ORGANIZATION - or MANAGERS: the league's own managers, who manage this league only
 * (docs/features/leagues/managers.md).
 */
readonly final class LeagueHomeTeam
{
    public const string MANAGERS = 'league';

    /**
     * @param list<LeagueHomePerson> $people the creator first, then by name
     */
    public function __construct(
        public string $kind,
        public string $id,
        public string $name,
        public array $people,
    ) {
    }

    /**
     * @param list<self> $teams
     *
     * @return list<LeagueHomePerson> everybody once
     */
    public static function people(array $teams): array
    {
        $people = [];

        foreach ($teams as $team) {
            foreach ($team->people as $person) {
                $people[$person->playerId] ??= $person;
            }
        }

        return array_values($people);
    }
}
