<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Query\GetLeagueManagerRounds;

/**
 * Whether a viewer reads a league's round as its organiser - its results before they are published - and may enter and
 * publish them: whoever edits the round's event, and the managers of THIS league (docs/features/leagues/managers.md).
 * Results only: everything about the event itself stays on LeagueHomeAccess::canEditCompetition() / COMPETITION_EDIT.
 */
readonly final class LeagueRoundRights
{
    public function __construct(
        private LeagueHomeAccess $leagueHomeAccess,
        private GetLeagueManagerRounds $getLeagueManagerRounds,
    ) {
    }

    /**
     * @param null|string $viewerPlayerId null = the internal API
     */
    public function mayWorkWithResults(null|string $viewerPlayerId, string $leagueId, string $roundId, string $competitionId): bool
    {
        return $this->leagueHomeAccess->canEditCompetition($viewerPlayerId, $competitionId)
            || ($viewerPlayerId !== null && $this->getLeagueManagerRounds->forPlayer($viewerPlayerId)->hasRound($roundId, $leagueId));
    }

    /**
     * May a person of this event be named among the league's people (its teams' links, a refusal's words): an event the
     * viewer edits, or one with a round they manage in this league.
     */
    public function mayNamePeopleOf(null|string $viewerPlayerId, string $leagueId, string $competitionId): bool
    {
        return $this->leagueHomeAccess->canEditCompetition($viewerPlayerId, $competitionId)
            || ($viewerPlayerId !== null && $this->getLeagueManagerRounds->forPlayer($viewerPlayerId)->hasEvent($competitionId, $leagueId));
    }

    /**
     * Neither on the team of the league's home nor an editor of the event: a league's manager as far as this event goes. A
     * night of it they take out of the league they could never put back, and its people beyond the league's nights are not
     * theirs to know. Null = the internal API, never only a manager.
     */
    public function isOnlyManagerFor(null|string $playerId, League $league, string $competitionId): bool
    {
        return $playerId !== null
            && $this->leagueHomeAccess->isOnHomeTeam($playerId, $league->series, $league->organization) === false
            && $this->leagueHomeAccess->canEditCompetition($playerId, $competitionId) === false;
    }
}
