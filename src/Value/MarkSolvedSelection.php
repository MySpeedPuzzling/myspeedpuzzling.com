<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Message\MarkPuzzlesSolved;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;

/**
 * What "Mark as solved…" of a selection bar would do (docs/features/collections/bulk-actions.md "Mark as solved"):
 * the selected puzzles the player has not solved yet, those already solved (left as they are, counted) and secret
 * puzzles before their reveal (left out up front - the batch would refuse all of them for one).
 */
readonly final class MarkSolvedSelection
{
    /**
     * @param list<string> $toMark
     */
    private function __construct(
        public array $toMark,
        public int $alreadySolved,
        public int $unavailable,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     * @param array<string, true> $secret SecretPuzzleAccess::pendingRevealAmong()
     */
    public static function of(array $puzzleIds, UserPuzzleStatuses $statuses, array $secret): self
    {
        $toMark = [];
        $alreadySolved = 0;
        $unavailable = 0;

        foreach (array_values(array_unique($puzzleIds)) as $puzzleId) {
            if (isset($secret[$puzzleId])) {
                $unavailable++;
            } elseif ($statuses->isSolved($puzzleId)) {
                $alreadySolved++;
            } else {
                $toMark[] = $puzzleId;
            }
        }

        return new self($toMark, $alreadySolved, $unavailable);
    }

    public function isTooMany(): bool
    {
        return count($this->toMark) > MarkPuzzlesSolved::MAX_PUZZLES;
    }

    public function canMark(): bool
    {
        return $this->toMark !== [] && !$this->isTooMany();
    }
}
