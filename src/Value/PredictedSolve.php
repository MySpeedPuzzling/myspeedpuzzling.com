<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One boxed solo solve with v12's and v7's stored prediction of it as a repeat (null = none) - what v13 is fitted on and
 * evaluated with. The moments are seconds since the epoch, wall time.
 */
readonly final class PredictedSolve
{
    public function __construct(
        public string $player,
        public string $puzzle,
        public int $seconds,
        public float $solved,
        public float $tracked,
        public null|int $v12,
        public null|int $v7,
        // v12's ranges - only the evaluation reads them
        public null|int $low80 = null,
        public null|int $low50 = null,
        public null|int $high50 = null,
        public null|int $high80 = null,
    ) {
    }
}
