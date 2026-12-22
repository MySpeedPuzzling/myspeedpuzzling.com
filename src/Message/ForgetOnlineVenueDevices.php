<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Forget all devices" (docs/features/online-competitions/venue.md §3 "As built: the door"): no device or account that
 * checked in at the venue before now is recognised any more - their personal links stay
 */
readonly final class ForgetOnlineVenueDevices
{
    public function __construct(
        public string $organizationId,
    ) {
    }
}
