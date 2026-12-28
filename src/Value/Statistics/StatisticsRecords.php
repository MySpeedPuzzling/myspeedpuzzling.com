<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Statistics;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\DatePrecision;

/**
 * The period's records: the biggest puzzle, the busiest day, the most solved puzzle, how many different puzzles
 */
readonly final class StatisticsRecords
{
    public function __construct(
        public int $biggestPieces,
        public null|int $biggestTime,
        public DateTimeImmutable $biggestSolvedAt,
        public DatePrecision $biggestDatePrecision,
        public null|DateTimeImmutable $busiestDay,
        public int $busiestDaySolves,
        public int $busiestDaySeconds,
        public null|string $mostSolvedPuzzleId,
        public null|string $mostSolvedPuzzleName,
        public null|string $mostSolvedPuzzleImage,
        public int $mostSolvedPieces,
        public null|string $mostSolvedBrandName,
        public int $mostSolvedCount,
        public int $distinctPuzzles,
        public int $solvedAgain,
    ) {
    }
}
