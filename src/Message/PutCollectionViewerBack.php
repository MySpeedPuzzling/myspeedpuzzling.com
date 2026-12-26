<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CollectionLevel;

/**
 * Undo of StopSharingCollectionWith: on the list again, since the day they were there before and with what they might do.
 */
readonly final class PutCollectionViewerBack implements SerializedByLock
{
    public function __construct(
        public string $ownerId,
        public null|string $collectionId,
        public string $viewerId,
        public CollectionLevel $level,
        public DateTimeImmutable $addedAt,
    ) {
    }

    public function lockKey(): string
    {
        return 'collection-viewers-' . strtolower($this->collectionId ?? $this->ownerId);
    }
}
