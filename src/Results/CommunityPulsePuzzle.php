<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The puzzle solved most often in the community's last 24 hours (GetCommunityPulse) - a puzzle, nobody named
 */
readonly final class CommunityPulsePuzzle
{
    public function __construct(
        public string $puzzleName,
        public null|string $brandName,
        public int $pieces,
        public int $solves,
    ) {
    }
}
