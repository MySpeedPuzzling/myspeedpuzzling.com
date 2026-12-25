<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * A guest in somebody's results whose name fits the player (docs/features/pairs-and-teams/guest-claims.md).
 */
readonly final class GuestClaimCandidate
{
    public function __construct(
        public string $partnerId,
        public string $partnerLabel,
        public null|string $partnerAvatar,
        public null|string $partnerCountry,
        public string $guestKey,
        public string $guestName,
        public int $resultsCount,
        public DateTimeImmutable $firstSolvedAt,
        public DateTimeImmutable $lastSolvedAt,
        // Of those, the solves the player saved too (same puzzle and day, at most 10 seconds apart)
        public int $savedTooCount,
        public bool $pending,
    ) {
    }
}
