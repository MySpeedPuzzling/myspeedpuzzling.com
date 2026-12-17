<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

/**
 * Somebody's place in a ranking as the cache keeps it (RankingReader::places()) - the same for every viewer, so the account
 * is there also when it is private: RankingReader::person() decides what a viewer gets of it.
 */
readonly final class RankingPlace
{
    public function __construct(
        public string $name,
        public null|string $country,
        public null|string $playerId,
        public bool $playerIsPrivate,
        public RankingRow $row,
    ) {
    }
}
