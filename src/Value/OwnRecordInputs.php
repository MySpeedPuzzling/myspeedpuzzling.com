<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What v12 (OwnRecordModel, README "Candidate v12") reads about the player before one solve - made only by
 * Services\PuzzleIntelligence\OwnRecord, the one definition of the daily fit, the live readers and the reconstruction.
 *
 * - $own: the shrunk decayed mean of the signed misses of their earlier predictions of the same kind (repeats)
 * - $record / $sizeRecord: ln of how large their misses were against the stated ranges, all sizes / the same size group
 *   (0 = as the ranges say, positive = further off)
 * - $away: ln(1 + (days since they last solved or recorded anything - 7) ÷ 30), 0 within a week
 * - $returning: the same of the last break of 30+ days that is already over, fading with every result since
 * - $awayDays: the days themselves (null = no earlier result)
 */
readonly final class OwnRecordInputs
{
    public function __construct(
        public float $own = 0.0,
        public float $record = 0.0,
        public float $sizeRecord = 0.0,
        public float $away = 0.0,
        public float $returning = 0.0,
        public null|int $awayDays = null,
    ) {
    }
}
