<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

use SpeedPuzzling\Web\Entity\LeagueRankingImport;

/**
 * A list already in a ranking, against the one being brought: how much of it is there again.
 */
readonly final class RankingListLikeThis
{
    public function __construct(
        public LeagueRankingImport $import,
        public int $lines,
        public int $again,
    ) {
    }

    public function share(): float
    {
        return $this->lines === 0 ? 0.0 : $this->again / $this->lines;
    }
}
