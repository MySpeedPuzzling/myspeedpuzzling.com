<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Query\GetCompetitionPermissions;
use SpeedPuzzling\Web\Query\GetLeagueCandidateRounds;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueCandidateRound;

/**
 * The rounds the organiser pages offer for a league's weeks (plan v2 ORG, J16): the rounds of the league's category of
 * the events under its home, and of every other event the organiser may edit (an admin: only the home's - and the event
 * asked for). The handlers check the rights again (LeagueRounds::weekRound()).
 */
readonly final class LeagueCandidateRounds
{
    public function __construct(
        private GetLeagueCandidateRounds $getLeagueCandidateRounds,
        private GetCompetitionPermissions $getCompetitionPermissions,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<LeagueCandidateRound>
     */
    public function of(League $league, string $playerId, bool $isAdmin, null|string $onlyCompetitionId = null): array
    {
        $competitionIds = $isAdmin ? [] : $this->getCompetitionPermissions->forPlayer($playerId)->editableCompetitionIds();

        if ($onlyCompetitionId !== null && ($isAdmin || in_array(strtolower($onlyCompetitionId), $competitionIds, true))) {
            $competitionIds[] = strtolower($onlyCompetitionId);
        }

        return $this->getLeagueCandidateRounds->forLeague(
            $league->category,
            $league->series?->id->toString(),
            $league->organization?->id->toString(),
            $competitionIds,
            $onlyCompetitionId,
            // One event's nights (add nights) all; the weeks page only those near the league's own
            $onlyCompetitionId === null ? $league->id->toString() : null,
            $this->clock->now(),
        );
    }
}
