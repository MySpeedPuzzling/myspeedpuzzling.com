<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Value\League\LeagueRules;

/**
 * What switching to divisions from the event asks (moving-divisions.md Part 1), for every write of the rules
 * (SetLeagueDivisionSettings, EditLeague): refused while somebody is linked to teams of two divisions - a person is one
 * team for the whole league then (LeagueDivisionLinks); the events' divisions are mapped by name. Switching back, or
 * staying, asks nothing.
 */
readonly final class LeagueDivisionsFromSwitch
{
    public function __construct(
        private LeagueDivisionLinks $leagueDivisionLinks,
        private LeagueDivisionRepository $leagueDivisionRepository,
        private LeagueEventDivisionMapping $leagueEventDivisionMapping,
    ) {
    }

    /**
     * @throws LeagueLinkRefused TEAMS_IN_SEVERAL_DIVISIONS, naming the participants
     */
    public function beforeChange(League $league, LeagueRules $rules): void
    {
        if ($rules->divisionsFromEvent() === false || $league->divisionsFromEvent()) {
            return;
        }

        $several = $this->leagueDivisionLinks->teamsInSeveralDivisions($league);

        if ($several !== []) {
            throw new LeagueLinkRefused(LeagueLinkRefused::TEAMS_IN_SEVERAL_DIVISIONS, array_map(strval(...), array_keys($several)));
        }

        $this->leagueEventDivisionMapping->fill($league, $this->leagueDivisionRepository->ofLeague($league));
    }
}
