<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What v11's repeat (RepeatRefinementModel, README "Candidate v11") reads about one repeat next to v10's centre - every
 * number as of the solve, from one definition (PuzzleRepeatTerms) in the daily fit, the live statements and the
 * reconstruction.
 *
 * - $recentLog: the mean ln seconds of the player's last (up to) PuzzleRepeatTerms::RECENT solves of the puzzle
 * - $previousGapDays: days between the last two of them - null when there is only one
 * - $puzzleMiss: how other players' repeats of the puzzle came out against their prediction (shrunk)
 * - $gapDays, $spread, $group, $pieces: the repeat's own, like RepeatCorrectionInputs'
 */
readonly final class RepeatRefinementInputs
{
    public function __construct(
        public float $recentLog,
        public null|float $previousGapDays,
        public float $puzzleMiss,
        public int $gapDays,
        public int $pieces,
        public float $spread,
        public PiecesGroup $group,
    ) {
    }
}
