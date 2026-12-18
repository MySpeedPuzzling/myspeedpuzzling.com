<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

use SpeedPuzzling\Web\Value\League\Ranking\RankingLineStatus;

/**
 * What the rules made of one line: its status and how many of the events it stands for count.
 */
readonly final class RankingLineVerdict
{
    public function __construct(
        public RankingLineStatus $status,
        public int $events,
    ) {
    }
}
