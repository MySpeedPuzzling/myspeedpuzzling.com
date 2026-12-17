<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Old results finish what came onto a To do list (docs/features/collections/types-and-look.md "Done (To do, Ordered,
 * Wishlist)"): a list switched to To do, or puzzles put onto one. Async - nothing of it in the request that changes the
 * list.
 */
readonly final class SettleToDoList
{
    /**
     * @param null|list<string> $puzzleIds null = every puzzle on the list
     */
    public function __construct(
        public string $collectionId,
        public null|array $puzzleIds = null,
    ) {
    }
}
