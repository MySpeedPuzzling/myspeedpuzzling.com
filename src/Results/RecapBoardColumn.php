<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One column of the result page's small chart (RecapBoard): how many players' best times fall into it
 */
readonly final class RecapBoardColumn
{
    public function __construct(
        public int $fromSeconds,
        public int $toSeconds,
        public int $players,
        public bool $hasPlayer,
    ) {
    }
}
