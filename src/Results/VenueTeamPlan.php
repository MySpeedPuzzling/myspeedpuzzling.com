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
     * @param list<CompetitionParticipantRound> $leaving
     */
    public function __construct(
        public CompetitionRound $round,
        // Their own entry in the round - null: they have none yet
        public null|CompetitionParticipantRound $ownRow,
        // The pair/team they are in already, or the partner's they join - null: a new one
        public null|CompetitionTeam $team,
        // They are in it already: nothing changes but its name, while it has none ($teamName)
        public bool $alreadyIn = false,
        public array $members = [],
        public null|string $teamName = null,
        // Who goes out of the pair/team a guest's form had put together, by a host's yes: the person themselves - or, where the
        // place is theirs by the organiser's list, whoever joined them
        public array $leaving = [],
    ) {
    }
}
