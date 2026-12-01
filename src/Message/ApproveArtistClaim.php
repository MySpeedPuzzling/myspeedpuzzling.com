<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\ArtistName;

/**
 * An admin approves a claim or a request of an artist page (docs/features/artists/README.md "P6") - under the artist
 * tools' lock, since a request's approval may create the artist (ArtistResolver is not race-safe on its own).
 */
readonly final class ApproveArtistClaim implements SerializedByLock
{
    public function __construct(
        public string $claimId,
        public string $adminPlayerId,
        public null|string $note = null,
    ) {
    }

    public function lockKey(): string
    {
        return ArtistName::LOCK_KEY;
    }
}
