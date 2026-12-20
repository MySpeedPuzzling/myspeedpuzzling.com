<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Value\OnlineJoinMember;

/**
 * What a check-in does in one pair or team round (VenueTeamPlanner decides it, VenueTeamWriter does it)
 */
readonly final class VenueTeamPlan
{
    /**
     * @param list<OnlineJoinMember> $members who joins the pair/team with them (nobody who is in it already)
     */
    public function __construct(
        public CompetitionRound $round,
        // Their own entry in the round - null: they have none yet
        public null|CompetitionParticipantRound $ownRow,
        // The pair/team they are in already, or the partner's they join - null: a new one
        public null|CompetitionTeam $team,
        // They are in it already: nothing changes
        public bool $alreadyIn = false,
        public array $members = [],
        public null|string $teamName = null,
    ) {
    }
}
