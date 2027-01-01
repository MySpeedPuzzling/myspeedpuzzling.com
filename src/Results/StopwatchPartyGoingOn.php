<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A stopwatch where the player's own part is over and others still puzzle
 */
readonly final class StopwatchPartyGoingOn
{
    public function __construct(
        // The player's own one: its page shows the list
        public string $stopwatchId,
        public null|string $name,
        // May be secret for this viewer: SecretPuzzleAccess decides
        public null|string $puzzleId,
        public null|string $puzzleName,
        public null|string $puzzleImage,
        public int $done,
        public int $everybody,
    ) {
    }
}
