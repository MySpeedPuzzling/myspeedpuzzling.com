<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Make a new QR code" (docs/features/online-competitions/venue.md §3 "As built: the door"): the venue's door key is
 * replaced, the old code - and every photo of it - opens nothing from the next request on
 */
readonly final class RenewOnlineVenueDoorKey
{
    public function __construct(
        public string $organizationId,
    ) {
    }
}
