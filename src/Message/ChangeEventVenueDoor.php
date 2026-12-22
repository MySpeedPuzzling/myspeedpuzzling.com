<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\VenueDoorPolicy;

/**
 * An event's own online venue door (docs/features/online-competitions/venue.md §3 "As built: the door") - null = the
 * venue's again. Works from the next request on.
 */
readonly final class ChangeEventVenueDoor
{
    public function __construct(
        public string $competitionId,
        public null|VenueDoorPolicy $door,
    ) {
    }
}
