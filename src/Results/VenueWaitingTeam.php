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
     * @param list<array{counts: bool, name: string, with: string}> $solvedAhead why the host has to say it (VenueSolvedAhead)
     */
    public function __construct(
        public string $roundId,
        public string $roundName,
        public null|string $teamName,
        public array $partners,
        // The round runs: the host's word still makes the pair, and it is urgent
        public bool $running = false,
        // It is over: nothing changes there any more
        public bool $ended = false,
        public array $solvedAhead = [],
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
