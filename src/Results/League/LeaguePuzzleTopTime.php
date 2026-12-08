<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * One of the fastest teams of a division on a puzzle: its place (equal times share it), the team and its time in
 * seconds - the round score the league counts (StandingCalculator::scoreOf(), finished results only).
 */
readonly final class LeaguePuzzleTopTime
{
    public function __construct(
        public int $place,
        public string $entrantId,
        public int $seconds,
    ) {
    }
}
