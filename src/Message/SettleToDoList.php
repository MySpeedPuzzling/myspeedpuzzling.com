<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A list switched to To do: the results the player has already finish what they finish (docs/features/collections/
 * types-and-look.md "Done (To do, Ordered, Wishlist)", by Value\ToDoRule - a result counts from the day the puzzle came
 * onto the list). Async - nothing of it in the request that changes the list.
 */
readonly final class SettleToDoList
{
    public function __construct(
        public string $collectionId,
    ) {
    }
}
