<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\VenueDoorPolicy;

/**
 * The online venue's door (docs/features/online-competitions/venue.md §3 "As built: the door") - for every event of the
 * organisation without a door of its own. Works from the next request on.
 */
readonly final class ChangeOnlineVenueDoor
{
    public function __construct(
        public string $organizationId,
        public VenueDoorPolicy $door,
    ) {
    }
}
