<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Services\PuzzleIntelligence\OwnRecord;

/**
 * One earlier result with its stored base prediction, as v12 remembers it (OwnRecord): the signed miss, how large it was
 * against the stated range, the size group, and when it was solved and recorded (seconds since the epoch, wall time).
 */
readonly final class OwnResult
{
    private function __construct(
        public float $miss,
        public float $size,
        public PiecesGroup $group,
        public float $solved,
        public float $tracked,
    ) {
    }

    /**
     * Null when there is nothing to measure a miss against (no time, no prediction, a range without a width) - then the
     * result is left out, never a miss of 0.
     */
    public static function of(int $seconds, null|int $predicted, null|int $low80, null|int $high80, PiecesGroup $group, float $solved, float $tracked): null|self
    {
        if ($seconds <= 0 || $predicted === null || $predicted <= 0 || $low80 === null || $high80 === null || $low80 <= 0 || $high80 <= $low80) {
            return null;
        }

        $miss = OwnRecord::miss($seconds, $predicted);

        return new self($miss, OwnRecord::size($miss, $low80, $high80), $group, $solved, $tracked);
    }
}
