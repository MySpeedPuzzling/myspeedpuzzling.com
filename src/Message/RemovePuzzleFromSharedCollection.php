<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A chosen person takes a puzzle off somebody else's collection - `playerId` is that person, not the owner.
 */
readonly final class RemovePuzzleFromSharedCollection
{
    public function __construct(
        public string $playerId,
        public string $collectionId,
        public string $puzzleId,
    ) {
    }
}
