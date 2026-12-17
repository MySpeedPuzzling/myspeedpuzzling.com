<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What an attempt at the online venue's door came to (OnlineVenueAttempts)
 */
enum VenueAttempt
{
    // The venue is open and the passcode is right
    case Passed;
    // A wrong passcode or a closed venue - never said which
    case Door;
    // This address has to wait
    case TooMany;
}
