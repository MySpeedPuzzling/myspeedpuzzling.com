<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Asks Query\GetOtherLineUpsAsFast about one pair/team result.
 */
readonly final class OtherLineUpsRequest
{
    public function __construct(
        // What the answer is keyed by - the time id in the scan. Letters, digits and dashes only
        public string $key,
        public string $puzzleId,
        public PuzzlingType $puzzlingType,
        // These people (puzzling_team) - their own other results never count. Null = nobody knows them yet
        public null|string $puzzlingTeamId,
        public int $seconds,
        // A result being edited: under the people it had before it would count as somebody else's
        public null|string $excludeTimeId = null,
    ) {
    }
}
