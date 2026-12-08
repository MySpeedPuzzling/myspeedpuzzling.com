<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * (Re)compute the community snapshot of a "Puzzled" year while it is stale (RecapFreshness) - about 1.5 s; while
 * another request computes it, an older snapshot is used instead of waiting (ComputeYearRecapCommunityHandler).
 */
readonly final class ComputeYearRecapCommunity
{
    public function __construct(
        public int $year,
    ) {
    }
}
