<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CountryCode;

/**
 * What tells two people of one name apart for a host (GetVenueAttendance) - the organiser's own data about a
 * participant, never a profile's
 */
readonly final class VenueCandidateFacts
{
    /**
     * @param list<array{id: string, name: string, table: null|int, with: null|string, by: null|string}> $rounds by start; by = whose
     *     check-in form put them into the pair/team, null: the organiser
     */
    public function __construct(
        public null|CountryCode $country,
        public null|string $externalId,
        public array $rounds,
        // They gave every round to this person (VenueAttendanceRow::isReplaced())
        public null|string $replacedBy = null,
    ) {
    }

    /**
     * Whom they play with in the round - null: nobody
     */
    public function partnersIn(string $roundId): null|string
    {
        return array_find($this->rounds, static fn (array $round): bool => $round['id'] === strtolower($roundId))['with'] ?? null;
    }
}
