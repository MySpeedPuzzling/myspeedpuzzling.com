<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The event's team shows a Community photo it hid on the event again (docs/features/galleries.md §4.2)
 */
readonly final class ShowEventPhotoAgain implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $photoId,
        public string $playerId,
    ) {
    }

    public function lockKey(): string
    {
        return HideResultFromEventPhotos::lockKeyOf($this->competitionId);
    }
}
