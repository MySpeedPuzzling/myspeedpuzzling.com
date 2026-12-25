<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;

/**
 * Undo of RemovePuzzleFromWishList: the same wish, with its id, day and setting. Unlike AddPuzzleToWishList it leaves a wish
 * made in the meantime as it is.
 */
readonly final class PutWishBack
{
    public function __construct(
        public string $playerId,
        public string $puzzleId,
        public string $wishListItemId,
        public bool $removeOnCollectionAdd,
        public DateTimeImmutable $wishedAt,
    ) {
    }
}
