<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Somebody who is in a pair/team of the round already and named nobody of it at check-in, for the host who answers
 * (VenueWaitingTeam, docs/features/online-competitions/venue-parts.md §9): the host reads both words, never finds out
 * afterwards that another partner stayed
 */
readonly final class VenueTeamTogether
{
    /**
     * @param list<string> $mates
     */
    public function __construct(
        public string $name,
        public array $mates,
        // Whose form put them together - null: the organiser did, and that stays
        public null|string $by,
    ) {
    }

    /**
     * They named the others themselves, and somebody else now
     */
    public function isOwnWord(): bool
    {
        return $this->by === $this->name;
    }
}
