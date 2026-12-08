<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * (Re)compute a player's "Puzzled" year while it is stale (RecapFreshness). Handled at once, in the request that opens
 * the story - about 25-45 ms for the busiest players (docs/features/puzzled-2026.md).
 */
readonly final class ComputePlayerYearRecap
{
    public function __construct(
        public string $playerId,
        public int $year,
    ) {
    }
}
