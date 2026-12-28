<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\MarkSolvedSelection;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;

/**
 * @see \SpeedPuzzling\Web\Services\MarkSelectedPuzzlesSolved
 */
readonly final class MarkSolvedAttempt
{
    public function __construct(
        public MarkSolvedSelection $selection,
        // The "When?" as typed - shown again when the modal comes back
        public string $year,
        public string $month,
        public string $day,
        // The latest year the "When?" offers - already the new one on a far-east New Year's morning
        public int $latestYear,
        // Why the date was refused (`invalid`, `future`) - the modal answers 422
        public null|string $error = null,
        // Done: the message for the toast
        public null|string $toast = null,
        public null|SelectedPuzzlesOutcome $outcome = null,
    ) {
    }

    public function isDone(): bool
    {
        return $this->toast !== null;
    }
}
