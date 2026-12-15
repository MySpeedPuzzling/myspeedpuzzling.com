<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One earlier repeat of the player as v13 remembers it (UsualChangeHistory): its kind (UsualChange::kind()), how the time
 * really changed against the last one, how v12 expected it to change, and v12's miss - all logs, clipped. Solved and
 * recorded in seconds since the epoch, wall time.
 */
readonly final class PastRepeat
{
    public function __construct(
        public int $kind,
        public float $change,
        public float $expected,
        public float $miss,
        public float $solved,
        public float $tracked,
    ) {
    }
}
