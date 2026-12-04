<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * One award line of a division - never a ranking input. `value` = basis points of expected ÷ actual ("Fastest against expected"), or the gain in pieces per minute × 100 ("Most improved").
 */
readonly final class LeagueAward
{
    public function __construct(
        public null|string $divisionId,
        public string $entrantId,
        public int $value,
    ) {
    }
}
