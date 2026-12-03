<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Multiscan's Move (docs/features/multiscan/README.md §4): every scanned puzzle leaves the collection it is in, so
 * one batch can take puzzles out of several collections - all in one transaction. Answers a SelectedPuzzlesOutcome.
 */
readonly final class MoveScannedPuzzlesToCollection
{
    /**
     * @param array<string, null|string> $sourceCollectionIds puzzleId => the collection it leaves, null = the system collection
     */
    public function __construct(
        public string $playerId,
        public array $sourceCollectionIds,
        public null|string $targetCollectionId,
    ) {
    }
}
