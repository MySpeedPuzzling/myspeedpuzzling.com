<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One solve on the record's plot (PredictionTrackRecord), over the zone it was in.
 */
readonly final class PredictionRecordDot
{
    public function __construct(
        // Percent of the plot's width
        public float $left,
        // From the bottom, 0 = the lowest
        public int $row,
        // It took longer than our range: a hollow dot
        public bool $longer,
        // The solve the card is about
        public bool $current,
    ) {
    }
}
