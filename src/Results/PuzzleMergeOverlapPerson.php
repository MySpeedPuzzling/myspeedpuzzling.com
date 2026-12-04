<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\DuplicateTier;

/**
 * A person with results on more than one puzzle of a merge request, and what approving the merge does with them
 * (PuzzleMergeOverlap): their results all end up on one puzzle - two with the same time become a duplicate case
 * of the tier the duplicate detection gives them, two first tries a first-try conflict, anything else stays a
 * solve of its own.
 *
 * A private player hidden from the reviewer ($masked) carries no name - the page shows only what will happen.
 */
readonly final class PuzzleMergeOverlapPerson
{
    /**
     * @param array<string, list<PuzzleMergeOverlapTime>> $timesByPuzzle puzzle id => the person's results on it, oldest first
     * @param list<array{older: PuzzleMergeOverlapTime, newer: PuzzleMergeOverlapTime, tier: DuplicateTier}> $duplicates
     */
    public function __construct(
        public string $playerId,
        public null|string $name,
        public string $code,
        public bool $masked,
        public array $timesByPuzzle,
        public array $duplicates,
        public bool $firstTryConflict,
    ) {
    }

    /**
     * Nothing but separate solves - the different times of somebody who solved the puzzle more than once.
     */
    public function onlySeparateSolves(): bool
    {
        return $this->duplicates === [] && $this->firstTryConflict === false;
    }
}
