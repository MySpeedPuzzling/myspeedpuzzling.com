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
        // For "Today in the community" (CommunityShowcase) - the widget's JSON does not carry them
        public string $puzzleId,
        // NULL while the puzzle's image is held back (`hide_image_until`), while the puzzle is not approved (an
        // unmoderated upload) or when it has none
        public null|string $puzzleImage,
    ) {
    }
}
