<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * A side in a side table: `weeks` = its score per week (null = no score that week, e.g. fewer than K teams); `total` = the season score by the league's groupRule (mean, weeks won or points).
 */
readonly final class LeagueGroupRow
{
    /**
     * @param array<string, null|int> $weeks by week id
     */
    public function __construct(
        public string $groupId,
        public null|int $rank,
        public null|int $total,
        public array $weeks,
    ) {
    }
}
