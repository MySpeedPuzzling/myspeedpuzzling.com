<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * One of an organisation's online events as its online venue sees it (GetVenueEvents, docs/features/
 * online-competitions/venue.md §3): the event, its first round with online timing, and the window the venue lets
 * people check in to it.
 */
readonly final class VenueEvent
{
    public function __construct(
        public string $competitionId,
        public string $name,
        public string $firstRoundId,
        public DateTimeImmutable $firstStartsAt,
        public DateTimeImmutable $opensAt,
        public DateTimeImmutable $closesAt,
    ) {
    }
}
