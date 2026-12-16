<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Group;

/**
 * One pair/team prediction (GroupPredictionModel::predictRow()), in log seconds - a row of GroupReplay, or a forward
 * estimate.
 */
readonly final class GroupRowPrediction
{
    /**
     * @param null|array{0: float, 1: float, 2: float, 3: float} $window 80 % low, 50 % low, 50 % high, 80 % high
     * @param null|array{0: float, 1: float, 2: float, 3: float} $baselineWindow
     */
    public function __construct(
        public float $centre,
        public null|array $window,
        public string $kind,
        public float $logDifficulty,
        public string $source,
        public float $base,
        public float $synergy,
        // null for a repeat after the own earlier time
        public null|float $puzzleOffset,
        public null|float $expectedError,
        public null|bool $rough,
        public string $bucket,
        public null|float $baselineCentre,
        public null|array $baselineWindow,
    ) {
    }

    /**
     * Whether a SHOWN estimate is rough (no "likely" 50 % range, only the wider one): the model's own flag (expected
     * error above GroupPredictionModel::ROUGH_ERROR), and always a prediction on a puzzle without any difficulty (no
     * solves, no picture estimate) unless it starts from the line-up's own earlier time - those first tries landed only
     * 35-39 % inside the 50 % window on every split (docs/features/pair-team-predictions/STATUS.md "Gate verdict after
     * step 1"). The stored replay rows keep the model's flag as it is; the forward path and the frozen shown
     * prediction read this.
     */
    public function shownAsRough(): bool
    {
        if ($this->rough !== false) {
            return true;
        }

        return $this->source === 'none' && $this->kind !== GroupReplay::KIND_OWN;
    }

    /**
     * Whether a rough estimate is rough because of the puzzle - nobody knows how hard it is (no solo times to learn it from,
     * no picture estimate) - read from the window bucket, which the frozen prediction stores too. True only where that is THE
     * reason: the model alone was sure ("firm" - the rule above made it rough), or the line-up has 10+ results together
     */
    public static function bucketIsRoughByPuzzle(null|string $bucket): bool
    {
        $parts = explode('|', $bucket ?? '');

        return count($parts) === 6
            && $parts[0] !== GroupReplay::KIND_OWN
            && $parts[3] === 'none'
            && ($parts[5] === 'firm' || $parts[1] === 'e10+');
    }
}
