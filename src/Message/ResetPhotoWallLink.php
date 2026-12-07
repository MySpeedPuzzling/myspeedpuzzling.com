<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "Reset link" of the photo wall (docs/features/galleries.md §4.1): a new token - the old link and its card answer 404
 */
readonly final class ResetPhotoWallLink implements SerializedByLock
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
