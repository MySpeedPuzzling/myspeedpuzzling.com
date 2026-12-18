<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * An organiser turns the organisation's online venue on (docs/features/online-competitions/venue.md §3): an address
 * from the organisation's name and a passcode, closed until they open it. Again = nothing changes.
 */
readonly final class SetUpOnlineVenue
{
    public function __construct(
        public string $venueId,
        public string $organizationId,
    ) {
    }
}
