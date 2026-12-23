<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Value\RoundEntryResult;

readonly final class LeagueWeekRankingRow
{
    public function __construct(
        public string $entrantId,
        public int $rank,
        // null = no result to show (a night without a readable one)
        public null|RoundEntryResult $result,
        public null|int $value,
    ) {
    }
}
