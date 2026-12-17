<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A chosen person adds a puzzle to somebody else's collection (docs/features/collections/types-and-look.md "Adding
 * together"). `playerId` is the person adding - the messages of one's own collections know the owner only, on purpose.
 */
readonly final class AddPuzzleToSharedCollection
{
    public function __construct(
        public string $playerId,
        public string $collectionId,
        public string $puzzleId,
    ) {
    }
}
