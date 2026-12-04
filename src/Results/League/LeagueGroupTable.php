<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * The sides of one division (J12, J16, Q6 - never across divisions). Computed before hidden rows drop: it names nobody.
 * `k` = the K the side scores used (sum_top_equal: the smaller side's ranked team count; null = no side score);
 * `topBySide` = each side's best 3 teams in table order (hidden teams skipped).
 */
readonly final class LeagueGroupTable
{
    /**
     * @param list<LeagueGroupRow> $rows
     * @param array<string, list<string>> $topBySide side id => team ids
     */
    public function __construct(
        public null|string $divisionId,
        public array $rows,
        public null|int $k = null,
        public array $topBySide = [],
    ) {
    }
}
