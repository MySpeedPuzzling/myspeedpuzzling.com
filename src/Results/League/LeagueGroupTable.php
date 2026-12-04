<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Value\League\LeagueValueFormat;

/**
 * The sides of one division (J12, J16, Q6 - never across divisions). Computed before hidden rows drop: it names nobody.
 * `k` = the K the side scores used (sum_top_equal: the smaller side's ranked team count; null = no side score);
 * `topBySide` = each side's best 3 teams in table order (hidden teams skipped, the next moves up - the calculator's,
 * never the side rule's); `format` = the unit of the side scores (LeagueSideRule::valueFormat()).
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
        public LeagueValueFormat $format = LeagueValueFormat::Seconds,
    ) {
    }
}
