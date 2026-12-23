<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Open or close the organisation's online venue's check-in (docs/features/online-competitions/venue.md §3) - closed,
 * nobody new checks in: a right passcode opens no check-in and the page says the same as for a wrong one. Late times
 * follow each round's setting (venue-parts.md §5 "As built: late times")
 */
readonly final class ChangeOnlineVenueOpening
{
    public function __construct(
        public string $organizationId,
        public bool $open,
    ) {
    }
}
