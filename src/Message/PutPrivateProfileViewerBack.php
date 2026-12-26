<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * Undo of RevokePrivateProfileViewer: on the list again, since the day they were there before.
 */
readonly final class PutPrivateProfileViewerBack implements SerializedByLock
{
    public function __construct(
        public string $ownerId,
        public string $viewerId,
        public DateTimeImmutable $addedAt,
    ) {
    }

    public function lockKey(): string
    {
        return 'private-profile-viewers-' . strtolower($this->ownerId);
    }
}
