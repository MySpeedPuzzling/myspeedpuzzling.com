<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\ArtistName;

/**
 * "Request your artist page" (docs/features/artists/README.md "P6") - a page for an artist no puzzle names yet. Only a
 * claim with the proposed name: the artist is made by the admin's approval (ApproveArtistClaimHandler).
 */
readonly final class RequestArtistPage implements SerializedByLock
{
    public function __construct(
        public string $claimId,
        public string $playerId,
        public string $proposedName,
        public string $note,
        public null|string $proofUrl,
    ) {
    }

    public function lockKey(): string
    {
        return ArtistName::LOCK_KEY;
    }
}
