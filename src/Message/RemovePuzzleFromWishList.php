<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

readonly final class RemovePuzzleFromWishList
{
    public function __construct(
        public string $playerId,
        public string $puzzleId,
        // The Undo of an add: only the wish which that add made. Null = whichever is there
        public null|string $onlyWishId = null,
    ) {
    }
}
