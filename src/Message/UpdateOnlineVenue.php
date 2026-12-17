<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The venue's address and passcode (docs/features/online-competitions/venue.md §3) - both work at once: the old
 * address leads nowhere, the old passcode opens nothing.
 */
readonly final class UpdateOnlineVenue
{
    public function __construct(
        public string $organizationId,
        public string $slug,
        public string $passcode,
    ) {
    }
}
