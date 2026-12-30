<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CountryCode;

/**
 * An event near the typed day, or a series that has no date yet (GetSameEventCandidates) - whether it may be the one being
 * added decides SameEventRule.
 */
readonly final class SameEventCandidate
{
    public function __construct(
        public string $id,
        public string $name,
        public null|string $shortcut,
        // A series without a date: no day, no series of its own
        public bool $isSeries,
        public null|string $seriesName,
        public null|string $seriesShortcut,
        // Of a series without a date - an event's page is found by its id (CompetitionDetailUrl)
        public null|string $slug,
        public null|DateTimeImmutable $dateFrom,
        public null|string $location,
        public null|CountryCode $countryCode,
        public bool $isOnline,
        public bool $isPublic,
        // The person may edit it
        public bool $isOwn,
    ) {
    }
}
