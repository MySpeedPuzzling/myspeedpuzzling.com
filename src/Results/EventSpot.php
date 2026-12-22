<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RegistrationEmail;
use SpeedPuzzling\Web\Value\RegistrationStatus;

/**
 * A spot at an event that manages registration, or a place on its waitlist (EventSpots)
 */
readonly final class EventSpot
{
    public function __construct(
        public RegistrationStatus $status,
        public null|int $waitlistPosition = null,
    ) {
    }

    public function email(): RegistrationEmail
    {
        return $this->status === RegistrationStatus::Waitlisted ? RegistrationEmail::Waitlisted : RegistrationEmail::Reserved;
    }
}
