<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class MissedScanSuggestion
{
    public function __construct(
        public PuzzleOverview $puzzle,
        // Another player scanned the code and picked this puzzle - else its brand code is in the code
        public bool $pickedByAnotherPlayer,
    ) {
    }
}
