<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\ArtistName;

/**
 * An admin rejects a claim or a request of an artist page (docs/features/artists/README.md "P6"), with optional words
 * for the player's e-mail.
 */
readonly final class RejectArtistClaim implements SerializedByLock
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
