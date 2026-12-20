<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A partner somebody waiting for a host named for a pair or team round (VenueWaitingTeam): the name as typed and who of
 * the event it may be. The host says who it is
 */
readonly final class VenueNamedPartner
{
    /**
     * @param list<VenueNameCandidate> $candidates exact ones first
     * @param list<string> $unavailable
     */
    public function __construct(
        public string $name,
        public array $candidates,
        // The one clear answer, taken without a word (VenueTeamPlanner::byHost()): somebody of the list without an account who
        // has not come (their id), or VenueTeamPlanner::NEW_PERSON - null: the host has to choose
        public null|string $suggested,
        // Somebody at the event has the name: a new person needs something that tells them apart
        public bool $nameTaken,
        // Participant ids of those who can not be chosen: they play with others, and no place is left there
        public array $unavailable = [],
    ) {
    }
}
