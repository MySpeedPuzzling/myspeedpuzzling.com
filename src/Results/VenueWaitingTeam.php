<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The partners a check-in waiting for a host names for one round (GetVenueAttendance, docs/features/online-competitions/
 * venue-parts.md §9)
 */
readonly final class VenueWaitingTeam
{
    /**
     * @param array<int, VenueNamedPartner> $partners by their place among the request's names
     */
    public function __construct(
        public string $roundId,
        public string $roundName,
        public null|string $teamName,
        public array $partners,
    ) {
    }
}
