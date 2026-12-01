<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\ArtistName;

/**
 * "This is me" on an artist's page (docs/features/artists/README.md "P6") - waits for an admin's decision.
 * Under the artist tools' lock: a merge never deletes the artist under a new claim, and a player's two submits at once
 * cannot both pass the limits.
 */
readonly final class ClaimArtist implements SerializedByLock
{
    public function __construct(
        public string $claimId,
        public string $playerId,
        public string $artistId,
        public string $note,
        public null|string $proofUrl,
    ) {
    }

    public function lockKey(): string
    {
        return ArtistName::LOCK_KEY;
    }
}
