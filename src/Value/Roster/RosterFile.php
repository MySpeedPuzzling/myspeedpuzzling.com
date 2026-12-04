<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Roster;

use SpeedPuzzling\Web\Value\ParticipantSheet;

/**
 * One uploaded file of a roster upload, read (ParticipantFileReader) - still with every column: RosterJoin keeps only
 * what its export format reads.
 */
readonly final class RosterFile
{
    public function __construct(
        public string $name,
        public ParticipantSheet $sheet,
    ) {
    }
}
