<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;

/**
 * Undo of RemoveCollectionItemAtOnce: the item stands where it was, as if it had never left - no wish and no waiting list
 * hears of it, unlike AddPuzzleToCollection.
 */
readonly final class PutCollectionItemBack
{
    public function __construct(
        public string $playerId,
        public string $puzzleId,
        public string $collectionItemId,
        // Null = the main collection
        public null|string $collectionId,
        public DateTimeImmutable $addedAt,
        // CollectionItem::$openSince
        public null|DateTimeImmutable $openSince = null,
    ) {
    }
}
