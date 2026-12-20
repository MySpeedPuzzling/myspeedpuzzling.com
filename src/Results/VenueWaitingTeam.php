<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The partners somebody typed for one round, waiting for a host's word (GetVenueAttendance, docs/features/online-competitions/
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
        // The round runs or is over: nothing changes there any more
        public bool $begun = false,
    ) {
    }

    /**
     * @return list<string> as they typed them
     */
    public function names(): array
    {
        return array_values(array_map(static fn (VenueNamedPartner $partner): string => $partner->name, $this->partners));
    }
}
