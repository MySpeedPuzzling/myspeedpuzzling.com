<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One partner on the join form (docs/features/online-competitions/join-link.md §3.4): a typed name, or a co-puzzler the
 * signed-in joiner picked (D5) - then $name is the label the joiner saw (a private player's code), stored as the member
 * row's name until the picked player accepts. Or - only made by the online venue's check-in and its hosts
 * (VenueTeamPlanner, docs/features/online-competitions/venue-parts.md §9), never read from a form of the join link - a
 * participant who is on the event's list already ($participantId): their own row joins the pair/team.
 */
readonly final class OnlineJoinMember
{
    public function __construct(
        public string $name,
        public null|string $pickedPlayerId = null,
        public null|string $participantId = null,
    ) {
    }
}
