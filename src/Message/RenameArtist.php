<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\ArtistName;

/**
 * A moderator corrects an artist's name (docs/features/artists/README.md "Moderator tools") - the old slug redirects.
 */
readonly final class RenameArtist implements SerializedByLock
{
    public function __construct(
        public string $artistId,
        public string $name,
        public string $moderatorId,
    ) {
    }

    public function lockKey(): string
    {
        return ArtistName::LOCK_KEY;
    }
}
