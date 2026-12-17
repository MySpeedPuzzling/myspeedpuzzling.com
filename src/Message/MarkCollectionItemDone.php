<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Mark as done" by hand on a list that keeps a Done section.
 */
readonly final class MarkCollectionItemDone
{
    public function __construct(
        public string $collectionItemId,
        public string $playerId,
    ) {
    }
}
