<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The player's last solve of a puzzle known before another one: its time, the days between them and how many solves of the
 * puzzle were known by then (UsualChangeHistory).
 */
readonly final class LastSolve
{
    public function __construct(
        public int $seconds,
        public float $gapDays,
        public int $solves,
    ) {
    }
}
