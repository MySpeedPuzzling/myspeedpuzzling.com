<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PopularWindow;

/**
 * The starting view of the puzzle database: the window actually shown (the switch marks it) with its ranking - null for
 * All time, which is the existing most-solved list - and the strips.
 */
readonly final class PopularPuzzlesView
{
    public function __construct(
        public PopularWindow $window,
        /** True when the visitor picked the window, false when the default view chose it (week, or its thin-window fallback) */
        public bool $chosen,
        public null|PopularPuzzlesList $list,
        public PopularStrips $strips,
    ) {
    }
}
