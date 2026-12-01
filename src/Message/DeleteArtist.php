<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\ArtistName;

/**
 * A moderator deletes an artist no puzzle has (docs/features/artists/README.md "Moderator tools").
 */
readonly final class DeleteArtist implements SerializedByLock
{
    public function __construct(
        public string $artistId,
        public string $moderatorId,
    ) {
    }

    public function lockKey(): string
    {
        return ArtistName::LOCK_KEY;
    }
}
