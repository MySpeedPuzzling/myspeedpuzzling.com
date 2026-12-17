<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\PuzzlePlan;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetLeagueParticipantEntrants;
use SpeedPuzzling\Web\Results\League\LeaguePublicHead;
use SpeedPuzzling\Web\Results\League\LeagueTeamPuzzle;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Value\League\LeaguePlanVisibility;

/**
 * "Your puzzle" on a league's public page (docs/features/leagues/puzzle-plan.md "Who sees the plan"): the puzzles of the
 * signed-in player's own teams, one per team - a player may have a team in each division -
 * the earlier night first. Only LeagueDetailController
 * asks, outside the table part that guests share; what it returns belongs to this player and goes into nothing cached.
 *
 * Only for a link that is more than the player's own word (ParticipantLinkMethod::isConfirmed()) - by default anybody may
 * pick an unlinked name from an event's list, a rival's too.
 *
 * Nothing is read unless the organisers opened the plan to the teams; one statement for a player of no team.
 */
readonly final class LeagueTeamPuzzles
{
    public function __construct(
        private GetLeagueParticipantEntrants $getLeagueParticipantEntrants,
        private LeaguePuzzlePlanReader $leaguePuzzlePlanReader,
        private HiddenPlayers $hiddenPlayers,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<LeagueTeamPuzzle>
     */
    public function ofPlayer(LeaguePublicHead $head, string $playerId): array
    {
        if ($head->planVisibility === LeaguePlanVisibility::Organisers || $head->isPublic() === false) {
            return [];
        }

        $participants = $this->getLeagueParticipantEntrants->read($head->id);
        $teamIds = $participants['identity']->confirmedTeamsOfPlayer($playerId);

        if ($teamIds === []) {
            return [];
        }

        $source = $this->leaguePuzzlePlanReader->source($head->id, $participants);
        $now = new TeamPuzzlesNow($source, $this->leaguePuzzlePlanReader->planOf($source, null), $head->planVisibility, $this->clock->now());
        $puzzles = [];

        foreach ($teamIds as $teamId) {
            $puzzle = $now->ofTeam($teamId);

            if ($puzzle !== null) {
                $withBlocked = array_intersect($participants['identity']->playersOfTeam($teamId), $this->hiddenPlayers->ids()) !== [];
                $puzzles[] = $withBlocked ? $puzzle->withoutTeamName() : $puzzle;
            }
        }

        usort($puzzles, static fn (LeagueTeamPuzzle $one, LeagueTeamPuzzle $other): int => [$one->localStart, $one->teamName] <=> [$other->localStart, $other->teamName]);

        return $puzzles;
    }
}
