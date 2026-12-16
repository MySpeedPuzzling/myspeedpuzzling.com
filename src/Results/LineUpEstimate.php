<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\EstimateTime;
use SpeedPuzzling\Web\Value\LineUpEstimateBasis;
use SpeedPuzzling\Web\Value\PredictionWindow;

/**
 * One puzzle's time estimate for a line-up (docs/features/pair-team-predictions/README.md, "Contract between the forward
 * path and the UI"): the time, the 50 % and 80 % windows, what it rests on, and `rough` - D5: a low-confidence estimate
 * (a new line-up, guests, teams until their slice proves itself) is always shown, clearly marked: dashed outline, "?"
 * and the reason (RoughEstimateNote) - never colour alone.
 *
 * Shown like the solo PersonalEstimate: the likely window, rounded by PredictionWindow; a rough one shows the 80 % range.
 */
readonly final class LineUpEstimate
{
    public function __construct(
        public string $puzzleId,
        public int $predictedSeconds,
        public int $range50Low,
        public int $range50High,
        public int $range80Low,
        public int $range80High,
        public bool $rough,
        public LineUpEstimateBasis $basis,
        // The line-up's "N together" (LineUp::$resultsTogether, Query\ResultsTogether; 0 for a new one) - the frozen
        // prediction's as stored at the add. Never the model's own count
        public int $resultsTogether,
        // Rough because nobody knows yet how hard the puzzle is, not because of the line-up (RoughEstimateNote says which)
        public bool $roughByPuzzle = false,
    ) {
    }

    /**
     * The time as shown: rounded (EstimateTime), always inside the shown window
     */
    public function roundedSeconds(): int
    {
        return EstimateTime::rounded($this->predictedSeconds, $this->window());
    }

    public function window(): PredictionWindow
    {
        return PredictionWindow::rounded($this->range50Low, $this->range50High, $this->predictedSeconds);
    }

    public function range80(): PredictionWindow
    {
        return PredictionWindow::rounded($this->range80Low, $this->range80High, $this->predictedSeconds);
    }

    /**
     * A list template tells the two kinds of estimate apart by this (PersonalEstimate says false)
     */
    public function isLineUp(): bool
    {
        return true;
    }

    /**
     * A line-up estimate carries no tier - the puzzle's tier stays on the list's own difficulty icon / corner
     */
    public function tierEstimated(): bool
    {
        return false;
    }

    /**
     * Marked estimated (dashed, "?") - the solo estimates' word for the same treatment
     */
    public function isEstimated(): bool
    {
        return $this->rough;
    }
}
