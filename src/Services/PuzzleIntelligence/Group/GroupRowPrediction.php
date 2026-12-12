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
}
