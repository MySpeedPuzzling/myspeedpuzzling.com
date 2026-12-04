<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * One team on an award line - never a ranking input. `value` is in the line's unit (`LeagueAwardLine::$format`); the
 * award strategy explains it.
 */
readonly final class LeagueAwardEntry
{
    public function __construct(
        public string $entrantId,
        public int $value,
    ) {
    }
}
