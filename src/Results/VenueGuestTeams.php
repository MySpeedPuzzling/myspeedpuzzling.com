<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What the partners somebody named at check-in come to without a host (VenueTeamPlanner::forGuest()): the pairs/teams that
 * are clear, and the rounds where a host has to say who it is
 */
readonly final class VenueGuestTeams
{
    /**
     * @param list<VenueTeamPlan> $plans
     * @param list<string> $toConfirm round ids
     */
    public function __construct(
        public array $plans = [],
        public array $toConfirm = [],
    ) {
    }
}
