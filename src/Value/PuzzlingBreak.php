<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Services\PuzzleIntelligence\OwnRecord;

/**
 * The player's break from puzzling altogether before a solve, once it is long enough to make us less sure of the
 * prediction (README "Candidate v12"): the days since they last solved or recorded any result here - never the same thing as
 * SolveBreak, the time since *this puzzle*, which most players fill with other puzzles. Only versions that count it say it:
 * ShownPredictionModel::AWAY_COUNTING_VERSIONS.
 */
readonly final class PuzzlingBreak
{
    /** The model's own long break: 30 days */
    public const int FROM_DAYS = OwnRecord::BREAK_DAYS;

    /**
     * "A little less sure" is said only when the break alone made the range this much wider: from here on most cards show
     * other ranges for it, below only about half do (measured, prediction-feel.md 11b)
     */
    public const float NOTICEABLE_WIDENING = 1.05;

    private function __construct(
        public int $days,
    ) {
    }

    public static function ofDays(null|int $days): null|self
    {
        return $days !== null && $days >= self::FROM_DAYS ? new self($days) : null;
    }

    public function translationKey(): string
    {
        return 'recap_prediction.away.' . ($this->days <= 365 ? 'months' : 'years');
    }

    /**
     * About so many months up to a year, then the whole years it is more than - chosen by %count%
     */
    public function count(): int
    {
        return $this->days <= 365 ? max(1, (int) round($this->days / 30.44)) : intdiv($this->days, 365);
    }
}
