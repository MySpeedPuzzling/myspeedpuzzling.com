<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\RatingPortfolio;

/**
 * One puzzle that counts in a player's MSP Rating, as the rating card's "What counts" lists it
 * (docs/features/msp-rating-history.md "What counts")
 */
readonly final class RatingWhatCountsEntry
{
    public function __construct(
        public string $puzzleId,
        public string $puzzleName,
        public int $piecesCount,
        public null|string $puzzleImage,
        public null|string $brandName,
        public RatingPortfolio $portfolio,
        public int $seconds,
        public DateTimeImmutable $solvedAt,
        /** 0.0 (slowest) to 1.0 (fastest) among the puzzle's times of the same kind (MspRatingFormula) */
        public float $percentile,
        /** The difficulty weight - a members' detail (difficulty is members-only) */
        public float $difficultyWeight,
        public null|float $puzzleImageRatio = null,
    ) {
    }

    // "Faster than N %": whole percent, never 100 % (somebody is always the fastest, and it may be a tie)
    public function fasterThanPercent(): int
    {
        return (int) min(99, max(0, floor($this->percentile * 100)));
    }

    // The difficulty's bonus (or discount) in percent, rounded: +12 means the puzzle counts 12 % more
    public function difficultyBonusPercent(): int
    {
        return (int) round(($this->difficultyWeight - 1) * 100);
    }
}
