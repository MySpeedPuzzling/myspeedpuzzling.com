<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Value\League\LeaguePuzzlePlanProblemKind;

/**
 * One line above the plan: a conflict, or what does not fit and why. Only the fields its kind needs are set; the pages
 * and the API write the words.
 */
final readonly class LeaguePuzzlePlanIssue
{
    /**
     * @param list<string> $weekIds
     * @param list<string> $roundIds the nights a line names
     */
    public function __construct(
        public LeaguePuzzlePlanProblemKind $kind,
        public array $weekIds = [],
        public null|string $divisionId = null,
        public null|string $evening = null,
        public null|string $teamId = null,
        public null|string $teamName = null,
        public null|LeaguePuzzlePlanPuzzle $puzzle = null,
        // Teams that need something, what there is of it, and how many go without
        public int $needed = 0,
        public int $available = 0,
        public int $without = 0,
        public array $roundIds = [],
    ) {
    }

    /**
     * @param list<string> $weekIds
     */
    public function inWeeksToo(array $weekIds): self
    {
        return new self($this->kind, [...$this->weekIds, ...$weekIds], $this->divisionId, $this->evening, $this->teamId, $this->teamName, $this->puzzle, $this->needed, $this->available, $this->without, $this->roundIds);
    }
}
