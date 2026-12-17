<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "It arrived" on an Ordered list: the puzzle goes into a collection of the player's own puzzles, the ordered item is done.
 */
readonly final class ReceiveOrderedPuzzle
{
    public function __construct(
        public string $collectionItemId,
        public string $playerId,
        // Null = the main collection
        public null|string $targetCollectionId,
    ) {
    }
}
