<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "Stop sharing" the photo wall (docs/features/galleries.md §4.1): the link answers 404 at once; the row and its token
 * stay, so only an explicit "Use the old link again" revives that link (D15)
 */
readonly final class StopSharingPhotoWall implements SerializedByLock
{
    public function __construct(
        public string $playerId,
    ) {
    }

    public function lockKey(): string
    {
        return 'gallery-owner-' . strtolower($this->playerId);
    }
}
