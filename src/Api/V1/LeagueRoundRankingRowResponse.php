<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

/**
 * One team of a week's ranking: its place among everybody, its result (finished in `seconds`, or `pieces_placed` when time
 * ran out, or `did_not_start`) and what the week is worth in the table.
 */
final readonly class LeagueRoundRankingRowResponse
{
    public function __construct(
        public int $rank,
        public string $name,
        public null|string $side,
        public null|int $seconds,
        public null|int $piecesPlaced,
        public bool $didNotStart,
        public null|int $value,
        public null|string $valueText,
    ) {
    }
}
