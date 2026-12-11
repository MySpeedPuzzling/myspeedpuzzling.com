<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\ArtistName;

/**
 * A moderator sets an artist's other names - aliases, pen names, other spellings (docs/features/artists/other-names.md).
 */
readonly final class ChangeArtistOtherNames implements SerializedByLock
{
    public function __construct(
        public string $artistId,
        /** @var list<string> As typed, in order - empty rows are dropped */
        public array $otherNames,
        public string $moderatorId,
    ) {
    }

    public function lockKey(): string
    {
        return ArtistName::LOCK_KEY;
    }
}
