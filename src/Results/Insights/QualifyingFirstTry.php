<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Insights;

use DateTimeImmutable;

/**
 * One of the player's qualifying first attempts at a piece count (PlayerBaselineCalculator::qualifyingFirstAttemptsQuery()
 * - the rows the pace history is built from) with the puzzle's difficulty, for the improvement curve's "on an average
 * puzzle" line. Numbers only: no puzzle id or name (a secret puzzle counts here like in the pace history).
 */
readonly final class QualifyingFirstTry
{
    public function __construct(
        public int $piecesCount,
        public DateTimeImmutable $solvedAt,
        public int $seconds,
        /** puzzle_difficulty.difficulty_score (1.0 = a puzzle of average difficulty), null = not rated yet */
        public null|float $difficultyScore,
    ) {
    }
}
