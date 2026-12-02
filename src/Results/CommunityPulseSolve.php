<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * One named solo solve of the community's last 24 hours (GetCommunityPulse): a public player nobody blocked
 */
readonly final class CommunityPulseSolve
{
    public function __construct(
        // NULL = a solve without a time (relax)
        public null|int $seconds,
        public int $pieces,
        public string $puzzleName,
        public null|string $brandName,
        // The player's name, or "#CODE" when they have none
        public string $playerName,
        public null|string $playerCountry,
        public DateTimeImmutable $trackedAt,
    ) {
    }
}
