<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Exceptions\CollectionItemHoldsMore;

/**
 * One tap on the puzzle page's "In collection", or on a line "Remove from X" of a ⋯ list ($fromItsLine): the item goes
 * without a question, so only when nothing is lost with it (BareCollectionItem) - refused with CollectionItemHoldsMore
 * otherwise.
 *
 * @see CollectionItemHoldsMore
 */
readonly final class RemoveCollectionItemAtOnce
{
    public function __construct(
        public string $playerId,
        public string $puzzleId,
        public string $collectionItemId,
        public bool $fromItsLine = false,
    ) {
    }
}
