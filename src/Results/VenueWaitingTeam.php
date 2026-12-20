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
     * @param list<VenueTeamTogether> $together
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
        // Who plays with somebody already whom they did not name (VenueTeamTogether)
        public array $together = [],
    ) {
    }

    /**
     * Their own word against the form that put them together: a yes takes them apart, a no leaves them
     */
    public function move(): null|VenueTeamTogether
    {
        return array_find($this->together, static fn (VenueTeamTogether $one): bool => $one->by !== null);
    }

    public function isAQuestionOfItsOwn(): bool
    {
        return $this->running || $this->move() !== null;
    }

    /**
     * @return list<string> as they typed them
     */
    public function names(): array
    {
        return array_values(array_map(static fn (VenueNamedPartner $partner): string => $partner->name, $this->partners));
    }
}
