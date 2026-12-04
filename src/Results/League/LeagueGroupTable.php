<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * The sides of one division (J12, Q6 - never across divisions). Computed before hidden rows drop: it names nobody.
 */
readonly final class LeagueGroupTable
{
    /**
     * @param list<LeagueGroupRow> $rows
     */
    public function __construct(
        public null|string $divisionId,
        public array $rows,
    ) {
    }
}
