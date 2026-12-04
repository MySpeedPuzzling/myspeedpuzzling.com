<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * One team on an award line - never a ranking input. `value` is the award's own measure (e.g. basis points of expected
 * ÷ actual, or the gain in pieces per minute × 100); the award strategy explains it.
 */
readonly final class LeagueAwardEntry
{
    public function __construct(
        public string $entrantId,
        public int $value,
    ) {
    }
}
