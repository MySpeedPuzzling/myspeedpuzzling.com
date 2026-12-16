<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One bar of RecapTries: its time and the time saved since the try before, both in percent of the longest try
 */
readonly final class RecapTry
{
    public function __construct(
        public SolvedPuzzle $result,
        public int $seconds,
        public float $share,
        public float $savedShare,
        public bool $isCurrent,
        public bool $isBest,
        // The others wait behind "Show all", so that 25 tries are as tall as four
        public bool $shownFirst,
    ) {
    }
}
