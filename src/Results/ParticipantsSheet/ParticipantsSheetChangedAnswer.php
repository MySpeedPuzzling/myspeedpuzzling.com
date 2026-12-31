<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ParticipantsSheet;

/**
 * One answer its person has changed. What it says now is in the sheet, what it said before nobody keeps.
 */
readonly final class ParticipantsSheetChangedAnswer
{
    public function __construct(
        public string $personId,
        public string $questionId,
        // ISO 8601, UTC
        public string $at,
    ) {
    }
}
