<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Statistics;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\DatePrecision;

/**
 * The fastest time of a puzzle size in the period when it beat every earlier time of that size (or was the first)
 */
readonly final class StatisticsPersonalBest
{
    public function __construct(
        public int $pieces,
        public int $time,
        public null|int $previousBest,
        public string $timeId,
        public string $puzzleId,
        public string $puzzleName,
        public null|string $puzzleImage,
        public DateTimeImmutable $solvedAt,
        public DatePrecision $datePrecision,
        public string $brandName,
    ) {
    }
}
