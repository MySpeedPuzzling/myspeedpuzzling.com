<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

/**
 * Whether a tap on "Show more" and the "⋯ N more" row of one puzzle's times brings only its new rows (docs/features/feature_flags.md
 * "PUZZLE_TIMES_IN_STEPS")
 */
readonly final class PuzzleTimesInSteps
{
    public function __construct(
        private ListWindow $listWindow,
        private string $puzzleTimesInStepsAudience,
    ) {
    }

    public function isOn(): bool
    {
        return $this->listWindow->isOpenFor($this->puzzleTimesInStepsAudience);
    }
}
