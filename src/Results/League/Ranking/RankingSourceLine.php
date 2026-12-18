<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

/**
 * A line of points as RankingDoubles reads it: whose, of which event, and from where.
 */
readonly final class RankingSourceLine
{
    /**
     * @param string $day Y-m-d
     * @param null|string $listId null = published results of a round
     * @param string $listOrder of two lists the greater one is the newer
     */
    public function __construct(
        public string $personId,
        public string $eventKey,
        public string $eventName,
        public string $day,
        public null|string $listId = null,
        public string $listOrder = '',
    ) {
    }
}
