<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\ArtistClaimStatus;

/**
 * A claim or a request of an artist page as the admins' queue and the player's own list show it
 * (docs/features/artists/README.md "P6", GetArtistClaims).
 */
readonly final class ArtistClaimOverview
{
    /**
     * @param list<string> $maintainerNames The artist's maintainers now (names or #codes) - the admin's context
     */
    public function __construct(
        public string $claimId,
        public ArtistClaimStatus $status,
        public string $playerId,
        public null|string $playerName,
        public string $playerCode,
        // The claimed artist - for a request: the artist it was approved for, null while it waits or after a rejection
        public null|string $artistId,
        public null|string $artistName,
        public null|string $artistSlug,
        public null|string $proposedName,
        public string $note,
        public null|string $proofUrl,
        public DateTimeImmutable $createdAt,
        public null|DateTimeImmutable $decidedAt,
        public null|string $decidedByName,
        public null|string $decisionNote,
        // How many puzzles name the artist (secret ones included - an admin's view)
        public int $artistPuzzlesCount = 0,
        public array $maintainerNames = [],
        // A request whose name is an artist already: approving it hands over that artist (ArtistResolver)
        public null|string $existingArtistName = null,
        public null|string $existingArtistSlug = null,
        public int $existingArtistPuzzlesCount = 0,
    ) {
    }

    public function isRequest(): bool
    {
        return $this->proposedName !== null;
    }

    /**
     * What the claim is about, for people: the artist's name, else the requested one.
     */
    public function displayName(): string
    {
        return $this->artistName ?? $this->proposedName ?? '';
    }
}
