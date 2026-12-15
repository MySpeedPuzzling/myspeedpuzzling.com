<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What v11's repeat (RepeatRefinementModel, README "Candidate v11") reads about one repeat next to v10's centre - every
 * number as of the solve, the player's own times from one definition (RecentPuzzleTimes) in the daily fit, the live
 * readers and the reconstruction.
 *
 * - $recentLog: the mean ln seconds of the player's last solves of the puzzle
 * - $previousGapDays: days between the last two of them - null when there is only one
 * - $statisticalSeconds: the statistical model's centre of the repeat (the pace term)
 * - $gapDays, $pieces, $spread, $group: the repeat's own, like RepeatCorrectionInputs'
 */
readonly final class RepeatRefinementInputs
{
    public function __construct(
        public float $recentLog,
        public null|float $previousGapDays,
        public int $statisticalSeconds,
        public int $gapDays,
        public int $pieces,
        public float $spread,
        public PiecesGroup $group,
    ) {
    }
}
