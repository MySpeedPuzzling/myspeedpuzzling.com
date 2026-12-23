<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class PuzzleBoxDetectionSummary
{
    public function __construct(
        public int $groups,
        public int $newCards,
        public int $closedCards,
    ) {
    }
}
