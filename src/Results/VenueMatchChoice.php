<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One "Yes, I'm …" button of "Is this you?" at the online venue (VenueAccountMatches): the organiser's name of a free
 * place that matches the viewer's own profile name, and the opaque token the answer sends - never the place's id
 */
readonly final class VenueMatchChoice
{
    public function __construct(
        public string $token,
        public string $name,
    ) {
    }
}
