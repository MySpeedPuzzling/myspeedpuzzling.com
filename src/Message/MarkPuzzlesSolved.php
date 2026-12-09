<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\SolveDate;

/**
 * "Mark as solved" for several puzzles at once - a backlog solved before joining (docs/features/collections/
 * bulk-actions.md "Mark as solved"): one relax result (no time) per puzzle the player has not solved yet, all sharing
 * one optional date, all-or-nothing. Puzzles already solved are skipped and counted. Answers SelectedPuzzlesOutcome
 * (changed = marked, alreadyThere = already solved).
 */
readonly final class MarkPuzzlesSolved
{
    // One submission writes at most this many results (measured: docs/features/collections/bulk-actions.md)
    public const int MAX_PUZZLES = 100;

    /**
     * @param list<string> $puzzleIds
     */
    public function __construct(
        public string $playerId,
        public array $puzzleIds,
        // Null = no date (finished_at null, like a relax result typed without one)
        public null|SolveDate $when = null,
    ) {
    }
}
