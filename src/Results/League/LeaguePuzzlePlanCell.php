<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Value\League\LeaguePuzzlePlanCellState;
use SpeedPuzzling\Web\Value\League\LeaguePuzzlePlanProblemKind;

/**
 * A team's place on the plan: its night of a week and the puzzle - the recorded one once it played, else the planned one.
 */
final readonly class LeaguePuzzlePlanCell
{
    /**
     * @param list<LeaguePuzzlePlanProblemKind> $conflicts
     */
    public function __construct(
        public string $weekId,
        public string $roundId,
        public LeaguePuzzlePlanCellState $state,
        public null|string $puzzleId,
        public bool $byHand = false,
        // Played on a make-up night
        public bool $madeUp = false,
        public array $conflicts = [],
    ) {
    }

    public function isOpen(): bool
    {
        return $this->puzzleId === null && $this->state->isFact() === false;
    }

    /**
     * @param list<LeaguePuzzlePlanProblemKind> $conflicts
     */
    public function withConflicts(array $conflicts): self
    {
        return new self($this->weekId, $this->roundId, $this->state, $this->puzzleId, $this->byHand, $this->madeUp, $conflicts);
    }
}
