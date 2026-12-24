<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\MyData;

/**
 * What the player's collections and wish list hold before any filter (docs/features/my-data.md)
 */
readonly final class MyDataPuzzleFacts
{
    public function __construct(
        public int $collectionItems = 0,
        public int $wishList = 0,
        // A comment at one of the collections' puzzles
        public bool $hasComments = false,
    ) {
    }
}
