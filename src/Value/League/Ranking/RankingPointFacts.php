<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League\Ranking;

/**
 * What one official result is worth in a ranking, with what the sentence under it needs. `points` in hundredths.
 */
final readonly class RankingPointFacts
{
    public function __construct(
        public int $points,
        public int $place,
        public int $fieldSize,
        public bool $unfinished,
    ) {
    }
}
