<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\ArtistName;

/**
 * A maintainer of an artist page leaves it, or an admin removes one (docs/features/artists/README.md "P6").
 */
readonly final class RemoveArtistMaintainer implements SerializedByLock
{
    public function __construct(
        public string $artistId,
        public string $playerId,
        public string $removedByPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return ArtistName::LOCK_KEY;
    }
}
