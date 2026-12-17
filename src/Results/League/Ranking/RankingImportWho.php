<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

use SpeedPuzzling\Web\Value\League\Ranking\RankingMatch;
use SpeedPuzzling\Web\Value\League\Ranking\RankingWait;

/**
 * Whose a line of a file will be: somebody new, a person of the ranking (`name`, joined by `match`), or it waits for the
 * organiser - `name` is then the most likely one.
 */
readonly final class RankingImportWho
{
    public function __construct(
        public null|string $name,
        public bool $isNew,
        public null|RankingMatch $match,
        public null|RankingWait $wait,
    ) {
    }
}
