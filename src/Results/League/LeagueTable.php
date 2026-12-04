<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * One division's table (`divisionId` null = the league has no divisions). `provisional` = fewer weeks counted than weeks that count.
 */
readonly final class LeagueTable
{
    /**
     * @param list<LeagueRow> $rows ranked rows first, then the unranked ones
     */
    public function __construct(
        public null|string $divisionId,
        public bool $provisional,
        public int $weeksCounted,
        public int $weeksCounting,
        public array $rows,
    ) {
    }
}
