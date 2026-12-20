<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Results\VenueTeamPlan;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;

/**
 * A solve recorded in advance is the whole pair's (docs/features/online-competitions/venue-parts.md §7), so nobody gets into
 * a pair/team with one by names typed at the door, and nobody who has one into another pair/team or a new one: a host
 * decides, and reads why (GetVenueSolvedAhead). Whoever typed the names reads what everybody reads whose partners a host has to confirm
 * (§9). Asked by VenueTeamPlanner::forGuest() and once more by VenueTeamWriter right before it writes.
 */
readonly final class VenueTeamRecordings
{
    public function __construct(
        private AdvanceSolving $advanceSolving,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
    ) {
    }

    public function needAHost(VenueTeamPlan $plan): bool
    {
        if ($plan->alreadyIn) {
            return false;
        }

        // The pair/team they join: its recording hangs on its captain's row
        $rows = [$plan->team?->onlineEntryRow()];

        // ... or one of their own: who plays with them counts as having solved it, and can not be in the live round
        if ($plan->members !== [] || $plan->ownRow?->team !== $plan->team) {
            $rows[] = $plan->ownRow;
        }

        foreach ($plan->members as $member) {
            $rows[] = $member->participantId === null ? null : $this->participantRoundRepository->findOfParticipantInRound($member->participantId, $plan->round->id->toString());
        }

        return array_any($rows, fn (null|CompetitionParticipantRound $row): bool => $row !== null && $this->advanceSolving->keepsOutOfTheLiveRound($row->id->toString()));
    }
}
