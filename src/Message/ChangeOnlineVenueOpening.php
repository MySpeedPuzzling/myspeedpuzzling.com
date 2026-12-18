<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Open or close the organisation's online venue (docs/features/online-competitions/venue.md §3) - closed, a right
 * passcode opens nothing and the page says the same as for a wrong one
 */
readonly final class ChangeOnlineVenueOpening
{
    public function __construct(
        public string $organizationId,
        public bool $open,
    ) {
    }
}
