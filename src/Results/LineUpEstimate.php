<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\EstimateCertainty;
use SpeedPuzzling\Web\Value\EstimateTime;
use SpeedPuzzling\Web\Value\LineUpEstimateBasis;
use SpeedPuzzling\Web\Value\PredictionWindow;

/**
 * One puzzle's time estimate for a line-up (docs/features/pair-team-predictions/README.md, "Contract between the forward
 * path and the UI"): the time, the 50 % and 80 % windows, what it rests on, and `rough` - D5: a low-confidence estimate
 * (a new line-up, guests, teams until their slice proves itself) is always shown, clearly marked: dashed outline, "?"
 * and "A rough estimate · not enough data on this line-up or puzzle yet" - never colour alone.
 *
 * Shown like the solo PersonalEstimate: the time rounded by EstimateTime inside the shown window, the windows by
 * PredictionWindow, the certainty bar and words from the 80 % range.
 */
readonly final class LineUpEstimate
{
    /** The certainty bar spans the time × 0.5 … × 1.5 (PersonalEstimate's) */
    private const float BAR_FROM = 0.5;
    private const float BAR_TO = 1.5;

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

    public function relativeWidth(): null|float
    {
        if ($this->predictedSeconds <= 0) {
            return null;
        }

        return max(0, $this->range80High - $this->range80Low) / $this->predictedSeconds;
    }

    public function certainty(): null|EstimateCertainty
    {
        $width = $this->relativeWidth();

        if ($width === null) {
            return null;
        }

        // D5: a rough estimate never reads "Quite sure", whatever its window says
        return $this->rough ? EstimateCertainty::Low : EstimateCertainty::fromRelativeWidth($width);
    }

    /**
     * Where the 80 % range sits on the certainty bar, as CSS insets in percent (PersonalEstimate::bar())
     *
     * @return null|array{left: int, right: int}
     */
    public function bar(): null|array
    {
        if ($this->predictedSeconds <= 0) {
            return null;
        }

        $low = $this->range80Low / $this->predictedSeconds;
        $high = $this->range80High / $this->predictedSeconds;
        $span = self::BAR_TO - self::BAR_FROM;

        $left = (int) round(max(0.0, min(0.48, ($low - self::BAR_FROM) / $span)) * 100);
        $right = (int) round(max(0.0, min(0.48, (self::BAR_TO - $high) / $span)) * 100);

        return ['left' => $left, 'right' => $right];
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
