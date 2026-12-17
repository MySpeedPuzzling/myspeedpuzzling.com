<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Who plays instead of a participant who gave every round away (GetVenueReplacement) - as the participant reads it
 */
readonly final class VenueReplacement
{
    public function __construct(
        // The organiser's names of the substitutes, null when the viewer may not be told one of them (a private player, a
        // blocked one): then only "somebody else"
        public null|string $names,
    ) {
    }
}
