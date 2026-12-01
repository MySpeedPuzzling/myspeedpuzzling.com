<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\ArtistName;

/**
 * A moderator folds a duplicate artist into another one (ArtistMerger, docs/features/artists/README.md).
 */
readonly final class MergeArtists implements SerializedByLock
{
    public function __construct(
        // The duplicate - deleted by the merge
        public string $artistId,
        // The artist that stays
        public string $intoArtistId,
        public string $moderatorId,
    ) {
    }

    public function lockKey(): string
    {
        return ArtistName::LOCK_KEY;
    }
}
