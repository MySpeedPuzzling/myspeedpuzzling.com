<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What became of the ticks "may solve in advance" (ChooseAdvanceSolvers)
 */
readonly final class AdvanceSolversChosen
{
    public function __construct(
        // How many of the shown people may now
        public int $count,
        // Somebody new was ticked, but the round records nothing - they did not get it, the rest is saved
        public bool $nobodyNew,
    ) {
    }
}
