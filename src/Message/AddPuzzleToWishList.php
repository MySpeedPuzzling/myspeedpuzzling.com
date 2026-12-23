<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;

readonly final class AddPuzzleToWishList
{
    public function __construct(
        public string $playerId,
        public string $puzzleId,
        public bool $removeOnCollectionAdd = false,
        /** An Undo of its removal: when it was wished for. Null = now */
        public null|DateTimeImmutable $wishedAt = null,
    ) {
    }
}
